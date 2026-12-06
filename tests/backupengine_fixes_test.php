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
 * Correcciones del helper privilegiado backupengine:
 *
 *  - el post-restore de mysql_db nunca crea root@'%' (GRANT ...
 *    IDENTIFIED BY lo creaba automáticamente); un root@'%' dejado por una restauración anterior
 *    con la contraseña de root se elimina, y asteriskuser solo recibe
 *    ALTER USER IF EXISTS.
 *  - el volcado del esquema mysql nunca se carga en la base de datos `mysql`
 *    activa (mysql.user es una vista en MariaDB >= 10.4): va a una
 *    base de datos temporal y solo se recrean las cuentas de aplicación y sus permisos
 *    de base de datos (CREATE USER IF NOT EXISTS / ALTER USER / GRANT);
 *    root, los usuarios del sistema, los roles y los privilegios globales se omiten.
 *  - restaurar em_db sin em_mailbox conserva los buzones activos
 *    (sin IMAP DELETE); el post-restore reutiliza un buzón existente.
 *  - --tmpdir acepta solo el directorio de backups.
 *  - los archivos de restauración se rechazan por encima de un número de miembros o cuando su
 *    contenido no cabría en el espacio libre de la base de trabajo.
 *
 * MariaDB pasa por un objeto PDO falso; IMAP por un transporte falso;
 * runuser/setsid/mysql/saslpasswd2/postconf/systemctl son stubs.
 *
 * Ejecutar: php tests/backupengine_fixes_test.php
 * Opcional: BACKUPENGINE=/ruta/a/backupengine, EMAIL_LIB_DIR=/ruta/a/libs/email
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. El estado temporal
 * vive en un directorio privado bajo el directorio temporal del sistema; se
 * elimina si tiene éxito y se conserva (se imprime la ruta) si falla.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
$LIBSRC = getenv('EMAIL_LIB_DIR') ?: dirname($REPO).'/tlania-email_admin/setup/usr/share/tlania/libs/email';
$failures = 0;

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

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    @chmod($d, 0700);
    foreach (scandir($d) as $e) {
        if ($e == '.' || $e == '..') continue;
        rm_tree("$d/$e");
    }
    rmdir($d);
}

class ExitException extends Exception {}
function error_exit($sMsg, $errorcode = 1)
{
    throw new ExitException($sMsg);
}

// Ejecutar $fn, capturar su stdout y un resultado sin stderr; error_exit() pasa a ser 'exit'
function run_quiet($fn)
{
    ob_start();
    try {
        $r = $fn();
    } catch (ExitException $e) {
        $r = 'exit';
    }
    ob_end_clean();
    return $r;
}

/* ---- conexión MariaDB falsa ------------------------------------------- */
class FakeStmt
{
    private $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
    public function execute($params = NULL) { return TRUE; }
    public function fetchAll($mode = PDO::FETCH_ASSOC)
    {
        if ($mode == PDO::FETCH_COLUMN) return array_map(function ($r) { return reset($r); }, $this->rows);
        return $this->rows;
    }
    public function fetchColumn() { return count($this->rows) ? reset($this->rows[0]) : FALSE; }
}

class FakePDO
{
    public $log = array();
    public $tables = array();       // tabla temporal => TABLE_TYPE
    public $users = array();        // filas de la tabla temporal user / global_priv
    public $db = array();           // filas de la tabla temporal db
    public $rootAnyMatches = 0;     // filas coincidentes con la consulta de limpieza de root@'%'
    public $failOn = NULL;          // expresión regular de las sentencias que lanzan una excepción

    public function quote($s) { return "'".strtr($s, array("\\" => "\\\\", "'" => "\\'", "\0" => "\\0"))."'"; }
    public function setAttribute($a, $v) { return TRUE; }
    public function exec($sql)
    {
        $this->log[] = $sql;
        if (!is_null($this->failOn) && preg_match($this->failOn, $sql)) throw new PDOException('fake failure');
        return 0;
    }
    public function query($sql)
    {
        $this->log[] = $sql;
        if (stripos($sql, 'information_schema') !== FALSE) {
            $rows = array();
            foreach ($this->tables as $t => $type) $rows[] = array('TABLE_NAME' => $t, 'TABLE_TYPE' => $type);
            return new FakeStmt($rows);
        }
        if (preg_match('/FROM `[^`]+`\.`(user|global_priv)`/', $sql)) return new FakeStmt($this->users);
        if (preg_match('/FROM `[^`]+`\.`db`/', $sql)) return new FakeStmt($this->db);
        if (stripos($sql, 'mysql.user') !== FALSE) return new FakeStmt(array(array('n' => $this->rootAnyMatches)));
        return new FakeStmt(array());
    }
    // consultas preparadas (rutinas de la base restaurada): sin filas
    public function prepare($sql) { return new FakeStmt(array()); }
}

/* ---- transporte IMAP falso: CREATE de un buzón en $IMAP_EXISTING responde NO,
 * GETACL responde un ACL para esos y NO para cualquier otro buzón, todo lo
 * demás OK; registra las líneas de comando sin la etiqueta ------------------------- */
$IMAP_LOG = array();
$IMAP_EXISTING = array();
class test_imap_transport
{
    private $queue = array();
    public function open($host, $port, $timeout) { $this->queue[] = "* OK fake ready\r\n"; return TRUE; }
    public function write($data)
    {
        foreach (explode("\r\n", rtrim($data, "\r\n")) as $sLine) {
            if (preg_match('/^(\S+) (.*)$/s', $sLine, $m)) {
                $GLOBALS['IMAP_LOG'][] = $m[2];
                $bExists = FALSE;
                foreach ($GLOBALS['IMAP_EXISTING'] as $mb) {
                    if ($m[2] === 'CREATE "'.$mb.'"') $bExists = TRUE;
                    if ($m[2] === 'GETACL "'.$mb.'"') $this->queue[] = '* ACL "'.$mb.'" "owner" "lrswipkxtecda"'."\r\n";
                }
                $bMissing = (strpos($m[2], 'GETACL ') === 0 && !in_array(substr($m[2], 8, -1), $GLOBALS['IMAP_EXISTING'], TRUE));
                $this->queue[] = $m[1].($bExists ? ' NO Mailbox already exists' : ($bMissing ? ' NO Mailbox does not exist' : ' OK done'))."\r\n";
            }
        }
        return TRUE;
    }
    public function readLine() { return count($this->queue) ? array_shift($this->queue) : FALSE; }
    public function read($n) { return FALSE; }
    public function close() { }
    public function lastError() { return ''; }
}
function test_imap_factory() { return new test_imap_transport(); }

function read_log($f)
{
    return is_file($f) ? file_get_contents($f) : '';
}

function reset_logs()
{
    global $LOGS, $IMAP_LOG;
    foreach ($LOGS as $f) @unlink($f);
    $IMAP_LOG = array();
}

function make_email_db($sPath, array $domains, array $accounts)
{
    @unlink($sPath);
    $db = new PDO('sqlite:'.$sPath);
    $db->exec('CREATE TABLE domain (id INTEGER PRIMARY KEY, domain_name VARCHAR(150))');
    $db->exec('CREATE TABLE accountuser (id INTEGER PRIMARY KEY, id_domain INTEGER, username VARCHAR(150), '
        .'password VARCHAR(150), quota INTEGER)');
    $db->exec('CREATE TABLE virtual (id INTEGER PRIMARY KEY, username VARCHAR(150), alias VARCHAR(150))');
    foreach ($domains as $id => $d)
        $db->prepare('INSERT INTO domain (id, domain_name) VALUES (?, ?)')->execute(array($id, $d));
    foreach ($accounts as $a)
        $db->prepare('INSERT INTO accountuser (id_domain, username, password, quota) VALUES (?, ?, ?, ?)')
            ->execute($a);
    $db = NULL;
}

// Tarball simple de $files (nombre => datos) construido con GNU tar desde $sDir
function make_tar($sTar, $sDir, array $files)
{
    mkdir($sDir, 0700, TRUE);
    foreach ($files as $sName => $sData) {
        @mkdir(dirname("$sDir/$sName"), 0700, TRUE);
        file_put_contents("$sDir/$sName", $sData);
    }
    $output = NULL;
    exec('tar -C '.escapeshellarg($sDir).' -czf '.escapeshellarg($sTar).' -- '
        .implode(' ', array_map('escapeshellarg', array_keys($files))), $output, $ret);
    return $ret == 0;
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-be-fixes-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
print "scratch: $SCRATCH\n";
$ME = posix_getpwuid(posix_geteuid())['name'];

// ---- stubs ----------------------------------------------------------------
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
$LOGS = array(
    'runuser'     => "$SCRATCH/runuser.log",
    'mysql'       => "$SCRATCH/mysql.log",
    'postconf'    => "$SCRATCH/postconf.log",
    'saslpasswd2' => "$SCRATCH/saslpasswd2.log",
    'systemctl'   => "$SCRATCH/systemctl.log",
);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nprintf '%s\\n' \"RUNUSER \$*\" >> \"$SCRATCH/runuser.log\"\n"
    ."while [ \$# -gt 0 ] && [ \"\$1\" != \"--\" ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
// mysql: registra argv y stdin; falla cuando existe mysql.fail
file_put_contents("$stubDir/mysql", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; } >> \"$SCRATCH/mysql.log\"\n"
    ."cat >> \"$SCRATCH/mysql.log\"\n[ -e \"$SCRATCH/mysql.fail\" ] && exit 1\nexit 0\n");
file_put_contents("$SCRATCH/postconf.state", "mail.example.net\n");
file_put_contents("$stubDir/postconf", "#!/bin/bash\n"
    ."{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; } >> \"$SCRATCH/postconf.log\"\n"
    ."[ \"\$1\" = -n ] && cat \"$SCRATCH/postconf.state\"\nexit 0\n");
file_put_contents("$stubDir/saslpasswd2", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n';"
    ." cat >/dev/null; } >> \"$SCRATCH/saslpasswd2.log\"\nexit 0\n");
file_put_contents("$stubDir/systemctl", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; }"
    ." >> \"$SCRATCH/systemctl.log\"\nexit 0\n");
foreach (array('runuser', 'setsid', 'mysql', 'postconf', 'saslpasswd2', 'systemctl') as $c)
    chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

ob_start();
require_once $ENGINE;
ob_end_clean();
// Capa de plataforma del checkout hermano ../tlania-config_helpers (unidades y rutas de correo)
require_once __DIR__.'/platform_fixture.php';
tp_load('debian13');

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secret";
mkdir("$SCRATCH/secret", 0700);
$GLOBALS['sMysqlRootPass'] = 'R00t pa$$';
$GLOBALS['mysqlSchemata'] = array('mysql', 'asterisk');
$dummy = array();

/* ------------------------------------------------------------------------ */
/* 1. postrestore_mysql_db nunca crea root@'%'                    */
/* ------------------------------------------------------------------------ */
$keys = "$SCRATCH/tlania.conf";
file_put_contents($keys, "mysqlrootpwd=R00t pa\$\$\namiadminpwd=ami'pw\n");
$beSrc = file_get_contents($ENGINE);
check(!preg_match('/TO\s+root\s+IDENTIFIED/i', $beSrc), 'backupengine has no GRANT ... TO root IDENTIFIED BY (creates root@\'%\')');
check(!preg_match('/GRANT[^"\n]*IDENTIFIED\s+BY/i', $beSrc), 'backupengine never creates accounts through GRANT ... IDENTIFIED BY');

$GLOBALS['BE_PASSWD_PATH'] = $keys;
$fake = new FakePDO();
$fake->rootAnyMatches = 1;
$GLOBALS['rootconn'] = $fake;
$r = run_quiet(function () use (&$dummy) { return postrestore_mysql_db('system/mysql_db', $dummy, '/nonexistent'); });
$sql = implode("\n", $fake->log);
check($r === TRUE, 'postrestore_mysql_db succeeds');
check(!preg_match("/(GRANT|CREATE USER)[^\n]*root/i", $sql), 'post-restore creates/grants nothing to root');
check(preg_match("/DROP USER IF EXISTS 'root'@'%'/", $sql) === 1
    && preg_match("/SELECT[^\n]*mysql\.user[^\n]*User = 'root' AND Host = '%'[^\n]*PASSWORD\('R00t pa\\$\\$'\)/", $sql) === 1,
    "a root@'%' with the root password (left by older restores) is dropped");
check(preg_match("/^ALTER USER IF EXISTS 'asteriskuser'@'localhost' IDENTIFIED BY 'ami\\\\'pw'$/m", $sql) === 1,
    'asteriskuser password reset with ALTER USER IF EXISTS (never creates the account)');

$fake = new FakePDO();
$fake->rootAnyMatches = 0;
$GLOBALS['rootconn'] = $fake;
run_quiet(function () use (&$dummy) { return postrestore_mysql_db('system/mysql_db', $dummy, '/nonexistent'); });
check(strpos(implode("\n", $fake->log), 'DROP USER') === FALSE, "a root@'%' with another password is kept (admin-created)");

/* ------------------------------------------------------------------------ */
/* 2. esquema mysql restaurado mediante una base de datos temporal                */
/* ------------------------------------------------------------------------ */
check(function_exists('be_mysql_account_plan'), 'backupengine exposes be_mysql_account_plan()');
if (function_exists('be_mysql_account_plan')) {
    $q = function ($s) { return "'".addslashes($s)."'"; };
    $hash = '*'.str_repeat('AB12', 10);
    // el8 (MariaDB 10.3) mysql.user rows
    $users = array(
        array('Host' => 'localhost', 'User' => 'root', 'Password' => $hash, 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N', 'Select_priv' => 'Y'),
        array('Host' => '%', 'User' => 'root', 'Password' => $hash, 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N', 'Select_priv' => 'Y'),
        array('Host' => 'localhost', 'User' => 'asteriskuser', 'Password' => $hash, 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N', 'Select_priv' => 'N'),
        array('Host' => 'localhost', 'User' => 'a2user', 'Password' => '', 'plugin' => 'mysql_native_password', 'authentication_string' => $hash, 'is_role' => 'N', 'Select_priv' => 'N', 'Super_priv' => 'Y'),
        array('Host' => 'localhost', 'User' => '', 'Password' => '', 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N', 'Select_priv' => 'N'),
        array('Host' => 'localhost', 'User' => 'nopw', 'Password' => '', 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N', 'Select_priv' => 'N'),
        array('Host' => '', 'User' => 'rolex', 'Password' => '', 'plugin' => '', 'authentication_string' => '', 'is_role' => 'Y', 'Select_priv' => 'N'),
        array('Host' => 'localhost', 'User' => "evil'@'%' IDENTIFIED BY 'x", 'Password' => $hash, 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N'),
        array('Host' => "local\nhost", 'User' => 'ctl', 'Password' => $hash, 'plugin' => '', 'authentication_string' => '', 'is_role' => 'N'),
        array('Host' => 'localhost', 'User' => 'mariadb.sys', 'Password' => '', 'plugin' => 'mysql_native_password', 'authentication_string' => '', 'is_role' => 'N'),
    );
    $db = array(
        array('Host' => 'localhost', 'Db' => 'asterisk', 'User' => 'asteriskuser', 'Select_priv' => 'Y', 'Insert_priv' => 'Y', 'Grant_priv' => 'N', 'Create_tmp_table_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'asteriskcdrdb', 'User' => 'asteriskuser', 'Select_priv' => 'Y', 'Grant_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'mya`2billing', 'User' => 'a2user', 'Select_priv' => 'Y'),
        array('Host' => '%', 'Db' => 'asterisk', 'User' => 'root', 'Select_priv' => 'Y'),
        array('Host' => 'localhost', 'Db' => 'nothing', 'User' => 'asteriskuser', 'Select_priv' => 'N'),
        array('Host' => 'localhost', 'Db' => 'x', 'User' => 'unknown', 'Select_priv' => 'Y'),
    );
    $plan = be_mysql_account_plan(array('users' => $users, 'db' => $db), $q);
    $st = implode("\n", $plan['statements']);
    check(strpos($st, "CREATE USER IF NOT EXISTS 'asteriskuser'@'localhost' IDENTIFIED BY PASSWORD '$hash'") !== FALSE
        && strpos($st, "ALTER USER 'asteriskuser'@'localhost' IDENTIFIED BY PASSWORD '$hash'") !== FALSE,
        'el8 account recreated with its password hash (CREATE USER IF NOT EXISTS + ALTER USER)');
    check(strpos($st, "CREATE USER IF NOT EXISTS 'a2user'@'localhost' IDENTIFIED BY PASSWORD '$hash'") !== FALSE,
        'native password hash taken from authentication_string when Password is empty');
    check(strpos($st, "GRANT SELECT, INSERT, CREATE TEMPORARY TABLES ON `asterisk`.* TO 'asteriskuser'@'localhost'") !== FALSE
        && strpos($st, "GRANT SELECT ON `asteriskcdrdb`.* TO 'asteriskuser'@'localhost' WITH GRANT OPTION") !== FALSE
        && strpos($st, "ON `mya``2billing`.* TO 'a2user'@'localhost'") !== FALSE,
        'database grants restored (privilege names, GRANT OPTION, quoted database name)');
    check(stripos($st, 'root') === FALSE && strpos($st, 'mariadb.sys') === FALSE && strpos($st, "''@") === FALSE
        && strpos($st, 'rolex') === FALSE && strpos($st, 'nopw') === FALSE && strpos($st, 'unknown') === FALSE,
        'root, system users, anonymous user, roles, passwordless and unknown accounts are skipped');
    check(strpos($st, 'evil') === FALSE && strpos($st, 'ctl') === FALSE, 'hostile user/host names are skipped');
    check(strpos($st, "'%'") === FALSE && strpos($st, 'SUPER') === FALSE && strpos($st, 'ON *.*') === FALSE,
        'no host is widened and global privileges are never granted');
    check(count(preg_grep('/global privileges/i', $plan['warnings'])) > 0, 'skipped global privileges are reported');

    // MariaDB >= 10.4 dump: global_priv rows
    $users = array(
        array('Host' => 'localhost', 'User' => 'root', 'Priv' => '{"access":18446744073709551615,"plugin":"mysql_native_password","authentication_string":"'.$hash.'"}'),
        array('Host' => 'localhost', 'User' => 'asteriskuser', 'Priv' => '{"access":0,"plugin":"mysql_native_password","authentication_string":"'.$hash.'"}'),
        array('Host' => 'localhost', 'User' => 'edu', 'Priv' => '{"access":0,"plugin":"ed25519","authentication_string":"abcDEF+/x"}'),
        array('Host' => 'localhost', 'User' => 'sock', 'Priv' => '{"access":1,"plugin":"unix_socket"}'),
        array('Host' => 'localhost', 'User' => 'badplug', 'Priv' => '{"access":0,"plugin":"x; DROP","authentication_string":""}'),
        array('Host' => '', 'User' => 'arole', 'Priv' => '{"access":0,"is_role":true}'),
        array('Host' => 'localhost', 'User' => 'broken', 'Priv' => 'not json'),
    );
    $plan = be_mysql_account_plan(array('users' => $users, 'db' => array()), $q);
    $st = implode("\n", $plan['statements']);
    check(strpos($st, "CREATE USER IF NOT EXISTS 'asteriskuser'@'localhost' IDENTIFIED BY PASSWORD '$hash'") !== FALSE
        && strpos($st, "CREATE USER IF NOT EXISTS 'edu'@'localhost' IDENTIFIED VIA ed25519 USING 'abcDEF+/x'") !== FALSE
        && strpos($st, "CREATE USER IF NOT EXISTS 'sock'@'localhost' IDENTIFIED VIA unix_socket") !== FALSE,
        'MariaDB >= 10.4 global_priv accounts recreated per authentication plugin');
    check(stripos($st, 'root') === FALSE && strpos($st, 'badplug') === FALSE && strpos($st, 'arole') === FALSE
        && strpos($st, 'broken') === FALSE, 'root, invalid plugins, roles and unreadable rows are skipped');

    // restoreComponent_mysqldb: el volcado nunca llega a la base de datos mysql activa
    $wd = "$SCRATCH/unpacked";
    mkdir($wd, 0700);
    $dump = "DROP TABLE IF EXISTS `user`;\nCREATE TABLE IF NOT EXISTS `user` (x int);\n";
    make_tar("$wd/mysql_mysql.tgz", "$SCRATCH/tarsrc-mysql", array('mysql.sql' => $dump));
    $fake = new FakePDO();
    $fake->tables = array('user' => 'BASE TABLE', 'db' => 'BASE TABLE');
    $fake->users = array(array('Host' => 'localhost', 'User' => 'asteriskuser', 'Password' => $hash, 'plugin' => '',
        'authentication_string' => '', 'is_role' => 'N'));
    $fake->db = array(array('Host' => 'localhost', 'Db' => 'asterisk', 'User' => 'asteriskuser', 'Select_priv' => 'Y'));
    $GLOBALS['rootconn'] = $fake;
    reset_logs();
    $comp = array('type' => 'mysqldb', 'database' => 'mysql', 'backupfile' => 'mysql_mysql.tgz');
    $r = run_quiet(function () use (&$comp, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp, $wd); });
    $my = read_log($LOGS['mysql']);
    $sql = implode("\n", $fake->log);
    $scratchDb = preg_match('/CREATE DATABASE `(tlania_restore_mysql_[0-9a-f]+)`/', $sql, $m) ? $m[1] : NULL;
    check($r === TRUE && !is_null($scratchDb), 'mysql schema restore succeeds through a scratch database');
    check(!is_null($scratchDb) && strpos($my, "[$scratchDb]") !== FALSE && strpos($my, '[mysql]') === FALSE
        && strpos($my, 'DROP TABLE IF EXISTS `user`') !== FALSE,
        'the dump is loaded into the scratch database, never into the live mysql database');
    check(strpos($sql, "CREATE USER IF NOT EXISTS 'asteriskuser'@'localhost'") !== FALSE
        && strpos($sql, "GRANT SELECT ON `asterisk`.* TO 'asteriskuser'@'localhost'") !== FALSE,
        'accounts and grants of the backup are recreated on the live server');
    check(!is_null($scratchDb) && strpos($sql, "DROP DATABASE IF EXISTS `$scratchDb`") !== FALSE, 'the scratch database is dropped');

    // un volcado que el servidor no puede cargar: error claro, temporal eliminada, nada concedido
    touch("$SCRATCH/mysql.fail");
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && strpos($sql, 'DROP DATABASE IF EXISTS') !== FALSE
        && preg_match("/CREATE USER (?!'tlania_rst_)/", $sql) === 0 && strpos($sql, 'GRANT SELECT ON') === FALSE,
        'a dump that fails to load is reported, the scratch database dropped and no account touched');
    unlink("$SCRATCH/mysql.fail");

    // las demás bases de datos se siguen restaurando directamente
    make_tar("$wd/asterisk_mysql.tgz", "$SCRATCH/tarsrc-ast", array('asterisk.sql' => "SELECT 1;\n"));
    reset_logs();
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $comp2 = array('type' => 'mysqldb', 'database' => 'asterisk', 'backupfile' => 'asterisk_mysql.tgz');
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $my = read_log($LOGS['mysql']);
    $sql = implode("\n", $fake->log);
    check($r === TRUE && strpos($my, '[asterisk]') !== FALSE, 'other databases are restored directly as before');

    /* Los volcados no confiables se cargan con una cuenta temporal de MariaDB limitada a la
     * base de datos de destino, nunca como root de MariaDB: GRANT, CREATE USER, FILE o
     * otra base de datos en el volcado fallan. */
    $acct = preg_match("/CREATE USER '(tlania_rst_[0-9a-f]{12})'@'localhost' IDENTIFIED BY '[0-9a-f]{48}'/", $sql, $m) ? $m[1] : NULL;
    check(!is_null($acct), 'a throwaway restore account is created', $sql);
    check(!is_null($acct) && preg_match("/GRANT ([A-Z ,]+) ON `asterisk`\.\* TO '$acct'@'localhost'$/m", $sql, $g) === 1
        && stripos($g[1], 'ALL') === FALSE && stripos($g[1], 'FILE') === FALSE && stripos($g[1], 'SUPER') === FALSE
        && stripos($sql, 'GRANT OPTION') === FALSE && strpos($sql, '*.*') === FALSE,
        'it may only touch the restored database (no global privileges, no GRANT OPTION)', $sql);
    check(!is_null($acct) && strpos($my, "[--user=$acct]") !== FALSE && strpos($my, '[--user=root]') === FALSE,
        'the mysql client connects with that account, not as root', $my);
    check(!is_null($acct) && strpos($sql, "DROP USER IF EXISTS '$acct'@'localhost'") !== FALSE
        && strrpos($sql, 'DROP USER') > strrpos($sql, 'GRANT'), 'the account is dropped after the restore');

    // la cuenta también se elimina cuando el volcado falla
    touch("$SCRATCH/mysql.fail");
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && preg_match("/DROP USER IF EXISTS 'tlania_rst_[0-9a-f]{12}'@'localhost'/", $sql) === 1,
        'a failed restore still drops the restore account', $sql);
    unlink("$SCRATCH/mysql.fail");

    // sin cuenta de restauración (MariaDB la rechaza): no se carga nada como root
    reset_logs();
    $fake = new FakePDO();
    $fake->failOn = '/^GRANT /';
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && trim(read_log($LOGS['mysql'])) === ''
        && preg_match("/DROP USER IF EXISTS 'tlania_rst_/", $sql) === 1,
        'when the restore account cannot be set up the dump is not loaded at all', read_log($LOGS['mysql']));

    // GRANT sobre un nombre de base de datos escapa los comodines LIKE _ y %
    check(be_mysql_grant_db('call_center') === '`call\\_center`' && be_mysql_grant_db('a%b') === '`a\\%b`',
        'database-level grants escape _ and % (no grant on look-alike databases)', be_mysql_grant_db('call_center'));

    // la carga temporal de mysql también usa una cuenta de restauración
    make_tar("$wd/mysql_mysql.tgz", "$SCRATCH/tarsrc-mysql2", array('mysql.sql' => "SELECT 1;\n"));
    reset_logs();
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $comp3 = array('type' => 'mysqldb', 'database' => 'mysql', 'backupfile' => 'mysql_mysql.tgz');
    run_quiet(function () use (&$comp3, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp3, $wd); });
    $my = read_log($LOGS['mysql']);
    check(preg_match('/\[--user=tlania_rst_[0-9a-f]{12}\]/', $my) === 1 && strpos($my, '[--user=root]') === FALSE,
        'the mysql schema scratch load connects with a restore account, not as root', $my);

    /* Volcado del esquema mysql de MariaDB >= 10.4: `user` es una vista cuya definición
     * final lleva DEFINER=`mariadb.sys`, que la cuenta de restauración no puede
     * usar (SET USER). Esa definición se omite; la vista de marcador de posición y
     * las tablas se cargan, y las cuentas se leen de global_priv. */
    $dump104 = "/*!50001 DROP VIEW IF EXISTS `user`*/;\nSET @saved_cs_client     = @@character_set_client;\n"
        ."/*!50001 CREATE VIEW `user` AS SELECT\n 1 AS `Host`,\n  1 AS `User` */;\n"
        ."CREATE TABLE IF NOT EXISTS `global_priv` (Host char(60), User char(80), Priv longtext);\n"
        ."/*!50001 DROP VIEW IF EXISTS `user`*/;\n"
        ."/*!50001 SET character_set_client      = latin1 */;\n"
        ."/*!50001 CREATE ALGORITHM=UNDEFINED */\n"
        ."/*!50013 DEFINER=`mariadb.sys`@`localhost` SQL SECURITY DEFINER */\n"
        ."/*!50001 VIEW `user` AS select `global_priv`.`Host` AS `Host`,`global_priv`.`User` AS `User` from `global_priv` */;\n"
        ."/*!50001 SET character_set_client      = @saved_cs_client */;\n"
        ."INSERT INTO `global_priv` VALUES ('localhost','asteriskuser','{}');\n";
    make_tar("$wd/mysql_mysql.tgz", "$SCRATCH/tarsrc-mysql3", array('mysql.sql' => $dump104));
    reset_logs();
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    run_quiet(function () use (&$comp3, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp3, $wd); });
    $my = read_log($LOGS['mysql']);
    check(strpos($my, 'DEFINER=') === FALSE && strpos($my, 'CREATE ALGORITHM') === FALSE
        && strpos($my, 'VIEW `user` AS select') === FALSE,
        'MariaDB >= 10.4 schema dump: the DEFINER view definition is not loaded', $my);
    check(strpos($my, "CREATE VIEW `user` AS SELECT\n 1 AS `Host`,\n  1 AS `User` */;") !== FALSE
        && strpos($my, 'CREATE TABLE IF NOT EXISTS `global_priv`') !== FALSE
        && strpos($my, "INSERT INTO `global_priv` VALUES ('localhost','asteriskuser','{}');") !== FALSE
        && strpos($my, 'SET character_set_client      = @saved_cs_client') !== FALSE,
        'MariaDB >= 10.4 schema dump: the placeholder view, tables, data and other statements are kept', $my);
}
$GLOBALS['rootconn'] = NULL;

/* ------------------------------------------------------------------------ */
/* --tmpdir solo acepta el directorio de backups                      */
/* ------------------------------------------------------------------------ */
$bdir = "$SCRATCH/backup";
mkdir($bdir, 0755);
mkdir("$SCRATCH/elsewhere", 0755);
symlink($bdir, "$SCRATCH/backuplink");
$GLOBALS['BE_BACKUP_DIRS'] = array($bdir);
$opt = function ($d) { return array(array(array('--restore', NULL), array('--tmpdir', $d)), array()); };
check(run_quiet(function () use ($opt, $bdir) { validateOptions($opt($bdir)); return 'ok'; }) === 'ok'
    && run_quiet(function () use ($opt, $bdir) { validateOptions($opt("$bdir/")); return 'ok'; }) === 'ok',
    '--tmpdir accepts the backup directory');
check(run_quiet(function () use ($opt, $SCRATCH) { validateOptions($opt("$SCRATCH/elsewhere")); return 'ok'; }) === 'exit'
    && run_quiet(function () use ($opt) { validateOptions($opt('/etc')); return 'ok'; }) === 'exit',
    '--tmpdir refuses any other directory');
check(run_quiet(function () use ($opt, $SCRATCH) { validateOptions($opt("$SCRATCH/backuplink")); return 'ok'; }) === 'exit'
    && run_quiet(function () use ($opt, $bdir) { validateOptions($opt("$bdir/../backup")); return 'ok'; }) === 'exit',
    '--tmpdir refuses symlinks and .. aliases of the backup directory');

/* ------------------------------------------------------------------------ */
/* límites de número de miembros y de espacio libre                      */
/* ------------------------------------------------------------------------ */
$files = array();
for ($i = 0; $i < 5; $i++) $files["d/f$i"] = str_repeat('x', 1000);
make_tar("$SCRATCH/many.tgz", "$SCRATCH/tarsrc-many", $files);
$allow = function ($n, $t) { return TRUE; };
$GLOBALS['BE_RESTORE_MAX_MEMBERS'] = 3;
$stage = be_restore_stage();
$r = run_quiet(function () use ($SCRATCH, $stage, $allow) { return be_safe_extract('t', "$SCRATCH/many.tgz", $stage, $allow); });
check($r === FALSE && count(scandir($stage)) == 2, 'an archive above the member limit is refused before extraction');
$GLOBALS['BE_RESTORE_MAX_MEMBERS'] = 1000;
$GLOBALS['BE_RESTORE_MIN_FREE'] = PHP_INT_MAX >> 2;
$stage = be_restore_stage();
$r = run_quiet(function () use ($SCRATCH, $stage, $allow) { return be_safe_extract('t', "$SCRATCH/many.tgz", $stage, $allow); });
check($r === FALSE && count(scandir($stage)) == 2, 'an archive that would not fit in the free space is refused');
$GLOBALS['BE_RESTORE_MIN_FREE'] = 0;
$stage = be_restore_stage();
$r = run_quiet(function () use ($SCRATCH, $stage, $allow) { return be_safe_extract('t', "$SCRATCH/many.tgz", $stage, $allow); });
check(is_array($r) && count($r) == 5 && is_file("$stage/d/f4"), 'an archive within the limits is extracted');
unset($GLOBALS['BE_RESTORE_MAX_MEMBERS'], $GLOBALS['BE_RESTORE_MIN_FREE']);

/* ------------------------------------------------------------------------ */
/* em_db restaurada sin em_mailbox conserva los buzones activos      */
/* ------------------------------------------------------------------------ */
$LIBDIR = "$SCRATCH/libs/email";
mkdir($LIBDIR, 0755, TRUE);
$bLibs = is_file("$LIBSRC/cyradm.php") && is_file("$LIBSRC/emailHelper.php");
if ($bLibs) {
    foreach (glob("$LIBSRC/*.php") as $f) copy($f, "$LIBDIR/".basename($f));
    foreach (glob("$LIBDIR/*.php") as $f) chmod($f, 0644);
}
check($bLibs, "email_admin libraries found in $LIBSRC");
if ($bLibs) {
    $GLOBALS['BE_EMAIL_LIB_DIR'] = $LIBDIR;
    $GLOBALS['BE_EMAIL_TOOLS'] = array('postconf' => "$stubDir/postconf", 'saslpasswd2' => "$stubDir/saslpasswd2",
        'systemctl' => "$stubDir/systemctl");
    $GLOBALS['BE_EMAIL_DB'] = "$SCRATCH/email.db";
    file_put_contents("$SCRATCH/cyrus.conf", "mysqlrootpwd=x\ncyrususerpwd=secret\n");
    file_put_contents("$SCRATCH/imapd.conf", "configdirectory: /var/lib/imap\nvirtdomains: yes\n");
    $GLOBALS['TLANIA_PRIV_PATHS'] = array('imap_transport_factory' => 'test_imap_factory',
        'tlania_conf' => "$SCRATCH/cyrus.conf", 'imapd_conf' => "$SCRATCH/imapd.conf");
    make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), array(array(1, 'alice@example.com', 'pw', 100)));

    // solo em_db: sin IMAP DELETE
    $GLOBALS['BE_RESTORE_SELECTION'] = array('em_db');
    reset_logs();
    $r = run_quiet(function () use (&$dummy) { return prerestore_em_db('email/em_db', $dummy, '/nonexistent'); });
    $imap = implode("\n", $IMAP_LOG);
    check($r === TRUE && strpos($imap, 'DELETE') === FALSE, 'em_db restored without em_mailbox deletes no mailbox');

    // em_db con em_mailbox: los buzones se reemplazan como antes
    $GLOBALS['BE_RESTORE_SELECTION'] = array('em_db', 'em_mailbox');
    reset_logs();
    run_quiet(function () use (&$dummy) { return prerestore_em_db('email/em_db', $dummy, '/nonexistent'); });
    check(strpos(implode("\n", $IMAP_LOG), 'DELETE "user/alice@example.com"') !== FALSE,
        'em_db restored with em_mailbox still deletes the current mailboxes');

    // post-restore: un buzón existente (conservado) se reutiliza, uno ausente se crea
    $GLOBALS['BE_RESTORE_SELECTION'] = array('em_db');
    make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), array(
        array(1, 'alice@example.com', 'pw', 100), array(1, 'bob@example.com', 'pw', 200)));
    chmod("$SCRATCH/email.db", 0640);
    $IMAP_EXISTING = array('user/alice@example.com');
    reset_logs();
    $r = run_quiet(function () use (&$dummy) { return postrestore_em_db('email/em_db', $dummy, '/nonexistent'); });
    $imap = implode("\n", $IMAP_LOG);
    check($r === TRUE, 'post-restore succeeds when a restored account already has its mailbox');
    check(strpos($imap, 'SETACL "user/alice@example.com" "cyrus" "lrswipcda"') !== FALSE
        && strpos($imap, 'SETQUOTA "user/alice@example.com" (STORAGE 100)') !== FALSE,
        'the kept mailbox gets the ACL and quota of the restored email.db');
    check(strpos($imap, 'CREATE "user/bob@example.com"') !== FALSE
        && strpos($imap, 'SETQUOTA "user/bob@example.com" (STORAGE 200)') !== FALSE,
        'a missing mailbox is created');
    $IMAP_EXISTING = array();
}

/* ------------------------------------------------------------------------ */
/* Credenciales web de administrador conservadas durante una restauración de acl.db (ambas columnas)      */
/* ------------------------------------------------------------------------ */
function acl_db($path, $withHash, $md5, $hash = NULL)
{
    $db = new PDO("sqlite:$path");
    $db->exec('CREATE TABLE acl_user (id integer primary key, name varchar(50), description varchar(180), md5_password varchar(50), extension varchar(20)'
        .($withHash ? ', password_hash text' : '').')');
    if ($withHash) {
        $st = $db->prepare("INSERT INTO acl_user (id, name, md5_password, password_hash) VALUES (1, 'admin', ?, ?)");
        $st->execute(array($md5, $hash));
    } else {
        $st = $db->prepare("INSERT INTO acl_user (id, name, md5_password) VALUES (1, 'admin', ?)");
        $st->execute(array($md5));
    }
    $db->exec("INSERT INTO acl_user (id, name, md5_password) VALUES (2, 'bob', 'bobmd5')");
}
$live = "$SCRATCH/acl-live.db";
$liveHash = 'pbkdf2_sha256$600000$00112233445566778899aabbccddeeff$'.str_repeat('ab', 32);
acl_db($live, TRUE, '', $liveHash);
$cred = be_admin_credentials_read($live);
check($cred === array('md5_password' => '', 'password_hash' => $liveHash), 'current admin credentials read (both columns)', var_export($cred, TRUE));

// acl.db restaurada de un backup antiguo: sin columna password_hash, MD5 antiguo para el administrador
$restored = "$SCRATCH/acl-restored.db";
acl_db($restored, FALSE, md5('old'));
$ok = run_quiet(function () use ($restored, $cred) { return be_admin_credentials_write('t/acl', $restored, $cred); });
$db = new PDO("sqlite:$restored");
$row = $db->query("SELECT md5_password, password_hash FROM acl_user WHERE name = 'admin'")->fetch(PDO::FETCH_ASSOC);
$bob = $db->query("SELECT md5_password FROM acl_user WHERE name = 'bob'")->fetchColumn();
$db = NULL;
check($ok === TRUE && $row === array('md5_password' => '', 'password_hash' => $liveHash),
    'restore keeps the current admin credentials, adding the password_hash column to an old acl.db', var_export($row, TRUE));
check($bob === 'bobmd5', 'other users of the backup are left as restored');

// fila activa heredada (todavía sin la columna): solo se traslada el MD5
$live2 = "$SCRATCH/acl-live2.db";
acl_db($live2, FALSE, md5('cur'));
$cred2 = be_admin_credentials_read($live2);
check($cred2 === array('md5_password' => md5('cur'), 'password_hash' => NULL), 'legacy live acl.db: MD5 read, no hash', var_export($cred2, TRUE));

// acl.db activa ilegible: la fila de administrador restaurada no se sobrescribe (sin contraseña por defecto fija)
check(be_admin_credentials_read("$SCRATCH/missing-dir/acl.db") === NULL, 'unreadable live acl.db gives no credentials');
$restored2 = "$SCRATCH/acl-restored2.db";
acl_db($restored2, TRUE, md5('frombackup'), NULL);
$ok = run_quiet(function () use ($restored2) { return be_admin_credentials_write('t/acl', $restored2, NULL); });
$db = new PDO("sqlite:$restored2");
$m = $db->query("SELECT md5_password FROM acl_user WHERE name = 'admin'")->fetchColumn();
$db = NULL;
check($ok === TRUE && $m === md5('frombackup'), 'without current credentials the restored admin row is kept as is', $m);
check(strpos($beSrc, "'issabel456'") === FALSE, 'no fixed default admin password in backupengine');

// ---- una restauración de acl.db desde la GUI mantiene funcionando XMPP -----------------------------
// El acl.db restaurado se escribe como asterisk:asterisk, por lo que Prosody (grupo prosody, mod_auth_tlania)
// perdía el acceso de lectura hasta la siguiente ejecución de prosodygroup. El post-restore de menús/permisos ejecuta el
// auxiliar de root prosodygroup de tlania-prosody-auth cuando está instalado (backupengine se ejecuta como root
// mediante tlania-helper, como faxconfig --refresh). Los secretos quedan en 0640 tras una restauración.
$mp = $BACKUP_PLAN['otros']['menus_permissions']['components'];
$aclPerm = $emailPerm = NULL;
foreach ($mp as $c) if ($c['path'] === '/var/www/db/acl.db') $aclPerm = $c['restoreperm'];
foreach ($BACKUP_PLAN['email']['em_db']['components'] as $c) if ($c['path'] === '/var/www/db/email.db') $emailPerm = $c['restoreperm'];
check($aclPerm === 0640, 'restored acl.db is 0640 (password hashes)', sprintf('%o', (int)$aclPerm));
check($emailPerm === 0640, 'restored email.db is 0640 (mail passwords)', sprintf('%o', (int)$emailPerm));

$pgMark = "$SCRATCH/prosodygroup.ran";
$pgStub = "$SCRATCH/prosodygroup-ok";
file_put_contents($pgStub, "#!/bin/sh\n[ \$# -eq 0 ] || exit 9\necho ran >> '$pgMark'\nexit 0\n");
chmod($pgStub, 0755);
$GLOBALS['BE_PROSODYGROUP'] = $pgStub;
$comp = $BACKUP_PLAN['otros']['menus_permissions'];
run_quiet(function () use ($comp) { $c = $comp; return postrestore_menu_permissions('menus_permissions', $c, '/nonexistent'); });
check(is_file($pgMark) && trim(file_get_contents($pgMark)) === 'ran',
    'menus/permissions post-restore runs the prosodygroup helper once, without arguments');

@unlink($pgMark);
$GLOBALS['BE_PROSODYGROUP'] = "$SCRATCH/not-installed/prosodygroup";
$r = run_quiet(function () { return be_prosody_refresh('menus_permissions'); });
check($r === TRUE && !is_file($pgMark), 'without tlania-prosody-auth nothing runs and the restore is not failed');

$pgFail = "$SCRATCH/prosodygroup-fail";
file_put_contents($pgFail, "#!/bin/sh\necho ran >> '$pgMark'\nexit 1\n");
chmod($pgFail, 0755);
$GLOBALS['BE_PROSODYGROUP'] = $pgFail;
$r = run_quiet(function () { return be_prosody_refresh('menus_permissions'); });
check($r === TRUE && is_file($pgMark), 'a failing prosodygroup is reported, not a failed restore (the data is restored)');
check(strpos($beSrc, "be_run(array(\$sHelper)") !== FALSE, 'prosodygroup runs through be_run with an argv array (no shell)');
unset($GLOBALS['BE_PROSODYGROUP']);

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "ALL PASS\n";
    exit(0);
}
print "$failures FAILED (scratch kept: $SCRATCH)\n";
exit(1);
