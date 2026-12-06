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
 * Pruebas de los helpers de backup/restauración, migración, limpieza de cron y detección de
 * hardware del módulo system de Tlania.
 *
 * Ejecutar: php tests/backup_hw_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. El estado temporal
 * vive en un directorio privado bajo el directorio temporal del sistema; se
 * elimina si tiene éxito y se conserva (se imprime la ruta) si falla.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$failures = 0;

/* Stub de la conexión root de MariaDB: registra las sentencias (preparación de la cuenta de restauración) */
class MiniRootPDO
{
    public $log = array();
    public function quote($s) { return "'".addslashes($s)."'"; }
    public function setAttribute($a, $v) { return TRUE; }
    public function exec($sql) { $this->log[] = $sql; return 0; }
    // consultas preparadas (rutinas de la base restaurada): sin filas
    public function prepare($sql) { return new MiniRootStmt(); }
}
class MiniRootStmt
{
    public function execute($params = NULL) { return TRUE; }
    public function fetchAll($mode = NULL) { return array(); }
}
function check($bCondition, $sLabel)
{
    global $failures;
    if ($bCondition) {
        print "PASS: $sLabel\n";
    } else {
        print "FAIL: $sLabel\n";
        $failures++;
    }
}

function make_scratch()
{
    $base = sys_get_temp_dir();
    for ($i = 0; $i < 10; $i++) {
        $d = $base.'/tlania-backup-hw-test.'.bin2hex(random_bytes(6));
        if (@mkdir($d, 0700)) return $d;
    }
    fwrite(STDERR, "cannot create scratch directory\n");
    exit(1);
}

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    foreach (scandir($d) as $e) {
        if ($e == '.' || $e == '..') continue;
        rm_tree("$d/$e");
    }
    rmdir($d);
}

/* Ejecuta un comando dado como argv (sin shell). Devuelve [exitcode, stdout, stderr]. */
function run_argv(array $argv, $env = NULL, $cwd = NULL)
{
    $p = proc_open($argv, array(0 => array('file', '/dev/null', 'r'),
        1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $cwd, $env);
    if (!is_resource($p)) return array(-1, '', 'proc_open failed');
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return array(proc_close($p), $out, $err);
}

/* Devuelve TRUE cuando el archivo PHP contiene el operador de ejecución de shell con acento grave. */
function has_backticks($sFile)
{
    foreach (token_get_all(file_get_contents($sFile)) as $t) {
        if ($t === '`') return TRUE;
    }
    return FALSE;
}

/* Incluye un script helper sin ejecutar su código principal; descarta el shebang. */
function include_helper($sFile)
{
    ob_start();
    require_once $sFile;
    ob_end_clean();
}

$SCRATCH = make_scratch();
print "scratch: $SCRATCH\n";

$HOSTILE_NAMES = array('a b.tar', '--checkpoint-action=exec=x.tar', '../x.tar', 'x.tar;id',
    'x.tar$(id)', "x\n.tar", '.hidden.tar', 'x.php', '');

/* ------------------------------------------------------------------------ */
/* helper de migración: validación del nombre del backup y construcción de argv           */
/* ------------------------------------------------------------------------ */
$backupDir = "$SCRATCH/backup";
mkdir($backupDir);
foreach (array('a b.tar', '--checkpoint-action=exec=x.tar', 'x.tar;id', 'x.tar$(id)',
    'tlaniabackup-20240101010101-ab.tar', 'elastix-old.tgz', 'other.tar.gz') as $f) {
    touch("$backupDir/$f");
}
touch("$SCRATCH/x.tar");
touch("$SCRATCH/outside.tar");
symlink("$SCRATCH/outside.tar", "$backupDir/link.tar");

include_helper("$PRIV/migration");
check(function_exists('migration_resolve_backup') && function_exists('migration_command'),
    'migration exposes migration_resolve_backup() and migration_command()');
if (function_exists('migration_resolve_backup')) {
    foreach (array_merge($HOSTILE_NAMES, array('link.tar', 'missing.tar')) as $name) {
        check(migration_resolve_backup($name, $backupDir) === FALSE,
            'migration rejects backup name '.json_encode($name));
    }
    check(migration_resolve_backup("$SCRATCH/x.tar", $backupDir) === FALSE,
        'migration rejects an absolute path outside the backup directory');
    $real = migration_resolve_backup('tlaniabackup-20240101010101-ab.tar', $backupDir);
    check($real === realpath("$backupDir/tlaniabackup-20240101010101-ab.tar"),
        'migration resolves a valid backup name inside the backup directory');
    check(migration_resolve_backup("$backupDir/tlaniabackup-20240101010101-ab.tar", $backupDir) === $real,
        'migration still accepts the absolute path form inside the backup directory');
    check(migration_command($real, FALSE) === array('/usr/sbin/tlania_migration.sh', '-b', $real),
        'migration passes the backup path as one argv element');
    check(migration_command($real, TRUE) === array('/usr/sbin/tlania_migration.sh', '-d', '-b', $real),
        'migration passes -d as its own argv element');
    $tgz = migration_resolve_backup('elastix-old.tgz', $backupDir);
    check(is_string($tgz) && migration_command($tgz, FALSE) === array('/usr/sbin/tlania_migration_fpbx.sh', '-b', $tgz),
        'migration routes .tgz backups to the FreePBX migration script');
}
check(strpos(file_get_contents("$PRIV/migration"), 'passthru(') === FALSE,
    'migration no longer runs a shell command string');

/* ------------------------------------------------------------------------ */
/* módulo backup_restore: nombres, saneado de subidas, tar sin shell     */
/* ------------------------------------------------------------------------ */
$BRLIB = "$REPO/modules/backup_restore/libs/backupFiles.lib.php";
check(is_file($BRLIB), 'backup_restore ships libs/backupFiles.lib.php');
if (is_file($BRLIB)) {
    require_once $BRLIB;
    foreach ($HOSTILE_NAMES as $name) {
        check(!backup_restore_is_valid_name($name), 'backup_restore rejects name '.json_encode($name));
    }
    check(backup_restore_is_valid_name('tlaniabackup-20240101010101-ab.tar'), 'backup_restore accepts a generated backup name');
    check(backup_restore_is_valid_name('20240101-010101-abc.tar.aes256'), 'backup_restore accepts an encrypted cloud backup name');
    check(backup_restore_sanitize_upload_name('a b;id.tar') === 'a_b_id.tar', 'upload name with blanks/metacharacters is sanitised');
    check(backup_restore_sanitize_upload_name('../../etc/x.tar') === 'x.tar', 'upload name loses its directory part');
    check(backup_restore_sanitize_upload_name('--checkpoint-action=exec=sh x.tar') === 'checkpoint-action_exec_sh_x.tar',
        'upload name cannot start with an option dash');
    check(backup_restore_sanitize_upload_name('evil.php') === FALSE, 'upload with a non-backup extension is refused');
    check(backup_restore_sanitize_upload_name('.tar') === FALSE, 'upload with an empty base name is refused');
    check(backup_restore_resolve($backupDir, 'link.tar') === FALSE, 'backup_restore refuses a symlink leaving the backup directory');
    check(backup_restore_resolve($backupDir, 'x.tar;id') === FALSE, 'backup_restore resolve refuses an invalid name');
    check(backup_restore_resolve($backupDir, 'tlaniabackup-20240101010101-ab.tar') === realpath("$backupDir/tlaniabackup-20240101010101-ab.tar"),
        'backup_restore resolves a valid existing backup');

    // la extracción de miembros de tar nunca pasa por una shell
    $tarSrc = "$SCRATCH/tarsrc";
    mkdir("$tarSrc/backup", 0755, TRUE);
    file_put_contents("$tarSrc/backup/versions.xml", '<versions><program id="tlaniapbx" ver="2.11.0" rel="1"/></versions>');
    $hostileArchive = "$SCRATCH/it's \$(touch PWNED) x.tar";
    list($rc) = run_argv(array('tar', '-C', $tarSrc, '-cf', $hostileArchive, 'backup'));
    check($rc == 0, 'fixture tarball created');
    $s = backup_restore_tar_member($hostileArchive, 'backup/versions.xml');
    check(is_string($s) && strpos($s, 'tlaniapbx') !== FALSE, 'tar member read from an archive whose path has shell metacharacters');
    check(!file_exists(getcwd().'/PWNED') && !file_exists("$SCRATCH/PWNED"), 'archive path was not interpreted by a shell');
    check(backup_restore_tar_member($hostileArchive, './manifest') === '', 'missing tar member yields an empty string');
}
foreach (array('index.php', 'restore.php') as $f) {
    check(!has_backticks("$REPO/modules/backup_restore/$f"), "backup_restore/$f has no backtick shell operator");
}
$restoreSrc = file_get_contents("$REPO/modules/backup_restore/restore.php");
check(strpos($restoreSrc, 'popen(') === FALSE && strpos($restoreSrc, 'escapeshellcmd') === FALSE,
    'restore.php runs the migration helper without a shell');
$indexSrc = file_get_contents("$REPO/modules/backup_restore/index.php");
check(strpos($indexSrc, "\$dir_backup.\"/\".\$_FILES['upload_backup_file']['name']") === FALSE,
    'upload is not stored under the raw client file name');
check(strpos($indexSrc, '-pass pass:') === FALSE, 'decrypt passphrase is not placed on the openssl command line');

/* ------------------------------------------------------------------------ */
/* create_rm_crons                                                          */
/* ------------------------------------------------------------------------ */
$cronDir = "$SCRATCH/cron.daily";
mkdir($cronDir);
$cronScript = "$SCRATCH/create_rm_crons";
$src = file_get_contents("$PRIV/create_rm_crons");
$n = 0;
$src = str_replace('/etc/cron.daily', $cronDir, $src, $n);
check($n > 0, 'create_rm_crons names its cron directory');
file_put_contents($cronScript, $src);
chmod($cronScript, 0755);

list($rc) = run_argv(array('bash', $cronScript, '--faxes', '3'));
check($rc == 0 && is_file("$cronDir/rm_faxes"), 'create_rm_crons --faxes alone creates rm_faxes (no longer gated on --backups)');
check(!file_exists("$cronDir/rm_backups"), 'create_rm_crons --faxes does not touch rm_backups');
list($rc) = run_argv(array('bash', $cronScript, '--recordings', '5'));
$gen = is_file("$cronDir/rm_recordings") ? file_get_contents("$cronDir/rm_recordings") : '';
check($rc == 0 && strpos($gen, '-mtime +5') !== FALSE, 'create_rm_crons --recordings 5 writes a 5-day cleanup');
check(strpos($gen, "'/var/spool/asterisk/monitor/'") !== FALSE && strpos($gen, "'*.*'") !== FALSE,
    'generated cleanup quotes its directory and pattern');
check(strpos($gen, '#!/bin/sh') === 0, 'generated cleanup has an interpreter line (run-parts needs it)');
check(strpos($gen, 'runuser -u asterisk') !== FALSE, 'generated cleanup deletes as the asterisk user, not root');
list($rc) = run_argv(array('bash', '-n', "$cronDir/rm_recordings"));
check($rc == 0, 'generated cleanup is valid shell');
check((fileperms("$cronDir/rm_recordings") & 0777) == 0700, 'generated cleanup is mode 0700');
list($rc) = run_argv(array('bash', $cronScript, '--backups', '7'));
$gen = is_file("$cronDir/rm_backups") ? file_get_contents("$cronDir/rm_backups") : '';
check($rc == 0 && strpos($gen, "'/var/www/backup/'") !== FALSE && strpos($gen, "'*.tar'") !== FALSE,
    'create_rm_crons --backups 7 writes the backup cleanup');
foreach (array('abc', '5;id', '-1', '1 2', '$(id)', '') as $bad) {
    list($rc) = run_argv(array('bash', $cronScript, '--backups', $bad));
    $after = is_file("$cronDir/rm_backups") ? file_get_contents("$cronDir/rm_backups") : '';
    check($rc != 0 && $after === $gen, 'create_rm_crons rejects days '.json_encode($bad).' and leaves the cron untouched');
}
list($rc) = run_argv(array('bash', $cronScript, '--bogus', '3'));
check($rc != 0, 'create_rm_crons rejects an unknown kind');
list($rc) = run_argv(array('bash', $cronScript, '--recordings', '0'));
check($rc == 0 && !file_exists("$cronDir/rm_recordings"), 'create_rm_crons --recordings 0 removes the cleanup');
list($rc) = run_argv(array('bash', $cronScript, '--backups', '3', '--recordings', '2'));
check($rc == 0 && strpos(file_get_contents("$cronDir/rm_backups"), '-mtime +3') !== FALSE
    && is_file("$cronDir/rm_recordings"), 'create_rm_crons still handles several kinds in one call');

/* ------------------------------------------------------------------------ */
/* backupengine: contraseña de MariaDB fuera de argv, nombres, sin acentos graves             */
/* ------------------------------------------------------------------------ */
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
$argLog = "$SCRATCH/argv.log";
$cnfLog = "$SCRATCH/cnf.log";
$stub = <<<'STUB'
#!/bin/bash
# Registra los argumentos, el contenido del archivo de opciones y la entrada estándar de la invocación.
{
    echo "CMD $(basename "$0")"
    for a in "$@"; do printf 'ARG %s\n' "$a"; done
} >> "$STUB_ARGLOG"
for a in "$@"; do
    case "$a" in
    --defaults-extra-file=*)
        f=${a#--defaults-extra-file=}
        stat -c 'MODE %a' "$f" >> "$STUB_CNFLOG"
        cat "$f" >> "$STUB_CNFLOG"
        ;;
    esac
done
if [ "$(basename "$0")" = mysql ]; then
    cat > "$STUB_ARGLOG.stdin"
    exit 0
fi
next_is_r=0
for a in "$@"; do
    if [ $next_is_r = 1 ]; then echo "INSERT INTO t VALUES (1);" > "$a"; next_is_r=0; fi
    [ "$a" = -r ] && next_is_r=1
    [ "$a" = --no-data ] && echo 'CREATE TABLE `t` (a int);'
done
exit 0
STUB;
foreach (array('mysqldump', 'mysql') as $c) {
    file_put_contents("$stubDir/$c", $stub);
    chmod("$stubDir/$c", 0755);
}
// stubs de runuser/setsid: ejecutan el comando como el usuario actual (workers de restauración, cliente mysql)
file_put_contents("$stubDir/runuser", "#!/bin/bash\nprintf 'RUNUSER %s\\n' \"\$*\" >> \"\$STUB_ARGLOG.runuser\"\n"
    ."while [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
chmod("$stubDir/runuser", 0755);
chmod("$stubDir/setsid", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));
putenv("STUB_ARGLOG=$argLog");
putenv("STUB_CNFLOG=$cnfLog");

include_helper("$PRIV/backupengine");
$secretBase = "$SCRATCH/secret";
mkdir($secretBase, 0700);
$GLOBALS['BE_SECRET_BASE'] = $secretBase;
$GLOBALS['sMysqlRootPass'] = 'S3cr"et pa$$ #x';
$GLOBALS['mysqlSchemata'] = array('asterisk');
$ME = posix_getpwuid(posix_geteuid())['name'];
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$work = "$SCRATCH/work";
mkdir($work);
$comp = array('type' => 'mysqldb', 'database' => 'asterisk', 'backupfile' => NULL);
$ok = function_exists('backupComponent_mysqldb') ? backupComponent_mysqldb('test/asterisk', $comp, $work) : FALSE;
$log = is_file($argLog) ? file_get_contents($argLog) : '';
check($ok === TRUE, 'backupComponent_mysqldb succeeds against the stub mysqldump');
check($log !== '' && strpos($log, 'S3cr') === FALSE, 'mysqldump argv never contains the MariaDB root password');
check(preg_match('/^CMD mysqldump\nARG --defaults-extra-file=/', $log) === 1, 'mysqldump receives --defaults-extra-file as its first option');
$cnf = is_file($cnfLog) ? file_get_contents($cnfLog) : '';
check(strpos($cnf, 'MODE 600') !== FALSE, 'defaults file is mode 0600');
check(strpos($cnf, "password='S3cr\"et pa\$\$ #x'\n") !== FALSE,
    'defaults file carries the password in the quote style MariaDB option files accept');
check(count(glob("$secretBase/*")) == 0, 'defaults file and its private directory are removed afterwards');
check(is_file("$work/asterisk.sql") && strpos(file_get_contents("$work/asterisk.sql"), 'CREATE TABLE IF NOT EXISTS') !== FALSE,
    'schema dump is written to the working directory');

@unlink($argLog); @unlink($cnfLog);
$GLOBALS['rootconn'] = new MiniRootPDO();
$ok = function_exists('restoreComponent_mysqldb') ? restoreComponent_mysqldb('test/asterisk', $comp, $work) : FALSE;
$log = is_file($argLog) ? file_get_contents($argLog) : '';
check($ok === TRUE, 'restoreComponent_mysqldb succeeds against the stub mysql');
$rlog = is_file("$argLog.runuser") ? file_get_contents("$argLog.runuser") : '';
check($log !== '' && strpos($log.$rlog, 'S3cr') === FALSE, 'mysql argv never contains the MariaDB root password');
check(preg_match("/RUNUSER -u $ME -- mysql --user=tlania_rst_[0-9a-f]{12} /", $rlog) === 1
    && strpos($rlog, '--user=root') === FALSE,
    'mysql restores the untrusted dump as the unprivileged user with the throwaway restore account');
$GLOBALS['rootconn'] = NULL;
check(is_file("$argLog.stdin") && file_get_contents("$argLog.stdin") === file_get_contents("$work/asterisk.sql"),
    'mysql reads the dump on stdin');
check(!file_exists("$work/asterisk.sqle"), 'schema fix-up does not leave a sed backup file behind');

// Una contraseña con ambos tipos de comillas no cabe en un archivo de opciones: MYSQL_PWD
@unlink($argLog);
$GLOBALS['sMysqlRootPass'] = 'both\'"quotes';
$output = NULL;
$ret = function_exists('be_mysql_run') ? be_mysql_run('mysql', array('-e', 'SELECT 1'), $output) : -1;
$log = is_file($argLog) ? file_get_contents($argLog) : '';
check($ret === 0 && $log !== '' && strpos($log, 'quotes') === FALSE && strpos($log, 'defaults-extra-file') === FALSE,
    'a password with both quote characters reaches mysql through MYSQL_PWD, not argv');
if (function_exists('be_mysql_option_value')) {
    check(be_mysql_option_value('a\\b') === '"a\\\\b"', 'backslashes are doubled in the option file value');
}

// Ida y vuelta de backup/restauración de un componente 'dir' y de uno pathlist, sin shell
$GLOBALS['sMysqlRootPass'] = 'S3cr"et pa$$ #x';
$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$srcParent = "$SCRATCH/src";
mkdir("$srcParent/conf dir", 0755, TRUE);
file_put_contents("$srcParent/conf dir/a.conf", "original\n");
mkdir("$srcParent/globs");
file_put_contents("$srcParent/globs/one.cfg", "1\n");
file_put_contents("$srcParent/globs/two.txt", "2\n");
$GLOBALS['BACKUP_PLAN'] = array('grp' => array(
    'dir_comp' => array('desc' => 'dir', 'components' => array(array('type' => 'dir',
        'parentdir' => $srcParent, 'dirname' => 'conf dir', 'backupfile' => 'conf.tgz'))),
    'glob_comp' => array('desc' => 'glob', 'components' => array(array('type' => 'dir',
        'parentdir' => $srcParent, 'pathlist' => array('globs/*.cfg'), 'backupfile' => 'globs.tgz'))),
));
$outDir = "$SCRATCH/outbackups";
mkdir($outDir);
ob_start();
$ok = function_exists('action_runBackup') ? action_runBackup(array(array(
    array('--backupfile', 'tlaniabackup-20240101010101-ab.tar'), array('--tmpdir', $outDir),
    array('--components', 'all')), array())) : FALSE;
ob_end_clean();
$tarball = "$outDir/tlaniabackup-20240101010101-ab.tar";
check($ok === TRUE && is_file($tarball), 'backup writes the tarball into the backup directory');
check(is_dir("$SCRATCH/workbase") && count(glob("$SCRATCH/workbase/*")) == 0,
    'backup working tree lives in the work base and is removed afterwards');
list($rc, $listing) = run_argv(array('tar', '-tf', $tarball));
check(strpos($listing, 'backup/a_options.xml') !== FALSE && strpos($listing, 'backup/conf.tgz') !== FALSE,
    'backup tarball keeps the backup/ layout');
$tmpX = "$SCRATCH/x"; mkdir($tmpX);
run_argv(array('tar', '-C', $tmpX, '-xf', $tarball));
list($rc, $globs) = run_argv(array('tar', '-tzf', "$tmpX/backup/globs.tgz"));
check(trim($globs) === 'globs/one.cfg', 'pathlist wildcards are expanded without a shell');
file_put_contents("$srcParent/conf dir/a.conf", "changed\n");
file_put_contents("$srcParent/conf dir/extra.conf", "extra\n");
ob_start();
$ok = function_exists('action_runRestore') ? action_runRestore(array(array(
    array('--backupfile', 'tlaniabackup-20240101010101-ab.tar'), array('--tmpdir', $outDir),
    array('--components', 'dir_comp')), array())) : FALSE;
ob_end_clean();
check($ok === TRUE && file_get_contents("$srcParent/conf dir/a.conf") === "original\n"
    && !file_exists("$srcParent/conf dir/extra.conf"), 'restore puts back the directory contents');
$safety = glob("$SCRATCH/workbase/safety/*.tgz");
check(count($safety) == 1, 'restore keeps the safety copy in the root-only work base');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'restore working tree is removed afterwards');
symlink($tarball, "$outDir/link.tar");
/* La CLI solo acepta /var/www/backup como --tmpdir: este envoltorio ejecuta el
 * main del helper permitiendo en su lugar el directorio de backups temporal. */
$cli = array(PHP_BINARY, '-r', 'define("TLANIA_HELPER_NO_MAIN", TRUE); require $argv[1];'
    .' $GLOBALS["BE_BACKUP_DIRS"] = array($argv[2]); exit(be_main(array_merge(array($argv[1]), array_slice($argv, 3))));',
    '--', "$PRIV/backupengine", $outDir);
list($rc, $out, $err) = run_argv(array_merge($cli, array('--restore', '--tmpdir', $outDir,
    '--backupfile', 'link.tar')));
check($rc != 0 && strpos($err, 'File not found') !== FALSE, 'backupengine refuses to restore from a symlinked backup');
list($rc, $out, $err) = run_argv(array_merge($cli, array('--restore', '--tmpdir', $outDir,
    '--backupfile', 'x.tar;id')));
check($rc != 0 && strpos($err, 'Invalid backup file name') !== FALSE, 'backupengine CLI rejects a hostile --backupfile');
list($rc, $out, $err) = run_argv(array(PHP_BINARY, "$PRIV/backupengine", '--restore', '--tmpdir', $outDir,
    '--backupfile', 'link.tar'));
check($rc != 0 && strpos($err, 'Backup directory must be /var/www/backup') !== FALSE,
    'backupengine CLI refuses a --tmpdir other than /var/www/backup');

check(function_exists('be_is_valid_backup_filename'), 'backupengine exposes be_is_valid_backup_filename()');
if (function_exists('be_is_valid_backup_filename')) {
    foreach ($HOSTILE_NAMES as $name) {
        check(!be_is_valid_backup_filename($name), 'backupengine rejects --backupfile '.json_encode($name));
    }
    check(be_is_valid_backup_filename('tlaniabackup-20240101010101-ab.tar'), 'backupengine accepts a generated backup name');
}
check(function_exists('be_autobackup_cron') && strpos(be_autobackup_cron('daily'), '/var/www/') === FALSE
    && strpos(be_autobackup_cron('daily'), 'root /usr/share/tlania/privileged/backupengine --automatic') !== FALSE,
    'automatic backup cron runs the root-owned backupengine, not a file under /var/www');
check(function_exists('be_autobackup_cron') && be_autobackup_cron('off') === '', 'automatic backup off writes an empty cron');
$beSrc = file_get_contents("$PRIV/backupengine");
check(!has_backticks("$PRIV/backupengine"), 'backupengine has no backtick shell operator');
check(strpos($beSrc, 'iSsAbEl.2o17') === FALSE, 'backupengine has no hardcoded MariaDB root password fallback');
check(strpos($beSrc, '/sbin/service') === FALSE, 'backupengine uses systemctl instead of service');
check(preg_match("/'-p'\\s*\\./", $beSrc) === 0, 'backupengine never builds a -p<password> argument');
if (function_exists('be_asterisk_argv')) {
    check(be_asterisk_argv(array('/var/lib/asterisk/bin/module_admin', 'reload'))
        === array('setsid', '-w', 'runuser', '-u', 'asterisk', '--', '/var/lib/asterisk/bin/module_admin', 'reload'),
        'module_admin runs as the asterisk user with argv only');
} else {
    check(FALSE, 'backupengine exposes be_asterisk_argv()');
}

/* ------------------------------------------------------------------------ */
/* dahdiconfig / hardware_detector: la ausencia de DAHDI degrada con limpieza           */
/* ------------------------------------------------------------------------ */
if (!is_dir('/proc/dahdi')) {
    list($rc, $out, $err) = run_argv(array(PHP_BINARY, '-d', 'error_reporting=E_ALL', "$PRIV/dahdiconfig", '--refresh'));
    check($rc == 0 && stripos($out.$err, 'no telephony hardware support installed') !== FALSE,
        'dahdiconfig --refresh without DAHDI reports "no telephony hardware support installed" and exits 0');
    check(stripos($out.$err, 'Warning') === FALSE && stripos($out.$err, 'Deprecated') === FALSE,
        'dahdiconfig without DAHDI emits no PHP warnings');
    list($rc, $out, $err) = run_argv(array('bash', "$PRIV/hardware_detector"));
    check($rc == 0 && stripos($out.$err, 'no telephony hardware support installed') !== FALSE,
        'hardware_detector without DAHDI reports "no telephony hardware support installed" and exits 0');
    check(strpos($out.$err, 'Stopping Asterisk') === FALSE, 'hardware_detector without DAHDI does not stop Asterisk');
} else {
    print "SKIP: DAHDI present on this host, absent-hardware checks not run\n";
}
list($rc) = run_argv(array('bash', "$PRIV/hardware_detector", '-x'));
check($rc == 1, 'hardware_detector still rejects an unknown option with exit 1');
list($rc, $out, $err) = run_argv(array('bash', "$PRIV/hardware_detector", '-h'));
check($rc == 0 && strpos($err, '-t: enable detection of Sangoma cards') !== FALSE, 'hardware_detector -h still prints its help');
$hwSrc = file_get_contents("$PRIV/hardware_detector");
check(strpos($hwSrc, 'eval ') === FALSE && strpos($hwSrc, '/sbin/service') === FALSE && strpos($hwSrc, 'chkconfig') === FALSE,
    'hardware_detector uses systemctl and no eval');

include_helper("$PRIV/dahdiconfig");
check(function_exists('dahdi_valid_echocanceller') && dahdi_valid_echocanceller('oslec')
    && !dahdi_valid_echocanceller("oslec\nspan=1,0,0,esf,b8zs") && !dahdi_valid_echocanceller('a,b'),
    'dahdiconfig only writes echo canceller names from a safe character set');
check(strpos(file_get_contents("$PRIV/dahdiconfig"), '/sbin/service') === FALSE, 'dahdiconfig uses systemctl instead of service');

if (!function_exists('_tr')) { function _tr($s) { return $s; } }
require_once "$REPO/modules/hardware_detector/libs/PaloSantoHardwareDetection.class.php";
$ctor = (new ReflectionClass('PaloSantoHardwareDetection'))->getConstructor();
check($ctor !== NULL && $ctor->getName() == '__construct', 'PaloSantoHardwareDetection has a PHP 8 constructor');
$hd = new PaloSantoHardwareDetection();
check($hd->errMsg === '', 'PaloSantoHardwareDetection constructor initialises errMsg');

/* ------------------------------------------------------------------------ */
/* setup/automatic_backup.php y switch_wanpipe_media                      */
/* ------------------------------------------------------------------------ */
$abSrc = file_get_contents("$REPO/setup/automatic_backup.php");
check(strpos($abSrc, 'system(') === FALSE && strpos($abSrc, '--automatic') !== FALSE,
    'automatic_backup.php delegates to backupengine --automatic without a shell');
check(strpos(file_get_contents("$REPO/setup/usr/sbin/switch_wanpipe_media"), "(int)\$span['span_num']") !== FALSE,
    'switch_wanpipe_media builds wanpipe paths from an integer span number');
foreach (array('tlania_migration.sh', 'tlania_migration_fpbx.sh') as $f) {
    $s = file_get_contents("$REPO/setup/usr/sbin/$f");
    check(strpos($s, '-p$MYSQLPWD') === FALSE, "$f keeps the MariaDB password off argv");
    check(preg_match('/^\s*(su -|\/var\/lib\/asterisk\/bin\/retrieve_conf)/m', $s) === 0, "$f runs retrieve_conf through runuser as asterisk");
    check(strpos($s, 'password_sha1 = sha1(') === FALSE,
        "$f never derives the tlaniaPBX admin password from the web password hash (sha1 of the MD5, or of '' once it is cleared)");
    check(stripos($s, 'cloud.issabel'.'.org') === FALSE && stripos($s, 'cloud2.issabel'.'.org') === FALSE,
        "$f does not point MODULE_REPO back at the upstream module repository");
    list($rc) = run_argv(array('bash', '-n', "$REPO/setup/usr/sbin/$f"));
    check($rc == 0, "$f is valid bash");
}

/* ------------------------------------------------------------------------ */
/* Manifiesto de paquetes y ruta de módulos mediante la capa de plataforma         */
/* ------------------------------------------------------------------------ */
require_once __DIR__.'/platform_fixture.php';
tp_load('debian13');
// stub de dpkg-query: imprime filas de los paquetes Debian que se le consultan y registra su argv
$pq = "$SCRATCH/dpkg-query";
file_put_contents($pq, "#!/bin/bash\nprintf '%s\\n' \"\$*\" > ".escapeshellarg("$SCRATCH/pkgq.argv")."\n"
    ."for p in \"\$@\"; do case \"\$p\" in\n"
    ."  tlaniapbx) echo 'installed tlaniapbx 2.11.0-3' ;;\n"
    ."  tlania-asterisk) echo 'installed tlania-asterisk 1:24.1.0-1' ;;\n"
    ."  tlania) echo 'installed tlania 5.0' ;;\n"
    ."  tlania-email-admin) echo 'config-files tlania-email-admin 5.0.0-12' ;;\n"
    ."  tlania-dahdi-dkms) echo 'not-installed tlania-dahdi-dkms ' ;;\n"
    ."  tlania-*|wanpipe-util) echo \"dpkg-query: no packages found matching \$p\" >&2 ;;\n"
    ."esac; done\nexit 1\n");
chmod($pq, 0755);
$GLOBALS['TLANIA_PLATFORM'] = array('bin.pkg_query' => $pq);
$expectedArgv = '-W -f ${db:Status-Status} ${Package} ${Version}\n -- tlania-asterisk tlania-dahdi-dkms wanpipe-util tlaniapbx '
    .'tlania tlania-pbx tlania-email-admin tlania-agenda tlania-fax tlania-vtigercrm tlania-a2billing tlania-sugarcrm-addon';
$expectedVersions = array(
    'asterisk' => array('version' => '1:24.1.0', 'release' => '1'),
    'tlaniapbx' => array('version' => '2.11.0', 'release' => '3'),
    'tlania' => array('version' => '5.0', 'release' => ''),
);
if (function_exists('writeInstalledPackagesManifest')) {
    writeInstalledPackagesManifest("$SCRATCH/versions.xml");
    $xml = (string)@file_get_contents("$SCRATCH/versions.xml");
    check(trim((string)@file_get_contents("$SCRATCH/pkgq.argv")) === $expectedArgv,
        'backupengine manifest: one bin.pkg_query -W call with the Debian names of the logical packages');
    check(strpos($xml, '<program id="asterisk" ver="1:24.1.0" rel="1"/>') !== FALSE
        && strpos($xml, '<program id="tlaniapbx" ver="2.11.0" rel="3"/>') !== FALSE
        && strpos($xml, '<program id="tlania" ver="5.0" rel=""/>') !== FALSE,
        'backupengine manifest: logical ids kept (asterisk, tlaniapbx), Debian version split at the last -');
    check(strpos($xml, '<program id="tlania-email_admin" ver="Package not installed" rel="Package not installed"/>') !== FALSE
        && strpos($xml, '<program id="dahdi" ver="Package not installed"') !== FALSE
        && strpos($xml, '<program id="wanpipe-util" ver="Package not installed"') !== FALSE
        && substr_count($xml, '<program ') == 12, 'backupengine manifest: absent, removed and unknown packages are "Package not installed"');
    check(strpos(file_get_contents("$PRIV/backupengine"), "'rpm'") === FALSE, 'backupengine runs no rpm query');
}
check(function_exists('backup_restore_installed_versions'), 'backup_restore exposes backup_restore_installed_versions()');
if (is_file($BRLIB) && function_exists('backup_restore_installed_versions')) {
    @unlink("$SCRATCH/pkgq.argv");
    $v = backup_restore_installed_versions();
    check(trim((string)@file_get_contents("$SCRATCH/pkgq.argv")) === $expectedArgv,
        'backup_restore: same bin.pkg_query call as the backupengine manifest');
    $installed = array_intersect_key($v, $expectedVersions);
    ksort($installed);
    $exp = $expectedVersions;
    ksort($exp);
    check($installed === $exp && count($v) == 12 && $v['tlania-email_admin']['version'] === 'Package not installed',
        'backup_restore: current versions with the manifest ids '.json_encode($v));
    // la comparación de la restauración lee un manifiesto de Debian y uno de la era EL
    $deb = '<versions><program id="asterisk" ver="1:24.1.0" rel="1"/><program id="tlaniapbx" ver="2.11.0" rel="3"/>'
        .'<program id="tlania" ver="5.0" rel=""/></versions>';
    $elEra = '<versions><program id="asterisk" ver="22.5.0" rel="1.el10"/><program id="tlaniapbx" ver="2.11.0" rel="3"/>'
        .'<program id="tlania" ver="5.0.0" rel="12.el10"/></versions>';
    $parsed = array();
    foreach (array('deb' => $deb, 'el' => $elEra) as $k => $x) {
        $d = "$SCRATCH/manifest-$k";
        mkdir("$d/backup", 0700, TRUE);
        file_put_contents("$d/backup/versions.xml", $x);
        exec('tar -C '.escapeshellarg($d).' -cf '.escapeshellarg("$d.tar").' backup/versions.xml');
        $parsed[$k] = backup_restore_versions_xml(backup_restore_tar_member("$d.tar", 'backup/versions.xml'));
    }
    check(is_array($parsed['deb']) && $parsed['deb']['tlania'] === array('version' => '5.0', 'release' => '')
        && is_array($parsed['el']) && $parsed['el']['asterisk'] === array('version' => '22.5.0', 'release' => '1.el10'),
        'backup_restore: Debian and EL-era manifests are both read');
    $cmpDeb = backup_restore_compare_versions($v, $parsed['deb']);
    $cmpEl = backup_restore_compare_versions($v, $parsed['el']);
    check(!isset($cmpDeb['asterisk']) && !isset($cmpDeb['tlaniapbx']) && !isset($cmpDeb['tlania'])
        && isset($cmpEl['asterisk']) && isset($cmpEl['tlania']) && !isset($cmpEl['tlaniapbx']),
        'backup_restore: the comparison flags only the packages whose version differs ('.json_encode(array($cmpDeb, $cmpEl)).')');
}
$GLOBALS['TLANIA_PLATFORM'] = array();
$brIndex = file_get_contents("$REPO/modules/backup_restore/index.php");
check(strpos($brIndex, 'rpm -q') === FALSE && strpos($brIndex, 'exec(') === FALSE, 'backup_restore runs no rpm query and no shell exec');

// la ruta de módulos de Asterisk de los archivos de configuración restaurados es el directorio de la capa
if (function_exists('be_asterisk_module_path_fix')) {
    $conf = "astmoddir => /usr/lib64/asterisk/modules\nastvarlibdir => /var/lib/asterisk\n";
    check(be_asterisk_module_path_fix($conf) === "astmoddir => /usr/lib/asterisk/modules\nastvarlibdir => /var/lib/asterisk\n",
        'module path of an EL x86_64 backup rewritten to dir.asterisk_modules (/usr/lib/asterisk/modules)');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    check(be_asterisk_module_path_fix("astmoddir => /usr/lib/asterisk/modules\n") === "astmoddir => /usr/lib64/asterisk/modules\n",
        'EL10 data: rewritten to /usr/lib64/asterisk/modules');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
} else {
    check(FALSE, 'backupengine exposes be_asterisk_module_path_fix()');
}
check(preg_match("/is_dir\\('\\/usr\\/lib64\\/asterisk\\/modules'\\)/", file_get_contents("$PRIV/backupengine")) === 0,
    'backupengine no longer probes /usr/lib64 for the module directory');

/* ------------------------------------------------------------------------ */
/* Los scripts de migración restauran archivos de la era EL en las rutas de la plataforma     */
/* ------------------------------------------------------------------------ */
/* Los archivos de un respaldo antiguo de la era EL (familia Elastix, FreePBX) conservan los nombres de sus miembros (tftpboot.tgz,
 * var.spool.imap.tgz: el formato de origen); los directorios en los que se restauran, y la copia local
 * tomada antes de la migración, son los del sistema actual: dir.tftp_root, dir.cyrus_partition. */
$MIG = "$SCRATCH/migration";
mkdir("$MIG/data/backup/src/tftpboot", 0700, TRUE);
mkdir("$MIG/data/backup/src/imap/user/alice", 0700, TRUE);
file_put_contents("$MIG/data/backup/src/tftpboot/SEP001.cnf.xml", "phone\n");
file_put_contents("$MIG/data/backup/src/imap/user/alice/1.", "mail\n");
run_argv(array('tar', '-C', "$MIG/data/backup/src", '-czf', "$MIG/data/backup/tftpboot.tgz", 'tftpboot'));
run_argv(array('tar', '-C', "$MIG/data/backup/src", '-czf', "$MIG/data/backup/var.spool.imap.tgz", 'imap'));
file_put_contents("$MIG/data/backup/endpointconfig.sql", "-- sql\n");
file_put_contents("$MIG/data/backup/roundcubedb.sql", "-- sql\n");
mkdir("$MIG/srv/tftp", 0700, TRUE);
mkdir("$MIG/spool/cyrus/mail", 0700, TRUE);
$migConf = (string)file_get_contents(tp_conf('debian13'));
$migConf = preg_replace('/^dir\.tftp_root=.*$/m', "dir.tftp_root=$MIG/srv/tftp", $migConf);
$migConf = preg_replace('/^dir\.cyrus_partition=.*$/m', "dir.cyrus_partition=$MIG/spool/cyrus/mail", $migConf);
file_put_contents("$MIG/platform.conf", $migConf);
foreach (array('tlania_migration.sh', 'tlania_migration_fpbx.sh') as $f) {
    $s = file_get_contents("$REPO/setup/usr/sbin/$f");
    check(strpos($s, ". /usr/share/tlania/platform.sh\n") !== FALSE
        && preg_match('/^TFTP_ROOT=\$\(platform_get dir\.tftp_root\) \|\|/m', $s) === 1,
        "$f loads the platform layer and takes the TFTP directory from dir.tftp_root");
    check(preg_match('#(?<![.\w])/(tftpboot|tftboot|var/spool/imap)\b#', $s) === 0,
        "$f has no EL target directory (/tftpboot, /var/spool/imap)");
    check(strpos($s, 'tftpboot.tgz.pre') !== FALSE
        && preg_match('/tar -czf \$DATADIR\/tftpboot\.tgz\.pre -C "\$\(dirname "\$TFTP_ROOT"\)" "\$\(basename "\$TFTP_ROOT"\)"/', $s) === 1,
        "$f keeps a copy of the current dir.tftp_root before the migration");
}
$mig = file_get_contents("$REPO/setup/usr/sbin/tlania_migration.sh");
check(preg_match('/^MAIL_PARTITION=\$\(platform_get dir\.cyrus_partition\) \|\|/m', $mig) === 1,
    'tlania_migration.sh takes the mail partition from dir.cyrus_partition');
check(strpos($mig, 'tftpboot.tgz') !== FALSE && strpos($mig, 'var.spool.imap.tgz') !== FALSE,
    'tlania_migration.sh still reads the archive names of the old backups');
check(strpos($mig, 'dnf') === FALSE, 'tlania_migration.sh: no dnf wording');
// funcional: las dos funciones de restauración de tlania_migration.sh con las variables de su encabezado
$harness = "set -u\n. ".escapeshellarg(tp_sh())."\nDATADIR=".escapeshellarg("$MIG/data")."\n"
    ."mysql() { echo \"mysql \$*\" >> ".escapeshellarg("$MIG/mysql.log")."; cat > /dev/null; }\n"
    .'eval "$(sed -n -e \'/^TFTP_ROOT=/p\' -e \'/^MAIL_PARTITION=/p\' "$1")"'."\n"
    .'eval "$(sed -n -e \'/^function restore_endpoint {/,/^}/p\' -e \'/^function restore_mail {/,/^}/p\' "$1")"'."\n"
    ."restore_endpoint; echo \"endpoint=\$?\"\nrestore_mail; echo \"mail=\$?\"\n";
file_put_contents("$MIG/harness.sh", $harness);
list($rc, $out, $err) = run_argv(array('bash', "$MIG/harness.sh", "$REPO/setup/usr/sbin/tlania_migration.sh"),
    array('PATH' => getenv('PATH'), 'TLANIA_PLATFORM_FILE' => "$MIG/platform.conf"));
check($rc == 0 && strpos($out, "endpoint=0\n") !== FALSE && strpos($out, "mail=0\n") !== FALSE
    && @file_get_contents("$MIG/srv/tftp/SEP001.cnf.xml") === "phone\n"
    && @file_get_contents("$MIG/spool/cyrus/mail/user/alice/1.") === "mail\n",
    "tlania_migration.sh restores tftpboot.tgz into dir.tftp_root and var.spool.imap.tgz into dir.cyrus_partition (rc=$rc out=".json_encode($out).' err='.json_encode($err).')');

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "ALL PASS\n";
    exit(0);
}
print "$failures FAILED (scratch kept: $SCRATCH)\n";
exit(1);
