<?php
/*
 * Backlog fixes of the backupengine privileged helper (triage unit U2):
 *
 *  - NEW-1: the mysql_db post-restore never creates root@'%' (GRANT ...
 *    IDENTIFIED BY auto-created it); a root@'%' left by an older restore
 *    with the root password is dropped, and asteriskuser only gets
 *    ALTER USER IF EXISTS.
 *  - N111: the mysql schema dump is never loaded into the live `mysql`
 *    database (mysql.user is a view on MariaDB >= 10.4): it goes into a
 *    scratch database and only the application accounts and their database
 *    grants are recreated (CREATE USER IF NOT EXISTS / ALTER USER / GRANT);
 *    root, system users, roles and global privileges are skipped.
 *  - N120: restoring em_db without em_mailbox keeps the live mailboxes
 *    (no IMAP DELETE); an existing mailbox is reused by the post-restore.
 *  - N115: --tmpdir accepts only the backup directory.
 *  - N118: restore archives are refused above a member count or when their
 *    contents would not fit in the free space of the work base.
 *
 * MariaDB goes through a fake PDO object; IMAP through a fake transport;
 * runuser/setsid/mysql/saslpasswd2/postconf/systemctl are stubs.
 *
 * Run: php tests/backupengine_fixes_test.php
 * Optional: BACKUPENGINE=/path/to/backupengine, EMAIL_LIB_DIR=/path/to/libs/email
 * Prints PASS/FAIL per check and exits 1 when any check fails. Scratch state
 * lives in a private directory under the system temporary directory; it is
 * removed on success and kept (path printed) on failure.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('ISSABEL_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/issabel/privileged/backupengine";
$LIBSRC = getenv('EMAIL_LIB_DIR') ?: dirname($REPO).'/email_admin/setup/usr/share/issabel/libs/email';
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

// Run $fn, capture its stdout and stderr-free result; error_exit() becomes 'exit'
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

/* ---- fake MariaDB connection ------------------------------------------- */
class FakeStmt
{
    private $rows;
    public function __construct(array $rows) { $this->rows = $rows; }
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
    public $tables = array();       // scratch table => TABLE_TYPE
    public $users = array();        // rows of the scratch user / global_priv table
    public $db = array();           // rows of the scratch db table
    public $rootAnyMatches = 0;     // rows matched by the root@'%' cleanup query
    public $failOn = NULL;          // regexp of statements that throw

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
}

/* ---- fake IMAP transport: CREATE of a mailbox in $IMAP_EXISTING answers NO,
 * GETACL answers an ACL for those and NO for any other mailbox, everything
 * else OK; logs the command lines without the tag ------------------------- */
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

// Plain tarball of $files (name => data) built with GNU tar from $sDir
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
    $d = sys_get_temp_dir().'/issabel-be-fixes-test.'.bin2hex(random_bytes(6));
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
// mysql: logs argv and stdin; fails when mysql.fail exists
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

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secret";
mkdir("$SCRATCH/secret", 0700);
$GLOBALS['sMysqlRootPass'] = 'R00t pa$$';
$GLOBALS['mysqlSchemata'] = array('mysql', 'asterisk');
$dummy = array();

/* ------------------------------------------------------------------------ */
/* 1. NEW-1: postrestore_mysql_db never creates root@'%'                    */
/* ------------------------------------------------------------------------ */
$keys = "$SCRATCH/issabel.conf";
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
/* 2. N111: mysql schema restored through a scratch database                */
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

    // restoreComponent_mysqldb: the dump never reaches the live mysql database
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
    $scratchDb = preg_match('/CREATE DATABASE `(issabel_restore_mysql_[0-9a-f]+)`/', $sql, $m) ? $m[1] : NULL;
    check($r === TRUE && !is_null($scratchDb), 'mysql schema restore succeeds through a scratch database');
    check(!is_null($scratchDb) && strpos($my, "[$scratchDb]") !== FALSE && strpos($my, '[mysql]') === FALSE
        && strpos($my, 'DROP TABLE IF EXISTS `user`') !== FALSE,
        'the dump is loaded into the scratch database, never into the live mysql database');
    check(strpos($sql, "CREATE USER IF NOT EXISTS 'asteriskuser'@'localhost'") !== FALSE
        && strpos($sql, "GRANT SELECT ON `asterisk`.* TO 'asteriskuser'@'localhost'") !== FALSE,
        'accounts and grants of the backup are recreated on the live server');
    check(!is_null($scratchDb) && strpos($sql, "DROP DATABASE IF EXISTS `$scratchDb`") !== FALSE, 'the scratch database is dropped');

    // a dump the server cannot load: clear error, scratch dropped, nothing granted
    touch("$SCRATCH/mysql.fail");
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && strpos($sql, 'DROP DATABASE IF EXISTS') !== FALSE
        && preg_match("/CREATE USER (?!'issabel_rst_)/", $sql) === 0 && strpos($sql, 'GRANT SELECT ON') === FALSE,
        'a dump that fails to load is reported, the scratch database dropped and no account touched');
    unlink("$SCRATCH/mysql.fail");

    // other databases are still restored directly
    make_tar("$wd/asterisk_mysql.tgz", "$SCRATCH/tarsrc-ast", array('asterisk.sql' => "SELECT 1;\n"));
    reset_logs();
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $comp2 = array('type' => 'mysqldb', 'database' => 'asterisk', 'backupfile' => 'asterisk_mysql.tgz');
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $my = read_log($LOGS['mysql']);
    $sql = implode("\n", $fake->log);
    check($r === TRUE && strpos($my, '[asterisk]') !== FALSE, 'other databases are restored directly as before');

    /* Untrusted dumps are loaded with a throwaway MariaDB account limited to the
     * target database, never as MariaDB root: GRANT, CREATE USER, FILE or
     * another database in the dump fail. */
    $acct = preg_match("/CREATE USER '(issabel_rst_[0-9a-f]{12})'@'localhost' IDENTIFIED BY '[0-9a-f]{48}'/", $sql, $m) ? $m[1] : NULL;
    check(!is_null($acct), 'a throwaway restore account is created', $sql);
    check(!is_null($acct) && preg_match("/GRANT ([A-Z ,]+) ON `asterisk`\.\* TO '$acct'@'localhost'$/m", $sql, $g) === 1
        && stripos($g[1], 'ALL') === FALSE && stripos($g[1], 'FILE') === FALSE && stripos($g[1], 'SUPER') === FALSE
        && stripos($sql, 'GRANT OPTION') === FALSE && strpos($sql, '*.*') === FALSE,
        'it may only touch the restored database (no global privileges, no GRANT OPTION)', $sql);
    check(!is_null($acct) && strpos($my, "[--user=$acct]") !== FALSE && strpos($my, '[--user=root]') === FALSE,
        'the mysql client connects with that account, not as root', $my);
    check(!is_null($acct) && strpos($sql, "DROP USER IF EXISTS '$acct'@'localhost'") !== FALSE
        && strrpos($sql, 'DROP USER') > strrpos($sql, 'GRANT'), 'the account is dropped after the restore');

    // the account is dropped when the dump fails too
    touch("$SCRATCH/mysql.fail");
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && preg_match("/DROP USER IF EXISTS 'issabel_rst_[0-9a-f]{12}'@'localhost'/", $sql) === 1,
        'a failed restore still drops the restore account', $sql);
    unlink("$SCRATCH/mysql.fail");

    // no restore account (MariaDB refuses it): nothing is loaded as root
    reset_logs();
    $fake = new FakePDO();
    $fake->failOn = '/^GRANT /';
    $GLOBALS['rootconn'] = $fake;
    $r = run_quiet(function () use (&$comp2, $wd) { return restoreComponent_mysqldb('as_db', $comp2, $wd); });
    $sql = implode("\n", $fake->log);
    check($r === FALSE && trim(read_log($LOGS['mysql'])) === ''
        && preg_match("/DROP USER IF EXISTS 'issabel_rst_/", $sql) === 1,
        'when the restore account cannot be set up the dump is not loaded at all', read_log($LOGS['mysql']));

    // GRANT on a database name escapes the LIKE wildcards _ and %
    check(be_mysql_grant_db('call_center') === '`call\\_center`' && be_mysql_grant_db('a%b') === '`a\\%b`',
        'database-level grants escape _ and % (no grant on look-alike databases)', be_mysql_grant_db('call_center'));

    // the mysql scratch load uses a restore account too
    make_tar("$wd/mysql_mysql.tgz", "$SCRATCH/tarsrc-mysql2", array('mysql.sql' => "SELECT 1;\n"));
    reset_logs();
    $fake = new FakePDO();
    $GLOBALS['rootconn'] = $fake;
    $comp3 = array('type' => 'mysqldb', 'database' => 'mysql', 'backupfile' => 'mysql_mysql.tgz');
    run_quiet(function () use (&$comp3, $wd) { return restoreComponent_mysqldb('system/mysql_db', $comp3, $wd); });
    $my = read_log($LOGS['mysql']);
    check(preg_match('/\[--user=issabel_rst_[0-9a-f]{12}\]/', $my) === 1 && strpos($my, '[--user=root]') === FALSE,
        'the mysql schema scratch load connects with a restore account, not as root', $my);

    /* MariaDB >= 10.4 dump of the mysql schema: `user` is a view whose final
     * definition carries DEFINER=`mariadb.sys`, which the restore account may
     * not use (SET USER). That definition is left out; the placeholder view and
     * the tables load, and accounts are read from global_priv. */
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
/* 3. N115: --tmpdir only accepts the backup directory                      */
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
/* 4. N118: member count and free space limits                              */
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
/* 5. N120: em_db restored without em_mailbox keeps the live mailboxes      */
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
    $GLOBALS['ISSABEL_PRIV_PATHS'] = array('imap_transport_factory' => 'test_imap_factory',
        'issabel_conf' => "$SCRATCH/cyrus.conf", 'imapd_conf' => "$SCRATCH/imapd.conf");
    make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), array(array(1, 'alice@example.com', 'pw', 100)));

    // em_db alone: no IMAP DELETE
    $GLOBALS['BE_RESTORE_SELECTION'] = array('em_db');
    reset_logs();
    $r = run_quiet(function () use (&$dummy) { return prerestore_em_db('email/em_db', $dummy, '/nonexistent'); });
    $imap = implode("\n", $IMAP_LOG);
    check($r === TRUE && strpos($imap, 'DELETE') === FALSE, 'em_db restored without em_mailbox deletes no mailbox');

    // em_db with em_mailbox: the mailboxes are replaced as before
    $GLOBALS['BE_RESTORE_SELECTION'] = array('em_db', 'em_mailbox');
    reset_logs();
    run_quiet(function () use (&$dummy) { return prerestore_em_db('email/em_db', $dummy, '/nonexistent'); });
    check(strpos(implode("\n", $IMAP_LOG), 'DELETE "user/alice@example.com"') !== FALSE,
        'em_db restored with em_mailbox still deletes the current mailboxes');

    // post-restore: an existing (kept) mailbox is reused, a missing one created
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
/* Admin web credentials kept across a restore of acl.db (both columns)      */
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

// restored acl.db from an old backup: no password_hash column, old MD5 for admin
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

// legacy live row (no column yet): only the MD5 is carried over
$live2 = "$SCRATCH/acl-live2.db";
acl_db($live2, FALSE, md5('cur'));
$cred2 = be_admin_credentials_read($live2);
check($cred2 === array('md5_password' => md5('cur'), 'password_hash' => NULL), 'legacy live acl.db: MD5 read, no hash', var_export($cred2, TRUE));

// unreadable live acl.db: the restored admin row is not overwritten (no fixed default password)
check(be_admin_credentials_read("$SCRATCH/missing-dir/acl.db") === NULL, 'unreadable live acl.db gives no credentials');
$restored2 = "$SCRATCH/acl-restored2.db";
acl_db($restored2, TRUE, md5('frombackup'), NULL);
$ok = run_quiet(function () use ($restored2) { return be_admin_credentials_write('t/acl', $restored2, NULL); });
$db = new PDO("sqlite:$restored2");
$m = $db->query("SELECT md5_password FROM acl_user WHERE name = 'admin'")->fetchColumn();
$db = NULL;
check($ok === TRUE && $m === md5('frombackup'), 'without current credentials the restored admin row is kept as is', $m);
check(strpos($beSrc, "'issabel456'") === FALSE, 'no fixed default admin password in backupengine');

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "ALL PASS\n";
    exit(0);
}
print "$failures FAILED (scratch kept: $SCRATCH)\n";
exit(1);
