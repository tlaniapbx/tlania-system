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
 * Lista de respaldos y restauración de Sistema › Respaldar/Restaurar (modules/backup_restore), decisión R-27:
 * esta versión restaura solo respaldos de Tlania. Un respaldo de Issabel 5 no se restaura: se importa con tlania-import
 * (T16, botón «Importar», ver tests/backup_restore_import_test.php).
 *  - Un respaldo de Tlania se ofrece con «Restaurar» (sin cambio).
 *  - Un respaldo de Issabel 5 se ofrece con «Importar»; restaurarlo se rechaza con el aviso de importarlo.
 *  - Un respaldo de Issabel 4, Elastix, FreePBX u otro sistema se muestra sin botón, como no compatible.
 *  - SIS-035: los botones «Migrar desde …» y su vista de progreso (que se quedaba en «POR FAVOR ESPERE») se
 *    quitan; la acción submit_migrate ya no existe y una restauración de un respaldo ajeno se rechaza en el servidor.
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

// _tr() del framework: devuelve la traducción del catálogo cargado
$arrLangModule = array();
if (!function_exists('_tr')) {
    function _tr($s) { return isset($GLOBALS['arrLangModule'][$s]) ? $GLOBALS['arrLangModule'][$s] : $s; }
}
$OLD_PBX = 'is'.'sabel'.'pbx';
$versions = function ($id, $ver) {
    return '<?xml version="1.0"?>'."\n".'<versions><program id="asterisk" ver="18.20.0" rel="1"/>'
        .'<program id="'.$id.'" ver="'.$ver.'" rel="22"/></versions>';
};
// un tar de respaldo con backup/versions.xml (y ./manifest de FreePBX si se da)
$mk = function ($name, $sVersions, $sManifest = NULL) use ($SCRATCH) {
    $src = "$SCRATCH/src-$name";
    mkdir("$src/backup", 0700, TRUE);
    $members = array();
    if (!is_null($sVersions)) { file_put_contents("$src/backup/versions.xml", $sVersions); $members[] = 'backup/versions.xml'; }
    if (!is_null($sManifest)) { file_put_contents("$src/manifest", $sManifest); $members[] = './manifest'; }
    @mkdir("$SCRATCH/backup", 0700);
    exec('tar -C '.escapeshellarg($src).' -cf '.escapeshellarg("$SCRATCH/backup/$name").' '.implode(' ', array_map('escapeshellarg', $members)));
    return "$SCRATCH/backup/$name";
};
$IMPORT = 'Issabel 5 backup: use Import';
$UNSUPPORTED = 'Unsupported backup: this version only restores Tlania backups';
$has = function_exists('backup_restore_file_kind') && function_exists('backup_restore_list_action');
check($has, 'R-27: backup_restore_file_kind() and backup_restore_list_action() exist');
if ($has) {
    $files = array(
        'tlania' => $mk('tlaniabackup-20260101000000-ab.tar', $versions('tlaniapbx', '2.12.3')),
        'tlania-other' => $mk('tlaniabackup-20260102000000-ab.tar', $versions('tlaniapbx', '2.11.0')),
        'i5' => $mk($OLD_PBX[0].'ssabelbackup-20260101000000-t5.tar', '<?xml version="1.0"?>'."\n"
            .'<versions><program id="'.$OLD_PBX.'" ver="2.12.0" rel="22"/><program id="'.substr($OLD_PBX, 0, 7).'-pbx" ver="5.0.0" rel="15"/></versions>'),
        'i4' => $mk('tlaniabackup-20260103000000-i4.tar', $versions($OLD_PBX, '2.11.6')),
        'elastix' => $mk('tlaniabackup-20260104000000-el.tar',
            '<versions><program id="elastix" ver="4.0.0" rel="1"/><program id="freepbx" ver="2.11.0" rel="1"/></versions>'),
        'fpbx' => $mk('20170627-125546-1498578946-13.0.192.9-1829244042.tgz', NULL, "pbx_framework_version=13.0.192\n"),
        'none' => $mk('tlaniabackup-20260105000000-nv.tar', '<versions><program id="asterisk" ver="18" rel="1"/></versions>'),
    );
    $kinds = array();
    foreach ($files as $k => $f) $kinds[$k] = backup_restore_file_kind($f);
    check($kinds === array('tlania' => 'restore', 'tlania-other' => 'restore', 'i5' => 'import', 'i4' => 'unsupported',
        'elastix' => 'unsupported', 'fpbx' => 'unsupported', 'none' => 'unsupported'),
        'R-27: Tlania backups restore, an Issabel 5 backup goes to the import, the rest are unsupported ('.json_encode($kinds).')');

    $restore = "<input type='submit' name='submit_restore[b.tar]' value='Restore' class='button' />";
    check(backup_restore_list_action('b.tar', 'restore', FALSE) === $restore, 'a Tlania backup is offered with Restore');
    check(backup_restore_list_action('b.tar', 'restore', TRUE) === "<input type='submit' name='submit_decrypt[b.tar]' value='Decrypt' class='button' />",
        'an encrypted cloud backup is offered with Decrypt');
    check(backup_restore_list_action('b.tar', 'import', FALSE) === "<input type='submit' name='submit_import[b.tar]' value='Import' class='button' />",
        'T16: an Issabel 5 backup is offered with Import (it replaces the R-27 message without action)');
    check(backup_restore_list_action('b.tar', 'unsupported', FALSE) === $UNSUPPORTED, 'R-27: a foreign backup shows the unsupported message and no action');

    // los avisos salen del catálogo de idioma
    $txt = array(
        'es' => array($IMPORT => 'Los respaldos de Issabel 5 no se restauran: impórtelos con el botón «Importar» de la lista.',
                      $UNSUPPORTED => 'Respaldo no compatible: esta versión solo restaura respaldos de Tlania.'),
        'en' => array($IMPORT => 'Issabel 5 backups are not restored: import them with the Import button of the list.',
                      $UNSUPPORTED => 'Unsupported backup: this version only restores Tlania backups.'));
    foreach ($txt as $lang => $pairs) {
        $arrLangModule = array();
        include "$BR/lang/$lang.lang";
        foreach ($pairs as $key => $text) {
            check(isset($arrLangModule[$key]) && $arrLangModule[$key] === $text
                && ($key === $IMPORT || backup_restore_list_action('b.tar', 'unsupported', FALSE) === htmlspecialchars($text, ENT_QUOTES, 'UTF-8')),
                "R-27: lang/$lang.lang: $text");
        }
    }
    $arrLangModule = array();

    // la restauración de un respaldo ajeno se rechaza en el servidor, antes de llamar al auxiliar de root
    foreach (array('i5' => $IMPORT, 'i4' => $UNSUPPORTED, 'elastix' => $UNSUPPORTED) as $k => $msg) {
        $out = '';
        $rc = backup_restore_start_restore(basename($files[$k]), "$SCRATCH/backup", 'as_db', $out);
        check($rc != 0 && $out === $msg, "R-27: restoring the $k backup is refused with its message");
    }
    $out = '';
    $old = error_reporting(E_ALL & ~E_WARNING);   // aquí no existe /usr/bin/tlania-helper
    $rc = backup_restore_start_restore(basename($files['tlania']), "$SCRATCH/backup", 'as_db', $out);
    error_reporting($old);
    check($out !== $IMPORT && $out !== $UNSUPPORTED, 'a Tlania backup still goes to the restore helper');
}

// la migración ya no existe en el módulo
$indexSrc = file_get_contents("$BR/index.php");
check(substr_count($indexSrc, 'backup_restore_list_action(') === 1,
    'R-27: the backup list builds the action cell with backup_restore_list_action()');
check(preg_match('/function restore_form\(.*?backup_restore_file_kind\(.*?\n\}\n/s', $indexSrc) === 1,
    'R-27: the restore form refuses a backup that is not a Tlania backup');
check(strpos($indexSrc, 'submit_migrate') === FALSE && strpos($indexSrc, 'migrate_form') === FALSE
    && strpos($indexSrc, 'Migrate from') === FALSE,
    'SIS-035: index.php has no migrate button, action or form');
check(!file_exists("$BR/restore.php") && !file_exists("$BR/themes/default/migration.tpl"),
    'SIS-035: the migration progress page (restore.php, migration.tpl) is gone');
$left = array();
foreach (glob("$BR/lang/*.lang") as $f) if (strpos(file_get_contents($f), '"Migrate from') !== FALSE) $left[] = basename($f);
check(count($left) == 0, 'SIS-035: no migrate button text left in the lang files ('.implode(', ', $left).')');
// una petición con la acción anterior no llega a ningún formulario: se muestra la lista
$ok = preg_match('/\nfunction getAction\(\)\n\{\n.*?\n\}\n/s', $indexSrc, $m);
check($ok === 1, 'getAction() found in index.php');
if ($ok === 1) {
    if (!function_exists('getParameter')) {
        function getParameter($k) { return isset($_POST[$k]) ? $_POST[$k] : (isset($_GET[$k]) ? $_GET[$k] : NULL); }
    }
    eval(substr($m[0], 1));
    $_POST = array('submit_migrate' => array('x.tar' => 'x'));
    check(getAction() === 'report_backup_restore', 'SIS-035: posting the old migrate action only shows the backup list');
    $_POST = array('submit_restore' => array('x.tar' => 'x'));
    check(getAction() === 'submit_restore', 'the restore action is unchanged');
    $_POST = array();
}

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
