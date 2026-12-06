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
 *  - SIS-037 (parte de backupengine): las vistas con DEFINER=root fallaban («SET USER»), y una vista que llama
 *    a una función que el volcado no trae detenía la restauración. Ahora las vistas pasan a CURRENT_USER con
 *    SQL SECURITY INVOKER, se cargan después del resto del volcado y una vista que no se puede crear es un
 *    aviso con su nombre («WARN: … view BASE.VISTA was not created: …»); la restauración sigue.
 *  - SIS-038: el respaldo de Tlania volcaba el esquema sin --routines: las funciones y procedimientos propios
 *    no se respaldaban y las vistas que dependen de ellos no se restauraban. Ahora el volcado del esquema
 *    incluye las rutinas (el de los datos no) y la restauración las recrea con la cuenta temporal.
 *
 * Requiere mariadbd, mariadb-install-db, el cliente mariadb y pdo_mysql (de lo contrario SKIP). El servidor
 * es privado (socket en un directorio temporal, sin red); setsid y runuser son stubs que ejecutan el
 * comando como el usuario actual, y mysql es un wrapper que apunta al socket privado.
 *
 * Ejecutar: php tests/backup_mariadb_routines_test.php   (termina con 1 cuando una comprobación falla)
 * El mismo archivo, con --restore-child BASE DIRECTORIO, es el proceso hijo que restaura un volcado para que
 * la prueba lea los avisos que el motor escribe en stderr.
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

// variables del motor para el servidor privado y el directorio temporal $scratch
function engine_globals($scratch, $root)
{
    $me = posix_getpwuid(posix_geteuid())['name'];
    $GLOBALS['BE_RESTORE_USERS'] = array($me);
    $GLOBALS['BE_SQL_USER'] = $me;
    $GLOBALS['BE_WORK_BASE'] = "$scratch/workbase";
    $GLOBALS['BE_SECRET_BASE'] = "$scratch/secret";
    $GLOBALS['rootconn'] = $root;
    $GLOBALS['sMysqlRootPass'] = '';
}

// proceso hijo: restaura la base $argv[2] desde el directorio $argv[3]; los avisos del motor quedan en stderr
if ($argc == 4 && $argv[1] === '--restore-child') {
    $scratch = getenv('TLANIA_TEST_SCRATCH');
    $root = new PDO("mysql:unix_socket=$scratch/mdb/sock", 'root', '');
    $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    tp_load('debian13');
    ob_start();
    require $ENGINE;
    engine_globals($scratch, $root);
    $c = array('type' => 'mysqldb', 'database' => $argv[2]);
    $r = restoreComponent_mysqldb('test/'.$argv[2], $c, $argv[3]);
    ob_end_clean();
    exit($r === TRUE ? 0 : 1);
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
// --defaults-extra-file debe ser la primera opción del cliente; mysqldump registra su argv
$DUMPLOG = "$SCRATCH/mysqldump.argv";
foreach (array('mysql' => $CLI, 'mysqldump' => $DUMP) as $name => $real) {
    file_put_contents("$stubDir/$name", "#!/bin/bash\n"
        .($name == 'mysqldump' ? "printf '%s\\n' \"\$*\" >> ".escapeshellarg($DUMPLOG)."\n" : '')."case \"\$1\" in --defaults-extra-file=*) f=\$1; shift; exec "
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
mkdir("$SCRATCH/secret", 0700);
engine_globals($SCRATCH, $root);
putenv("TLANIA_TEST_SCRATCH=$SCRATCH");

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
// lo mismo en un proceso hijo: devuelve array(código de salida, stderr del motor)
function restore_dump_child($db, $sql)
{
    $GLOBALS['root']->exec("DROP DATABASE IF EXISTS `$db`; CREATE DATABASE `$db`");
    file_put_contents($GLOBALS['DUMPDIR']."/$db.sql", $sql);
    $p = proc_open(array(PHP_BINARY, __FILE__, '--restore-child', $db, $GLOBALS['DUMPDIR']),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('pipe', 'w')), $pipes);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return array(proc_close($p), $err);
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

/* ==== SIS-037: vistas con DEFINER=root, vista con función del volcado y vista con función ausente ===== */
print "# SIS-037 views with DEFINER=root\n";
// la forma de mysqldump: marcadores de las vistas con las tablas, rutinas, vistas finales, pie y después
// los datos (backupComponent_mysqldb escribe el esquema y luego los datos)
$view = function ($name, $select) {
    return "--\n-- Final view structure for view `$name`\n--\n\n/*!50001 DROP VIEW IF EXISTS `$name`*/;\n"
        ."/*!50001 SET @saved_cs_client          = @@character_set_client */;\n"
        ."/*!50001 CREATE ALGORITHM=UNDEFINED */\n/*!50013 DEFINER=`root`@`localhost` SQL SECURITY DEFINER */\n"
        ."/*!50001 VIEW `$name` AS $select */;\n/*!50001 SET character_set_client      = @saved_cs_client */;\n\n";
};
$placeholder = function ($name) {
    return "--\n-- Temporary table structure for view `$name`\n--\n\nDROP TABLE IF EXISTS `$name`;\n"
        ."/*!50001 DROP VIEW IF EXISTS `$name`*/;\n/*!50001 CREATE VIEW `$name` AS SELECT\n 1 AS `f` */;\n\n";
};
$views = "/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n/*!40103 SET TIME_ZONE='+00:00' */;\n"
    ."--\n-- Table structure for table `calls`\n--\n\nCREATE TABLE `calls` (`id` int PRIMARY KEY, `d` date);\n\n"
    .$placeholder('v_calls').$placeholder('v_first').$placeholder('v_missing')
    ."--\n-- Dumping routines for database 'vw'\n--\n/*!50003 SET @saved_sql_mode = @@sql_mode */ ;\nDELIMITER ;;\n"
    ."CREATE DEFINER=`root`@`localhost` FUNCTION `FIRST_DAY`(d date) RETURNS date\n    DETERMINISTIC\n"
    ."RETURN DATE_SUB(d, INTERVAL DAYOFMONTH(d) - 1 DAY) ;;\nDELIMITER ;\n\n"
    ."--\n-- Current Database: `vw`\n--\n\n"
    .$view('v_calls', 'select `calls`.`id` AS `id` from `calls`')
    .$view('v_first', 'select `FIRST_DAY`(`calls`.`d`) AS `f` from `calls`')
    .$view('v_missing', 'select `NO_SUCH_FN`(`calls`.`d`) AS `f` from `calls`')
    ."/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n\n-- Dump completed\n"
    ."--\n-- Dumping data for table `calls`\n--\n\nINSERT INTO `calls` (`id`, `d`) VALUES (1,'2026-12-06'),(2,'2026-11-20');\n";
list($rc, $err) = restore_dump_child('vw', $views);
check($rc === 0, 'SIS-037: a dump whose views have DEFINER=root and one view calls a missing function restores'
    .($rc === 0 ? '' : ' ('.trim($err).')'));
$vsec = q("SELECT TABLE_NAME, SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_SCHEMA = 'vw' ORDER BY TABLE_NAME");
check($vsec === array(array('v_calls', 'INVOKER'), array('v_first', 'INVOKER')),
    'SIS-037: the views are created with SQL SECURITY INVOKER ('.json_encode($vsec).')');
check(q('SELECT COUNT(*) FROM vw.v_calls')[0][0] == 2, 'SIS-037: a view with DEFINER=root answers');
check(q('SELECT f FROM vw.v_first ORDER BY f') === array(array('2026-11-01'), array('2026-12-01')),
    'SIS-037: a view that calls a function of the same dump is created and answers');
check(preg_match('/^WARN: test\/vw: view vw\.v_missing was not created: .*NO_SUCH_FN/m', $err) === 1
    && q("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = 'vw' AND TABLE_NAME = 'v_missing'")[0][0] == 0,
    'SIS-037: a view that calls a missing function is a warning with its name, not a failed restore');
check(q('SELECT COUNT(*) FROM vw.calls')[0][0] == 2,
    'SIS-037: the rows after the dump footer are loaded (the footer stays outside the views)');
check(restore_accounts_left() === 0, 'SIS-037: the temporary restore account is dropped');

/* ==== SIS-038: el respaldo incluye las rutinas y la restauración las recrea ============================ */
print "# SIS-038 backup with routines\n";
$root->exec("DROP DATABASE IF EXISTS bk; CREATE DATABASE bk");
$root->exec("CREATE TABLE bk.calls (id int PRIMARY KEY, d date)");
$root->exec("INSERT INTO bk.calls VALUES (1, '2026-12-06'), (2, '2026-11-20')");
$root->exec("CREATE DEFINER=`root`@`localhost` FUNCTION bk.FIRST_DAY(d date) RETURNS date DETERMINISTIC"
    ." RETURN DATE_SUB(d, INTERVAL DAYOFMONTH(d) - 1 DAY)");
$root->exec("CREATE DEFINER=`root`@`localhost` VIEW bk.v_first AS SELECT bk.FIRST_DAY(d) AS f FROM bk.calls");
$BK = "$SCRATCH/bk";
mkdir($BK, 0700);
@unlink($DUMPLOG);
$GLOBALS['mysqlSchemata'] = array('bk');
$c = array('type' => 'mysqldb', 'database' => 'bk');
list($r, $o) = quiet(function () use (&$c, $BK) { return backupComponent_mysqldb('test/bk', $c, $BK); });
$argv = file_exists($DUMPLOG) ? file($DUMPLOG, FILE_IGNORE_NEW_LINES) : array();
$schemaCalls = preg_grep('/(^| )--no-data( |$)/', $argv);
$dataCalls = preg_grep('/(^| )-t( |$)/', $argv);
check($r === TRUE && count($schemaCalls) == 1 && count($dataCalls) == 1, 'backupComponent_mysqldb dumps the schema and the data');
$bRoutines = (count(preg_grep('/(^| )--routines( |$)/', $schemaCalls)) == 1);
check($bRoutines, 'SIS-038: the schema dump includes the routines (--routines)'
    .($bRoutines ? '' : ' ('.json_encode(array_values($schemaCalls)).')'));
check(count(preg_grep('/--routines/', $dataCalls)) == 0, 'the data dump does not repeat the routines');
$sql = (string)@file_get_contents("$BK/bk.sql");
check(preg_match('/FUNCTION `FIRST_DAY`/', $sql) === 1, 'SIS-038: the backup file holds the function');

$root->exec('DROP DATABASE bk; CREATE DATABASE bk');
$p = proc_open(array(PHP_BINARY, __FILE__, '--restore-child', 'bk', $BK),
    array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('pipe', 'w')), $pipes);
$err = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$rc = proc_close($p);
check($rc === 0, 'SIS-038: the backup restores'.($rc === 0 ? '' : ' ('.trim($err).')'));
check(q("SELECT bk.FIRST_DAY('2026-12-06')")[0][0] === '2026-12-01'
    && q("SELECT SECURITY_TYPE FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = 'bk' AND ROUTINE_NAME = 'FIRST_DAY'") === array(array('INVOKER')),
    'SIS-038: the restore recreates the function as the restore account (SQL SECURITY INVOKER)');
check(q('SELECT f FROM bk.v_first ORDER BY f') === array(array('2026-11-01'), array('2026-12-01')),
    'SIS-038: the view that depends on the function is restored and answers');
check(strpos($err, 'v_first was not created') === FALSE && restore_accounts_left() === 0,
    'SIS-038: no view warning and the temporary restore account is dropped');

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
