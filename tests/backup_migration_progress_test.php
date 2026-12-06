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
 * Vista de progreso de «Migrar desde …» en Sistema › Respaldar/Restaurar (modules/backup_restore/restore.php):
 *  - SIS-035: cuando el script de migración rechaza el respaldo («Versión … no compatible…» y «Error!»), la
 *    vista seguía mostrando «--POR FAVOR ESPERE HASTA QUE FINALICE--» y la marca verde de terminado. Ahora
 *    al terminar se quita el aviso de espera, y la marca de terminado sale solo si la migración terminó bien;
 *    si falló, el estado final es «Error!» en rojo.
 *
 * Ejecutar: php tests/backup_migration_progress_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla.
 */

error_reporting(E_ALL);

$REPO = dirname(__DIR__);
$BR = "$REPO/modules/backup_restore";
$failures = 0;

function check($bCondition, $sLabel)
{
    global $failures;
    print ($bCondition ? 'PASS: ' : 'FAIL: ').$sLabel."\n";
    if (!$bCondition) $failures++;
}

require_once "$BR/libs/backupFiles.lib.php";
include "$BR/lang/es.lang";
$wait = $arrLangModule['--PLEASE WAIT UNTIL FINISHED--'];

$has = function_exists('backup_restore_migration_line') && function_exists('backup_restore_migration_footer');
check($has, 'SIS-035: backup_restore_migration_line() and backup_restore_migration_footer() exist');
if ($has) {
    // la salida del script de migración con un respaldo que no es de una versión compatible
    $page = '';
    foreach (array("$wait\n", "\n", "Abriendo archivo de respaldo...OK\n", "\n",
        $arrLangModule['Wrong Elastix Version or Backup File']."\n") as $l) {
        $page .= backup_restore_migration_line($l);
    }
    $page .= backup_restore_migration_footer(FALSE);
    check(preg_match('/<div class=\'wait-notice\'>'.preg_quote($wait, '/').'<\/div>/', $page) === 1,
        'SIS-035: the wait notice is marked so that the end of the view can remove it');
    check(strpos($page, "querySelectorAll('.wait-notice')") !== FALSE && strpos($page, 'removeChild') !== FALSE,
        'SIS-035: a failed migration removes the wait notice');
    check(strpos($page, '<span style="color:red;">Error!') !== FALSE,
        'SIS-035: a failed migration ends with Error! in red');
    check(strpos($page, "getElementById('check')") === FALSE && strpos($page, "getElementById('loader').style.display='none'") !== FALSE,
        'SIS-035: a failed migration stops the spinner and does not show the finished check mark');

    $ok = backup_restore_migration_footer(TRUE);
    check(strpos($ok, "querySelectorAll('.wait-notice')") !== FALSE
        && strpos($ok, "getElementById('check').style.display='block'") !== FALSE
        && strpos($ok, "getElementById('loader').style.display='none'") !== FALSE
        && strpos($ok, 'parent.clearInterval(parent.pepe)') !== FALSE
        && strpos($ok, 'Error!') === FALSE,
        'a finished migration removes the wait notice, stops the spinner and shows the check mark');

    // comportamiento previo de cada línea, sin cambio
    check(backup_restore_migration_line("Restaurando AstDB...\n") === "Restaurando AstDB...\n<br>",
        'an ordinary line is printed as before');
    check(backup_restore_migration_line("Error <b>x</b>\n") === "<span style=\"color:red;\">Error &lt;b&gt;x&lt;/b&gt;\n</span><br>",
        'an error line is escaped and shown in red as before');
}
$restoreSrc = file_get_contents("$BR/restore.php");
check(strpos($restoreSrc, 'backup_restore_migration_line($line)') !== FALSE
    && strpos($restoreSrc, 'backup_restore_migration_footer($bOk)') !== FALSE,
    'SIS-035: restore.php prints the migration output and its end with the shared helpers');

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
