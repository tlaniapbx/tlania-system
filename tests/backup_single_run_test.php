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
copy("$PRIV/backupengine", $be);
// el cerrojo vive en $BE_SECRET_BASE (/run en producción), aquí el directorio run del área temporal
$cli = array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r',
    'define("TLANIA_HELPER_NO_MAIN", TRUE); require $argv[1];'
    .' $GLOBALS["BE_BACKUP_DIRS"] = array($argv[2]); $GLOBALS["BE_WORK_BASE"] = $argv[3];'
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

// comportamiento previo: cualquier otro error muestra la salida del auxiliar
file_put_contents($helper, "#!/bin/bash\necho 'ERR: <disk> full' >&2\nexit 1\n");
$smarty = new FakeSmarty();
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, 'Could not generate backup file') !== FALSE && strpos($msg, 'ERR: &lt;disk&gt; full') !== FALSE
        && strpos($msg, $busy) === FALSE,
    'previous behavior: another failure shows the escaped helper output');

exit($fails > 0 ? 1 : 0);
