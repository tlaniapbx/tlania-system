<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * Importar un respaldo de Issabel 5 desde Sistema › Respaldar/Restaurar (T16). La lista ofrece «Importar» para un
 * respaldo de Issabel 5; el módulo pide al auxiliar de root tlaniaimport que analice el respaldo (tlania-import
 * --dry-run) y, solo después de un análisis correcto del mismo archivo, que lo importe; ambos corren como la unidad
 * transitoria tlania-import-web y la página consulta su estado. Los respaldos de Tlania se siguen restaurando igual.
 *
 *  1. Lista: «Importar» para Issabel 5, «Restaurar» sin cambio para Tlania, aviso sin botón para lo no compatible.
 *  2. submit_import inicia el análisis (argv exacto al auxiliar) y muestra el consultor de estado; un respaldo que no
 *     es de Issabel 5 o un nombre no válido nunca llega al auxiliar.
 *  3. import_status convierte el estado del auxiliar en JSON (estado, modo, archivo, informe escapado, listo).
 *  4. process_import solo inicia la importación después de un análisis correcto del mismo archivo.
 *  5. El auxiliar tlaniaimport: valida el nombre, rechaza enlaces y archivos ausentes, entrega tlania-import a
 *     systemd-run (solo argv), no arranca con otra importación, una restauración o un respaldo en curso e informa
 *     running/ok/failed/none.
 *  6. Textos en en/es, ayuda actualizada.
 *
 * Ejecución: php tests/backup_restore_import_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$BR = "$REPO/modules/backup_restore";
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$fails = 0;

function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
}

function rmTree($path)
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $e) if ($e != '.' && $e != '..') rmTree("$path/$e");
    rmdir($path);
}

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-restore-import-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });

function copyReplacing($src, $dst, array $replace)
{
    $code = file_get_contents($src);
    foreach ($replace as $from => $to) {
        if (strpos($code, "'$from'") === FALSE) ok(FALSE, basename($src).": expected literal '$from' to stub");
        $code = str_replace("'$from'", var_export($to, TRUE), $code);
    }
    if (!is_dir(dirname($dst))) mkdir(dirname($dst), 0700, TRUE);
    file_put_contents($dst, $code);
}

// Binario stub: registra "name\0arg1\0...\n" en $log y luego ejecuta $body (bash)
function stubBin($path, $log, $body)
{
    file_put_contents($path, "#!/bin/bash\n".
        "{ printf '%s' ".escapeshellarg(basename($path))."; for a in \"\$@\"; do printf '\\0%s' \"\$a\"; done; printf '\\n'; } >> ".escapeshellarg($log)."\n".
        $body."\nexit 0\n");
    chmod($path, 0755);
}

function calls($log)
{
    $r = array();
    if (!file_exists($log)) return $r;
    foreach (explode("\n", rtrim(file_get_contents($log), "\n")) as $line) if ($line !== '') $r[] = explode("\0", $line);
    return $r;
}

function runArgv(array $cmd)
{
    $p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($p), $out, $err);
}

// tar de respaldo con backup/versions.xml
$OLD_PBX = 'is'.'sabel'.'pbx';
$backupDir = "$SCRATCH/backup";
mkdir($backupDir, 0700);
$mk = function ($name, $id, $ver) use ($SCRATCH, $backupDir) {
    $src = "$SCRATCH/src-$name";
    mkdir("$src/backup", 0700, TRUE);
    file_put_contents("$src/backup/versions.xml", '<?xml version="1.0"?>'."\n".'<versions><program id="'.$id.'" ver="'.$ver.'" rel="5"/></versions>');
    exec('tar -C '.escapeshellarg($src).' -cf '.escapeshellarg("$backupDir/$name").' backup/versions.xml');
    return $name;
};
$i5 = $mk('tlaniabackup-20261205215921-up.tar', $OLD_PBX, '2.12.0');
$tl = $mk('tlaniabackup-20261206000000-ab.tar', 'tlaniapbx', '2.12.3');
$i4 = $mk('tlaniabackup-20261206000001-i4.tar', $OLD_PBX, '2.11.6');

/* ------------------------------------------------------------------ */
/* Módulo web con un auxiliar simulado                                   */
/* ------------------------------------------------------------------ */
$guiLog = "$SCRATCH/gui-calls.log";
$helper = "$SCRATCH/bin/tlania-helper";
mkdir("$SCRATCH/bin", 0700);
$statusFile = "$SCRATCH/status.out";
// --imported: ningún respaldo importado en este sistema (la sección 8 cubre el respaldo ya importado)
$helperBody = 'case " $* " in'."\n".
    '  *" --status "*) cat '.escapeshellarg($statusFile).' 2>/dev/null ;;'."\n".
    '  *" --imported "*) echo "IMPORTED no" ;;'."\n".
    'esac';
stubBin($helper, $guiLog, $helperBody);

$mod = "$SCRATCH/web/modules/backup_restore";
copyReplacing("$BR/index.php", "$mod/index.php", array());
copyReplacing("$BR/libs/backupFiles.lib.php", "$mod/libs/backupFiles.lib.php", array('/usr/bin/tlania-helper' => $helper));
mkdir("$SCRATCH/web/libs", 0700, TRUE);
foreach (array('paloSantoConfig.class.php', 'paloSantoGrid.class.php') as $f) file_put_contents("$SCRATCH/web/libs/$f", "<?php\n");
file_put_contents("$SCRATCH/web/libs/TlaniaPlatform.class.php",
    "<?php class TlaniaPlatform { static function pkg(\$s) { throw new RuntimeException('x'); }"
    ." static function get(\$s) { throw new RuntimeException('x'); } }\n");

class FakeSmarty
{
    public $vars = array();
    public $fetched = array();
    function assign($k, $v = NULL) { $this->vars[$k] = $v; }
    function fetch($t) { $this->fetched[] = $t; return 'FETCHED:'.basename($t); }
}
$arrLangModule = array();
function _tr($s) { return isset($GLOBALS['arrLangModule'][$s]) ? $GLOBALS['arrLangModule'][$s] : $s; }
function getParameter($k) { return isset($_POST[$k]) ? $_POST[$k] : (isset($_GET[$k]) ? $_GET[$k] : NULL); }

chdir("$SCRATCH/web");
set_include_path("$SCRATCH/web".PATH_SEPARATOR.get_include_path());
require "$mod/index.php";

/* 1. lista */
$restore = "<input type='submit' name='submit_restore[b.tar]' value='Restore' class='button' />";
ok(backup_restore_list_action('b.tar', 'restore', FALSE) === $restore, 'a Tlania backup is still offered with Restore');
ok(backup_restore_list_action('b.tar', 'restore', TRUE) === "<input type='submit' name='submit_decrypt[b.tar]' value='Decrypt' class='button' />",
    'an encrypted cloud backup is still offered with Decrypt');
ok(backup_restore_list_action('b.tar', 'import', FALSE) === "<input type='submit' name='submit_import[b.tar]' value='Import' class='button' />",
    'an Issabel 5 backup is offered with Import ('.backup_restore_list_action('b.tar', 'import', FALSE).')');
ok(backup_restore_list_action('b.tar', 'unsupported', FALSE) === 'Unsupported backup: this version only restores Tlania backups',
    'an unsupported backup still shows its message and no action');
ok(backup_restore_file_kind("$backupDir/$i5") === 'import' && backup_restore_file_kind("$backupDir/$tl") === 'restore',
    'the kinds of the test backups (Issabel 5 import, Tlania restore)');
$_POST = array('submit_import' => array($i5 => 'Import'));
ok(getAction() === 'submit_import', 'getAction routes the Import button');
$_POST = array('process_import' => 'Import now', 'backup_file' => $i5);
ok(getAction() === 'process_import', 'getAction routes the import confirmation');
$_POST = array(); $_GET = array('action' => 'import_status');
ok(getAction() === 'import_status', 'getAction routes action=import_status');
$_GET = array();
$_POST = array('submit_restore' => array($tl => 'Restore'));
ok(getAction() === 'submit_restore', 'the restore action is unchanged');
$_POST = array();
// la restauración de un respaldo de Tlania sigue llegando al auxiliar de restauración, la de Issabel 5 no
$out = '';
@unlink($guiLog);
$rc = backup_restore_start_restore($tl, $backupDir, 'as_db', $out);
$c = calls($guiLog);
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'backupengine', '--restore', '--detach', '--backupfile', $tl,
    '--tmpdir', $backupDir, '--components', 'as_db'), 'a Tlania backup still goes to the detached restore ('.json_encode($c).')');
@unlink($guiLog);
$rc = backup_restore_start_restore($i5, $backupDir, 'as_db', $out);
ok($rc != 0 && count(calls($guiLog)) == 0, 'restoring an Issabel 5 backup is still refused before the helper');

/* 2. submit_import: análisis */
@unlink($guiLog);
$smarty = new FakeSmarty();
$_POST = array('submit_import' => array($i5 => 'Import'));
$html = import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$c = array_values(array_filter(calls($guiLog), function ($x) { return in_array('--start', $x, TRUE); }));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'analyze', '--file', $i5),
    'Import starts the analysis of that backup through the root helper ('.json_encode($c).')');
ok($html === 'FETCHED:import.tpl' && isset($smarty->vars['STATUS_URL'])
    && strpos($smarty->vars['STATUS_URL'], 'action=import_status') !== FALSE && strpos($smarty->vars['STATUS_URL'], 'rawmode=yes') !== FALSE
    && $smarty->vars['BACKUP_FILE'] === $i5, 'the import page polls import_status for that backup');
foreach (array($tl => 'a Tlania backup', $i4 => 'an Issabel 4 backup', 'x.tar;id' => 'an invalid name', 'missing.tar' => 'a missing file') as $name => $what) {
    @unlink($guiLog);
    $smarty = new FakeSmarty();
    $_POST = array('submit_import' => array($name => 'Import'));
    @import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
    ok(count(calls($guiLog)) == 0, "Import of $what runs no helper");
}
// el auxiliar rechaza el inicio (otra importación en curso): el mensaje se muestra escapado
stubBin($helper, $guiLog, 'case " $* " in *" --start "*) echo "ERR: an import is already running <b>"; exit 1;; esac');
$smarty = new FakeSmarty();
$_POST = array('submit_import' => array($i5 => 'Import'));
import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$msg = isset($smarty->vars['IMPORT_MESSAGE']) ? $smarty->vars['IMPORT_MESSAGE'] : '';
ok(strpos($msg, 'An import is already running') !== FALSE && strpos($msg, '<b>') === FALSE,
    'a refused start shows the reason, escaped ('.$msg.')');
// sin sondeo: el estado de la ejecución anterior (por ejemplo una importación terminada) no reemplaza el motivo
ok(isset($smarty->vars['STATUS_URL']) && $smarty->vars['STATUS_URL'] === '',
    'a refused start does not poll the status of the previous run (STATUS_URL '.json_encode(isset($smarty->vars['STATUS_URL']) ? $smarty->vars['STATUS_URL'] : NULL).')');
$tplSrc = file_get_contents("$BR/themes/default/import.tpl");
ok(preg_match("/if \\(!box \\|\\| !box.getAttribute\\('data-status-url'\\)\\) return;/", $tplSrc) === 1,
    'import.tpl does not poll without a status URL');
stubBin($helper, $guiLog, $helperBody);

/* 3. import_status */
$status = function ($text) use ($statusFile) {
    file_put_contents($statusFile, $text);
    $_GET = array();
    return json_decode(import_status(), TRUE);
};
$r = $status("STATE running\nMODE analyze\nFILE $i5\nnote: converting <x>\n");
ok(is_array($r) && $r['state'] === 'running' && $r['mode'] === 'analyze' && $r['file'] === $i5 && $r['ready'] === FALSE
    && strpos($r['output'], '&lt;x&gt;') !== FALSE && strpos($r['message'], 'Analysis in progress') !== FALSE,
    'import_status: a running analysis ('.json_encode($r).')');
$r = $status("STATE ok\nMODE analyze\nFILE $i5\npreconditions: all met\n");
ok($r['state'] === 'ok' && $r['ready'] === TRUE && strpos($r['message'], 'Analysis finished') !== FALSE,
    'import_status: a finished analysis offers the import');
$r = $status("STATE failed\nMODE analyze\nFILE $i5\ntlania-import: refused: x\n");
ok($r['state'] === 'failed' && $r['ready'] === FALSE && strpos($r['message'], 'Nothing was changed') !== FALSE,
    'import_status: a refused analysis');
$r = $status("STATE ok\nMODE import\nFILE $i5\ntlania-import: import finished\n");
ok($r['state'] === 'ok' && $r['mode'] === 'import' && $r['ready'] === FALSE && strpos($r['message'], 'Import finished') !== FALSE,
    'import_status: a finished import');
$r = $status("STATE failed\nMODE import\nFILE $i5\nSTEP\tmariadb\tfailed\n");
ok($r['state'] === 'failed' && strpos($r['message'], 'tlania-import --rollback') !== FALSE, 'import_status: a failed import');
$r = $status("STATE none\nMODE \nFILE \n");
ok($r['state'] === 'none', 'import_status: nothing started');
$r = $status("garbage\n");
ok($r['state'] === 'unknown', 'import_status: an unreadable answer is unknown');

/* 4. process_import */
$tryImport = function ($post) use ($SCRATCH, $backupDir, $guiLog) {
    @unlink($guiLog);
    $smarty = new FakeSmarty();
    $_POST = $post;
    @process_import($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
    $r = array();
    foreach (calls($guiLog) as $c) if (in_array('--start', $c, TRUE)) $r[] = $c;
    return array($r, $smarty);
};
file_put_contents($statusFile, "STATE running\nMODE analyze\nFILE $i5\n");
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5, 'keep_admin_password' => 'on'));
ok(count($c) == 0, 'the import does not start while the analysis is running');
file_put_contents($statusFile, "STATE failed\nMODE analyze\nFILE $i5\n");
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5));
ok(count($c) == 0, 'the import does not start after a refused analysis');
file_put_contents($statusFile, "STATE ok\nMODE analyze\nFILE $tl\n");
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5));
ok(count($c) == 0, 'the import does not start after the analysis of another file');
file_put_contents($statusFile, "STATE ok\nMODE analyze\nFILE $i5\n");
list($c, $sm) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5, 'keep_admin_password' => 'on'));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'import', '--file', $i5, '--keep-admin-password'),
    'after its analysis the import starts, keeping the admin password when checked ('.json_encode($c).')');
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'import', '--file', $i5),
    'without the checkbox the admin password of the backup is imported');
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $tl));
ok(count($c) == 0, 'a Tlania backup is never imported');

/* 5. auxiliar tlaniaimport */
$hLog = "$SCRATCH/h-calls.log";
$sdRun = "$SCRATCH/bin/systemd-run";
$sctl = "$SCRATCH/bin/systemctl";
// con sdrun.fail systemd-run no arranca la unidad (sale con error, como cuando systemd la rechaza)
stubBin($sdRun, $hLog, '[ -f '.escapeshellarg("$SCRATCH/sdrun.fail").' ] && { echo "Failed to start transient service unit: Unit tlania-import-web.service already exists." >&2; exit 1; }');
// systemctl is-active <unidad>: activa cuando existe el archivo <unidad>.active
stubBin($sctl, $hLog, 'u=${@: -1}; [ -f '.escapeshellarg("$SCRATCH/run").'"/$u.active" ] && exit 0; exit 3');
$run = "$SCRATCH/run";
mkdir($run, 0700);
$hdir = "$SCRATCH/priv";
mkdir($hdir, 0700);
copyReplacing("$PRIV/backupengine", "$hdir/backupengine", array('/usr/bin/systemctl' => $sctl));
copyReplacing("$PRIV/tlaniaimport", "$hdir/tlaniaimport", array(
    '/usr/bin/systemd-run' => $sdRun, '/usr/bin/systemctl' => $sctl, '/var/www/backup' => $backupDir, '/run' => $run));
$noPhp = function ($s) {
    foreach (explode("\n", $s) as $l)
        if (preg_match('/(Deprecated|Warning|Notice|Fatal error|Parse error):/', $l) && strpos($l, 'Console/Getopt.php') === FALSE) return FALSE;
    return TRUE;
};
$h = function (array $args) use ($hdir) { return runArgv(array_merge(array(PHP_BINARY, "$hdir/tlaniaimport"), $args)); };
list($rc, $out, $err) = $h(array('--start', 'analyze', '--file', $i5));
$c = array_values(array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; }));
ok($rc == 0 && count($c) == 1 && $c[0] === array('systemd-run', '--quiet', '--collect', '--expand-environment=no',
    '--unit=tlania-import-web', '--description=Tlania import of an Issabel 5 backup from the web interface',
    '--property=StandardOutput=append:'."$run/tlania-import-web.log", '--property=StandardError=inherit',
    '--', '/bin/sh', '-c', '"$@"; echo "TLANIA-IMPORT-EXIT rc=$?"', 'tlaniaimport',
    '/usr/bin/tlania-import', '--dry-run', '--', "$backupDir/$i5") && $noPhp($err),
    'tlaniaimport --start analyze hands tlania-import --dry-run to systemd-run, argv only (rc='.$rc.' '.$err.json_encode($c).')');
ok(is_file("$run/tlania-import-web.log") && (fileperms("$run/tlania-import-web.log") & 0777) == 0600
    && (fileperms("$run/tlania-import-web.info") & 0777) == 0600, 'the log and the run data are private (0600)');
@unlink($hLog);
list($rc) = $h(array('--start', 'import', '--file', $i5, '--keep-admin-password'));
$c = array_values(array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; }));
ok($rc == 0 && count($c) == 1 && array_slice($c[0], -4) === array('/usr/bin/tlania-import', '--keep-admin-password', '--', "$backupDir/$i5"),
    'tlaniaimport --start import runs the real import ('.json_encode($c).')');
symlink("$backupDir/$i5", "$backupDir/link.tar");
foreach (array(array(array('--start', 'analyze', '--file', '../x.tar'), 'a path'),
    array(array('--start', 'analyze', '--file', '-x.tar'), 'a name starting with -'),
    array(array('--start', 'analyze', '--file', 'missing.tar'), 'a missing file'),
    array(array('--start', 'analyze', '--file', 'link.tar'), 'a symbolic link'),
    array(array('--start', 'analyze', '--file', 'x.tgz'), 'a name that is not .tar'),
    array(array('--start', 'analyze', '--file', $i5, '--keep-admin-password'), '--keep-admin-password with analyze'),
    array(array('--start', 'rollback', '--file', $i5), 'an unknown mode'),
    array(array('--file', $i5), 'no --start')) as $case) {
    @unlink($hLog);
    list($rc) = $h($case[0]);
    $sd = array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; });
    ok($rc != 0 && count($sd) == 0, "tlaniaimport refuses {$case[1]} before systemd-run");
}
foreach (array('tlania-import-web' => 'an import', 'tlania-restore' => 'a restore') as $unit => $what) {
    touch("$run/$unit.service.active");
    @unlink($hLog);
    list($rc, $out, $err) = $h(array('--start', 'analyze', '--file', $i5));
    $sd = array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; });
    ok($rc != 0 && count($sd) == 0, "tlaniaimport does not start while $what is running ($err)");
    unlink("$run/$unit.service.active");
}
// un respaldo en curso tiene el cerrojo de respaldo de backupengine
$hl = fopen("$run/tlania-backup.lock", 'c');
flock($hl, LOCK_EX);
@unlink($hLog);
list($rc, $out, $err) = $h(array('--start', 'analyze', '--file', $i5));
$sd = array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; });
ok($rc != 0 && count($sd) == 0 && strpos($err, 'a backup is running') !== FALSE, 'tlaniaimport does not start while a backup is running');
flock($hl, LOCK_UN);
fclose($hl);
// una importación desde la consola (tlania-import.lock exclusivo): ni análisis ni importación desde la web
$hl = fopen("$run/tlania-import.lock", 'c');
flock($hl, LOCK_EX);
foreach (array('analyze', 'import') as $mode) {
    @unlink($hLog);
    list($rc, $out, $err) = $h(array('--start', $mode, '--file', $i5));
    $sd = array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; });
    ok($rc != 0 && count($sd) == 0 && strpos($err, 'ERR: an import is already running') !== FALSE,
        "tlaniaimport --start $mode does not start while tlania-import runs from the console ($err)");
}
flock($hl, LOCK_UN);
// un análisis desde la consola (compartido): el análisis web puede correr a la vez
flock($hl, LOCK_SH);
@unlink($hLog);
list($rc, $out, $err) = $h(array('--start', 'analyze', '--file', $i5));
$sd = array_filter(calls($hLog), function ($x) { return $x[0] == 'systemd-run'; });
ok($rc == 0 && count($sd) == 1, 'tlaniaimport --start analyze runs while a console analysis (--dry-run) runs ('.$err.')');
flock($hl, LOCK_UN);
fclose($hl);
/* un inicio que systemd-run no arranca no ejecutó nada: --status sigue mostrando la ejecución anterior (aquí el
 * análisis correcto, que permite reintentar «Importar ahora») y no una importación fallida con el informe vacío */
file_put_contents("$run/tlania-import-web.info", "MODE analyze\nFILE $i5\n");
file_put_contents("$run/tlania-import-web.log", "analysis report\nTLANIA-IMPORT-EXIT rc=0\n");
touch("$SCRATCH/sdrun.fail");
list($rc, $out, $err) = $h(array('--start', 'import', '--file', $i5));
unlink("$SCRATCH/sdrun.fail");
ok($rc != 0 && strpos($err, 'ERR: failed to start tlania-import-web.service') !== FALSE && strpos($err, 'already exists') !== FALSE,
    'a start that systemd-run refuses fails and reports why ('.json_encode($err).')');
list($rc, $out) = $h(array('--status'));
ok($out === "STATE ok\nMODE analyze\nFILE $i5\nanalysis report\n",
    '--status after a refused start shows the previous run, not a failed import ('.json_encode($out).')');
ok((fileperms("$run/tlania-import-web.log") & 0777) == 0600 && (fileperms("$run/tlania-import-web.info") & 0777) == 0600,
    'the restored log and run data stay private (0600)');
// sin ejecución anterior: tras un inicio no arrancado no queda estado (none)
unlink("$run/tlania-import-web.info");
unlink("$run/tlania-import-web.log");
touch("$SCRATCH/sdrun.fail");
list($rc) = $h(array('--start', 'analyze', '--file', $i5));
unlink("$SCRATCH/sdrun.fail");
list($rc2, $out) = $h(array('--status'));
ok($rc != 0 && strpos($out, "STATE none\n") === 0, '--status after a refused first start is none ('.json_encode($out).')');
// estado
file_put_contents("$run/tlania-import-web.info", "MODE analyze\nFILE $i5\n");
file_put_contents("$run/tlania-import-web.log", "note: x\nTLANIA-IMPORT-EXIT rc=0\n");
list($rc, $out) = $h(array('--status'));
ok($rc == 0 && $out === "STATE ok\nMODE analyze\nFILE $i5\nnote: x\n", '--status: ok ('.json_encode($out).')');
file_put_contents("$run/tlania-import-web.log", "tlania-import: refused: x\nTLANIA-IMPORT-EXIT rc=1\n");
list($rc, $out) = $h(array('--status'));
ok(strpos($out, "STATE failed\n") === 0, '--status: failed');
file_put_contents("$run/tlania-import-web.log", "step mariadb\n");
list($rc, $out) = $h(array('--status'));
ok(strpos($out, "STATE failed\n") === 0, '--status: a log without the exit line of an inactive unit is failed');
touch("$run/tlania-import-web.service.active");
list($rc, $out) = $h(array('--status'));
ok(strpos($out, "STATE running\nMODE analyze\n") === 0, '--status: running while the unit is active');
unlink("$run/tlania-import-web.service.active");
unlink("$run/tlania-import-web.log");
list($rc, $out) = $h(array('--status'));
ok(strpos($out, "STATE none\n") === 0, '--status: none without a log');

/* 6. textos y ayuda */
$es = array(
    'Import' => 'Importar',
    'Import now' => 'Importar ahora',
    'Keep the admin password of this system' => 'Conservar la contraseña de admin de este sistema',
);
$arrLangModule = array();
include "$BR/lang/es.lang";
foreach ($es as $k => $v) ok(isset($arrLangModule[$k]) && $arrLangModule[$k] === $v, "es.lang: $k => $v");
$keys = array();
foreach (array("$BR/index.php", "$BR/libs/backupFiles.lib.php", "$BR/themes/default/import.tpl") as $f) {
    if (!is_file($f)) { ok(FALSE, basename($f).' exists'); continue; }
    preg_match_all("/_tr\\('((?:[^'\\\\]|\\\\.)*)'\\)/", file_get_contents($f), $m);
    $keys = array_merge($keys, $m[1]);
}
$missing = array();
foreach (array('en', 'es') as $lang) {
    $arrLangModule = array();
    include "$BR/lang/$lang.lang";
    foreach (array_unique($keys) as $k) if (stripos($k, 'import') !== FALSE && !isset($arrLangModule[stripslashes($k)])) $missing[] = "$lang: $k";
}
ok(count($missing) == 0, 'every import text is in en.lang and es.lang ('.implode('; ', $missing).')');
$arrLangModule = array();
$hlp = file_get_contents("$BR/help/es.hlp");
ok(strpos($hlp, 'Importar') !== FALSE && strpos($hlp, 'migrate with tlania-import') === FALSE && strpos($hlp, 'tlania-export y tlania-import') === FALSE,
    'help/es.hlp explains the Import button');

/* 7. los avisos de éxito del módulo usan la caja de éxito del tema (mb_type 'success', tlania-theme _common/index.tpl);
 * los de error siguen sin mb_type (la caja por omisión) */
$smarty = new FakeSmarty();
backup_restore_notice_success($smarty, 'Upload successfully');
ok($smarty->vars === array('mb_message' => 'Upload successfully', 'mb_type' => 'success'),
    'a success notice assigns mb_message and mb_type success ('.json_encode($smarty->vars).')');
$src = file_get_contents("$BR/index.php");
foreach (array("_tr('SUCCESSFUL').\". \"._tr('EVERYDAYBACKUP')", "_tr('SUCCESSFUL').\". \"._tr('NOHEAVYCONTENT')", "_tr('SUCCESSFUL')", '_tr("Upload successfully")') as $m)
    ok(strpos($src, "backup_restore_notice_success(\$smarty, $m") !== FALSE, "index.php shows $m as a success notice");
ok(!preg_match('/assign\(\s*["\']mb_message["\']\s*,\s*_tr\(\s*["\'](SUCCESSFUL|Upload successfully)/', $src),
    'no success text is assigned as a plain (default) message box');
ok(substr_count($src, "mb_type") == 0, 'index.php sets mb_type only through backup_restore_notice_success()');

/* 8. Un respaldo que ya se importó en este sistema: el análisis avisa (mb_type warning) cuándo se importó y que
 * importarlo de nuevo reemplaza todo lo cambiado desde entonces; «Importar ahora» exige la casilla «Sí, importar de
 * nuevo», comprobada en el servidor. Otro respaldo sigue igual. La fuente es el estado de tlania-import
 * (/var/lib/tlania/import/state, solo de root) que lee el auxiliar: tlaniaimport --imported --file NOMBRE. */
$importedFile = "$SCRATCH/imported.out";
$helperBody8 = 'case " $* " in'."\n".
    '  *" --status "*) cat '.escapeshellarg($statusFile).' 2>/dev/null ;;'."\n".
    '  *" --imported "*) if [ "${@: -1}" = '.escapeshellarg($i5).' ]; then cat '.escapeshellarg($importedFile).'; else echo "IMPORTED no"; fi ;;'."\n".
    'esac';
stubBin($helper, $guiLog, $helperBody8);
file_put_contents($importedFile, "IMPORTED yes\nFINISHED 2026-12-07T00:04:17Z\n");
// 8.1 análisis de un respaldo ya importado: aviso de advertencia con la fecha y casilla de confirmación
@unlink($guiLog);
$smarty = new FakeSmarty();
$_POST = array('submit_import' => array($i5 => 'Import'));
import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$c = calls($guiLog);
$when = date('Y-m-d H:i', strtotime('2026-12-07T00:04:17Z'));
$mb = isset($smarty->vars['mb_message']) ? $smarty->vars['mb_message'] : '';
ok(isset($smarty->vars['mb_type']) && $smarty->vars['mb_type'] === 'warning'
    && strpos($mb, 'already imported') !== FALSE && strpos($mb, $when) !== FALSE && strpos($mb, 'replaces everything changed since') !== FALSE,
    'the analysis of an already imported backup shows a warning with the date ('.json_encode($smarty->vars).')');
ok(!empty($smarty->vars['REIMPORT']) && isset($smarty->vars['LBL_REIMPORT']) && $smarty->vars['LBL_REIMPORT'] === 'Yes, import it again',
    'the analysis page asks for the extra confirmation');
ok(in_array(array('tlania-helper', 'tlaniaimport', '--imported', '--file', $i5), $c, TRUE)
    && in_array(array('tlania-helper', 'tlaniaimport', '--start', 'analyze', '--file', $i5), $c, TRUE),
    'the page asks the root helper whether that backup was imported and still analyzes it ('.json_encode($c).')');
$tplSrc = file_get_contents("$BR/themes/default/import.tpl");
ok(preg_match('/\{if \$REIMPORT\}.*name="reimport_confirm" value="yes".*\{\$LBL_REIMPORT\}.*\{\/if\}/s', $tplSrc) === 1,
    'import.tpl shows the «Yes, import it again» checkbox when REIMPORT is set');
// 8.2 «Importar ahora» sin la casilla: rechazado en el servidor, no se llama al auxiliar
file_put_contents($statusFile, "STATE ok\nMODE analyze\nFILE $i5\npreconditions: all met\n");
list($c, $sm) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5, 'keep_admin_password' => 'on'));
$mb = isset($sm->vars['mb_message']) ? $sm->vars['mb_message'] : '';
ok(count($c) == 0 && isset($sm->vars['mb_type']) && $sm->vars['mb_type'] === 'warning' && strpos($mb, 'Yes, import it again') !== FALSE
    && !empty($sm->vars['REIMPORT']), 'Import now of an already imported backup without the confirmation is refused ('.json_encode($c).' '.$mb.')');
foreach (array('', 'no', 'on ') as $v) {
    list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5, 'reimport_confirm' => $v));
    ok(count($c) == 0, 'reimport_confirm='.json_encode($v).' is not a confirmation');
}
// 8.3 con la casilla: la importación arranca
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5, 'keep_admin_password' => 'on', 'reimport_confirm' => 'yes'));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'import', '--file', $i5, '--keep-admin-password'),
    'with «Yes, import it again» the import starts ('.json_encode($c).')');
// 8.4 si no se puede saber (respuesta ilegible del auxiliar) se exige igualmente la confirmación
file_put_contents($importedFile, "garbage\n");
list($c, $sm) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5));
ok(count($c) == 0 && isset($sm->vars['mb_type']) && $sm->vars['mb_type'] === 'warning',
    'when the helper cannot tell, Import now also needs the confirmation ('.json_encode($c).')');
file_put_contents($importedFile, "IMPORTED no\n");
@unlink($guiLog);
$smarty = new FakeSmarty();
$_POST = array('submit_import' => array($i5 => 'Import'));
import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
ok(!isset($smarty->vars['mb_message']) && !isset($smarty->vars['mb_type']) && empty($smarty->vars['REIMPORT']),
    'a backup that was not imported shows no warning ('.json_encode($smarty->vars).')');
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $i5));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'import', '--file', $i5),
    'a backup that was not imported starts without the extra confirmation');
// 8.5 otro respaldo (el registrado es $i5): comportamiento de hoy
$other = $mk('tlaniabackup-20261207000000-zz.tar', $OLD_PBX, '2.12.0');
file_put_contents($importedFile, "IMPORTED yes\nFINISHED 2026-12-07T00:04:17Z\n");
$smarty = new FakeSmarty();
$_POST = array('submit_import' => array($other => 'Import'));
import_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
ok(!isset($smarty->vars['mb_type']) && empty($smarty->vars['REIMPORT']), 'another backup shows no warning');
file_put_contents($statusFile, "STATE ok\nMODE analyze\nFILE $other\n");
list($c) = $tryImport(array('process_import' => 'x', 'backup_file' => $other));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'tlaniaimport', '--start', 'import', '--file', $other),
    'another backup imports without the extra confirmation ('.json_encode($c).')');
stubBin($helper, $guiLog, $helperBody);

// 8.6 el auxiliar: tlaniaimport --imported lee el estado de tlania-import (solo lectura)
$stateDir = "$SCRATCH/import-state";
mkdir($stateDir, 0700);
copyReplacing("$PRIV/tlaniaimport", "$hdir/tlaniaimport", array(
    '/usr/bin/systemd-run' => $sdRun, '/usr/bin/systemctl' => $sctl, '/var/www/backup' => $backupDir, '/run' => $run,
    '/var/lib/tlania/import' => $stateDir));
$steps = array();
foreach (explode(' ', 'restore-point mariadb names sqlite schema files mail dialplan firewall services verify') as $i => $st)
    $steps[$st] = array('status' => 'done', 'start' => sprintf('2026-12-06T23:%02d:00Z', 30 + $i), 'end' => sprintf('2026-12-06T23:%02d:30Z', 30 + $i));
$steps['verify']['end'] = '2026-12-07T00:04:17Z';
$writeState = function ($path, $steps) use ($stateDir) {
    file_put_contents("$stateDir/state", json_encode(array('export_sha256' => str_repeat('a', 64), 'export_path' => $path,
        'created_utc' => '2026-12-06T23:30:27Z', 'steps' => $steps, 'flags' => array())));
};
list($rc, $out, $err) = $h(array('--imported', '--file', $i5));
ok($rc == 0 && $out === "IMPORTED no\n" && $noPhp($err), '--imported without a recorded import: no ('.json_encode($out).$err.')');
$writeState("$backupDir/$i5", $steps);
list($rc, $out, $err) = $h(array('--imported', '--file', $i5));
ok($rc == 0 && $out === "IMPORTED yes\nFINISHED 2026-12-07T00:04:17Z\n" && $noPhp($err),
    '--imported for the finished import of that backup: yes and when it finished ('.json_encode($out).$err.')');
list($rc, $out) = $h(array('--imported', '--file', $other));
ok($rc == 0 && $out === "IMPORTED no\n", '--imported for another backup: no ('.json_encode($out).')');
$failed = $steps;
$failed['schema']['status'] = 'failed';
$failed['files']['status'] = 'pending';
$writeState("$backupDir/$i5", $failed);
list($rc, $out) = $h(array('--imported', '--file', $i5));
ok($rc == 0 && $out === "IMPORTED no\n", '--imported for a failed (resumable) import: no ('.json_encode($out).')');
file_put_contents("$stateDir/state", "{not json");
list($rc, $out) = $h(array('--imported', '--file', $i5));
ok($rc == 0 && $out === "IMPORTED unknown\n", '--imported with an unreadable state: unknown ('.json_encode($out).')');
unlink("$stateDir/state");
$writeState("$backupDir/$i5", $steps);
rename("$stateDir/state", "$SCRATCH/state.real");
symlink("$SCRATCH/state.real", "$stateDir/state");
list($rc, $out) = $h(array('--imported', '--file', $i5));
ok($rc == 0 && $out === "IMPORTED unknown\n", '--imported does not follow a symbolic link as the state ('.json_encode($out).')');
unlink("$stateDir/state");
foreach (array(array('--imported', '--file', '../x.tar'), array('--imported'), array('--imported', '--file', $i5, '--keep-admin-password')) as $a) {
    @unlink($hLog);
    list($rc, $out) = $h($a);
    ok($rc != 0 && strpos($out, 'IMPORTED') === FALSE && count(calls($hLog)) == 0, 'tlaniaimport refuses '.implode(' ', $a));
}

/* 9. textos y ayuda de la reimportación */
$arrLangModule = array();
include "$BR/lang/es.lang";
ok(isset($arrLangModule['Yes, import it again']) && $arrLangModule['Yes, import it again'] === 'Sí, importar de nuevo',
    'es.lang: Yes, import it again => Sí, importar de nuevo');
$keys = array();
foreach (array("$BR/index.php", "$BR/libs/backupFiles.lib.php", "$BR/themes/default/import.tpl") as $f) {
    preg_match_all("/_tr\\('((?:[^'\\\\]|\\\\.)*)'\\)/", file_get_contents($f), $m);
    $keys = array_merge($keys, $m[1]);
}
$missing = array();
foreach (array('en', 'es') as $lang) {
    $arrLangModule = array();
    include "$BR/lang/$lang.lang";
    foreach (array_unique($keys) as $k) if (stripos($k, 'again') !== FALSE && !isset($arrLangModule[stripslashes($k)])) $missing[] = "$lang: $k";
}
ok(count($missing) == 0, 'every re-import text is in en.lang and es.lang ('.implode('; ', $missing).')');
$arrLangModule = array();
ok(strpos(file_get_contents("$BR/help/es.hlp"), 'Sí, importar de nuevo') !== FALSE
    && strpos(file_get_contents("$BR/help/en.hlp"), 'Yes, import it again') !== FALSE, 'the help explains the re-import confirmation');

echo ($fails ? "FAILED: $fails check(s)\n" : "OK\n");
exit($fails ? 1 : 0);
