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
 * FX-64: the GUI restore must not run inside the web request. Apache's Timeout 300 answered
 * HTTP 504 on a loaded host while the restore kept running. The module now asks the root
 * helper to start the restore as a transient systemd unit (backupengine --restore --detach)
 * and the page polls backupengine --restore-status.
 *
 *  1. process_restore() of modules/backup_restore/index.php with a stubbed slow helper (a
 *     foreground restore sleeps 6 s): the request returns at once, the helper got --detach and
 *     the page carries the status poller.
 *  2. The restore_status action turns the helper's status into JSON (ok, failed, running).
 *  3. backupengine --restore --detach validates the options as before, then hands the same
 *     restore to systemd-run (argv only) with its output in a root-only log; a second restore
 *     is refused while the unit is active.
 *  4. backupengine --restore-status reports running / ok / failed / none from the unit state
 *     and the exit marker in that log.
 *  5. FX-70 hardening: systemd-run gets --expand-environment=no; the start holds a root-only
 *     lock (refused when held or when it is a symlink) so a second start cannot truncate the log
 *     of a running restore; the exit marker counts only as the last non-empty line of the log of
 *     an inactive unit; the page stops polling after a bounded number of failed answers with a
 *     translated message; the --detach path refuses symlinked backups, a --tmpdir outside the
 *     backup directories and unknown components.
 *
 * Run: php tests/restore_detach_test.php   (exit code 1 on any FAIL)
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

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-restore-detach-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });

// Copy $src to $dst replacing quoted literals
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

// Stub binary: records "name\0arg1\0...\n" in $log, then runs $body (bash)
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

/* ------------------------------------------------------------------ */
/* 1-2. GUI: process_restore() and restore_status with a stub helper   */
/* ------------------------------------------------------------------ */
$guiLog = "$SCRATCH/gui-calls.log";
$helper = "$SCRATCH/bin/tlania-helper";
mkdir("$SCRATCH/bin", 0700);
// a foreground restore is slow (6 s), the detached start and the status query are quick
stubBin($helper, $guiLog,
    'case " $* " in'."\n".
    '  *" --restore-status "*) cat '.escapeshellarg("$SCRATCH/status.out").' 2>/dev/null ;;'."\n".
    '  *" --detach "*) ;;'."\n".
    '  *" --restore "*) sleep 6 ;;'."\n".
    'esac');

$mod = "$SCRATCH/web/modules/backup_restore";
copyReplacing("$BR/index.php", "$mod/index.php", array('/usr/bin/tlania-helper' => $helper));
$libSrc = file_get_contents("$BR/libs/backupFiles.lib.php");
file_put_contents("$SCRATCH/lib.tmp", $libSrc);
copyReplacing("$SCRATCH/lib.tmp", "$mod/libs/backupFiles.lib.php",
    (strpos($libSrc, "'/usr/bin/tlania-helper'") !== FALSE) ? array('/usr/bin/tlania-helper' => $helper) : array());
// framework libraries included by index.php: empty stand-ins; no platform layer (packages read as absent)
mkdir("$SCRATCH/web/libs", 0700, TRUE);
foreach (array('paloSantoConfig.class.php', 'paloSantoGrid.class.php') as $f) file_put_contents("$SCRATCH/web/libs/$f", "<?php\n");
file_put_contents("$SCRATCH/web/libs/TlaniaPlatform.class.php",
    "<?php class TlaniaPlatform { static function pkg(\$s) { throw new RuntimeException('x'); }"
    ." static function get(\$s) { throw new RuntimeException('x'); } }\n");

$backupDir = "$SCRATCH/backup";
mkdir($backupDir, 0700);
$backupName = 'tlaniabackup-20240101010101-ab.tar';
touch("$backupDir/$backupName");

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { $this->vars[$k] = $v; }
    function fetch($t) { return ''; }
}
function _tr($s) { return $s; }

chdir("$SCRATCH/web");
set_include_path("$SCRATCH/web".PATH_SEPARATOR.get_include_path());
require "$mod/index.php";

$smarty = new FakeSmarty();
$_POST = array('backup_file' => $backupName, 'as_db' => 'on', 'process' => 'Process', 'option_url' => 'restore');
$t0 = microtime(TRUE);
process_restore($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$elapsed = microtime(TRUE) - $t0;
$c = calls($guiLog);
ok($elapsed < 3, sprintf('process_restore returns at once with a slow helper (%.1f s)', $elapsed));
ok(count($c) == 1 && $c[0] === array('tlania-helper', 'backupengine', '--restore', '--detach',
        '--backupfile', $backupName, '--tmpdir', $backupDir, '--components', 'as_db'),
    'process_restore asks the helper for a detached restore with the validated options ('.json_encode($c).')');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, 'id="restore_status"') !== FALSE
        && strpos($msg, 'action=restore_status') !== FALSE && strpos($msg, 'rawmode=yes') !== FALSE,
    'process_restore shows the restore status poller');
$lost = 'The restore status could not be read: the session may have expired or the server is unavailable. Reload the page.';
ok(strpos($msg, 'data-lost-message="'.htmlspecialchars($lost, ENT_QUOTES, 'UTF-8').'"') !== FALSE,
    'FX-70: the poller carries the translated "session lost or server unavailable" message');
$tpl = file_get_contents("$BR/themes/default/backup.tpl");
ok(preg_match('/var\s+RESTORE_POLL_MAX_FAILURES\s*=\s*([0-9]+)\s*;/', $tpl, $m) && (int)$m[1] > 0 && (int)$m[1] <= 60
        && substr_count($tpl, 'restoreStatusFailed()') >= 2 && strpos($tpl, "getAttribute('data-lost-message')") !== FALSE
        && strpos($tpl, 'textContent') !== FALSE,
    'FX-70: backup.tpl stops polling after a bounded number of failed or non-JSON answers and shows that message as text');
foreach (array('en' => $lost,
    'es' => 'No se pudo consultar el estado de la restauración: la sesión pudo haber caducado o el servidor no está disponible. Recargue la página.')
    as $lang => $text) {
    $arrLangModule = array();
    include "$BR/lang/$lang.lang";
    ok(isset($arrLangModule[$lost]) && $arrLangModule[$lost] === $text, "FX-70: $lang.lang translates the lost-status message");
}
ok(strpos(file_get_contents("$BR/themes/default/backup.tpl"), 'restore_status') !== FALSE,
    'backup.tpl polls the restore status');

// an invalid name never reaches the helper
@unlink($guiLog);
$smarty = new FakeSmarty();
$_POST = array('backup_file' => 'x.tar;id', 'as_db' => 'on');
@process_restore($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');   // restore_form() sends a Location header
ok(count(calls($guiLog)) == 0, 'process_restore with an invalid backup name runs no helper');

// a refused start shows the helper output, escaped
@unlink($guiLog);
stubBin($helper, $guiLog, 'echo "ERR: a restore is already running <b>"; exit 1');
$smarty = new FakeSmarty();
$_POST = array('backup_file' => $backupName, 'as_db' => 'on');
process_restore($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$msg = isset($smarty->vars['ERROR_MSG']) ? (string)$smarty->vars['ERROR_MSG'] : '';
ok(strpos($msg, 'Could not restore from backup file') !== FALSE && strpos($msg, 'already running &lt;b&gt;') !== FALSE
        && strpos($msg, 'restore_status') === FALSE,
    'a refused start shows the escaped helper output and no poller');

// restore_status: JSON from the helper's status
stubBin($helper, $guiLog, 'cat '.escapeshellarg("$SCRATCH/status.out"));
$status = function ($text) use ($SCRATCH) {
    file_put_contents("$SCRATCH/status.out", $text);
    return function_exists('restore_status') ? json_decode(restore_status(), TRUE) : NULL;
};
$j = $status("STATE ok\nrestoring as_db\n");
ok(is_array($j) && $j['state'] === 'ok' && strpos($j['message'], 'Restore Complete!') !== FALSE,
    'restore_status: ok reports "Restore Complete!" ('.json_encode($j).')');
$j = $status("STATE failed\nERR: <mysql> failed\n");
ok(is_array($j) && $j['state'] === 'failed' && strpos($j['message'], 'Could not restore from backup file') !== FALSE
        && strpos($j['message'], 'ERR: &lt;mysql&gt; failed') !== FALSE,
    'restore_status: failed reports the escaped output');
$j = $status("STATE running\n");
ok(is_array($j) && $j['state'] === 'running', 'restore_status: running');
$j = $status("garbage\n");
ok(is_array($j) && $j['state'] === 'unknown', 'restore_status: unreadable helper answer is "unknown"');
ok(function_exists('getAction') && strpos(file_get_contents("$BR/index.php"), '"restore_status"') !== FALSE,
    'getAction routes action=restore_status');

/* ------------------------------------------------------------------ */
/* 3-4. backupengine --restore --detach / --restore-status             */
/* ------------------------------------------------------------------ */
$beLog = "$SCRATCH/be-calls.log";
$sdRun = "$SCRATCH/bin/systemd-run";
$sctl = "$SCRATCH/bin/systemctl";
stubBin($sdRun, $beLog, '');
// systemctl is-active: exit code from systemctl.rc (3 = inactive when absent)
stubBin($sctl, $beLog, 'if [ -f '.escapeshellarg("$sctl.rc").' ]; then exit $(cat '.escapeshellarg("$sctl.rc").'); fi; exit 3');
$restoreLog = "$SCRATCH/run/tlania-restore.log";
$restoreLock = "$SCRATCH/run/tlania-restore.lock";
mkdir("$SCRATCH/run", 0700);
$be = "$SCRATCH/be/backupengine";
copyReplacing("$PRIV/backupengine", $be, array(
    '/usr/bin/systemd-run'      => $sdRun,
    '/usr/bin/systemctl'        => $sctl,
    '/run/tlania-restore.log'   => $restoreLog,
    '/run/tlania-restore.lock'  => $restoreLock,
));
$cli = array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r',
    'define("TLANIA_HELPER_NO_MAIN", TRUE); require $argv[1];'
    .' $GLOBALS["BE_BACKUP_DIRS"] = array($argv[2]); exit(be_main(array_merge(array($argv[1]), array_slice($argv, 3))));',
    '--', $be, $backupDir);
// PEAR Console_Getopt itself raises a strlen(null) deprecation on some PHP 8.5 builds: not ours
$noPhp = function ($s) {
    foreach (explode("\n", $s) as $l)
        if (preg_match('/(Deprecated|Warning|Notice|Fatal error|Parse error):/', $l) && strpos($l, 'Console/Getopt.php') === FALSE) return FALSE;
    return TRUE;
};

list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db,fx_db')));
$c = calls($beLog);
$run = NULL;
foreach ($c as $call) if ($call[0] == 'systemd-run') $run = $call;
ok($rc === 0 && $noPhp($err), "backupengine --restore --detach exits 0 (rc=$rc err=".json_encode($err).')');
ok($run === array('systemd-run', '--quiet', '--collect', '--expand-environment=no', '--unit=tlania-restore',
        '--description=Tlania restore from the web interface',
        '--property=StandardOutput=append:'.$restoreLog, '--property=StandardError=inherit',
        '--', '/bin/sh', '-c', '"$@"; echo "BACKUPENGINE-EXIT rc=$?"', 'backupengine',
        $be, '--restore', '--backupfile', $backupName, '--tmpdir', $backupDir, '--components', 'as_db,fx_db'),
    'the restore runs as the transient unit tlania-restore with the same validated options ('.json_encode($run).')');
ok(is_file($restoreLog) && filesize($restoreLog) === 0 && (fileperms($restoreLog) & 0777) === 0600,
    'the restore log is truncated and root-only (0600)');
ok(is_file($restoreLock) && !is_link($restoreLock) && (fileperms($restoreLock) & 0777) === 0600,
    'FX-70: the start lock is a root-only regular file');

// options are still validated before anything starts
@unlink($beLog);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', 'x.tar;id',
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && strpos($err, 'Invalid backup file name') !== FALSE && count(calls($beLog)) == 0,
    '--detach with a hostile --backupfile is refused before systemd-run');
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', 'missing.tar',
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && count(calls($beLog)) == 0, '--detach with a missing backup file is refused before systemd-run');
list($rc, $out, $err) = runArgv(array_merge($cli, array('--backup', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && strpos($err, '--detach') !== FALSE && count(calls($beLog)) == 0, '--detach is only accepted with --restore');
// FX-70: the --detach path refuses what the foreground restore refuses
symlink("$backupDir/$backupName", "$backupDir/linked.tar");
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', 'linked.tar',
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && strpos($err, 'File not found') !== FALSE && count(calls($beLog)) == 0,
    'FX-70: --detach with a symlinked backup file is refused before systemd-run');
unlink("$backupDir/linked.tar");
mkdir("$SCRATCH/elsewhere", 0700);
copy("$backupDir/$backupName", "$SCRATCH/elsewhere/$backupName");
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', "$SCRATCH/elsewhere", '--components', 'as_db')));
ok($rc != 0 && strpos($err, 'Backup directory must be') !== FALSE && count(calls($beLog)) == 0,
    'FX-70: --detach with a --tmpdir outside the backup directories is refused before systemd-run');
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db,no_such_thing')));
ok($rc != 0 && strpos($err, 'unimplemented components: no_such_thing') !== FALSE && count(calls($beLog)) == 0,
    'FX-70: --detach with an unknown component is refused before systemd-run');

// FX-70: a start lock held by another start refuses this one and keeps the log
file_put_contents($restoreLog, "restoring\n");
$hLock = fopen($restoreLock, 'c');
flock($hLock, LOCK_EX);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
flock($hLock, LOCK_UN);
fclose($hLock);
$c = calls($beLog);
$sdCalls = array_filter($c, function ($call) { return $call[0] == 'systemd-run'; });
ok($rc != 0 && strpos($err, 'already') !== FALSE && count($sdCalls) == 0 && file_get_contents($restoreLog) === "restoring\n",
    'FX-70: a held start lock refuses a second start without systemd-run and keeps the log ('.json_encode($c).')');
// a symlinked lock or log is refused and its target is not touched
@unlink($beLog);
file_put_contents("$SCRATCH/victim", "keep\n");
unlink($restoreLock);
symlink("$SCRATCH/victim", $restoreLock);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
ok($rc != 0 && count(calls($beLog)) == 0 && file_get_contents("$SCRATCH/victim") === "keep\n",
    'FX-70: a symlinked start lock is refused before systemd-run');
unlink($restoreLock);
unlink($restoreLog);
symlink("$SCRATCH/victim", $restoreLog);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
$sdCalls = array_filter(calls($beLog), function ($call) { return $call[0] == 'systemd-run'; });
ok($rc != 0 && count($sdCalls) == 0 && file_get_contents("$SCRATCH/victim") === "keep\n",
    'FX-70: a symlinked restore log is refused before systemd-run and its target is kept');
unlink($restoreLog);

// a second restore is refused while the unit is active, and the running log is kept
file_put_contents($restoreLog, "restoring\n");
file_put_contents("$sctl.rc", '0');
@unlink($beLog);
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore', '--detach', '--backupfile', $backupName,
    '--tmpdir', $backupDir, '--components', 'as_db')));
$c = calls($beLog);
ok($rc != 0 && strpos($err, 'already running') !== FALSE && count($c) == 1
        && $c[0] === array('systemctl', '--quiet', 'is-active', 'tlania-restore.service')
        && file_get_contents($restoreLog) === "restoring\n",
    'a restore already running refuses a second one and keeps its log ('.json_encode($c).')');

// --restore-status
$st = function ($log, $active) use ($cli, $restoreLog, $sctl) {
    if (is_null($log)) @unlink($restoreLog); else file_put_contents($restoreLog, $log);
    file_put_contents("$sctl.rc", $active ? '0' : '3');
    return runArgv(array_merge($cli, array('--restore-status')));
};
list($rc, $out, $err) = $st("restoring as_db\n", TRUE);
ok($rc === 0 && $out === "STATE running\nrestoring as_db\n", '--restore-status: active unit is running ('.json_encode($out).')');
list($rc, $out, $err) = $st("restoring as_db\nBACKUPENGINE-EXIT rc=0\n", FALSE);
ok($rc === 0 && $out === "STATE ok\nrestoring as_db\n", '--restore-status: exit marker rc=0 is ok ('.json_encode($out).')');
list($rc, $out, $err) = $st("ERR: failed\nBACKUPENGINE-EXIT rc=1\n", FALSE);
ok($rc === 0 && $out === "STATE failed\nERR: failed\n", '--restore-status: exit marker rc=1 is failed');
list($rc, $out, $err) = $st("half done\n", FALSE);
ok($rc === 0 && $out === "STATE failed\nhalf done\n", '--restore-status: inactive unit without exit marker (killed) is failed');
list($rc, $out, $err) = $st(NULL, FALSE);
ok($rc === 0 && $out === "STATE none\n", '--restore-status: no log and no unit is none');
// FX-70: the exit marker counts only as the last non-empty line of the log of an inactive unit
list($rc, $out, $err) = $st("x\nBACKUPENGINE-EXIT rc=0\nmore\n", TRUE);
ok($rc === 0 && strpos($out, "STATE running\n") === 0, 'FX-70: --restore-status: marker before more output with the unit active is running ('.json_encode($out).')');
list($rc, $out, $err) = $st("x\nBACKUPENGINE-EXIT rc=0\n", TRUE);
ok($rc === 0 && strpos($out, "STATE running\n") === 0, 'FX-70: --restore-status: marker while the unit is still active is running');
list($rc, $out, $err) = $st("x\nBACKUPENGINE-EXIT rc=0\nmore\n", FALSE);
ok($rc === 0 && strpos($out, "STATE failed\n") === 0, 'FX-70: --restore-status: marker that is not the last line of an inactive unit is failed ('.json_encode($out).')');
list($rc, $out, $err) = $st("x\nBACKUPENGINE-EXIT rc=0\n\n\n", FALSE);
ok($rc === 0 && $out === "STATE ok\nx\n", 'FX-70: --restore-status: trailing blank lines after the marker are ignored ('.json_encode($out).')');
list($rc, $out, $err) = $st("x\nBACKUPENGINE-EXIT rc=0 junk\n", FALSE);
ok($rc === 0 && strpos($out, "STATE failed\n") === 0, 'FX-70: --restore-status: a malformed marker is not trusted');
file_put_contents("$SCRATCH/victim", "y\nBACKUPENGINE-EXIT rc=0\n");
@unlink($restoreLog);
symlink("$SCRATCH/victim", $restoreLog);
file_put_contents("$sctl.rc", '3');
list($rc, $out, $err) = runArgv(array_merge($cli, array('--restore-status')));
ok($rc === 0 && $out === "STATE none\n", 'FX-70: --restore-status: a symlinked log is none ('.json_encode($out).')');
unlink($restoreLog);
ok($noPhp($err), '--restore-status: no PHP messages');

echo ($fails == 0) ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails == 0 ? 0 : 1);
