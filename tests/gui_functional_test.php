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
 * Pruebas de regresión de los defectos de backup_restore encontrados por la ejecución
 * funcional de la GUI en AlmaLinux 10 / PHP 8.5 (docker/tests/gui_functional_a.sh):
 *  - el formulario de backup FTP lanzaba "Only variables should be passed by
 *    reference" (array_pop(explode()) en paloSantoFTPBackup::obtainFiles);
 *  - la frecuencia del backup automático nunca se almacenaba: sin ninguna fila en
 *    automatic_backup el módulo ejecutaba un UPDATE (array() != "" es TRUE), de modo que el
 *    archivo cron se escribía pero la página seguía mostrando "Disabled";
 *  - un campo submit_decrypt / submit_restore que no es un arreglo (el formulario
 *    envía submit_decrypt[<file>]) terminaba en un TypeError fatal (HTTP 500).
 *
 * Ejecutar: php tests/gui_functional_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. Los archivos temporales
 * viven en un directorio privado bajo el directorio temporal del sistema y se
 * eliminan al final.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$BR = dirname(__DIR__).'/modules/backup_restore';
$failures = 0;

$phpErrors = array();
set_error_handler(function ($no, $str, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "$str at $file:$line";
    return TRUE;
});

function check($bCondition, $sLabel)
{
    global $failures;
    print ($bCondition ? 'PASS' : 'FAIL').": $sLabel\n";
    if (!$bCondition) $failures++;
}

/* Sustituto mínimo de paloDB: recuerda las sentencias y responde los SELECT */
class FakeDB
{
    public $errMsg = '';
    public $rows = array();     // id => status
    public $queries = array();
    function getFirstRowQuery($sql, $assoc = FALSE, $params = array())
    {
        if (preg_match('/WHERE id=(\d+)/', $sql, $m) && isset($this->rows[$m[1]]))
            return array('status' => $this->rows[$m[1]]);
        return array();         // paloDB: arreglo vacío cuando no hay fila
    }
    function genQuery($sql, $params = array())
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'INSERT') === 0) $this->rows[$params[0]] = $params[1];
        elseif (stripos($sql, 'UPDATE') === 0 && isset($this->rows[$params[1]])) $this->rows[$params[1]] = $params[0];
        return TRUE;
    }
}

require_once "$BR/libs/paloSantoFTPBackup.class.php";

/* 1. obtainFiles(): nombres .tar locales sin avisos de PHP */
$SCRATCH = sys_get_temp_dir().'/tlania-gui-functional-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
foreach (array('tlaniabackup-20260101010101-ab.tar', 'other.txt') as $f) touch("$SCRATCH/$f");
$db = new FakeDB();
$ftp = new paloSantoFTPBackup($db);
$phpErrors = array();
$files = $ftp->obtainFiles($SCRATCH);
check($files === array('tlaniabackup-20260101010101-ab.tar'), 'obtainFiles: lists the .tar file names only');
check(count($phpErrors) == 0, 'obtainFiles: no PHP notices'.(count($phpErrors) ? ' ('.$phpErrors[0].')' : ''));
foreach (scandir($SCRATCH) as $f) if ($f != '.' && $f != '..') unlink("$SCRATCH/$f");
rmdir($SCRATCH);

/* 2. estado del backup automático: el primer guardado inserta, los siguientes actualizan.
 * automatic_backup() también renderiza la página, por lo que la decisión que toma
 * se repite aquí con las mismas líneas de index.php. */
$src = file_get_contents("$BR/index.php");
$ok = preg_match('/function automatic_backup\(.*?\n    \$result = \$pFTPBackup->getStatusAutomaticBackupById\(\$id\);\n(.*?)\n        \$pFTPBackup->insertStatus\(\$id,\$time\);/s', $src, $m);
check($ok === 1, 'automatic_backup: status update/insert block found');
if ($ok === 1) {
    $decision = $m[1]."\n        \$pFTPBackup->insertStatus(\$id,\$time);";
    $run = function ($pFTPBackup, $id, $time) use ($decision) {
        $result = $pFTPBackup->getStatusAutomaticBackupById($id);
        eval($decision);
    };
    $db = new FakeDB();
    $pFTP = new paloSantoFTPBackup($db);
    $run($pFTP, 1, 'WEEKLY');
    check(isset($db->rows[1]) && $db->rows[1] === 'WEEKLY', 'automatic_backup: first save stores WEEKLY (INSERT)');
    $run($pFTP, 1, 'DISABLED');
    check(isset($db->rows[1]) && $db->rows[1] === 'DISABLED' && count($db->rows) == 1,
        'automatic_backup: second save updates the same row to DISABLED');
}

/* 3. un submit_decrypt / submit_restore que no es un arreglo nunca llega a array_keys() */
foreach (array('submit_decrypt', 'submit_restore') as $field) {
    $guarded = preg_match('/isset\(\$_POST\["'.$field.'"\]\) && is_array\(\$_POST\["'.$field.'"\]\)\) \{\s*\$arr = array_keys\(\$_POST\["'.$field.'"\]\);/', $src);
    $unguarded = preg_match('/isset\(\$_POST\["'.$field.'"\]\)\) \{\s*\$arr = array_keys/', $src);
    check($guarded === 1 && $unguarded === 0, "$field: array_keys() only on an array");
}

print $failures ? "FAILED: $failures\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
