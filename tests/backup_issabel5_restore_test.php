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
 * Restauración de un respaldo de la GUI de Issabel 5 (issabelbackup-*.tar, con la forma del respaldo de la
 * VM de referencia) en Tlania Debian: los miembros del respaldo con rutas de EL caen en las rutas de
 * Debian de la capa de plataforma, y las sentencias de migración de nombres (los archivos de
 * additionals/usr/share/tlania/migration de tlania-framework, los mismos que ejecuta tlania-import) se
 * aplican después de cargar as_db, de nuevo después de as_config_files, y sobre los menu.db/acl.db restaurados.
 *
 * Fixture: tests/fixtures/issabel5/make_backup.php construye un respaldo sintético (sin datos reales).
 * Secciones:
 *   1 nombres de archivo, destinos de la plataforma y restauración de los miembros de EL (no requiere base de datos)
 *   2 sentencias de menu.db/acl.db mediante action_runRestore del tar sintético
 *   3 el archivo de overrides de /etc/asterisk (extensions_override_issabelpbx.conf)
 *   4 MariaDB: carga de as_db + postrestore_as_db (sentencias antes de retrieve_conf), la tabla activa
 *     obsoleta, la segunda ejecución de postrestore_as_config_files, un respaldo de Tlania que queda sin cambios
 *     (requiere mariadbd, mariadb-install-db, el cliente mariadb y pdo_mysql; de lo contrario se omite con SKIP)
 *   5 el respaldo real de la VM de referencia cuando TLANIA_T06_DIR nombra su directorio (SKIP en caso contrario, como en CI)
 *
 * Ejecución: php tests/backup_issabel5_restore_test.php   (termina con 1 cuando una comprobación falla)
 * Opcional: BACKUPENGINE=/ruta/a/backupengine, TLANIA_MIGRATION_DIR=/ruta/a/migration,
 *           TLANIA_T06_DIR=/ruta/a/t0-2026-11-20 (copia privada; no se imprime nada de ella).
 * runuser/setsid son stubs que ejecutan el comando como el usuario actual y registran argv; systemctl es un
 * stub. El estado temporal vive en un directorio privado bajo el directorio temporal del sistema, que se elimina al final.
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
$MIGDIR = getenv('TLANIA_MIGRATION_DIR') ?: dirname($REPO).'/tlania-framework/additionals/usr/share/tlania/migration';
require __DIR__.'/platform_fixture.php';
$failures = 0;
$skips = 0;

function check($ok, $label)
{
    global $failures;
    print ($ok ? 'PASS' : 'FAIL').": $label\n";
    if (!$ok) $failures++;
}

function skip($label)
{
    global $skips;
    print "SKIP: $label\n";
    $skips++;
}

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    foreach (scandir($d) as $e) if ($e !== '.' && $e !== '..') rm_tree("$d/$e");
    rmdir($d);
}

function run_argv(array $argv, $env = NULL)
{
    $p = proc_open($argv, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($p), $out, $err);
}

// Ejecuta $fn capturando stdout (líneas INFO) y stderr (líneas ERR/WARN escritas con fwrite(STDERR))
function quiet($fn)
{
    ob_start();
    $r = $fn();
    $out = ob_get_clean();
    return array($r, $out);
}

if (!is_file("$MIGDIR/statements.tsv")) {
    print "FAIL: the migration statements are missing: expected the sibling checkout $MIGDIR (tlania-framework)\n";
    exit(1);
}
if (!extension_loaded('pdo_sqlite')) {
    print "SKIP: php pdo_sqlite not installed\n";
    exit(0);
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-issabel5-restore-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
$LIVE = NULL;
register_shutdown_function(function () use (&$LIVE, $SCRATCH) {
    if (is_resource($LIVE)) { proc_terminate($LIVE); proc_close($LIVE); }
    rm_tree($SCRATCH);
});

// ---- stubs -------------------------------------------------------------------------------
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
$RUNLOG = "$SCRATCH/runuser.log";
/* runuser: registra argv; cuando el comando es retrieve_conf también registra qué tablas de ajustes existen
 * en ese momento (la comprobación de orden de la sección 4) */
file_put_contents("$stubDir/runuser", "#!/bin/bash\nprintf 'RUNUSER %s\\n' \"\$*\" >> '$RUNLOG'\n"
    ."while [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\n"
    ."case \"\$1\" in */retrieve_conf) [ -n \"\${STUB_TABLES_CMD:-}\" ] && printf 'TABLES-AT-RETRIEVE_CONF %s\\n' \"\$(eval \"\$STUB_TABLES_CMD\")\" >> '$RUNLOG'; exit 0;;\n"
    ."  */module_admin) exit 0;; esac\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
file_put_contents("$stubDir/systemctl", "#!/bin/bash\nprintf 'SYSTEMCTL %s\\n' \"\$*\" >> '$RUNLOG'\nexit 0\n");
foreach (array('runuser', 'setsid', 'systemctl') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

// ---- el respaldo sintético ------------------------------------------------------------------
mkdir("$SCRATCH/backups", 0700);
list($rc, $out, $err) = run_argv(array(PHP_BINARY, "$REPO/tests/fixtures/issabel5/make_backup.php", "$SCRATCH/backups"));
$TAR = trim($out);
check($rc == 0 && is_file($TAR) && basename($TAR) === 'issabelbackup-20260101000000-t5.tar', 'the fixture script builds the synthetic Issabel 5 backup');
$X = "$SCRATCH/x";
mkdir($X, 0700);
run_argv(array('tar', '-C', $X, '-xf', $TAR));
$U = "$X/backup";

// ---- el motor ------------------------------------------------------------------------------
$ME = posix_getpwuid(posix_geteuid())['name'];
$MYGROUP = posix_getgrgid(posix_getegid())['name'];
$FAKE = "$SCRATCH/debroot";
tp_load('debian13');
ob_start();
require $ENGINE;
ob_end_clean();
$GLOBALS['BE_MIGRATION_DIR'] = $MIGDIR;
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secret";
mkdir("$SCRATCH/secret", 0700);
$hasNames = function_exists('be_name_migration_mariadb') && function_exists('be_name_migration_sqlite')
    && function_exists('be_name_migration_etc');
check($hasNames, 'backupengine has the name migration steps (be_name_migration_mariadb/_sqlite/_etc)');

/* ==== 1. names, platform targets, EL members ===================================================== */
print "# 1 file names and platform targets\n";
check(be_is_valid_backup_filename('issabelbackup-20261120235100-t0.tar') && be_is_valid_backup_filename(basename($TAR))
    && be_is_valid_backup_filename('tlaniabackup-20261120235100-ab.tar'),
    'issabelbackup-*.tar (Issabel backups) and tlaniabackup-*.tar are accepted backup names');
be_plan_platform();
$plan = $GLOBALS['BACKUP_PLAN'];
$sasl = array_values(array_filter($plan['email']['em_db']['components'], function ($c) { return $c['type'] == 'file'; }))[0];
$spool = $plan['email']['em_mailbox']['components'][0];
$lib = $plan['email']['em_mailbox']['components'][1];
$tftp = $plan['endpoint']['ep_config_files']['components'][0];
check($sasl['path'] === '/etc/sasldb2' && $sasl['restoreown'] === array('root', 'sasl') && basename($sasl['path']) === 'sasldb2',
    'sasldb: the member sasldb2 of both EL locations (/etc/sasldb2 EL8, /etc/sasl2/sasldb2 EL10) restores to file.sasldb /etc/sasldb2 root:sasl');
check($spool['parentdir'].'/'.$spool['dirname'] === '/var/spool/cyrus/mail' && $spool['archivedir'] === 'imap',
    'mail spool: archive imap/ (EL /var/spool/imap) restores to dir.cyrus_partition /var/spool/cyrus/mail');
check($lib['parentdir'].'/'.$lib['dirname'] === '/var/lib/cyrus/domain' && $lib['backupfile'] === 'var.lib.imap.tgz',
    'Cyrus metadata: var.lib.imap.tgz (EL /var/lib/imap) restores to dir.cyrus_lib /var/lib/cyrus');
check($tftp['parentdir'].'/'.$tftp['dirname'] === '/srv/tftp' && $tftp['archivedir'] === 'tftpboot',
    'TFTP: archive tftpboot/ (EL /tftpboot) restores to dir.tftp_root /srv/tftp');

// los miembros del respaldo sintético de Issabel caen en una raíz falsa de Debian
foreach (array('etc', 'var/spool/cyrus/mail', 'var/lib/cyrus', 'srv/tftp') as $d) mkdir("$FAKE/$d", 0755, TRUE);
$saslC = $sasl; $saslC['path'] = "$FAKE/etc/sasldb2"; unset($saslC['rootfiles']);
$spoolC = $spool; $spoolC['parentdir'] = "$FAKE/var/spool/cyrus";
$libC = $lib; $libC['parentdir'] = "$FAKE/var/lib/cyrus";
$tftpC = $tftp; $tftpC['parentdir'] = "$FAKE/srv"; $tftpC['restoreown'] = array($ME, $MYGROUP);
list($r, $o) = quiet(function () use ($saslC, $spoolC, $libC, $tftpC, $U) {
    return array(restoreComponent_file('email/em_db', $saslC, $U), restoreComponent_dir('email/em_mailbox', $spoolC, $U),
        restoreComponent_dir('email/em_mailbox', $libC, $U), restoreComponent_dir('endpoint/ep_config_files', $tftpC, $U));
});
clearstatcache();
check($r === array(TRUE, TRUE, TRUE, TRUE), 'the EL members of the Issabel backup restore (sasldb2, imap/, domain/, tftpboot/)');
check(is_file("$FAKE/etc/sasldb2") && (fileperms("$FAKE/etc/sasldb2") & 0777) === 0640, 'sasldb2 is written at the Debian path with mode 0640');
check(is_file("$FAKE/var/spool/cyrus/mail/user/alice/1.") && !file_exists("$FAKE/var/spool/cyrus/mail/imap"),
    'the imap/ tree lands in the Debian partition, without an imap/ level');
check(is_file("$FAKE/var/lib/cyrus/domain/e/example.test/a/alice.sub"), 'the domain/ tree lands in /var/lib/cyrus');
check(is_file("$FAKE/srv/tftp/SEP000000000001.cnf.xml") && !file_exists("$FAKE/tftpboot") && !file_exists("$FAKE/srv/tftp/tftpboot"),
    'the tftpboot/ tree lands in /srv/tftp; no /tftpboot is created');

/* ==== 2. menu.db/acl.db mediante la restauración real del tar =========================================== */
print "# 2 SQLite statements on the restored menu.db/acl.db\n";
$WWW = "$FAKE/var/www/db";
mkdir($WWW, 0755, TRUE);
$mp = &$GLOBALS['BACKUP_PLAN']['otros']['menus_permissions'];
$savedMp = $mp;
foreach ($mp['components'] as $i => $c) {
    $mp['components'][$i]['path'] = "$WWW/".basename($c['path']);
    $mp['components'][$i]['restoreown'] = array($ME, $MYGROUP);
}
unset($mp);
$sq = function ($db, $sql) { $c = new PDO("sqlite:$db"); return $c->query($sql)->fetchAll(PDO::FETCH_NUM); };
/* Tlania Meet se retiró (EXT-001): sin modules/meet bajo la raíz web, la restauración retira con tlania-menuremove
 * (aquí un stub que borra las filas de menu.db y acl.db) la entrada Extras → Tlania Meet que trae el respaldo.
 * Con el módulo instalado, las filas se conservan tal como vienen: ninguna sentencia de nombres renombra Meet. */
$OLD_MEET = 'Is'.'sabel Meet';
$WEBROOT = "$SCRATCH/webroot";
mkdir("$WEBROOT/modules", 0755, TRUE);
$MENUREMOVE = "$stubDir/tlania-menuremove";
file_put_contents($MENUREMOVE, "#!".PHP_BINARY."\n<?php\n\$d = getenv('TLANIA_DB_DIR');\n"
    ."\$m = new PDO('sqlite:'.\$d.'/menu.db'); \$m->prepare('DELETE FROM menu WHERE id = ?')->execute(array(\$argv[1]));\n"
    ."\$a = new PDO('sqlite:'.\$d.'/acl.db'); \$a->prepare('DELETE FROM acl_resource WHERE name = ?')->execute(array(\$argv[1]));\n");
chmod($MENUREMOVE, 0755);
$GLOBALS['BE_WEB_ROOT'] = $WEBROOT;
$GLOBALS['BE_MENUREMOVE'] = $MENUREMOVE;
list($r, $o) = quiet(function () use ($TAR) {
    return action_runRestore(array(array(array('--backupfile', basename($TAR)), array('--tmpdir', dirname($TAR)),
        array('--components', 'menus_permissions')), array()));
});
check($r === TRUE, 'action_runRestore of issabelbackup-*.tar (menus_permissions) succeeds without the Meet module');
check(is_file("$WWW/menu.db") && $sq("$WWW/menu.db", 'SELECT id FROM menu ORDER BY id') === array(array('_tlaniautils')),
    'EXT-001: without modules/meet the restored menu.db keeps no meet row and no childless extras row');
check(is_file("$WWW/acl.db") && $sq("$WWW/acl.db", 'SELECT id, name FROM acl_resource ORDER BY id') === array(array(86, '_tlaniautils')),
    'EXT-001: without modules/meet the restored acl.db keeps no meet or extras resource');
check(strpos(@file_get_contents($RUNLOG), "RUNUSER -u asterisk -- env TLANIA_DB_DIR=$WWW $MENUREMOVE meet") !== FALSE
    && strpos(@file_get_contents($RUNLOG), "RUNUSER -u asterisk -- env TLANIA_DB_DIR=$WWW $MENUREMOVE extras") !== FALSE,
    'EXT-001: the retired menus are removed through tlania-menuremove as asterisk, never as root');
mkdir("$WEBROOT/modules/meet");
list($r, $o) = quiet(function () use ($TAR) {
    return action_runRestore(array(array(array('--backupfile', basename($TAR)), array('--tmpdir', dirname($TAR)),
        array('--components', 'menus_permissions')), array()));
});
check($r === TRUE, 'action_runRestore of issabelbackup-*.tar (menus_permissions) succeeds');
check(is_file("$WWW/menu.db") && $sq("$WWW/menu.db", "SELECT Name FROM menu WHERE id = 'meet'") === array(array($OLD_MEET)),
    'EXT-001: no statement renames the retired Meet menu (Meet module installed: its row is kept as restored)');
check(is_file("$WWW/menu.db") && $sq("$WWW/menu.db", "SELECT COUNT(*) FROM menu WHERE id = '_tlaniautils'") === array(array(1))
    && $sq("$WWW/menu.db", 'SELECT COUNT(*) FROM menu') === array(array(3)), 'Q2a on the restored menu.db, row count kept (3)');
check(is_file("$WWW/acl.db") && $sq("$WWW/acl.db", 'SELECT id, name, description FROM acl_resource ORDER BY id')
    === array(array(1, 'extras', 'Extras'), array(85, 'meet', $OLD_MEET), array(86, '_tlaniautils', 'Utilities')),
    'Q2d on the restored acl.db: ids kept, names renamed; the retired Meet description is not renamed');
check(strpos(@file_get_contents($RUNLOG), "RUNUSER -u asterisk -- ".PHP_BINARY." $MIGDIR/tlania-name-migration --sqlite $WWW/menu.db --sqlite $WWW/acl.db") !== FALSE,
    'the SQLite statements run as asterisk through tlania-name-migration, never as root');
check(strpos($o, 'names: SUMMARY sqlite menu.db: applied 1') !== FALSE && strpos($o, 'names: SUMMARY sqlite acl.db: applied 1') !== FALSE,
    'the restore output reports the applied statements');
list($r, $o) = quiet(function () use ($TAR) {
    return action_runRestore(array(array(array('--backupfile', basename($TAR)), array('--tmpdir', dirname($TAR)),
        array('--components', 'menus_permissions')), array()));
});
check($r === TRUE && strpos($o, 'names: SUMMARY sqlite menu.db: applied 1') !== FALSE,
    'a second restore of the same backup renames the freshly restored files again');
$GLOBALS['BE_MIGRATION_DIR'] = "$SCRATCH/no-such-dir";
list($r, $o) = quiet(function () { $c = $GLOBALS['BACKUP_PLAN']['otros']['menus_permissions']; return be_name_migration_sqlite('otros/menus_permissions', $c); });
check($r === FALSE, 'without the statement files the SQLite step fails (ERR), it does not pass silently');
$GLOBALS['BE_MIGRATION_DIR'] = $MIGDIR;

/* ==== 3. /etc/asterisk overrides file ==================================================================== */
print "# 3 extensions_override_issabelpbx.conf\n";
$E = "$SCRATCH/etc-asterisk";
mkdir($E, 0755);
$old = "; overrides\n[from-internal-custom]\nexten => 7000,1,Playback(demo-congrats)\n";
file_put_contents("$E/extensions_override_issabelpbx.conf", $old);
list($r, $o) = quiet(function () use ($E) { return be_name_migration_etc('asterisk/as_config_files', $E); });
check($r === TRUE && @file_get_contents("$E/extensions_override_tlaniapbx.conf") === $old && is_file("$E/extensions_override_issabelpbx.conf"),
    'the overrides are carried to extensions_override_tlaniapbx.conf; the old file stays');
file_put_contents("$E/extensions_override_tlaniapbx.conf", "; TlaniaPBX default: no overrides\n");
list($r, $o) = quiet(function () use ($E) { return be_name_migration_etc('asterisk/as_config_files', $E); });
check($r === TRUE && @file_get_contents("$E/extensions_override_tlaniapbx.conf") === $old, 'a new-name file with only comments is replaced');
$mine = "[from-internal-custom]\nexten => 7002,1,Answer()\n";
file_put_contents("$E/extensions_override_tlaniapbx.conf", $mine);
list($r, $o) = quiet(function () use ($E) { return be_name_migration_etc('asterisk/as_config_files', $E); });
check($r === TRUE && @file_get_contents("$E/extensions_override_tlaniapbx.conf") === $mine, 'different overrides under both names: the new file is kept (WARN)');
unlink("$E/extensions_override_issabelpbx.conf");
file_put_contents("$E/extensions_override_tlaniapbx.conf", $mine);
list($r, $o) = quiet(function () use ($E) { return be_name_migration_etc('asterisk/as_config_files', $E); });
check($r === TRUE && @file_get_contents("$E/extensions_override_tlaniapbx.conf") === $mine, 'a Tlania /etc/asterisk is left alone');

/* ==== 4. MariaDB ==================================================================================== */
print "# 4 MariaDB: as_db and as_config_files\n";
$find = function ($names, $dirs) {
    foreach ($names as $n) foreach ($dirs as $d) if (is_executable("$d/$n")) return "$d/$n";
    return NULL;
};
$PATHS = array_merge(explode(':', getenv('PATH')), array('/usr/sbin', '/usr/libexec', '/usr/bin'));
$MDB = $find(array('mariadbd'), $PATHS);
$MDI = $find(array('mariadb-install-db'), $PATHS);
$CLI = $find(array('mariadb', 'mysql'), $PATHS);
$DBOK = $MDB && $MDI && $CLI && extension_loaded('pdo_mysql');
$SOCK = "$SCRATCH/mdb/sock";
$root = NULL;
if (!$DBOK) {
    skip('mariadbd, mariadb-install-db, the mariadb client or pdo_mysql not installed (MariaDB section)');
} else {
    mkdir("$SCRATCH/mdb", 0700);
    run_argv(array($MDI, '--no-defaults', '--auth-root-authentication-method=normal', "--user=$ME", "--datadir=$SCRATCH/mdb/data"));
    $LIVE = proc_open(array($MDB, '--no-defaults', "--user=$ME", "--datadir=$SCRATCH/mdb/data", "--socket=$SOCK",
        '--skip-networking', "--pid-file=$SCRATCH/mdb/pid", "--log-error=$SCRATCH/mdb/err.log"),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp);
    for ($i = 0; $i < 150 && !file_exists($SOCK); $i++) usleep(200000);
    try {
        $root = new PDO("mysql:unix_socket=$SOCK", 'root', '');
        $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    } catch (PDOException $e) {
        $root = NULL;
    }
    check(!is_null($root), 'private MariaDB started');
}

/* Carga el paquete as_db del respaldo como lo hace la restauración (be_mysql_load_untrusted: cuenta
 * restringida, cliente como usuario sin privilegios) en el servidor privado */
function load_as_db($U)
{
    $bundle = $GLOBALS['BACKUP_PLAN']['asterisk']['as_db']['components'][0];
    return quiet(function () use ($bundle, $U) { return restoreComponent_bundle('asterisk/as_db', $bundle, $U); });
}
function q1($sql)
{
    try {
        return $GLOBALS['root']->query($sql)->fetchAll(PDO::FETCH_NUM);
    } catch (PDOException $e) {
        return array(array('ERROR: '.$e->getMessage()));
    }
}
function tables($db) { return array_map(function ($r) { return $r[0]; }, q1("SELECT table_name FROM information_schema.tables WHERE table_schema = '$db' ORDER BY table_name")); }
function fresh_dbs()
{
    $GLOBALS['root']->exec('DROP DATABASE IF EXISTS asterisk; DROP DATABASE IF EXISTS asteriskcdrdb');
    $GLOBALS['root']->exec('CREATE DATABASE asterisk; CREATE DATABASE asteriskcdrdb');
}

if (!is_null($root)) {
    $GLOBALS['rootconn'] = $root;
    $GLOBALS['sMysqlRootPass'] = '';
    $GLOBALS['mysqlSchemata'] = array('asterisk', 'asteriskcdrdb');
    /* el cliente que ejecuta la restauración (mysql, como usuario sin privilegios con la cuenta de restauración) llega
     * al servidor privado mediante este wrapper: los archivos de opciones del sistema nombran el socket predeterminado */
    file_put_contents("$stubDir/mysql", "#!/bin/bash\nexec ".escapeshellarg($CLI).' --socket='.escapeshellarg($SOCK)." \"\$@\"\n");
    chmod("$stubDir/mysql", 0755);
    putenv('STUB_TABLES_CMD='.escapeshellarg($CLI)." --no-defaults -S ".escapeshellarg($SOCK)." -uroot -N -e \"SELECT GROUP_CONCAT(table_name ORDER BY table_name) FROM information_schema.tables WHERE table_schema = 'asterisk' AND table_name LIKE '%pbx_settings'\"");

    // un sistema Tlania activo: su propia tlaniapbx_settings existe antes de la restauración
    fresh_dbs();
    $root->exec("CREATE TABLE asterisk.tlaniapbx_settings (keyword varchar(50) NOT NULL PRIMARY KEY, value varchar(255)) ENGINE=InnoDB");
    $root->exec("INSERT INTO asterisk.tlaniapbx_settings VALUES ('BRAND_TITLE', 'TlaniaPBX'), ('LIVE_ONLY', 'x')");
    usleep(1200000);    // la tabla restaurada se crea al menos un segundo después
    list($r, $o) = load_as_db($U);
    check($r === TRUE && in_array('issabelpbx_settings', tables('asterisk')) && in_array('tlaniapbx_settings', tables('asterisk')),
        'loading the Issabel dump over a Tlania system leaves both settings tables');
    @unlink($RUNLOG);
    $comp = $GLOBALS['BACKUP_PLAN']['asterisk']['as_db'];
    list($r, $o) = quiet(function () use ($comp, $U) { return postrestore_as_db('asterisk/as_db', $comp, $U); });
    $log = @file_get_contents($RUNLOG);
    check($r === TRUE, 'postrestore_as_db succeeds');
    check(strpos($o, 'names: the live asterisk.tlaniapbx_settings is replaced by the restored issabelpbx_settings') !== FALSE,
        'the stale live tlaniapbx_settings is replaced by the restored table (strictly older creation time)');
    check(preg_match('/^TABLES-AT-RETRIEVE_CONF tlaniapbx_settings$/m', $log) === 1,
        'the statements ran before retrieve_conf: at that moment only tlaniapbx_settings exists');
    check(tables('asterisk') === array('admin', 'notifications', 'tlaniapbx_log', 'tlaniapbx_settings', 'users'),
        'after as_db: issabelpbx_settings/issabelpbx_log renamed, no table with the old name ('.implode(',', tables('asterisk')).')');
    check(q1('SELECT COUNT(*) FROM asterisk.tlaniapbx_settings') === array(array(8))
        && q1("SELECT COUNT(*) FROM asterisk.tlaniapbx_settings WHERE keyword = 'LIVE_ONLY'") === array(array(0)),
        "tlaniapbx_settings holds the backup's 8 rows, none of the replaced live table");
    check(q1("SELECT value FROM asterisk.tlaniapbx_settings WHERE keyword = 'BRAND_TLANIAPBX_ALT_LEFT'") === array(array('Example PBX'))
        && q1("SELECT value FROM asterisk.tlaniapbx_settings WHERE keyword = 'BRAND_TITLE'") === array(array('TlaniaPBX'))
        && q1("SELECT value FROM asterisk.tlaniapbx_settings WHERE keyword = 'MODULE_REPO'") === array(array(''))
        && q1("SELECT value, options FROM asterisk.tlaniapbx_settings WHERE keyword = 'PHP_ERROR_HANDLER_OUTPUT'") === array(array('tlaniapbxlog', 'dbug,tlaniapbxlog,off')),
        'settings rows: keyword renamed with the administrator value, old defaults replaced');
    check(q1('SELECT module, id FROM asterisk.notifications ORDER BY id') === array(array('tlaniapbx', 'NEWUPDATES'), array('retrieve_conf', 'SYMLINKNOTICE')),
        'M6: notifications module renamed');
    check(q1('SELECT COUNT(*) FROM asteriskcdrdb.cdr') === array(array(2)) && q1("SELECT dcontext FROM asteriskcdrdb.cdr WHERE uniqueid = '1767225600.1'") === array(array('issabel-test-echo')),
        'CDR rows restored and kept as they are (call history)');
    check(strpos($o, 'names: SUMMARY mariadb asterisk: applied ') !== FALSE && strpos($o, 'rows 8 = 8') !== FALSE,
        'the restore output carries the per-statement verification (rows before = after)');

    // as_config_files: las sentencias se ejecutan de nuevo (aquí reaparece entre medias una fila con el nombre anterior)
    $root->exec("INSERT INTO asterisk.notifications VALUES ('issabelpbx', 'NOEMAIL', 600, 'No email', '', '', 0, 1, 1767225602)");
    if (file_exists('/etc/asterisk')) {
        skip('/etc/asterisk exists on this host: postrestore_as_config_files is not run by the test');
    } else {
        $comp = $GLOBALS['BACKUP_PLAN']['asterisk']['as_config_files'];
        list($r, $o) = quiet(function () use ($comp, $U) { return postrestore_as_config_files('asterisk/as_config_files', $comp, $U); });
        check($r === TRUE && q1("SELECT COUNT(*) FROM asterisk.notifications WHERE module = 'issabelpbx'") === array(array(0))
            && strpos($o, 'names: APPLY M6') !== FALSE, 'postrestore_as_config_files runs the statements again (M6 applied to the re-appeared row)');
        list($r, $o) = quiet(function () use ($comp, $U) { return postrestore_as_config_files('asterisk/as_config_files', $comp, $U); });
        check($r === TRUE && strpos($o, 'names: SUMMARY mariadb asterisk: applied 0,') !== FALSE, 'a further run applies 0 statements');
    }

    // ambos nombres restaurados desde el respaldo (misma carga): se rechaza y se conservan ambos
    fresh_dbs();
    list($r, $o) = load_as_db($U);
    $root->exec('CREATE TABLE asterisk.tlaniapbx_settings LIKE asterisk.issabelpbx_settings');
    list($r, $o) = quiet(function () { return be_name_migration_mariadb('asterisk/as_db'); });
    check($r === FALSE && in_array('issabelpbx_settings', tables('asterisk')) && in_array('tlaniapbx_settings', tables('asterisk')),
        'both names created by the same restore: refused (FALSE), both tables kept');

    // previous accepted behaviour: a Tlania backup (new names) restores unchanged
    fresh_dbs();
    $TL = "$SCRATCH/tlania-backup";
    mkdir("$TL/db/mysqldb_asterisk", 0700, TRUE);
    file_put_contents("$TL/db/mysqldb_asterisk/asterisk.sql", strtr(file_get_contents("$REPO/tests/fixtures/issabel5/asterisk.sql"), array(
        'issabelpbx_settings' => 'tlaniapbx_settings', 'issabelpbx_log' => 'tlaniapbx_log', "'issabelpbx'" => "'tlaniapbx'",
        'BRAND_ISSABELPBX_ALT_LEFT' => 'BRAND_TLANIAPBX_ALT_LEFT', 'DIE_ISSABELPBX_VERBOSE' => 'DIE_TLANIAPBX_VERBOSE',
        'VIEW_ISSABELPBX' => 'VIEW_TLANIAPBX', "'IssabelPBX'" => "'TlaniaPBX'", 'issabelpbx.php' => 'tlaniapbx.php',
        "'http://cloud.issabel.org,http://cloud2.issabel.org'" => "''", 'issabelpbxlog' => 'tlaniapbxlog')));
    file_put_contents("$TL/db/mysqldb_asterisk/asteriskcdrdb.sql", file_get_contents("$REPO/tests/fixtures/issabel5/asteriskcdrdb.sql"));
    mkdir("$TL/backup", 0700);
    run_argv(array('tar', '-C', "$TL/db", '-czf', "$TL/backup/mysqldb_asterisk.tgz", 'mysqldb_asterisk'));
    list($r, $o) = load_as_db("$TL/backup");
    $digest = function () {
        $s = '';
        foreach (array('asterisk', 'asteriskcdrdb') as $db) foreach (tables($db) as $t)
            $s .= "$db.$t ".json_encode(q1("SELECT * FROM `$db`.`$t` ORDER BY 1, 2"))."\n";
        return $s;
    };
    $before = $digest();
    $comp = $GLOBALS['BACKUP_PLAN']['asterisk']['as_db'];
    list($r, $o) = quiet(function () use ($comp, $TL) { return postrestore_as_db('asterisk/as_db', $comp, "$TL/backup"); });
    check($r === TRUE && $digest() === $before && strpos($o, 'names: SUMMARY mariadb asterisk: applied 0,') !== FALSE
        && strpos($o, 'is replaced by') === FALSE, 'a Tlania backup: postrestore_as_db changes no row and drops nothing (0 applied)');

    /* La restauración desde la GUI de una base de datos (restoreComponent_mysqldb, el mismo cargador que
     * tlania-import) ejecuta el cliente real con --sandbox: un comando de cliente en un volcado, al inicio
     * de una línea o tras una sentencia, aborta la carga y nunca se ejecuta */
    foreach (array('line start' => "\\! touch %s\nCREATE TABLE t (a int);\n", 'after a statement' => "CREATE TABLE t (a int);\nSELECT 1; \\! touch %s\n") as $how => $fmt) {
        $HD = "$SCRATCH/hostile-dump";
        @mkdir($HD, 0700);
        $mark = "$SCRATCH/sql-pwned";
        @unlink($mark);
        file_put_contents("$HD/hostiledb.sql", sprintf($fmt, $mark));
        $root->exec('DROP DATABASE IF EXISTS hostiledb; CREATE DATABASE hostiledb');
        $hc = array('type' => 'mysqldb', 'database' => 'hostiledb');
        list($r, $o) = quiet(function () use (&$hc, $HD) { return restoreComponent_mysqldb('t186/hostiledb', $hc, $HD); });
        check($r === FALSE && !file_exists($mark), "GUI restore: a client command (\\!) in a dump ($how) fails the load and is never run");
    }
    /* --sandbox no bloquea LOAD DATA LOCAL INFILE (el cliente y el servidor MariaDB 11.8 lo permiten
     * por omisión): un volcado podría copiar a una tabla que muestra la GUI cualquier archivo que pueda leer el
     * usuario del cliente (p. ej. /etc/tlania.conf). El cliente se ejecuta con --local-infile=0: la carga falla, sin ninguna fila */
    $secret = "$SCRATCH/b1-secret.conf";
    file_put_contents($secret, "mysqlrootpwd=B1-LEAK-MARKER\n");
    file_put_contents("$HD/hostiledb.sql", "CREATE TABLE leak (l TEXT);\nLOAD DATA LOCAL INFILE '$secret' INTO TABLE leak;\n");
    $root->exec('DROP DATABASE IF EXISTS hostiledb; CREATE DATABASE hostiledb');
    $hc = array('type' => 'mysqldb', 'database' => 'hostiledb');
    list($r, $o) = quiet(function () use (&$hc, $HD) { return restoreComponent_mysqldb('b1/hostiledb', $hc, $HD); });
    $rows = q1('SELECT COUNT(*) FROM hostiledb.leak');
    check($r === FALSE && (string)$rows[0][0] === '0',
        'GUI restore: LOAD DATA LOCAL INFILE in a dump fails the load and copies no row (rows='.json_encode($rows).')');
    $root->exec('DROP DATABASE IF EXISTS hostiledb');

    $GLOBALS['BE_MIGRATION_DIR'] = "$SCRATCH/no-such-dir";
    list($r, $o) = quiet(function () { return be_name_migration_mariadb('asterisk/as_db'); });
    check($r === FALSE, 'without the statement files the MariaDB step fails (ERR)');
    $GLOBALS['BE_MIGRATION_DIR'] = $MIGDIR;
}

/* ==== 5. el respaldo real de la VM de referencia ========================================================================== */
print "# 5 real Issabel backup (TLANIA_T06_DIR)\n";
$T06 = getenv('TLANIA_T06_DIR');
$real = ($T06 !== FALSE && $T06 !== '') ? glob(rtrim($T06, '/').'/issabelbackup-*.tar') : array();
if (count($real) != 1) {
    skip('TLANIA_T06_DIR not set or without one issabelbackup-*.tar (the real backup never lives in the repository)');
} elseif (is_null($root)) {
    skip('the real backup needs the MariaDB section');
} else {
    $RX = "$SCRATCH/real";
    mkdir($RX, 0700);
    run_argv(array('tar', '-C', $RX, '-xf', $real[0], 'backup/mysqldb_asterisk.tgz', 'backup/menu.db', 'backup/acl.db'));
    fresh_dbs();
    list($r, $o) = load_as_db("$RX/backup");
    $rows0 = q1('SELECT COUNT(*) FROM asterisk.issabelpbx_settings');
    list($r1, $o1) = quiet(function () { return be_name_migration_mariadb('asterisk/as_db'); });
    list($r2, $o2) = quiet(function () { return be_name_migration_mariadb('asterisk/as_db'); });
    check($r === TRUE && $r1 === TRUE && q1('SELECT COUNT(*) FROM asterisk.tlaniapbx_settings') === $rows0,
        'real backup: as_db loads and the statements apply; tlaniapbx_settings keeps its '.$rows0[0][0].' rows');
    check(count(preg_grep('/issabel/i', tables('asterisk'))) == 0, 'real backup: no table name with the old name');
    check($r2 === TRUE && strpos($o2, 'SUMMARY mariadb asterisk: applied 0,') !== FALSE, 'real backup: the second run applies 0');
    require_once "$MIGDIR/TlaniaNameMigration.class.php";
    $mm = new TlaniaNameMigration($MIGDIR);
    $un = 0;
    foreach (array('asterisk', 'asteriskcdrdb') as $db) foreach ($mm->scan($root, 'mariadb', $db) as $f) $un += $f['unclassified'];
    foreach (array('menu.db', 'acl.db') as $f) {
        copy("$RX/backup/$f", "$RX/$f");
        $c = new PDO("sqlite:$RX/$f");
        $mm->out = function ($s) { };
        $sum = $mm->runSqlite($c, $f);
        foreach ($mm->scan($c, 'sqlite', $f) as $x) $un += $x['unclassified'];
        check($sum['ok'], "real backup: SQLite statements on $f");
    }
    check($un === 0, "real backup: the leftover scan finds 0 unclassified matches (asterisk, asteriskcdrdb, menu.db, acl.db): $un");
}

print ($failures ? "FAILED: $failures check(s)" : 'OK').($skips ? ", $skips section(s) skipped" : '')."\n";
exit($failures ? 1 : 0);
