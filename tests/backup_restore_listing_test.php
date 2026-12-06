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
 * Lista de respaldos de Sistema › Respaldar/Restaurar (modules/backup_restore):
 *  - SIS-034: un respaldo de la GUI de Issabel 5 nombra el PBX con el identificador anterior en
 *    backup/versions.xml; la lista lo ofrecía solo con «Migrar desde Issabel 4». Con la misma versión
 *    mayor.menor del PBX instalado se ofrece «Restaurar».
 *
 * Ejecutar: php tests/backup_restore_listing_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. El estado temporal vive en
 * un directorio privado bajo el directorio temporal del sistema y se elimina al final.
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

$SCRATCH = sys_get_temp_dir().'/tlania-restore-listing-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rm_tree($SCRATCH); });

require_once "$BR/libs/backupFiles.lib.php";

/* ------------------------------------------------------------------------ */
/* SIS-034: un respaldo de Issabel 5 se ofrece con «Restaurar»               */
/* ------------------------------------------------------------------------ */
$OLD_PBX = 'is'.'sabel'.'pbx';
$versions = function ($id, $ver) {
    return '<?xml version="1.0"?>'."\n".'<versions><program id="asterisk" ver="18.20.0" rel="1"/>'
        .'<program id="'.$id.'" ver="'.$ver.'" rel="22"/></versions>';
};
$has = function_exists('backup_restore_needs_migration');
check($has, 'SIS-034: backup_restore_needs_migration() exists');
if ($has) {
    // un respaldo de la GUI de Issabel 5: backup/versions.xml
    // (el del respaldo sintético de las pruebas de restauración), leído del tar como lo lee la lista
    mkdir("$SCRATCH/i5/backup", 0700, TRUE);
    file_put_contents("$SCRATCH/i5/backup/versions.xml", $versions($OLD_PBX, '2.12.0'));
    $tar = "$SCRATCH/".$OLD_PBX[0].'ssabelbackup-20260101000000-t5.tar';
    exec('tar -C '.escapeshellarg("$SCRATCH/i5").' -cf '.escapeshellarg($tar).' backup/versions.xml', $o, $rc);
    $i5Versions = ($rc == 0) ? backup_restore_tar_member($tar, 'backup/versions.xml') : '';
    check(strpos($i5Versions, 'id="'.$OLD_PBX.'" ver="2.12.0"') !== FALSE,
        'the Issabel 5 manifest is read from the backup tar');
    check(backup_restore_needs_migration($i5Versions, '2.12') === FALSE,
        'SIS-034: an Issabel 5 backup (old PBX id 2.12.0) on PBX 2.12 is offered with Restore, not with the migration');
    check(backup_restore_needs_migration($versions($OLD_PBX, '2.11.6'), '2.12') === TRUE,
        'an Issabel 4 backup (old PBX id 2.11) still gets the migration');

    // comportamiento previo, sin cambio
    check(backup_restore_needs_migration($versions('tlaniapbx', '2.12.3'), '2.12') === FALSE,
        'a Tlania backup with the same major.minor PBX version is restorable');
    check(backup_restore_needs_migration($versions('tlaniapbx', '2.11.0'), '2.12') === TRUE,
        'a Tlania backup with another PBX version gets the migration');
    check(backup_restore_needs_migration('<versions><program id="asterisk" ver="18" rel="1"/></versions>', '2.12') === TRUE,
        'a manifest without a PBX program gets the migration');
    check(backup_restore_needs_migration('', '2.12') === FALSE
        && backup_restore_needs_migration('not xml', '2.12') === FALSE
        && backup_restore_needs_migration('<versions/>', '2.12') === FALSE,
        'a backup without a readable manifest or without programs is restorable');
}
$indexSrc = file_get_contents("$BR/index.php");
check(substr_count($indexSrc, 'backup_restore_needs_migration($versions, $tlaniaPBX_current_version)') === 1,
    'SIS-034: the backup list classifies each backup with backup_restore_needs_migration()');

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
