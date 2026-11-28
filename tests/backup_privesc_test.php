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
 * Privilege-boundary tests of the root helper backupengine (sudo tlania-helper backupengine,
 * argv chosen by the web user asterisk).
 *
 *  1. Backup never follows a symlink an unprivileged user planted: a file component
 *     (/var/www/db/calendar.db -> /etc/shadow), a symlinked parent directory of a dir
 *     component, a symlinked pathlist directory or member. A non-regular file (fifo) is
 *     not copied. The final tarball is not world-readable. A legitimate backup and restore
 *     round trip of the same components still works, and a symlink inside a backed-up tree
 *     is archived as a symlink, never as its target's content.
 *  2. Restore of the root-only /etc/dahdi files validates their content: init.conf (sourced
 *     by the DAHDI init scripts as root) only takes plain KEY=VALUE settings, modules only
 *     module names (the rule of dahdiconfig), system.conf and the span files only plain
 *     tokens. An invalid file is not installed; valid ones still restore.
 *  3. The account restore of the mysql_db component never grants on the MariaDB system
 *     databases.
 *
 * The root-only half (the real /etc/dahdi writer, ownership, the attack as the asterisk user)
 * is tests/backup_privesc_root_test.sh, which runs only as root inside a container.
 *
 * Run: php tests/backup_privesc_test.php   (BACKUPENGINE=/path to test another copy)
 * Prints PASS/FAIL per check, exit 1 when any fails. Scratch state lives in a private
 * directory under the system temporary directory; removed on success, kept (path printed) on failure.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$ENGINE = getenv('BACKUPENGINE') ?: "$PRIV/backupengine";
$failures = 0;

function check($bCondition, $sLabel)
{
    global $failures;
    print ($bCondition ? 'PASS' : 'FAIL').": $sLabel\n";
    if (!$bCondition) $failures++;
}

class ExitException extends Exception {}
function error_exit($sMsg, $errorcode = 1)
{
    throw new ExitException($sMsg);
}

function rm_tree($d)
{
    if (is_link($d) || (file_exists($d) && !is_dir($d))) { unlink($d); return; }
    if (!is_dir($d)) return;
    @chmod($d, 0700);
    foreach (scandir($d) as $e) {
        if ($e == '.' || $e == '..') continue;
        rm_tree("$d/$e");
    }
    rmdir($d);
}

function run_argv(array $argv)
{
    $p = proc_open($argv, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'),
        2 => array('pipe', 'w')), $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return array(proc_close($p), $out, $err);
}

// Runs $fn with the helper's stdout discarded (its stderr stays visible); returns array(result)
function quiet($fn)
{
    ob_start();
    try {
        $r = $fn();
    } catch (ExitException $e) {
        $r = 'exit';
    }
    ob_end_clean();
    return array($r);
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-backup-privesc-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
print "scratch: $SCRATCH\n";
$ME = posix_getpwuid(posix_geteuid())['name'];

// runuser/setsid stubs: the restore workers run as the current user
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
chmod("$stubDir/runuser", 0755);
chmod("$stubDir/setsid", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

ob_start();
require_once $ENGINE;
ob_end_clean();

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secretbase";
mkdir("$SCRATCH/secretbase", 0700);

$live = "$SCRATCH/live";
$secret = "$SCRATCH/secret";     // stands for root-only files (/etc/shadow, /root)
$outDir = "$SCRATCH/backups";
mkdir($outDir);

$dahdi = $GLOBALS['BACKUP_PLAN']['asterisk']['as_dahdi']['components'][0];
$dahdi['parentdir'] = "$live/etc";
$GLOBALS['BACKUP_PLAN'] = array('grp' => array(
    'calendar_db' => array('desc' => 'calendar', 'components' => array(array('type' => 'sqlitedb',
        'path' => "$live/db/calendar.db", 'restoreperm' => 0644, 'restoreown' => array($ME, $ME)))),
    'astdb' => array('desc' => 'astdb', 'components' => array(array('type' => 'file',
        'path' => array("$live/lib/astdb.sqlite3", "$live/lib/astdb"),
        'restoreperm' => 0664, 'restoreown' => array($ME, $ME)))),
    'agi' => array('desc' => 'agi-bin', 'components' => array(array('type' => 'dirkeep',
        'parentdir' => "$live/lib", 'dirname' => 'agi-bin', 'backupfile' => 'agi.tgz'))),
    'sounds' => array('desc' => 'sounds', 'components' => array(array('type' => 'dir',
        'parentdir' => "$live/lib/sounds", 'dirname' => 'custom', 'backupfile' => 'sounds.tgz'))),
    'fop' => array('desc' => 'fop', 'components' => array(array('type' => 'dir',
        'parentdir' => "$live/web/", 'pathlist' => array('fw_fop/*.cfg', 'fw_fop/*.txt'),
        'backupfile' => 'fop.tgz', 'mustExist' => 'no', 'optional' => TRUE))),
    'dahdi' => array('desc' => 'dahdi', 'components' => array($dahdi)),
));

function reset_live()
{
    global $live, $secret;
    rm_tree($live); rm_tree($secret);
    mkdir("$secret/custom", 0700, TRUE);
    file_put_contents("$secret/shadow", "root:SECRET-HASH:19000::::::\n");
    file_put_contents("$secret/custom/s.wav", "SECRET-DIR\n");
    file_put_contents("$secret/x.cfg", "SECRET-CFG\n");
    mkdir("$live/db", 0755, TRUE);
    file_put_contents("$live/db/calendar.db", "CALENDAR-DATA\n");
    chmod("$live/db/calendar.db", 0640);
    mkdir("$live/lib/agi-bin", 0755, TRUE);
    file_put_contents("$live/lib/astdb.sqlite3", "ASTDB-DATA\n");
    file_put_contents("$live/lib/agi-bin/a.agi", "AGI\n");
    mkdir("$live/lib/sounds/custom", 0755, TRUE);
    file_put_contents("$live/lib/sounds/custom/hello.wav", "WAV\n");
    mkdir("$live/web/fw_fop", 0755, TRUE);
    file_put_contents("$live/web/fw_fop/op.cfg", "CFG\n");
    file_put_contents("$live/web/fw_fop/op.txt", "TXT\n");
    mkdir("$live/etc/dahdi", 0755, TRUE);
    file_put_contents("$live/etc/dahdi/init.conf", "# original\n");
    file_put_contents("$live/etc/dahdi/modules", "dahdi\nwctdm24xxp\n");
}

$iBackup = 0;
// Backup of $sComponents; returns array(result, tarball path, extracted tree)
function do_backup($sComponents)
{
    global $outDir, $SCRATCH, $iBackup;
    $sName = 'b'.(++$iBackup).'.tar';
    list($r) = quiet(function () use ($sName, $outDir, $sComponents) {
        return action_runBackup(array(array(array('--backupfile', $sName), array('--tmpdir', $outDir),
            array('--components', $sComponents)), array()));
    });
    $sTree = "$SCRATCH/x$iBackup";
    mkdir($sTree);
    if (is_file("$outDir/$sName")) {
        run_argv(array('tar', '-C', $sTree, '-xf', "$outDir/$sName"));
        foreach (glob("$sTree/backup/*.tgz") as $t) {
            mkdir("$t.d");
            run_argv(array('tar', '-C', "$t.d", '-xzf', $t));
        }
    }
    return array($r, "$outDir/$sName", $sTree);
}

// All regular-file bytes of a tree (symlinks are not followed)
function tree_bytes($d)
{
    $s = '';
    foreach (scandir($d) ?: array() as $e) {
        if ($e == '.' || $e == '..') continue;
        $p = "$d/$e";
        if (is_link($p)) continue;
        if (is_dir($p)) $s .= tree_bytes($p);
        elseif (is_file($p)) $s .= file_get_contents($p);
    }
    return $s;
}

function no_secret($sTree)
{
    $s = tree_bytes($sTree);
    return strpos($s, 'SECRET') === FALSE;
}

/* ------------------------------------------------------------------------ */
/* 1. legitimate backup and restore round trip                             */
/* ------------------------------------------------------------------------ */
reset_live();
symlink("$secret/shadow", "$live/lib/agi-bin/link.agi");   // a symlink inside a backed-up tree
list($r, $tar, $tree) = do_backup('calendar_db,astdb,agi,sounds,fop,dahdi');
check($r === TRUE && is_file($tar), 'legitimate backup of file, dir, dirkeep and pathlist components succeeds');
check(@file_get_contents("$tree/backup/calendar.db") === "CALENDAR-DATA\n", 'file component content is in the backup');
check(is_file("$tree/backup/calendar.db") && (fileperms("$tree/backup/calendar.db") & 0777) === 0640,
    'file component keeps its mode (0640) inside the backup instead of widening it');
check(@file_get_contents("$tree/backup/sounds.tgz.d/custom/hello.wav") === "WAV\n", 'dir component content is in the backup');
check(@file_get_contents("$tree/backup/fop.tgz.d/fw_fop/op.cfg") === "CFG\n"
    && @file_get_contents("$tree/backup/fop.tgz.d/fw_fop/op.txt") === "TXT\n", 'pathlist component content is in the backup');
check(is_link("$tree/backup/agi.tgz.d/agi-bin/link.agi") && no_secret($tree),
    'a symlink inside a backed-up tree is archived as a symlink, never as its target');
check(is_file($tar) && (fileperms($tar) & 0007) === 0, 'the backup tarball is not world-readable');
unlink("$live/lib/agi-bin/link.agi");

// restore the backup over a changed system
file_put_contents("$live/db/calendar.db", "CHANGED\n");
file_put_contents("$live/lib/sounds/custom/hello.wav", "CHANGED\n");
file_put_contents("$live/web/fw_fop/op.cfg", "CHANGED\n");
file_put_contents("$live/etc/dahdi/modules", "changed\n");
list($r) = quiet(function () use ($tar, $outDir) {
    return action_runRestore(array(array(array('--backupfile', basename($tar)), array('--tmpdir', $outDir),
        array('--components', 'calendar_db,sounds,fop,dahdi')), array()));
});
check($r === TRUE, 'the legitimate backup restores');
check(@file_get_contents("$live/db/calendar.db") === "CALENDAR-DATA\n"
    && @file_get_contents("$live/lib/sounds/custom/hello.wav") === "WAV\n"
    && @file_get_contents("$live/web/fw_fop/op.cfg") === "CFG\n", 'file, dir and pathlist components round-trip');
check(@file_get_contents("$live/etc/dahdi/modules") === "dahdi\nwctdm24xxp\n"
    && @file_get_contents("$live/etc/dahdi/init.conf") === "# original\n", 'valid /etc/dahdi files round-trip');

/* ------------------------------------------------------------------------ */
/* 2. backup: planted symlinks are never followed                          */
/* ------------------------------------------------------------------------ */
// PoC: ln -s /etc/shadow /var/www/db/calendar.db; backupengine --backup --components calendar_db
reset_live();
unlink("$live/db/calendar.db");
symlink("$secret/shadow", "$live/db/calendar.db");
list($r, $tar, $tree) = do_backup('calendar_db');
check(no_secret($tree) && !file_exists("$tree/backup/calendar.db"),
    'file component: a symlink planted at the component path is not followed (no secret in the backup)');
check($r === FALSE, 'file component: the refused symlink is reported as a failed component');

// the first existing entry of a path list is a symlink
reset_live();
unlink("$live/lib/astdb.sqlite3");
symlink("$secret/shadow", "$live/lib/astdb.sqlite3");
list($r, $tar, $tree) = do_backup('astdb');
check(no_secret($tree), 'file component with alternative paths: a symlinked path is not followed');

// the directory holding the file is a symlink planted in a user-owned directory
reset_live();
rm_tree("$live/db");
mkdir("$secret/db", 0700);
file_put_contents("$secret/db/calendar.db", "SECRET-DB\n");
symlink("$secret/db", "$live/db");
list($r, $tar, $tree) = do_backup('calendar_db');
check(no_secret($tree), 'file component: a symlinked parent directory planted by the user is not followed');

// a fifo (or any non-regular file) is not read
reset_live();
unlink("$live/db/calendar.db");
posix_mkfifo("$live/db/calendar.db", 0600);
list($r, $tar, $tree) = do_backup('calendar_db');
check(!file_exists("$tree/backup/calendar.db"), 'file component: a fifo at the component path is not copied');

// dir component whose parent directory (owned by the user) was replaced by a symlink
reset_live();
rm_tree("$live/lib/sounds");
symlink($secret, "$live/lib/sounds");
list($r, $tar, $tree) = do_backup('sounds');
check(no_secret($tree), 'dir component: a symlinked parent directory planted by the user is not followed');
check($r === FALSE, 'dir component: the refused parent symlink is reported as a failed component');

// dir component whose top directory is a symlink
reset_live();
rm_tree("$live/lib/agi-bin");
symlink("$secret/custom", "$live/lib/agi-bin");
list($r, $tar, $tree) = do_backup('agi');
check(no_secret($tree), 'dir component: a symlinked top directory planted by the user is not followed');

// pathlist: the matched directory is a symlink
reset_live();
rm_tree("$live/web/fw_fop");
symlink($secret, "$live/web/fw_fop");
list($r, $tar, $tree) = do_backup('fop');
check(no_secret($tree), 'pathlist component: a symlinked directory planted by the user is not followed');

// pathlist: a matched member is a symlink
reset_live();
symlink("$secret/x.cfg", "$live/web/fw_fop/evil.cfg");
list($r, $tar, $tree) = do_backup('fop');
check(no_secret($tree) && @file_get_contents("$tree/backup/fop.tgz.d/fw_fop/op.cfg") === "CFG\n",
    'pathlist component: a symlinked member is skipped, the regular members are still backed up');

/* ------------------------------------------------------------------------ */
/* 3. restore: the root-only /etc/dahdi files are validated                 */
/* ------------------------------------------------------------------------ */
// PoC: a crafted backup in /var/www/backup overwrites /etc/dahdi/init.conf (sourced as root)
function dahdi_backup($sName, array $files)
{
    global $SCRATCH, $outDir;
    $d = "$SCRATCH/craft-$sName";
    rm_tree($d);
    mkdir("$d/backup", 0755, TRUE);
    mkdir("$d/x/dahdi", 0755, TRUE);
    file_put_contents("$d/backup/a_options.xml",
        '<?xml version="1.0"?><raiz><options id="grp"><option>dahdi</option></options></raiz>');
    foreach ($files as $f => $s) file_put_contents("$d/x/dahdi/$f", $s);
    run_argv(array('tar', '-C', "$d/x", '-czf', "$d/backup/etc.dahdi.tgz", 'dahdi'));
    run_argv(array('tar', '-C', $d, '-cf', "$outDir/$sName", 'backup'));
}
function restore_dahdi($sName)
{
    global $outDir;
    list($r) = quiet(function () use ($sName, $outDir) {
        return action_runRestore(array(array(array('--backupfile', $sName), array('--tmpdir', $outDir),
            array('--components', 'dahdi')), array()));
    });
    return $r;
}

reset_live();
dahdi_backup('evil-init.tar', array(
    'init.conf' => "#!/bin/sh\nid > /tmp/PWNED-by-dahdi-init\n",
    'modules' => "dahdi\n",
));
restore_dahdi('evil-init.tar');
check(strpos((string)@file_get_contents("$live/etc/dahdi/init.conf"), 'PWNED') === FALSE,
    'restore: an init.conf with commands is not installed');
check(@file_get_contents("$live/etc/dahdi/modules") === "dahdi\n", 'restore: the valid modules file of the same archive is installed');

$evilInit = array(
    'command substitution' => "DAHDI_UNLOAD_MODULES=\"\$(id)\"\n",
    'backticks' => "DAHDI_UNLOAD_MODULES=`id`\n",
    'semicolon' => "XPP_SYNC=auto; id\n",
    'unquoted blank (runs a command)' => "XPP_SYNC=auto id\n",
    'PATH' => "PATH=/var/www/backup\n",
    'LD_PRELOAD' => "LD_PRELOAD=/var/www/backup/x.so\n",
    'pipe' => "XPP_SYNC=auto|id\n",
    'redirection' => "XPP_SYNC=auto>/etc/passwd\n",
    'variable expansion' => "XPP_SYNC=\"\${IFS}\"\n",
    'bare command' => "id\n",
    'source' => ". /var/www/backup/x\n",
    'backslash newline' => "XPP_SYNC=a\\\nid\n",
    'NUL byte' => "XPP_SYNC=a\0b\n",
);
foreach ($evilInit as $sWhat => $s) {
    reset_live();
    dahdi_backup('evil.tar', array('init.conf' => $s));
    restore_dahdi('evil.tar');
    check(@file_get_contents("$live/etc/dahdi/init.conf") !== $s, "restore: init.conf with $sWhat is not installed");
}
$evilModules = array("dahdi\nwct4xxp; id\n", "dahdi\n\$(id)\n", "-r\n", "dahdi\n../../x\n", "dahdi\nfoo bar\n");
foreach ($evilModules as $s) {
    reset_live();
    dahdi_backup('evil.tar', array('modules' => $s));
    restore_dahdi('evil.tar');
    check(@file_get_contents("$live/etc/dahdi/modules") !== $s, 'restore: modules with '.json_encode($s).' is not installed');
}
$evilOther = array(
    'system.conf' => "span=1,1,0,esf,b8zs\nloadzone=us\$(id)\n",
    'genconf_parameters' => "base_exten 4000\nlc_country `id`\n",
    'assigned-spans.conf' => "/sys/x 1:1:1; id\n",
    'span-types.conf' => "* E1|id\n",
);
foreach ($evilOther as $f => $s) {
    reset_live();
    dahdi_backup('evil.tar', array($f => $s));
    restore_dahdi('evil.tar');
    check(@file_get_contents("$live/etc/dahdi/$f") !== $s, "restore: $f with shell syntax is not installed");
}

// legitimate content (the stock files of dahdi-tools) still restores
$good = array(
    'init.conf' => "#\n# Shell settings for Dahdi initialization scripts.\n#\n\n#DAHDI_DEV_TIMEOUT=40\n"
        ."DAHDI_UNLOAD_MODULES=\"dahdi echo\"\t# If you use OSLEC\nXPP_SYNC=auto\nASTERISK_SUPPORTS_DAHDI_HOTPLUG=yes\n"
        ."DAHDI_DEV_TIMEOUT='40'\n",
    'modules' => "# Contains the list of modules to be loaded\n#wct4xxp\nwctdm24xxp # TDM\ndahdi_echocan_oslec\n\n",
    'system.conf' => "# Autogenerated by /usr/sbin/dahdi_genconf on Mon \"x\" (MASTER) <test>\n"
        ."span=1,1,0,esf,b8zs\nbchan=1-23\ndchan=24\nechocanceller=oslec,1-23\nloadzone = us\ndefaultzone=us\n"
        ."fxoks=25-28\ndynamic=eth,eth0/00:11:22:33:44:55/0,1,0\ne&m=29\n",
    'genconf_parameters' => "# comment\nbase_exten\t\t4000\nlc_country\tus\npri_termtype\n\tSPAN/1\t\tNT\n\tSPAN/*\t\tTE\n",
    'assigned-spans.conf' => "# Autogenerated\n/sys/devices/pci0000:00/0000:00:1e.0/0000:05:03.0 1:1:1\n@usb:X1234 2:2:32\n",
    'span-types.conf' => "* E1\n@usb:X1234 1:T1\n",
);
reset_live();
dahdi_backup('good-dahdi.tar', $good);
$r = restore_dahdi('good-dahdi.tar');
$bAll = TRUE;
foreach ($good as $f => $s) if (@file_get_contents("$live/etc/dahdi/$f") !== $s) { $bAll = FALSE; print "  not restored: $f\n"; }
check($r === TRUE && $bAll, 'restore: the stock/legitimate /etc/dahdi files restore unchanged');

// the modules rule is the one of the dahdiconfig helper
require_once "$PRIV/dahdiconfig";
$lines = array('dahdi', '#wct4xxp', 'wctdm24xxp # TDM', 'wctdm24xxp#x', 'dahdi_echocan_oslec', 'foo bar',
    'a;b', '$(id)', '-r', 'UPPER', 'x/y', str_repeat('a', 65), 'ok_1');
$bSame = TRUE;
foreach ($lines as $l) {
    $bDahdi = !is_null(dahdi_parse_module_line($l));
    $bEngine = function_exists('be_valid_dahdi_modules') && be_valid_dahdi_modules("$l\n") === TRUE;
    if (substr($l, 0, 1) === '#') continue;    // comment lines: dahdiconfig ignores them, restore accepts them
    if ($bDahdi !== $bEngine) { $bSame = FALSE; print "  differs: ".json_encode($l)."\n"; }
}
check($bSame, 'restore validates /etc/dahdi/modules lines with the rule of dahdiconfig (dahdi_parse_module_line)');

/* ------------------------------------------------------------------------ */
/* 4. MariaDB accounts restore never grants on the system databases         */
/* ------------------------------------------------------------------------ */
$plan = be_mysql_account_plan(array(
    'users' => array(array('Host' => 'localhost', 'User' => 'asterisk',
        'Priv' => json_encode(array('access' => 0, 'plugin' => 'mysql_native_password',
            'authentication_string' => '*'.str_repeat('A', 40))))),
    'db' => array(
        array('Host' => 'localhost', 'Db' => 'asterisk', 'User' => 'asterisk', 'Select_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'mysql', 'User' => 'asterisk', 'Select_priv' => 'Y', 'Update_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'MySQL', 'User' => 'asterisk', 'Insert_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'performance_schema', 'User' => 'asterisk', 'Select_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'sys', 'User' => 'asterisk', 'Select_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'mysq_', 'User' => 'asterisk', 'Select_priv' => 'Y'),
    )), function ($s) { return "'".addslashes($s)."'"; });
$grants = preg_grep('/^GRANT /', $plan['statements']);
check(count(preg_grep('/ ON `(mysql|performance_schema|sys)`/i', $grants)) == 0,
    'account restore: no grant on the mysql, performance_schema or sys databases');
check(count(preg_grep('/ ON `asterisk`/', $grants)) == 1, 'account restore: the application database grant is kept');
check(count(preg_grep('/ ON `mysq_`/', $grants)) == 0, 'account restore: a grant pattern matching the mysql database is skipped');

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "OK\n";
} else {
    print "$failures check(s) failed; scratch kept at $SCRATCH\n";
}
exit($failures ? 1 : 0);
