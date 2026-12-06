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
 * Rutinas y vistas de MariaDB en el respaldo y la restauración de backupengine (la misma carga que usa
 * tlania-import):
 *  - SIS-036: las funciones y procedimientos de un volcado traen DEFINER=root@localhost; la cuenta temporal
 *    de la restauración no podía crearlos («alter routine command denied»). Ahora se cargan a nombre de la
 *    cuenta temporal (DEFINER=CURRENT_USER), quedan con SQL SECURITY INVOKER y la cuenta se borra.
 *
 * Requiere mariadbd, mariadb-install-db, el cliente mariadb y pdo_mysql (de lo contrario SKIP). El servidor
 * es privado (socket en un directorio temporal, sin red); setsid y runuser son stubs que ejecutan el
 * comando como el usuario actual, y mysql es un wrapper que apunta al socket privado.
 *
 * Ejecutar: php tests/backup_mariadb_routines_test.php   (termina con 1 cuando una comprobación falla)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
require __DIR__.'/platform_fixture.php';
$failures = 0;

function check($ok, $label)
{
    global $failures;
    print ($ok ? 'PASS' : 'FAIL').": $label\n";
    if (!$ok) $failures++;
}

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    foreach (scandir($d) as $e) if ($e !== '.' && $e !== '..') rm_tree("$d/$e");
    rmdir($d);
}

// Ejecuta $fn y devuelve array(resultado, salida estándar); los avisos ERR/WARN van a stderr
function quiet($fn)
{
    ob_start();
    $r = $fn();
    $out = ob_get_clean();
    return array($r, $out);
}

$find = function ($names) {
    $dirs = array_merge(explode(':', getenv('PATH')), array('/usr/sbin', '/usr/libexec', '/usr/bin'));
    foreach ($names as $n) foreach ($dirs as $d) if (is_executable("$d/$n")) return "$d/$n";
    return NULL;
};
$MDB = $find(array('mariadbd'));
$MDI = $find(array('mariadb-install-db'));
$CLI = $find(array('mariadb', 'mysql'));
$DUMP = $find(array('mariadb-dump', 'mysqldump'));
if (!($MDB && $MDI && $CLI && $DUMP && extension_loaded('pdo_mysql'))) {
    print "SKIP: mariadbd, mariadb-install-db, the mariadb client, mariadb-dump or pdo_mysql not installed\n";
    exit(0);
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-mariadb-routines-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
$LIVE = NULL;
register_shutdown_function(function () use (&$LIVE, $SCRATCH) {
    if (is_resource($LIVE)) { proc_terminate($LIVE); proc_close($LIVE); }
    rm_tree($SCRATCH);
});

// ---- servidor privado ------------------------------------------------------------------------
$ME = posix_getpwuid(posix_geteuid())['name'];
$SOCK = "$SCRATCH/mdb/sock";
mkdir("$SCRATCH/mdb", 0700);
$p = proc_open(array($MDI, '--no-defaults', '--auth-root-authentication-method=normal', "--user=$ME", "--datadir=$SCRATCH/mdb/data"),
    array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp);
proc_close($p);
$LIVE = proc_open(array($MDB, '--no-defaults', "--user=$ME", "--datadir=$SCRATCH/mdb/data", "--socket=$SOCK",
    '--skip-networking', "--pid-file=$SCRATCH/mdb/pid", "--log-error=$SCRATCH/mdb/err.log"),
    array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pp);
for ($i = 0; $i < 150 && !file_exists($SOCK); $i++) usleep(200000);
$root = NULL;
try {
    $root = new PDO("mysql:unix_socket=$SOCK", 'root', '');
    $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (PDOException $e) {
    $root = NULL;
}
check(!is_null($root), 'private MariaDB started');
if (is_null($root)) exit(1);

function q($sql)
{
    try {
        return $GLOBALS['root']->query($sql)->fetchAll(PDO::FETCH_NUM);
    } catch (PDOException $e) {
        return array(array('ERROR: '.$e->getMessage()));
    }
}
function restore_accounts_left()
{
    return (int)q("SELECT COUNT(*) FROM mysql.user WHERE user LIKE 'tlania\\_rst\\_%'")[0][0];
}

// ---- stubs: setsid/runuser como el usuario actual; clientes de MariaDB hacia el socket privado ------
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
// --defaults-extra-file debe ser la primera opción del cliente
foreach (array('mysql' => $CLI, 'mysqldump' => $DUMP) as $name => $real) {
    file_put_contents("$stubDir/$name", "#!/bin/bash\ncase \"\$1\" in --defaults-extra-file=*) f=\$1; shift; exec "
        .escapeshellarg($real)." \"\$f\" --socket=".escapeshellarg($SOCK)." \"\$@\";; esac\nexec "
        .escapeshellarg($real).' --socket='.escapeshellarg($SOCK)." \"\$@\"\n");
}
foreach (array('setsid', 'runuser', 'mysql', 'mysqldump') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

// ---- el motor ------------------------------------------------------------------------------
tp_load('debian13');
ob_start();
require $ENGINE;
ob_end_clean();
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secret";
mkdir("$SCRATCH/secret", 0700);
$GLOBALS['rootconn'] = $root;
$GLOBALS['sMysqlRootPass'] = '';

$DUMPDIR = "$SCRATCH/dump";
mkdir($DUMPDIR, 0700);
// restaura $sql como la base $db con restoreComponent_mysqldb (el cargador de la GUI y de tlania-import)
function restore_dump($db, $sql)
{
    $GLOBALS['root']->exec("DROP DATABASE IF EXISTS `$db`; CREATE DATABASE `$db`");
    file_put_contents($GLOBALS['DUMPDIR']."/$db.sql", $sql);
    $c = array('type' => 'mysqldb', 'database' => $db);
    return quiet(function () use (&$c, $db) { return restoreComponent_mysqldb("test/$db", $c, $GLOBALS['DUMPDIR']); });
}

/* ==== SIS-036: funciones y procedimientos con DEFINER=root ======================================== */
print "# SIS-036 routines with DEFINER=root\n";
// los dos formatos de mysqldump: «CREATE DEFINER=… FUNCTION» y el de comentarios versionados
$routines = "CREATE TABLE calls (id int PRIMARY KEY, d date);\nINSERT INTO calls VALUES (1, '2026-12-06');\n"
    ."/*!50003 SET @saved_sql_mode = @@sql_mode */ ;\nDELIMITER ;;\n"
    ."CREATE DEFINER=`root`@`localhost` FUNCTION `FIRST_DAY`(d date) RETURNS date\n"
    ."    DETERMINISTIC\nRETURN DATE_SUB(d, INTERVAL DAYOFMONTH(d) - 1 DAY) ;;\nDELIMITER ;\n"
    ."DELIMITER ;;\n/*!50003 CREATE*/ /*!50020 DEFINER=`root`@`localhost`*/ /*!50003 PROCEDURE `count_calls`(OUT n int)\n"
    ."BEGIN SELECT COUNT(*) INTO n FROM calls; END */;;\nDELIMITER ;\n";
list($r, $o) = restore_dump('rtn', $routines);
check($r === TRUE, 'SIS-036: a dump with a function and a procedure with DEFINER=root@localhost restores');
check(q("SELECT rtn.FIRST_DAY('2026-12-06')")[0][0] === '2026-12-01', 'SIS-036: the restored function runs');
try { $root->exec('SET @n = NULL'); $root->exec('CALL rtn.count_calls(@n)'); } catch (PDOException $e) { }
$n = q('SELECT @n');
check((string)$n[0][0] === '1', 'SIS-036: the restored procedure runs ('.json_encode($n).')');
$sec = q("SELECT ROUTINE_NAME, SECURITY_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'rtn' ORDER BY BINARY ROUTINE_NAME");
check($sec === array(array('FIRST_DAY', 'INVOKER'), array('count_calls', 'INVOKER')),
    'SIS-036: both routines run with SQL SECURITY INVOKER ('.json_encode($sec).')');
check(restore_accounts_left() === 0, 'SIS-036: the temporary restore account is dropped');

// comportamiento previo: un volcado sin rutinas se carga igual, sin rutinas nuevas
list($r, $o) = restore_dump('plain', "CREATE TABLE t (a int);\nINSERT INTO t VALUES (7);\n");
check($r === TRUE && q('SELECT a FROM plain.t') === array(array(7))
    && q("SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'plain'")[0][0] == 0
    && restore_accounts_left() === 0,
    'a dump without routines restores as before');

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
