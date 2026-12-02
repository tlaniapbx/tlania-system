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
 * dahdiconfig se ejecuta como root y lee /var/www/db/hardware_detector.db, un archivo de
 * /var/www/db, propiedad de asterisk. Abrir en lectura-escritura una base de datos SQLite inexistente la crea
 * vacía y propiedad de root, y el módulo web lo reporta entonces como "attempt to write a readonly
 * database". El auxiliar abre la base de datos en solo lectura: un archivo ausente sigue ausente, y uno
 * existente se lee y nunca se escribe.
 *
 * Uso: php tests/dahdiconfig_readonly_test.php   (termina con 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$fails = 0;
function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
}

$T = rtrim(sys_get_temp_dir(), '/').'/dahdiconfig-ro-test.'.bin2hex(random_bytes(6));
mkdir($T, 0700);
register_shutdown_function(function () use ($T) {
    foreach (glob("$T/*") as $f) @unlink($f);
    @rmdir($T);
});

define('TLANIA_HELPER_NO_MAIN', TRUE);
define('DAHDI_HW_DB', "$T/hardware_detector.db");
$helper = dirname(__DIR__).'/setup/usr/share/tlania/privileged/dahdiconfig';
// el auxiliar empieza con una línea #!: se incluye sin esa línea
$code = preg_replace('/^#![^\n]*\n/', '', file_get_contents($helper));
$tmp = "$T/dahdiconfig.php";
file_put_contents($tmp, $code);
require $tmp;

ok(function_exists('dahdi_open_hw_db'), 'dahdi_open_hw_db() exists');
ok(!preg_match("/new PDO\\('sqlite:\\/var\\/www\\/db/", $code), 'no direct read-write PDO open of /var/www/db');

// base de datos ausente: la apertura falla y no crea nada
$threw = FALSE;
try { dahdi_open_hw_db()->query('SELECT 1'); } catch (PDOException $e) { $threw = TRUE; }
ok($threw, 'missing hardware_detector.db: the open fails');
ok(!file_exists(DAHDI_HW_DB), 'missing hardware_detector.db: no file created');

// base de datos existente: se lee, nunca se escribe
$w = new PDO('sqlite:'.DAHDI_HW_DB);
$w->exec('CREATE TABLE echo_canceller (num_port INTEGER, echocanceller TEXT)');
$w->exec("INSERT INTO echo_canceller VALUES (1, 'oslec')");
$w = NULL;
$before = md5_file(DAHDI_HW_DB);
$conn = dahdi_open_hw_db();
ok($conn->query('SELECT echocanceller FROM echo_canceller')->fetchColumn() === 'oslec', 'existing database is read');
$refused = FALSE;
try { $conn->exec("INSERT INTO echo_canceller VALUES (2, 'mg2')"); } catch (PDOException $e) { $refused = TRUE; }
ok($refused, 'existing database: a write is refused (read-only open)');
$conn = NULL;
ok(md5_file(DAHDI_HW_DB) === $before, 'existing database unchanged');

echo $fails ? "FAILED: $fails\n" : "ALL PASS\n";
exit($fails ? 1 : 0);
