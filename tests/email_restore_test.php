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
 * Pruebas de backup/restauración de correo del helper privilegiado backupengine
 * (port de email_admin).
 *
 * La restauración usa las bibliotecas de email_admin propiedad de root
 * (/usr/share/tlania/libs/email: cyradm.php, emailValidate.php,
 * emailHelper.php), nunca el árbol web escribible por asterisk. Todo dominio,
 * cuenta, alias, cuota y contraseña leído de email.db (actual o
 * restaurado) se valida antes de llegar a IMAP (cyradm), saslpasswd2 o
 * postconf; las herramientas de Cyrus se ejecutan como cyrus con argv; sin email_admin
 * los componentes de correo se omiten con una advertencia.
 *
 * Las bibliotecas de email_admin se copian de EMAIL_LIB_DIR (por defecto: el
 * checkout hermano ../tlania-email_admin/setup/usr/share/tlania/libs/email); las
 * comprobaciones que las necesitan se informan como FAIL cuando faltan.
 * IMAP pasa por un transporte falso que responde OK y registra los comandos;
 * runuser/setsid/postconf/saslpasswd2/reconstruct/cyr_quota/systemctl son
 * stubs que registran su argv (y stdin).
 *
 * Ejecutar: php tests/email_restore_test.php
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

/* Transporte IMAP falso: saluda, responde "<tag> OK" a cada comando y registra
 * las líneas de comando (sin la etiqueta). */
$IMAP_LOG = array();
class test_imap_transport
{
    private $queue = array();
    public function open($host, $port, $timeout) { $this->queue[] = "* OK fake ready\r\n"; return TRUE; }
    public function write($data)
    {
        foreach (explode("\r\n", rtrim($data, "\r\n")) as $sLine) {
            if (preg_match('/^(\S+) (.*)$/s', $sLine, $m)) {
                $GLOBALS['IMAP_LOG'][] = $m[2];
                // IMAP_LOGIN_GATE: Cyrus autentica el LOGIN contra el sasldb2 (restaurado)
                $bOk = !(strncmp($m[2], 'LOGIN ', 6) == 0 && isset($GLOBALS['IMAP_LOGIN_GATE'])
                    && !call_user_func($GLOBALS['IMAP_LOGIN_GATE']));
                $this->queue[] = $m[1].($bOk ? ' OK done' : ' NO Login failed: authentication failure')."\r\n";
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

function make_email_db($sPath, array $domains, array $accounts, array $aliases)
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
    foreach ($aliases as $a)
        $db->prepare('INSERT INTO virtual (username, alias) VALUES (?, ?)')->execute($a);
    $db = NULL;
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-email-restore-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
print "scratch: $SCRATCH\n";

// ---- stubs ----------------------------------------------------------------
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
$LOGS = array(
    'runuser'     => "$SCRATCH/runuser.log",
    'postconf'    => "$SCRATCH/postconf.log",
    'saslpasswd2' => "$SCRATCH/saslpasswd2.log",
    'reconstruct' => "$SCRATCH/reconstruct.log",
    'cyr_quota'   => "$SCRATCH/cyr_quota.log",
    'cyr_expire'  => "$SCRATCH/cyr_expire.log",
    'systemctl'   => "$SCRATCH/systemctl.log",
);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nprintf '%s\\n' \"RUNUSER \$*\" >> \"$SCRATCH/runuser.log\"\n"
    ."while [ \$# -gt 0 ] && [ \"\$1\" != \"--\" ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
// postconf: -n -h KEY imprime el valor actual desde un archivo de estado
file_put_contents("$SCRATCH/postconf.state", "mail.example.net\n");
file_put_contents("$stubDir/postconf", "#!/bin/bash\n"
    ."{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; } >> \"$SCRATCH/postconf.log\"\n"
    ."[ \"\$1\" = -n ] && cat \"$SCRATCH/postconf.state\"\nexit 0\n");
file_put_contents("$stubDir/saslpasswd2", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n';"
    ." printf 'STDIN [%s]\\n' \"\$(cat; printf x)\"; } >> \"$SCRATCH/saslpasswd2.log\"\nexit 0\n");
// cyr_expire: anota si Cyrus ya estaba detenido cuando se ejecutó
file_put_contents("$stubDir/cyr_expire", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\";"
    ." grep -q '\\[stop\\]' \"$SCRATCH/systemctl.log\" 2>/dev/null && printf ' AFTER_STOP'; printf '\\n'; }"
    ." >> \"$SCRATCH/cyr_expire.log\"\nexit 0\n");
foreach (array('reconstruct', 'systemctl') as $c) {
    file_put_contents("$stubDir/$c", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; }"
        ." >> \"$SCRATCH/$c.log\"\nexit 0\n");
}
/* cyr_quota: falla según el modo de cyr_quota.fail: "global" (solo falla la ejecución
 * sin argumentos de buzón, como con un buzón DELETED.* colgante) o
 * "all" */
file_put_contents("$stubDir/cyr_quota", "#!/bin/bash\n{ printf 'ARGV'; printf ' [%s]' \"\$@\"; printf '\\n'; }"
    ." >> \"$SCRATCH/cyr_quota.log\"\nm=\$(cat \"$SCRATCH/cyr_quota.fail\" 2>/dev/null)\n"
    ."[ \"\$m\" = all ] && exit 1\n[ \"\$m\" = global ] && [ \$# -le 1 ] && exit 1\nexit 0\n");
// sasldblistusers2 -f DB: imprime DB.list (las entradas existentes)
file_put_contents("$stubDir/sasldblistusers2", "#!/bin/bash\n[ \"\$1\" = -f ] && cat \"\$2.list\" 2>/dev/null\nexit 0\n");
foreach (array('runuser', 'setsid', 'postconf', 'saslpasswd2', 'sasldblistusers2', 'reconstruct', 'cyr_quota', 'cyr_expire', 'systemctl') as $c)
    chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

// ---- bibliotecas de email_admin (copiadas: las comprobaciones de permisos hacen chmod a la copia) --
$LIBDIR = "$SCRATCH/libs/email";
mkdir($LIBDIR, 0755, TRUE);
$bLibs = is_file("$LIBSRC/cyradm.php") && is_file("$LIBSRC/emailHelper.php");
if ($bLibs) {
    foreach (glob("$LIBSRC/*.php") as $f) copy($f, "$LIBDIR/".basename($f));
    foreach (glob("$LIBDIR/*.php") as $f) chmod($f, 0644);
}
check($bLibs, "email_admin libraries found in $LIBSRC");

ob_start();
require_once $ENGINE;
ob_end_clean();

/* Capa de plataforma del checkout hermano ../tlania-config_helpers: las rutas de
 * correo del plan, las unidades de Cyrus/postfix y bin.reconstruct provienen de ella (datos de Debian 13);
 * el plan la lee solo cuando se inicia un respaldo o una restauración (be_plan_platform). */
require_once __DIR__.'/platform_fixture.php';
tp_load('debian13');
$beSrc = file_get_contents($ENGINE);
check(function_exists('be_plan_platform'), 'backupengine resolves the platform paths of the plan (be_plan_platform)');
if (function_exists('be_plan_platform')) be_plan_platform();

/* ------------------------------------------------------------------------ */
/* 1. Sin código del árbol web, ruta de biblioteca propiedad de root, entradas del plan               */
/* ------------------------------------------------------------------------ */
check(strpos($beSrc, 'include_path') === FALSE
    && !preg_match('#\b(?:require|include)(?:_once)?\s*\(?\s*[\'"](?:/var/www/html|libs/)#', $beSrc),
    'backupengine sets no include path and loads no code from /var/www/html');
check(strpos($beSrc, "libs/cyradm.php") === FALSE, 'backupengine does not require libs/cyradm.php from the include path');
check(strpos($beSrc, '/usr/share/tlania/libs/email') !== FALSE, 'backupengine loads the email libraries from /usr/share/tlania/libs/email');
check(strpos($beSrc, '/usr/lib/cyrus-imapd/') === FALSE, 'no el8 /usr/lib/cyrus-imapd tool paths');
check(stripos($beSrc, "'PASS'  =>  'palosanto'") === FALSE && stripos($beSrc, 'palosanto\'') === FALSE,
    'no built-in Cyrus admin password');
$plan = $GLOBALS['BACKUP_PLAN']['email'];
check(!isset($plan['em_db']['restorerefused']) && !isset($plan['em_mailbox']['restorerefused']),
    'email components are no longer refused unconditionally');
check(isset($plan['em_db']['restorecheck']) && isset($plan['em_mailbox']['restorecheck']),
    'email components check for email_admin before restoring');
$bCyrusWriter = TRUE;
foreach ($plan['em_mailbox']['components'] as $c)
    $bCyrusWriter = $bCyrusWriter && isset($c['restoreusers']) && $c['restoreusers'] === array('cyrus');
check($bCyrusWriter, 'IMAP spool and /var/lib/imap are restored as cyrus');
$bPrivate = TRUE;
foreach ($plan['em_mailbox']['components'] as $c) $bPrivate = $bPrivate && !empty($c['private']);
check($bPrivate, 'IMAP spool and /var/lib/imap are private trees (0600 files / 0700 dirs)');
$bShared = TRUE;
foreach ($GLOBALS['BACKUP_PLAN'] as $sGroup => $group) foreach ($group as $sComp => $comp)
    if ($sComp != 'em_mailbox') foreach ($comp['components'] as $c) $bShared = $bShared && empty($c['private']);
check($bShared, 'no other component is restored as a private tree');

$GLOBALS['BE_EMAIL_TOOLS'] = array(
    'postconf' => "$stubDir/postconf", 'saslpasswd2' => "$stubDir/saslpasswd2",
    'sasldblistusers2' => "$stubDir/sasldblistusers2",
    'reconstruct' => "$stubDir/reconstruct", 'cyr_quota' => "$stubDir/cyr_quota",
    'cyr_expire' => "$stubDir/cyr_expire",
    'systemctl' => "$stubDir/systemctl",
);
$GLOBALS['BE_EMAIL_DB'] = "$SCRATCH/email.db";
$GLOBALS['BE_EMAIL_SPOOL'] = "$SCRATCH/spool";
$GLOBALS['BE_EMAIL_SASLDB'] = "$SCRATCH/sasldb2";
file_put_contents("$SCRATCH/tlania.conf", "mysqlrootpwd=x\ncyrususerpwd=secret\n");
file_put_contents("$SCRATCH/imapd.conf", "configdirectory: /var/lib/imap\nvirtdomains: yes\n");
$GLOBALS['TLANIA_PRIV_PATHS'] = array(
    'imap_transport_factory' => 'test_imap_factory',
    'tlania_conf' => "$SCRATCH/tlania.conf",
    'imapd_conf' => "$SCRATCH/imapd.conf",
);
make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), array(array(1, 'alice@example.com', 'pw', 100)), array());

/* ------------------------------------------------------------------------ */
/* 2. Sin email_admin (o con bibliotecas inseguras) la restauración se omite     */
/* ------------------------------------------------------------------------ */
if (function_exists('be_email_restore_unavailable')) {
    $GLOBALS['BE_EMAIL_LIB_DIR'] = "$SCRATCH/not-installed";
    $why = be_email_restore_unavailable();
    check(is_string($why) && stripos($why, 'email_admin') !== FALSE, 'missing email_admin is reported');
    reset_logs();
    $comp = $plan['em_db'];
    $r = restoreComponent('email/em_db', $comp, "$SCRATCH/unpacked");
    $comp = $plan['em_mailbox'];
    $r2 = restoreComponent('email/em_mailbox', $comp, "$SCRATCH/unpacked");
    $bQuiet = TRUE;
    foreach ($LOGS as $f) $bQuiet = $bQuiet && !file_exists($f);
    check($r === TRUE && $r2 === TRUE && $bQuiet && count($IMAP_LOG) == 0,
        'without email_admin the email components are skipped (success, nothing run)');

    // directorio de biblioteca escribible por todos, o una biblioteca propiedad de otra persona
    $GLOBALS['BE_EMAIL_LIB_DIR'] = $LIBDIR;
    chmod($LIBDIR, 0777);
    check(is_string(be_email_restore_unavailable()), 'a world-writable library directory is refused');
    chmod($LIBDIR, 0755);
    if ($bLibs) {
        chmod("$LIBDIR/cyradm.php", 0666);
        check(is_string(be_email_restore_unavailable()), 'a group/world-writable cyradm.php is refused');
        chmod("$LIBDIR/cyradm.php", 0644);
        rename("$LIBDIR/cyradm.php", "$LIBDIR/cyradm.real");
        symlink("$LIBDIR/cyradm.real", "$LIBDIR/cyradm.php");
        check(is_string(be_email_restore_unavailable()), 'a symlinked cyradm.php is refused');
        unlink("$LIBDIR/cyradm.php");
        rename("$LIBDIR/cyradm.real", "$LIBDIR/cyradm.php");
        check(be_email_restore_unavailable() === NULL, 'installed root-owned libraries are accepted');
    }
} else {
    check(FALSE, 'backupengine exposes be_email_restore_unavailable()');
}

if (!$bLibs || !function_exists('be_email_restore_unavailable')) {
    print "$failures FAILED (scratch kept: $SCRATCH)\n";
    exit(1);
}

/* ------------------------------------------------------------------------ */
/* 3. postrestore_em_db: email.db restaurado con nombres hostiles               */
/* ------------------------------------------------------------------------ */
make_email_db("$SCRATCH/email.db", array(
        1 => 'example.com',
        2 => "evil.com\nmydestination = attacker.org",
        3 => '-x.com',
        4 => 'EXAMPLE.ORG',
        5 => 'other.net',
    ), array(
        array(1, 'alice@example.com', 'pa ss"w0rd', 5000),
        array(1, "bob@example.com\r\nA1 DELETE user/victim", 'pw', 100),
        array(1, '-d@example.com', 'pw', 100),
        array(1, 'carol@other.net', 'pw', 100),          // dominio no coincide
        array(1, 'dave@example.com', "pw\nsecond", 100), // contraseña con salto de línea
        array(1, 'erin@example.com', 'pw', -1),          // cuota inválida
        array(2, "mal@evil.com\nmydestination = attacker.org", 'pw', 100),
        array(5, 'frank@other.net', 'fr4nk', 0),
        array(1, "z\xff@example.com", 'pw', 100),     // no es UTF-8
        array(1, '../../etc@example.com', 'pw', 100), // recorrido de rutas
    ), array(
        array('alice@example.com', 'alice@example.com'),
        array('alice@example.com', '-x'),
        array('alice@example.com', "al\nias@example.com"),
        array('frank@other.net', 'frank@other.net'),
        array("bob@example.com\r\nA1 DELETE user/victim", 'bob@example.com'),
    ));
chmod("$SCRATCH/email.db", 0640);
reset_logs();
file_put_contents("$SCRATCH/postconf.state", "mail.example.net\n");
$dummy = array();
$r = postrestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
$pc = read_log($LOGS['postconf']);
$sasl = read_log($LOGS['saslpasswd2']);
$imap = implode("\n", $IMAP_LOG);
check($r === FALSE, 'postrestore_em_db reports the refused entries as a failure');
check(strpos($pc, '[-e] [virtual_mailbox_domains=mail.example.net,example.com,other.net]') !== FALSE,
    'postconf -e adds only the valid domains (argv)');
check(strpos($pc, 'evil') === FALSE && strpos($pc, 'attacker') === FALSE && strpos($pc, '-x.com') === FALSE
    && strpos($pc, 'EXAMPLE.ORG') === FALSE, 'hostile domain names never reach postconf');
check(strpos(read_log($LOGS['systemctl']), '[try-reload-or-restart] [postfix.service]') !== FALSE,
    'postfix reloaded with systemctl');
check(strpos($sasl, "ARGV [-p] [-c] [--] [alice@example.com]\nSTDIN [pa ss\"w0rdx]") !== FALSE,
    'saslpasswd2 -p -c gets the password on stdin, never in argv');
check(strpos($sasl, "ARGV [-p] [-c] [--] [frank@other.net]\nSTDIN [fr4nkx]") !== FALSE, 'second domain account created');
check(strpos($sasl, 'bob') === FALSE && strpos($sasl, '[-d@') === FALSE && strpos($sasl, 'carol') === FALSE
    && strpos($sasl, 'dave') === FALSE && strpos($sasl, 'erin') === FALSE && strpos($sasl, 'mal@') === FALSE,
    'hostile or inconsistent accounts never reach saslpasswd2');
check(!preg_match('/^ARGV.*(?:pa ss|fr4nk)/m', $sasl), 'passwords never appear in the saslpasswd2 argv');
check(strpos($imap, 'CREATE "user/alice@example.com"') !== FALSE
    && strpos($imap, 'SETACL "user/alice@example.com" "cyrus" "lrswipcda"') !== FALSE
    && strpos($imap, 'SETQUOTA "user/alice@example.com" (STORAGE 5000)') !== FALSE,
    'mailbox, ACL and quota created through cyradm');
check(strpos($imap, 'victim') === FALSE && strpos($imap, 'bob') === FALSE && strpos($imap, '-d@') === FALSE
    && strpos($imap, 'carol') === FALSE && strpos($imap, 'erin') === FALSE,
    'hostile names never reach the IMAP command stream');
check(strpos($imap, 'LOGIN "cyrus" "secret"') !== FALSE, 'IMAP admin password read from tlania.conf');
// las filas rechazadas se eliminan del email.db restaurado (como su propietario, asterisk)
$db = new PDO('sqlite:'.$SCRATCH.'/email.db');
$left = array(
    'domain' => $db->query('SELECT domain_name FROM domain ORDER BY domain_name')->fetchAll(PDO::FETCH_COLUMN),
    'accountuser' => $db->query('SELECT username FROM accountuser ORDER BY username')->fetchAll(PDO::FETCH_COLUMN),
    'virtual' => $db->query("SELECT username || ' ' || alias FROM virtual ORDER BY id")->fetchAll(PDO::FETCH_COLUMN),
);
$db = NULL;
check($left['domain'] === array('example.com', 'other.net'), 'refused domains are deleted from the restored email.db');
check($left['accountuser'] === array('alice@example.com', 'frank@other.net'),
    'refused accounts (hostile names, traversal, non-UTF-8, bad quota/password, refused domain) are deleted');
check($left['virtual'] === array('alice@example.com alice@example.com', 'frank@other.net frank@other.net'),
    'aliases that are invalid or belong to refused accounts are deleted');
check(preg_match('/RUNUSER -u asterisk -- \S*php\S* /', read_log($LOGS['runuser'])) === 1,
    'the restored email.db is rewritten by a worker running as asterisk');
clearstatcache();
check((fileperms("$SCRATCH/email.db") & 0777) === 0640 && !file_exists("$SCRATCH/email.db-journal"),
    'the restored email.db keeps its mode and no journal is left');

/* ------------------------------------------------------------------------ */
/* 4. prerestore_em_db: email.db actual, solo lectura, validado              */
/* ------------------------------------------------------------------------ */
/* email_admin >= 5.0.0-12 no guarda ninguna contraseña de buzón en email.db (solo sasldb2):
 * el backup lleva /etc/sasl2/sasldb2 y la restauración debe aceptar cuentas
 * sin contraseña en lugar de descartarlas junto con sus buzones. Los backups
 * antiguos (EL8, versiones anteriores) todavía traen la contraseña en email.db. */
$emdb = $plan['em_db']['components'];
$saslc = array_values(array_filter($emdb, function ($c) { return $c['type'] == 'file'; }));
check(count($saslc) == 1 && $saslc[0]['path'] === tp_value('debian13', 'file.sasldb') && $saslc[0]['path'] === '/etc/sasldb2'
    && $saslc[0]['restoreown'] === array('root', 'sasl') && $saslc[0]['restoreperm'] === 0640
    && isset($saslc[0]['rootfiles']) && $saslc[0]['rootfiles'] === array('sasldb2'),
    'em_db backs up file.sasldb (/etc/sasldb2, root:group.sasldb 0640, root-only directory: allowlisted name sasldb2)');
make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), array(
    array(1, 'nopw@example.com', '', 100),
    array(1, 'old@example.com', '0ldPw', 100),
), array());
chmod("$SCRATCH/email.db", 0640);
reset_logs();
$IMAP_LOG = array();
$dummy = array();
$r = postrestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
$sasl = read_log($LOGS['saslpasswd2']);
$imap = implode("\n", $IMAP_LOG);
check($r === TRUE, 'restore with an account whose password is only in sasldb2 succeeds');
$prSrc = substr($beSrc, strpos($beSrc, 'function postrestore_em_db('));
check(strpos($prSrc, 'be_email_fix_sasldb();') !== FALSE
    && strpos($prSrc, 'be_email_fix_sasldb();') < strpos($prSrc, 'be_email_imap_login('),
    'restored sasldb2 made readable by Cyrus (root:mail) before the admin IMAP login');
check(strpos($imap, 'user/nopw@example.com') !== FALSE, 'its mailbox is created');
check(strpos($sasl, 'nopw') === FALSE, 'no saslpasswd2 for it: the restored sasldb2 keeps its password');
check(strpos($sasl, "[old@example.com]\nSTDIN [0ldPwx]") !== FALSE, 'an older backup password still recreates the SASL user');
$db = new PDO("sqlite:$SCRATCH/email.db");
check($db->query("SELECT COUNT(*) FROM accountuser WHERE username = 'nopw@example.com'")->fetchColumn() == 1,
    'the account stays in email.db');
check($db->query("SELECT COUNT(*) FROM accountuser WHERE password <> ''")->fetchColumn() == 0,
    'no plaintext password copy is left in email.db after the restore');
$db = NULL;

make_email_db("$SCRATCH/email.db", array(1 => 'example.com', 2 => "bad.com\nx=y", 3 => 'other.net'), array(
        array(1, 'alice@example.com', 'pw', 100),
        array(3, '-rf@other.net', 'pw', 100),
        array(2, "z@bad.com\nx=y", 'pw', 100),
    ), array(
        array('alice@example.com', 'alice@example.com'),
        array('alice@example.com', '-x'),
        array('alice@example.com', "al\nice@example.com"),
    ));
// T6-08: sin sasldb2 no hay entradas SASL que borrar: saslpasswd2 -d no se ejecuta
@unlink("$SCRATCH/sasldb2");
reset_logs();
file_put_contents("$SCRATCH/postconf.state", "mail.example.net, example.com other.net\n");
$GLOBALS['BE_RESTORE_SELECTION'] = array('em_db', 'em_mailbox');
$r = prerestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
check(!preg_match('/^ARGV \[-d\]/m', read_log($LOGS['saslpasswd2'])),
    'T6-08: without sasldb2 no saslpasswd2 -d is run (no DB_NOTFOUND in the journal)');
check(strpos(implode("\n", $IMAP_LOG), 'DELETE "user/alice@example.com"') !== FALSE,
    'T6-08: without sasldb2 the mailboxes are still deleted');
make_email_db("$SCRATCH/email.db", array(1 => 'example.com', 2 => "bad.com\nx=y", 3 => 'other.net'), array(
        array(1, 'alice@example.com', 'pw', 100),
        array(3, '-rf@other.net', 'pw', 100),
        array(2, "z@bad.com\nx=y", 'pw', 100),
    ), array(
        array('alice@example.com', 'alice@example.com'),
        array('alice@example.com', '-x'),
        array('alice@example.com', "al\nice@example.com"),
        array('alice@example.com', 'gone@example.com'),
    ));
$before = hash_file('sha256', "$SCRATCH/email.db");
// con sasldb2 solo se borran las entradas que existen (gone@example.com no está en la base)
file_put_contents("$SCRATCH/sasldb2", "SASLDB\n");
file_put_contents("$SCRATCH/sasldb2.list", "alice@example.com: userPassword\ncyrus@example.com: userPassword\n");
reset_logs();
file_put_contents("$SCRATCH/postconf.state", "mail.example.net, example.com other.net\n");
// em_db restaurada junto con em_mailbox (em_db sola conserva los buzones: backupengine_fixes_test)
$GLOBALS['BE_RESTORE_SELECTION'] = array('em_db', 'em_mailbox');
$r = prerestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
$pc = read_log($LOGS['postconf']);
$sasl = read_log($LOGS['saslpasswd2']);
$imap = implode("\n", $IMAP_LOG);
check(strpos($imap, 'DELETE "user/alice@example.com"') !== FALSE, 'current account mailbox deleted through cyradm');
check(strpos($sasl, 'ARGV [-d] [--] [alice@example.com]') !== FALSE, 'current SASL user deleted (argv)');
check(strpos($sasl, 'gone@example.com') === FALSE, 'T6-08: an alias without a sasldb2 entry is not deleted (no DB_NOTFOUND)');
check(strpos($sasl, '[-x]') === FALSE && strpos($sasl, "al\nice") === FALSE && strpos($sasl, '-rf') === FALSE,
    'hostile aliases/usernames never reach saslpasswd2 -d');
check(strpos($imap, '-rf') === FALSE && strpos($imap, 'bad.com') === FALSE, 'hostile names never reach IMAP DELETE');
check(strpos($pc, '[-e] [virtual_mailbox_domains=mail.example.net,other.net]') !== FALSE,
    'postconf -e removes the current domains (a domain with a refused account is kept)');
check(strpos($pc, 'bad.com') === FALSE, 'hostile current domain never reaches postconf');
clearstatcache();
check(hash_file('sha256', "$SCRATCH/email.db") === $before && !file_exists("$SCRATCH/email.db-journal"),
    'the asterisk-owned email.db is only read by root (no writes, no journal)');

/* ------------------------------------------------------------------------ */
/* 5. em_mailbox: Cyrus detenido, cabeceras registradas, reconstruct como cyrus   */
/* ------------------------------------------------------------------------ */
make_email_db("$SCRATCH/email.db", array(1 => 'example.com', 2 => "evil.org"), array(
        array(1, 'alice@example.com', 'pw', 2048),
        array(1, "x@example.com\n-V", 'pw', 100),
    ), array());
rm_tree("$SCRATCH/spool");
$headers = array(
    'uuid/4/7/470c2f16-edb1-441c-bef6-40f56a803a31/cyrus.header' => TRUE,
    // el análisis se ejecuta sobre la partición predeterminada (dir.cyrus_partition; Debian: /var/spool/cyrus/mail),
    // por lo que un buzón uuid de Debian queda en la parte superior de ella y no se acepta un nombre de partición anidado
    'uuid/o/r/oraux4ol3tu7dxiype9efjuw/cyrus.header' => TRUE,
    'mail/uuid/o/r/oraux4ol3tu7dxiype9efjuw/cyrus.header' => FALSE,
    'domain/e/example.com/a/user/alice/cyrus.header' => TRUE,
    'domain/e/example.com/a/user/alice/Sent/cyrus.header' => TRUE,
    'domain/n/notindb.org/x/user/x/cyrus.header' => FALSE,
    'shared/cyrus.header' => FALSE,
    "domain/e/example.com/a/user/we\nird/cyrus.header" => FALSE,
);
foreach ($headers as $h => $bWanted) {
    mkdir(dirname("$SCRATCH/spool/$h"), 0700, TRUE);
    file_put_contents("$SCRATCH/spool/$h", "header\n");
}
mkdir("$SCRATCH/outside/user/z", 0700, TRUE);
file_put_contents("$SCRATCH/outside/user/z/cyrus.header", "x\n");
symlink("$SCRATCH/outside", "$SCRATCH/spool/domain/e/example.com/link");
reset_logs();
$r1 = prerestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
$r2 = postrestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
$ru = read_log($LOGS['runuser']);
$rc = read_log($LOGS['reconstruct']);
$sc = read_log($LOGS['systemctl']);
$imap = implode("\n", $IMAP_LOG);
check(strpos($sc, '[stop] [cyrus-imapd.service]') !== FALSE && strpos($sc, '[start] [cyrus-imapd.service]') !== FALSE
    && strpos($sc, '[stop]') < strpos($sc, '[start]'), 'Cyrus stopped before the spool restore and started after');
check(preg_match('/RUNUSER -u cyrus -- \S*cyr_expire -D 0$/m', $ru) === 1
    && read_log($LOGS['cyr_expire']) === "ARGV [-D] [0]\n",
    'deleted mailboxes (DELETED.*) are purged with cyr_expire -D 0 as cyrus while Cyrus still runs');
check(preg_match('/RUNUSER -u cyrus -- \S*reconstruct -P /', $ru) === 1, 'reconstruct -P runs as cyrus (runuser argv)');
$bAll = TRUE;
foreach ($headers as $h => $bWanted) {
    $bIn = strpos($rc, '['.$GLOBALS['BE_EMAIL_SPOOL'].'/'.$h.']') !== FALSE;
    $bAll = $bAll && ($bIn === $bWanted);
}
check($bAll, 'only cyrus.header files of uuid/ and validated domain trees are registered');
check(strpos($rc, 'outside') === FALSE, 'symlinked directories in the spool are not followed');
check(strpos($rc, 'ARGV [-r] [-f] [-V] [max] [user/alice@example.com]') !== FALSE,
    'reconstruct -r -f -V max per validated account');
check(strpos($rc, 'x@example.com') === FALSE, 'hostile account never reaches reconstruct');
check(strpos(read_log($LOGS['cyr_quota']), 'ARGV [-f]') !== FALSE && preg_match('/RUNUSER -u cyrus -- \S*cyr_quota -f/', $ru) === 1,
    'cyr_quota -f runs as cyrus');
check(strpos($imap, 'SETQUOTA "user/alice@example.com" (STORAGE 2048)') !== FALSE
    && strpos($imap, 'SETACL "user/alice@example.com" "cyrus" "lrswipcda"') !== FALSE,
    'quota and admin ACL re-applied from email.db after the spool restore');
check(strpos($imap, 'SETQUOTA') < strpos($imap, 'LOGOUT') && $r1 === TRUE && $r2 === TRUE,
    'em_mailbox pre/post restore succeed');

/* ------------------------------------------------------------------------ */
/* 6. cyr_quota -f fallando fuera de las cuentas de email.db es una advertencia       */
/* ------------------------------------------------------------------------ */
file_put_contents("$SCRATCH/cyr_quota.fail", "global\n");
reset_logs();
$r = postrestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
$cq = read_log($LOGS['cyr_quota']);
check(strpos($cq, "ARGV [-f]\n") !== FALSE && strpos($cq, 'ARGV [-f] [user/alice@example.com]') !== FALSE,
    'a failed cyr_quota -f is retried per email.db account');
check($r === TRUE, 'a quota failure outside the accounts (dangling DELETED.*) is only a warning');
file_put_contents("$SCRATCH/cyr_quota.fail", "all\n");
reset_logs();
$r = postrestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
check($r === FALSE, 'a quota failure on an email.db account still fails the restore');
@unlink("$SCRATCH/cyr_quota.fail");

/* ------------------------------------------------------------------------ */
/* 7. Capa de plataforma: distribución de Debian, archivos de la era EL                      */
/* ------------------------------------------------------------------------ */
if (function_exists('be_plan_platform')) {
    $plan = $GLOBALS['BACKUP_PLAN']['email'];
    $mb = $plan['em_mailbox']['components'];
    check($mb[0]['parentdir'] === '/var/spool/cyrus' && $mb[0]['dirname'] === 'mail' && $mb[0]['archivedir'] === 'imap'
        && $mb[0]['backupfile'] === 'var.spool.imap.tgz' && $mb[0]['restoreown'] === array('cyrus', 'mail'),
        'em_mailbox: partition from dir.cyrus_partition (/var/spool/cyrus/mail), archive member var.spool.imap.tgz with top directory imap ('.json_encode($mb[0]).')');
    check($mb[1]['parentdir'] === tp_value('debian13', 'dir.cyrus_lib') && $mb[1]['dirname'] === 'domain'
        && $mb[1]['backupfile'] === 'var.lib.imap.tgz', 'em_mailbox: metadata from dir.cyrus_lib, archive member var.lib.imap.tgz');
    $savedTools = $GLOBALS['BE_EMAIL_TOOLS'];
    unset($GLOBALS['BE_EMAIL_SPOOL'], $GLOBALS['BE_EMAIL_SASLDB'], $GLOBALS['BE_EMAIL_TOOLS']);
    check(be_email_cfg('spool') === '/var/spool/cyrus/mail' && be_email_cfg('sasldb') === '/etc/sasldb2'
        && be_email_tool('reconstruct') === tp_value('debian13', 'bin.reconstruct'),
        'mail paths and reconstruct default to the platform layer (spool = dir.cyrus_partition)');
    check(be_email_tool('cyr_quota') === tp_value('debian13', 'bin.cyr_quota')
        && be_email_tool('cyr_expire') === tp_value('debian13', 'bin.cyr_expire')
        && be_email_tool('cyr_quota') === '/usr/lib/cyrus/bin/quota',
        'cyr_quota and cyr_expire default to bin.cyr_quota and bin.cyr_expire (got '.be_email_tool('cyr_quota').', '.be_email_tool('cyr_expire').')');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    check(be_email_tool('cyr_quota') === '/usr/sbin/cyr_quota' && be_email_tool('cyr_expire') === '/usr/sbin/cyr_expire'
        && be_email_cfg('spool') === '/var/spool/imap',
        'EL10 data: /usr/sbin/cyr_quota, /usr/sbin/cyr_expire and the spool /var/spool/imap as before');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    $GLOBALS['BE_EMAIL_SPOOL'] = "$SCRATCH/spool";
    $GLOBALS['BE_EMAIL_SASLDB'] = "$SCRATCH/sasldb2";
    $GLOBALS['BE_EMAIL_TOOLS'] = $savedTools;
    check(be_email_cfg('spool') === "$SCRATCH/spool", 'the test overrides keep the first priority');

    // unidades de la capa: un nombre de unidad distinto en los datos llega a systemctl
    $GLOBALS['TLANIA_PLATFORM'] = array('unit.imap' => 'cyrus-test', 'unit.postfix' => 'postfix-test');
    reset_logs();
    prerestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
    postrestore_em_mailbox('email/em_mailbox', $dummy, "$SCRATCH/unpacked");
    file_put_contents("$SCRATCH/postconf.state", "mail.example.net\n");
    be_email_postfix_domains('email/em_db', array('new.example'), array(), TRUE);
    $sc = read_log($LOGS['systemctl']);
    check(strpos($sc, '[stop] [cyrus-test.service]') !== FALSE && strpos($sc, '[start] [cyrus-test.service]') !== FALSE
        && strpos($sc, '[try-reload-or-restart] [postfix-test.service]') !== FALSE && strpos($sc, 'cyrus-imapd') === FALSE,
        'Cyrus and postfix units come from unit.imap and unit.postfix');
    $GLOBALS['TLANIA_PLATFORM'] = array();

    // datos de EL10: los valores anteriores del plan
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    $GLOBALS['BACKUP_PLAN_RESOLVED'] = FALSE;
    be_plan_platform();
    $el = $GLOBALS['BACKUP_PLAN']['email'];
    $elSasl = array_values(array_filter($el['em_db']['components'], function ($c) { return $c['type'] == 'file'; }));
    check($elSasl[0]['path'] === '/etc/sasl2/sasldb2' && $elSasl[0]['restoreown'] === array('root', 'mail')
        && $el['em_mailbox']['components'][0]['parentdir'] === '/var/spool' && $el['em_mailbox']['components'][0]['dirname'] === 'imap'
        && $el['em_mailbox']['components'][1]['parentdir'] === '/var/lib/imap',
        'EL10 data: /etc/sasl2/sasldb2 root:mail, /var/spool/imap, /var/lib/imap as before');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    $GLOBALS['BACKUP_PLAN_RESOLVED'] = FALSE;
    be_plan_platform();

    /* Un respaldo de la era EL (miembros imap/... en var.spool.imap.tgz, domain/... en var.lib.imap.tgz,
     * sasldb2) se restaura en una raíz falsa de Debian: la partición /var/spool/cyrus/mail (no la
     * raíz del spool /var/spool/cyrus), /var/lib/cyrus, /etc/sasldb2 */
    $ME = posix_getpwuid(posix_geteuid())['name'];
    $GLOBALS['BE_RESTORE_USERS'] = array($ME);
    $GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
    $FAKE = "$SCRATCH/debroot";
    foreach (array('var/spool/cyrus/mail', 'var/lib/cyrus', 'etc') as $d) mkdir("$FAKE/$d", 0700, TRUE);
    $W = "$SCRATCH/elbackup";
    mkdir("$W/src/imap/domain/e/example.com/a/user/alice", 0700, TRUE);
    file_put_contents("$W/src/imap/domain/e/example.com/a/user/alice/1.", "Subject: hi\n");
    file_put_contents("$W/src/imap/domain/e/example.com/a/user/alice/cyrus.header", "header\n");
    mkdir("$W/src/lib/domain/e/example.com", 0700, TRUE);
    file_put_contents("$W/src/lib/domain/e/example.com/x.seen", "seen\n");
    exec('tar -C '.escapeshellarg("$W/src").' -czf '.escapeshellarg("$W/var.spool.imap.tgz").' imap', $o, $rcTar1);
    exec('tar -C '.escapeshellarg("$W/src/lib").' -czf '.escapeshellarg("$W/var.lib.imap.tgz").' domain', $o, $rcTar2);
    file_put_contents("$W/sasldb2", "SASLDB\n");
    $spoolC = $mb[0];
    $spoolC['parentdir'] = "$FAKE/var/spool/cyrus";
    $libC = $mb[1];
    $libC['parentdir'] = "$FAKE/var/lib/cyrus";
    $saslC = $saslc[0];
    $saslC['path'] = "$FAKE/etc/sasldb2";
    ob_start();
    $r1 = restoreComponent_dir('email/em_mailbox', $spoolC, $W);
    $r2 = restoreComponent_dir('email/em_mailbox', $libC, $W);
    $r3 = restoreComponent_file('email/em_db', $saslC, $W);
    ob_end_clean();
    clearstatcache();
    check($rcTar1 == 0 && $rcTar2 == 0 && $r1 === TRUE && $r2 === TRUE && $r3 === TRUE,
        'EL-era archives restore into the Debian layout');
    check(@file_get_contents("$FAKE/var/spool/cyrus/mail/domain/e/example.com/a/user/alice/1.") === "Subject: hi\n"
        && !file_exists("$FAKE/var/spool/imap") && !file_exists("$FAKE/var/spool/cyrus/imap")
        && !file_exists("$FAKE/var/spool/cyrus/domain") && !file_exists("$FAKE/var/spool/cyrus/mail/imap"),
        'EL-era spool archive imap/... lands in the partition dir.cyrus_partition (/var/spool/cyrus/mail), not the spool root');
    check((fileperms("$FAKE/var/spool/cyrus/mail/domain/e/example.com/a/user/alice/1.") & 0777) === 0600
        && (fileperms("$FAKE/var/spool/cyrus/mail/domain/e/example.com/a/user/alice") & 0777) === 0700,
        'restored spool keeps the private modes (0600 files, 0700 directories)');
    // el análisis de cabeceras de buzón de la restauración encuentra el buzón en la partición de Debian
    ob_start();
    $hdr = be_email_spool_headers('email/em_mailbox', "$FAKE/var/spool/cyrus/mail", array('example.com'));
    $hdrErr = ob_get_clean();
    check($hdr === array("$FAKE/var/spool/cyrus/mail/domain/e/example.com/a/user/alice/cyrus.header"),
        'the header scan finds the restored EL-era mailbox in the Debian partition ('.json_encode($hdr).')');
    check(@file_get_contents("$FAKE/var/lib/cyrus/domain/e/example.com/x.seen") === "seen\n", 'metadata lands in dir.cyrus_lib');
    check(@file_get_contents("$FAKE/etc/sasldb2") === "SASLDB\n" && (fileperms("$FAKE/etc/sasldb2") & 0777) === 0640,
        'sasldb2 member lands in file.sasldb with mode 0640');

    // un respaldo de Debian conserva los nombres de los miembros y el directorio superior imap de los archivos de EL
    mkdir("$FAKE/var/spool/cyrus/mail/uuid/o/r/u1", 0700, TRUE);
    file_put_contents("$FAKE/var/spool/cyrus/mail/uuid/o/r/u1/cyrus.header", "h\n");
    mkdir("$W/out", 0700);
    $r = backupComponent_dir('email/em_mailbox', $spoolC, "$W/out");
    exec('tar -tzf '.escapeshellarg("$W/out/var.spool.imap.tgz"), $members, $rcList);
    check($r === TRUE && $rcList == 0 && in_array('imap/uuid/o/r/u1/cyrus.header', $members)
        && count(preg_grep('#^(?!imap(/|$))#', $members)) == 0 && count(preg_grep('#^imap/mail/#', $members)) == 0,
        'Debian backup of the partition /var/spool/cyrus/mail: var.spool.imap.tgz with the EL layout imap/<partition> ('.implode(' ', array_slice($members, 0, 4)).')');
    // y se restaura de vuelta en la partición de Debian
    rm_tree("$FAKE/var/spool/cyrus/mail");
    mkdir("$FAKE/var/spool/cyrus/mail", 0700);
    ob_start();
    $r = restoreComponent_dir('email/em_mailbox', $spoolC, "$W/out");
    ob_end_clean();
    check($r === TRUE && @file_get_contents("$FAKE/var/spool/cyrus/mail/uuid/o/r/u1/cyrus.header") === "h\n",
        'a Debian backup restores into the Debian partition');

    /* Los archivos de aprovisionamiento de endpoints (ep_config_files) se restauran en dir.tftp_root; el
     * archivo conserva los nombres de sus miembros (tftpboot.tgz con directorio superior tftpboot/) */
    $ep = $GLOBALS['BACKUP_PLAN']['endpoint']['ep_config_files']['components'][0];
    check($ep['parentdir'] === '/srv' && $ep['dirname'] === 'tftp' && ($ep['archivedir'] ?? NULL) === 'tftpboot'
        && $ep['backupfile'] === 'tftpboot.tgz' && $ep['restoreown'] === array('root', 'root'),
        'ep_config_files: target from dir.tftp_root (/srv/tftp), archive member tftpboot.tgz with top directory tftpboot ('.json_encode($ep).')');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    $GLOBALS['BACKUP_PLAN_RESOLVED'] = FALSE;
    be_plan_platform();
    $epEl = $GLOBALS['BACKUP_PLAN']['endpoint']['ep_config_files']['components'][0];
    check($epEl['parentdir'] === '/' && $epEl['dirname'] === 'tftpboot' && $epEl['backupfile'] === 'tftpboot.tgz',
        'EL10 data: ep_config_files stays /tftpboot');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    $GLOBALS['BACKUP_PLAN_RESOLVED'] = FALSE;
    be_plan_platform();
    mkdir("$W/src/tftpboot/polycom", 0755, TRUE);
    file_put_contents("$W/src/tftpboot/SEP001122334455.cnf.xml", "phone\n");
    file_put_contents("$W/src/tftpboot/polycom/sip.cfg", "sip\n");
    exec('tar -C '.escapeshellarg("$W/src").' -czf '.escapeshellarg("$W/tftpboot.tgz").' tftpboot', $o, $rcTar3);
    mkdir("$FAKE/srv/tftp", 0755, TRUE);
    $epC = $ep;
    $epC['parentdir'] = "$FAKE/srv";
    $epC['restoreown'] = array($ME, posix_getgrgid(posix_getegid())['name']);
    ob_start();
    $r = restoreComponent_dir('endpoint/ep_config_files', $epC, $W);
    ob_end_clean();
    clearstatcache();
    check($rcTar3 == 0 && $r === TRUE && @file_get_contents("$FAKE/srv/tftp/SEP001122334455.cnf.xml") === "phone\n"
        && @file_get_contents("$FAKE/srv/tftp/polycom/sip.cfg") === "sip\n"
        && !file_exists("$FAKE/tftpboot") && !file_exists("$FAKE/srv/tftpboot") && !file_exists("$FAKE/srv/tftp/tftpboot"),
        'EL-era tftpboot.tgz restores into dir.tftp_root (/srv/tftp), no /tftpboot created');
    mkdir("$W/out-ep", 0700);
    $r = backupComponent_dir('endpoint/ep_config_files', $epC, "$W/out-ep");
    $members = array();
    exec('tar -tzf '.escapeshellarg("$W/out-ep/tftpboot.tgz"), $members, $rcList);
    check($r === TRUE && $rcList == 0 && in_array('tftpboot/polycom/sip.cfg', $members)
        && count(preg_grep('#^(?!tftpboot(/|$))#', $members)) == 0,
        'Debian backup of /srv/tftp: tftpboot.tgz with every member under tftpboot/ ('.implode(' ', array_slice($members, 0, 3)).')');
    unset($GLOBALS['BE_RESTORE_USERS']);
}

/* ------------------------------------------------------------------------ */
/* El sasldb2 restaurado trae la contraseña del admin de Cyrus del ORIGEN */
/* ------------------------------------------------------------------------ */
/* La restauración de em_db copia el sasldb2 del origen; Cyrus valida el LOGIN del admin
 * contra él, de modo que la entrada cyrus del destino debe volver a fijarse con el
 * cyrususerpwd de /etc/tlania.conf del destino (como tlania-admin-passwords:
 * saslpasswd2 -c cyrus -u example.com) antes de cualquier LOGIN de admin. */
$sAdminSet = "ARGV [-p] [-c] [-u] [example.com] [--] [cyrus]\nSTDIN [secretx]";
$GLOBALS['IMAP_LOGIN_GATE'] = function () use ($LOGS, $sAdminSet) {
    return strpos(read_log($LOGS['saslpasswd2']), $sAdminSet) !== FALSE;
};
foreach (array('with accounts' => array(array(1, 'nopw@example.com', '', 100)), 'without accounts' => array()) as $sCase => $acc) {
    make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), $acc, array());
    chmod("$SCRATCH/email.db", 0640);
    reset_logs();
    $dummy = array();
    ob_start();
    $r = postrestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
    ob_end_clean();
    $sasl = read_log($LOGS['saslpasswd2']);
    $imap = implode("\n", $IMAP_LOG);
    check($r === TRUE, "FX-108 ($sCase): restore succeeds when Cyrus checks the admin against the restored sasldb2");
    check(strpos($sasl, $sAdminSet) !== FALSE,
        "FX-108 ($sCase): Cyrus admin SASL entry re-set from the target cyrususerpwd (saslpasswd2 -p -c -u example.com, password on stdin)");
    check(!preg_match('/^ARGV.*secret/m', $sasl), "FX-108 ($sCase): the admin password never appears in the saslpasswd2 argv");
    check(strpos($sasl, '[-d]') === FALSE && strpos($sasl, 'nopw') === FALSE,
        "FX-108 ($sCase): the users' own restored SASL entries are kept (no saslpasswd2 -d, no re-set)");
    if ($acc) check(strpos($imap, 'LOGIN "cyrus" "secret"') !== FALSE && strpos($imap, 'user/nopw@example.com') !== FALSE,
        "FX-108 ($sCase): the admin IMAP login works and the mailbox is created");
}
/* T6-08: cada saslpasswd2 (-c o -d) escribe en el diario «error deleting entry from sasldb:
 * BDB0073 DB_NOTFOUND» por cada secreto de mecanismo ausente que borra (3 líneas por ejecución con
 * Cyrus SASL 2.1.28). Cuando el sasldb2 restaurado ya acepta el cyrususerpwd del destino (respaldo
 * del mismo sistema), la entrada de administrador no se vuelve a fijar: ningún saslpasswd2. */
$GLOBALS['IMAP_LOGIN_GATE'] = function () { return TRUE; };
foreach (array('with accounts' => array(array(1, 'nopw@example.com', '', 100)), 'without accounts' => array()) as $sCase => $acc) {
    make_email_db("$SCRATCH/email.db", array(1 => 'example.com'), $acc, array());
    chmod("$SCRATCH/email.db", 0640);
    reset_logs();
    $dummy = array();
    ob_start();
    $r = postrestore_em_db('email/em_db', $dummy, "$SCRATCH/unpacked");
    ob_end_clean();
    $imap = implode("\n", $IMAP_LOG);
    check($r === TRUE, "T6-08 ($sCase): restore succeeds when the restored sasldb2 already accepts the target admin password");
    check(read_log($LOGS['saslpasswd2']) === '',
        "T6-08 ($sCase): no saslpasswd2 is run (no DB_NOTFOUND lines in the journal)");
    check(strpos($imap, 'LOGIN "cyrus" "secret"') !== FALSE,
        "T6-08 ($sCase): the target admin password is checked with an IMAP login");
    if ($acc) check(strpos($imap, 'user/nopw@example.com') !== FALSE, "T6-08 ($sCase): the mailbox is still created");
}
unset($GLOBALS['IMAP_LOGIN_GATE']);

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "ALL PASS\n";
    exit(0);
}
print "$failures FAILED (scratch kept: $SCRATCH)\n";
exit(1);
