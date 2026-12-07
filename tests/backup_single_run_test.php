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
 * R-29: dos respaldos no deben ejecutarse a la vez. Al lanzar el respaldo web dos veces seguidas ambos
 * terminaban. Ahora backupengine --backup (y --automatic, que usa la misma acción) toma un cerrojo
 * exclusivo de root con el mismo mecanismo que el inicio de la restauración (be_open_private_file + flock
 * sin bloqueo) y lo conserva hasta terminar; un segundo respaldo se rechaza con un mensaje claro.
 *
 *  1. Con el cerrojo tomado por otro proceso, --backup termina con error, dice que ya hay un respaldo
 *     en curso y no crea el archivo de respaldo.
 *  2. Con el cerrojo libre, --backup lo pasa (falla después por otra causa simulada) y el cerrojo es un
 *     archivo regular solo de root (0600); un cerrojo con enlace simbólico se rechaza sin tocar su destino.
 *  3. El módulo web muestra un mensaje traducido cuando el auxiliar rechaza el respaldo por ese motivo.
 *
 * Ejecución: php tests/backup_single_run_test.php   (código de salida 1 ante cualquier FAIL)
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

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-backup-single-run-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });

function runArgv(array $cmd)
{
    $p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($p), $out, $err);
}

/* ------------------------------------------------------------------ */
/* 1-2. backupengine --backup con el cerrojo tomado y libre            */
/* ------------------------------------------------------------------ */
$backupLock = "$SCRATCH/run/tlania-backup.lock";
mkdir("$SCRATCH/run", 0700);
$backupDir = "$SCRATCH/backup";
mkdir($backupDir, 0700);
// base de trabajo imposible: un respaldo que pasa el cerrojo falla después con FATAL, sin tocar el sistema
file_put_contents("$SCRATCH/notadir", "x\n");
$be = "$SCRATCH/be/backupengine";
mkdir(dirname($be), 0700);
// systemctl simulado: is-active sale con el código de systemctl.rc (3 = inactiva); systemd-run solo registra
$sbin = "$SCRATCH/sbin";
mkdir($sbin, 0700);
$sdLog = "$SCRATCH/systemd-run.log";
// con <unidad>.active solo esa unidad está activa
file_put_contents("$sbin/systemctl", "#!/bin/bash\n[ -f '$sbin/systemctl.rc' ] && exit \$(cat '$sbin/systemctl.rc')\n"
    ."[ -f '$sbin/'\"\${@: -1}\".active ] && exit 0\nexit 3\n");
file_put_contents("$sbin/systemd-run", "#!/bin/bash\necho \"\$*\" >> '$sdLog'\nexit 0\n");
chmod("$sbin/systemctl", 0755);
chmod("$sbin/systemd-run", 0755);
$code = file_get_contents("$PRIV/backupengine");
foreach (array('/usr/bin/systemctl' => "$sbin/systemctl", '/usr/bin/systemd-run' => "$sbin/systemd-run",
    '/run/tlania-restore.lock' => "$SCRATCH/run/tlania-restore.lock", '/run/tlania-restore.log' => "$SCRATCH/run/tlania-restore.log")
    as $from => $to) {
    if (strpos($code, "'$from'") === FALSE) ok(FALSE, "backupengine: expected literal '$from' to stub");
    $code = str_replace("'$from'", var_export($to, TRUE), $code);
}
file_put_contents($be, $code);
/* el cerrojo vive en $BE_SECRET_BASE (/run en producción), aquí el directorio run del área temporal.
 * Con BE_TEST_SLOW=<archivo> el plan tiene un componente de prueba slow_test que espera a que exista
 * <archivo> (y crea <archivo>.started al empezar): un respaldo real que se queda en curso. */
$cli = array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r',
    'define("TLANIA_HELPER_NO_MAIN", TRUE); require $argv[1];'
    .' function backupComponent_slowtest($t, &$c, $d) { $f = getenv("BE_TEST_SLOW"); touch("$f.started");'
    .'   while (!file_exists($f)) usleep(50000); return TRUE; }'
    .' if (getenv("BE_TEST_SLOW")) $GLOBALS["BACKUP_PLAN"]["test"]["slow_test"]'
    .'   = array("desc" => "slow", "components" => array(array("type" => "slowtest")));'
    .' $GLOBALS["BACKUP_PLAN_RESOLVED"] = TRUE;'   // sin capa de plataforma: el plan de prueba no la necesita
    .' $GLOBALS["BE_BACKUP_DIRS"] = array($argv[2], "/var/www/backup"); $GLOBALS["BE_WORK_BASE"] = $argv[3];'
    .' $GLOBALS["BE_SECRET_BASE"] = $argv[4];'
    .' exit(be_main(array_merge(array($argv[1]), array_slice($argv, 5))));',
    '--', $be, $backupDir, "$SCRATCH/notadir/work", "$SCRATCH/run");
$backupName = 'tlaniabackup-20240101010101-ab.tar';
$args = array('--backup', '--backupfile', $backupName, '--tmpdir', $backupDir, '--components', 'as_db');

ok(strpos(file_get_contents("$PRIV/backupengine"), "\$BE_SECRET_BASE.'/tlania-backup.lock'") !== FALSE,
    'backupengine keeps the backup lock in the root-only /run directory ($BE_SECRET_BASE)');

// 1. otro respaldo tiene el cerrojo
touch($backupLock);
$hLock = fopen($backupLock, 'c');
flock($hLock, LOCK_EX);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
flock($hLock, LOCK_UN);
fclose($hLock);
ok($rc != 0 && strpos($err, 'ERR: a backup is already running') !== FALSE && strpos($err, 'FATAL') === FALSE,
    'a second backup while the lock is held is refused with a clear message (rc='.$rc.' err='.json_encode($err).')');
ok(!file_exists("$backupDir/$backupName"), 'the refused backup creates no backup file');

// 2. cerrojo libre: el respaldo lo pasa y el cerrojo es solo de root
@unlink($backupLock);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok(strpos($err, 'already running') === FALSE && strpos($err, 'FATAL') !== FALSE,
    'previous behavior: with the lock free the backup goes on (err='.json_encode($err).')');
ok(is_file($backupLock) && !is_link($backupLock) && (fileperms($backupLock) & 0777) === 0600,
    'the backup lock is a root-only regular file (0600)');

// un cerrojo con enlace simbólico se rechaza y su destino no se toca
unlink($backupLock);
file_put_contents("$SCRATCH/victim", "keep\n");
chmod("$SCRATCH/victim", 0644);
symlink("$SCRATCH/victim", $backupLock);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
clearstatcache();
ok($rc != 0 && strpos($err, 'FATAL: failed to open') !== FALSE && file_get_contents("$SCRATCH/victim") === "keep\n"
        && (fileperms("$SCRATCH/victim") & 0777) === 0644,
    'a symlinked backup lock is refused and its target is left alone (err='.json_encode($err).')');
@unlink($backupLock);

/* ------------------------------------------------------------------ */
/* 2b. Respaldo y restauración se excluyen; respaldos reales simultáneos */
/* ------------------------------------------------------------------ */
// un respaldo con la unidad tlania-restore activa se rechaza
file_put_contents("$sbin/systemctl.rc", "0");
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
unlink("$sbin/systemctl.rc");
ok($rc != 0 && strpos($err, 'ERR: a restore is running') !== FALSE && strpos($err, 'FATAL') === FALSE,
    'a backup while the restore unit is active is refused (rc='.$rc.' err='.json_encode($err).')');

// una restauración desde la GUI con el cerrojo de respaldo tomado se rechaza sin systemd-run
touch("$backupDir/$backupName");
touch($backupLock);
$hLock = fopen($backupLock, 'c');
flock($hLock, LOCK_EX);
@unlink($sdLog);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && strpos($err, 'ERR: a backup is running') !== FALSE && !file_exists($sdLog),
    'a restore while a backup holds the lock is refused before systemd-run (rc='.$rc.' err='.json_encode($err).')');
// --automatic (cron) con el cerrojo tomado: rechazado, código 1
list($rc, $out, $err) = runArgv(array_merge($cli, array('--automatic')));
ok($rc === 1 && strpos($err, 'ERR: a backup is already running') !== FALSE,
    '--automatic while the backup lock is held is refused with exit 1 (rc='.$rc.' err='.json_encode($err).')');
flock($hLock, LOCK_UN);
fclose($hLock);
// comportamiento previo: con el cerrojo libre la restauración desde la GUI arranca
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc === 0 && file_exists($sdLog), 'previous behavior: with the backup lock free the restore starts (err='.json_encode($err).')');
unlink("$backupDir/$backupName");

// dos respaldos reales simultáneos: el segundo sale con 1 mientras el primero sigue y termina bien
mkdir("$SCRATCH/work", 0700);
$cliWork = $cli;
$cliWork[count($cliWork) - 2] = "$SCRATCH/work";
$slowArgs = array('--backup', '--tmpdir', $backupDir, '--components', 'slow_test');
$startSlow = function ($flag) use ($cliWork, $slowArgs) {
    putenv("BE_TEST_SLOW=$flag");
    $p = proc_open(array_merge($cliWork, $slowArgs), array(0 => array('file', '/dev/null', 'r'),
        1 => array('file', "$flag.out", 'w'), 2 => array('file', "$flag.err", 'w')), $pipes);
    putenv('BE_TEST_SLOW');
    for ($i = 0; $i < 200 && !file_exists("$flag.started"); $i++) usleep(50000);
    return $p;
};
$flag = "$SCRATCH/slow1";
$p1 = $startSlow($flag);
ok(file_exists("$flag.started"), 'the first backup is running (slow component started, err='
    .json_encode((string)@file_get_contents("$flag.err")).')');
list($rc, $out, $err) = runArgv(array_merge($cliWork, array('--backup', '--tmpdir', $backupDir, '--components', 'as_db')));
$st = proc_get_status($p1);
ok($rc === 1 && strpos($err, 'ERR: a backup is already running') !== FALSE && $st['running'],
    'a second real backup exits 1 while the first one keeps running (rc='.$rc.' err='.json_encode($err).')');
touch($flag);
$rc1 = proc_close($p1);
ok($rc1 === 0 && strpos((string)file_get_contents("$flag.err"), 'already running') === FALSE,
    'the first backup finishes normally (rc='.$rc1.' err='.json_encode((string)file_get_contents("$flag.err")).')');

// kill -9 del respaldo que tiene el cerrojo: el sistema libera el cerrojo y el siguiente respaldo avanza
$flag = "$SCRATCH/slow2";
$p2 = $startSlow($flag);
$st = proc_get_status($p2);
// proc_open ejecuta el comando directamente (argv), así que pid es el del propio respaldo
posix_kill($st['pid'], 9);
proc_close($p2);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok(file_exists("$flag.started") && strpos($err, 'already running') === FALSE && strpos($err, 'FATAL') !== FALSE,
    'after kill -9 of the holder the lock is released and the next backup goes on (err='.json_encode($err).')');

/* ------------------------------------------------------------------ */
/* 2c. Respaldo, restauración e importación se excluyen                */
/* ------------------------------------------------------------------ */
/* tlania-import (consola o unidad tlania-import-web) tiene tlania-import.lock exclusivo y el cerrojo de respaldo
 * mientras importa o revierte; un análisis (--dry-run) tiene tlania-import.lock compartido y nada más. */
$importLock = "$SCRATCH/run/tlania-import.lock";
$holdImport = function ($iMode, $bBackupToo) use ($importLock, $backupLock) {
    $h = array(fopen($importLock, 'c'));
    flock($h[0], $iMode);
    if ($bBackupToo) { $h[] = fopen($backupLock, 'c'); flock($h[1], LOCK_EX); }
    return $h;
};
$release = function (array $h) { foreach ($h as $x) { flock($x, LOCK_UN); fclose($x); } };
$restoreArgs = array('--restore', '--detach', '--backupfile', $backupName, '--tmpdir', $backupDir, '--components', 'as_db');
// una importación en curso (los dos cerrojos)
$held = $holdImport(LOCK_EX, TRUE);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE && strpos($err, 'FATAL') === FALSE,
    'a backup while an import runs is refused with a clear message (rc='.$rc.' err='.json_encode($err).')');
list($rc, $out, $err) = runArgv(array_merge($cli, array('--automatic')));
ok($rc === 1 && strpos($err, 'ERR: an import is running') !== FALSE,
    '--automatic while an import runs is refused with exit 1 (rc='.$rc.' err='.json_encode($err).')');
@unlink($sdLog);
touch("$backupDir/$backupName");
list($rc, $out, $err) = runArgv(array_merge($cli, $restoreArgs));
unlink("$backupDir/$backupName");
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE && !file_exists($sdLog),
    'a restore while an import runs is refused before systemd-run (rc='.$rc.' err='.json_encode($err).')');
$release($held);
// el arranque de una importación: tlania-import.lock exclusivo antes de tomar el cerrojo de respaldo
$held = $holdImport(LOCK_EX, FALSE);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE,
    'a backup while an import is starting (import lock only) is refused (err='.json_encode($err).')');
@unlink($sdLog);
touch("$backupDir/$backupName");
list($rc, $out, $err) = runArgv(array_merge($cli, $restoreArgs));
unlink("$backupDir/$backupName");
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE && !file_exists($sdLog),
    'a restore while an import is starting is refused before systemd-run (err='.json_encode($err).')');
$release($held);
// un análisis no cambia nada: el respaldo sigue (falla después por la causa simulada)
$held = $holdImport(LOCK_SH, FALSE);
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok(strpos($err, 'import') === FALSE && strpos($err, 'FATAL') !== FALSE,
    'a backup during an analysis (--dry-run) goes on (err='.json_encode($err).')');
$release($held);
/* la ventana de arranque de la importación web: tlaniaimport suelta el cerrojo de respaldo en cuanto systemd-run
 * arrancó la unidad tlania-import-web, antes de que tlania-import tome sus cerrojos. Mientras esa unidad está activa
 * con una importación (MODE import en tlania-import-web.info) cuenta como importación en curso; con un análisis no. */
$webInfo = "$SCRATCH/run/tlania-import-web.info";
touch("$sbin/tlania-import-web.service.active");
file_put_contents($webInfo, "MODE import\nFILE issabelbackup-20240101010101-ab.tar\n");
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE && strpos($err, 'FATAL') === FALSE,
    'a backup while the web import unit starts (no lock taken yet) is refused (rc='.$rc.' err='.json_encode($err).')');
@unlink($sdLog);
touch("$backupDir/$backupName");
list($rc, $out, $err) = runArgv(array_merge($cli, $restoreArgs));
unlink("$backupDir/$backupName");
ok($rc != 0 && strpos($err, 'ERR: an import is running') !== FALSE && !file_exists($sdLog),
    'a restore while the web import unit starts is refused before systemd-run (rc='.$rc.' err='.json_encode($err).')');
file_put_contents($webInfo, "MODE analyze\nFILE issabelbackup-20240101010101-ab.tar\n");
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok(strpos($err, 'import') === FALSE && strpos($err, 'FATAL') !== FALSE,
    'a backup during a web analysis goes on (err='.json_encode($err).')');
unlink("$sbin/tlania-import-web.service.active");
file_put_contents($webInfo, "MODE import\nFILE issabelbackup-20240101010101-ab.tar\n");
list($rc, $out, $err) = runArgv(array_merge($cli, $args));
ok(strpos($err, 'import') === FALSE && strpos($err, 'FATAL') !== FALSE,
    'the data of a finished web import (unit inactive) does not block a backup (err='.json_encode($err).')');
unlink($webInfo);
// comportamiento previo: sin importación la restauración desde la GUI arranca
@unlink($sdLog);
touch("$backupDir/$backupName");
list($rc, $out, $err) = runArgv(array_merge($cli, $restoreArgs));
unlink("$backupDir/$backupName");
ok($rc === 0 && file_exists($sdLog), 'previous behavior: with no import the restore starts (err='.json_encode($err).')');

/* ------------------------------------------------------------------ */
/* 3. El módulo web muestra el rechazo traducido                       */
/* ------------------------------------------------------------------ */
$helper = "$SCRATCH/bin/tlania-helper";
mkdir("$SCRATCH/bin", 0700);
file_put_contents($helper, "#!/bin/bash\necho 'ERR: a backup is already running' >&2\nexit 1\n");
chmod($helper, 0755);
$mod = "$SCRATCH/web/modules/backup_restore";
mkdir("$mod/libs", 0700, TRUE);
foreach (array('index.php', 'libs/backupFiles.lib.php') as $f)
    file_put_contents("$mod/$f", str_replace("'/usr/bin/tlania-helper'", var_export($helper, TRUE), file_get_contents("$BR/$f")));
mkdir("$SCRATCH/web/libs", 0700, TRUE);
foreach (array('paloSantoConfig.class.php', 'paloSantoGrid.class.php') as $f) file_put_contents("$SCRATCH/web/libs/$f", "<?php\n");
file_put_contents("$SCRATCH/web/libs/TlaniaPlatform.class.php",
    "<?php class TlaniaPlatform { static function pkg(\$s) { throw new RuntimeException('x'); }"
    ." static function get(\$s) { throw new RuntimeException('x'); } }\n");

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return ''; }
}
function _tr($s) { return $s; }

chdir("$SCRATCH/web");
set_include_path("$SCRATCH/web".PATH_SEPARATOR.get_include_path());
require "$mod/index.php";

$busy = 'Another backup is already running. Wait for it to finish and try again.';
$smarty = new FakeSmarty();
$_POST = array('process' => 'Process', 'as_db' => 'on');
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, $busy) !== FALSE && strpos($msg, 'Backup Complete!') === FALSE,
    'the web module shows that another backup is already running ('.json_encode($msg).')');
$arrLangModule = array();
include "$BR/lang/es.lang";
ok(isset($arrLangModule[$busy])
        && $arrLangModule[$busy] === 'Ya hay otro respaldo en curso. Espere a que termine e inténtelo de nuevo.',
    'es.lang translates the message');

// rechazos cruzados: respaldo durante una restauración y restauración durante un respaldo
$restoreBusy = 'A restore is running. Wait for it to finish and try again.';
file_put_contents($helper, "#!/bin/bash\necho 'ERR: a restore is running' >&2\nexit 1\n");
$smarty = new FakeSmarty();
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok($msg === $restoreBusy, 'the web module explains that a restore is running ('.json_encode($msg).')');
$backupBusy = 'A backup is running. Wait for it to finish and try again.';
file_put_contents($helper, "#!/bin/bash\necho 'ERR: a backup is running' >&2\nexit 1\n");
touch("$backupDir/$backupName");
$smarty = new FakeSmarty();
$_POST = array('backup_file' => $backupName, 'as_db' => 'on');
process_restore($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, $backupBusy) !== FALSE && strpos($msg, 'restore_status') === FALSE,
    'the web module explains that a backup is running when a restore is refused ('.json_encode($msg).')');
ok(isset($arrLangModule[$restoreBusy]) && $arrLangModule[$restoreBusy] === 'Hay una restauración en curso. Espere a que termine e inténtelo de nuevo.'
        && isset($arrLangModule[$backupBusy]) && $arrLangModule[$backupBusy] === 'Hay un respaldo en curso. Espere a que termine e inténtelo de nuevo.',
    'es.lang translates both messages');
$_POST = array('process' => 'Process', 'as_db' => 'on');

// respaldo o restauración durante una importación
$importBusy = 'An import is running. Wait for it to finish and try again.';
file_put_contents($helper, "#!/bin/bash\necho 'ERR: an import is running' >&2\nexit 1\n");
$smarty = new FakeSmarty();
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok($msg === $importBusy, 'the web module explains that an import is running when a backup is refused ('.json_encode($msg).')');
touch("$backupDir/$backupName");
$smarty = new FakeSmarty();
$_POST = array('backup_file' => $backupName, 'as_db' => 'on');
process_restore($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, $importBusy) !== FALSE && strpos($msg, 'restore_status') === FALSE,
    'the web module explains that an import is running when a restore is refused ('.json_encode($msg).')');
ok(isset($arrLangModule[$importBusy]) && $arrLangModule[$importBusy] === 'Hay una importación en curso. Espere a que termine e inténtelo de nuevo.',
    'es.lang translates the import message');
$_POST = array('process' => 'Process', 'as_db' => 'on');

// comportamiento previo: cualquier otro error muestra la salida del auxiliar
file_put_contents($helper, "#!/bin/bash\necho 'ERR: <disk> full' >&2\nexit 1\n");
$smarty = new FakeSmarty();
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, 'Could not generate backup file') !== FALSE && strpos($msg, 'ERR: &lt;disk&gt; full') !== FALSE
        && strpos($msg, $busy) === FALSE,
    'previous behavior: another failure shows the escaped helper output');

exit($fails > 0 ? 1 : 0);
