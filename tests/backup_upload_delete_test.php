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
 * Pruebas de regresión de T3-02 y T3-03 (validación del manual, capítulo 08):
 *  - T3-02: la página de respaldo rechazaba en el navegador, con «Invalid file name» en inglés, cualquier
 *    .tar cuyo nombre no tuviera fecha, aunque el servidor ya lo guarda como tlaniabackup-<fecha>-up.tar.
 *    Ahora el navegador acepta cualquier .tar y sus avisos salen del catálogo de idioma.
 *  - T3-03: «Eliminar» rechazaba un respaldo listado sin fecha (tlaniabackup-manual-01.tar). Ahora se
 *    elimina cualquier nombre de respaldo seguro dentro del directorio de respaldos, sin seguir enlaces.
 *  - B2-01: el navegador aceptaba RESPALDO.TAR (extensión sin distinguir mayúsculas), pero el servidor lo
 *    rechazaba con «Nombre de archivo de respaldo no válido». Ahora ambos aceptan .tar en cualquier
 *    combinación de mayúsculas y el servidor lo guarda como tlaniabackup-<fecha>-up.tar.
 *
 * Ejecutar: php tests/backup_upload_delete_test.php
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

$SCRATCH = sys_get_temp_dir().'/tlania-upload-delete-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);

require_once "$BR/libs/backupFiles.lib.php";

/* ------------------------------------------------------------------------ */
/* T3-03: eliminar cualquier respaldo listado                                */
/* ------------------------------------------------------------------------ */
$hasDelete = function_exists('backup_restore_delete_files');
check($hasDelete, 'T3-03: backup_restore_delete_files() exists');
if ($hasDelete) {
    $dir = "$SCRATCH/backup";
    mkdir($dir, 0700);
    file_put_contents("$SCRATCH/outside.tar", 'x');
    foreach (array('tlaniabackup-manual-01.tar', 'tlaniabackup-20261205103000-ab.tar',
                   '20170627-125546-1498578946-13.0.192.9-1829244042.tgz', 'keep.tar') as $n) {
        file_put_contents("$dir/$n", 'x');
    }
    symlink("$SCRATCH/outside.tar", "$dir/link.tar");

    check(backup_restore_delete_files($dir, array('tlaniabackup-manual-01.tar', 'tlaniabackup-20261205103000-ab.tar')) === 'ok'
        && !file_exists("$dir/tlaniabackup-manual-01.tar") && !file_exists("$dir/tlaniabackup-20261205103000-ab.tar"),
        'T3-03: an undated backup is deleted together with a dated one');
    check(backup_restore_delete_files($dir, array('20170627-125546-1498578946-13.0.192.9-1829244042.tgz')) === 'ok'
        && !file_exists("$dir/20170627-125546-1498578946-13.0.192.9-1829244042.tgz"),
        'previous behaviour: a dated FreePBX backup is still deleted');
    check(backup_restore_delete_files($dir, array()) === 'none', 'an empty selection reports nothing selected');
    foreach (array('../outside.tar', 'keep.tar/../../outside.tar', '.hidden.tar', 'evil.php', "keep.tar\0.php") as $bad) {
        check(backup_restore_delete_files($dir, array('keep.tar', $bad)) === 'invalid' && file_exists("$dir/keep.tar"),
            'a hostile name rejects the whole selection: '.addcslashes($bad, "\0"));
    }
    check(backup_restore_delete_files($dir, array('link.tar')) === 'error'
        && is_link("$dir/link.tar") && file_exists("$SCRATCH/outside.tar"),
        'a symbolic link is neither followed nor removed');
    check(backup_restore_delete_files($dir, array('missing.tar')) === 'ok',
        'previous behaviour: a name that no longer exists is not an error');
}
$indexSrc = file_get_contents("$BR/index.php");
check(strpos($indexSrc, 'backup_restore_delete_files($dir_backup, $archivos_borrar)') !== FALSE,
    'T3-03: the delete action uses backup_restore_delete_files()');

/* ------------------------------------------------------------------------ */
/* T3-02: validación de la subida en el navegador                            */
/* ------------------------------------------------------------------------ */
$MSG = array(
    'data-msg-name' => 'Select a backup file (.tar). A .tar whose name does not follow tlaniabackup-YYYYMMDDhhmmss-xx.tar is stored as tlaniabackup-<date>-up.tar',
    'data-msg-size' => 'The maximum allowed backup file size is 3 GB',
    'data-msg-confirm' => 'Do you want to upload this backup file?',
);
foreach ($MSG as $attr => $key) {
    check(preg_match('/'.preg_quote($attr, '/').'=\'"\.htmlspecialchars\(_tr\(\''.preg_quote($key, '/').'\'\)/', $indexSrc) === 1,
        "T3-02: the upload input carries $attr from the language catalog");
}
$arrLangModule = NULL;
include "$BR/lang/es.lang";
foreach ($MSG as $attr => $key) {
    check(isset($arrLangModule[$key]) && $arrLangModule[$key] !== $key && strpos($arrLangModule[$key], 'usted') === FALSE,
        "T3-02: es.lang translates «{$key}»");
}

$js = "$BR/themes/default/js/jquery3.upload.js";
$node = trim((string)shell_exec('command -v node || command -v nodejs'));
if ($node === '') {
    print "SKIP: node not found, browser upload check not executed\n";
} else {
    // Ejecuta confirm_upload() con un navegador simulado y devuelve los alert()/confirm() mostrados
    $harness = "$SCRATCH/harness.js";
    file_put_contents($harness, <<<'JS'
const fs = require('fs'), vm = require('vm');
const [src, name, size] = process.argv.slice(2);
const shown = [];
const attrs = {'data-msg-name': 'MSG-NAME', 'data-msg-size': 'MSG-SIZE', 'data-msg-confirm': 'MSG-CONFIRM'};
const ctx = {navigator: {userAgent: 'Mozilla/5.0'}, alert: m => shown.push('alert:' + m),
             window: {confirm: m => { shown.push('confirm:' + m); return false; }}, document: {}};
vm.createContext(ctx);
vm.runInContext(fs.readFileSync(src, 'utf8'), ctx);
const obj = {files: [{name: name, size: Number(size)}], getAttribute: k => attrs[k]};
ctx.obj = obj;
vm.runInContext('confirm_upload(obj)', ctx);
process.stdout.write(shown.join('|'));
JS
    );
    $run = function ($name, $size = 1024) use ($node, $harness, $js) {
        return (string)shell_exec(escapeshellarg($node).' '.escapeshellarg($harness).' '.escapeshellarg($js)
            .' '.escapeshellarg($name).' '.escapeshellarg((string)$size).' 2>&1');
    };
    check($run('tlaniabackup-manual-01.tar') === 'confirm:MSG-CONFIRM',
        'T3-02: an undated .tar reaches the translated upload confirmation');
    check($run('respaldo de la oficina.tar') === 'confirm:MSG-CONFIRM', 'T3-02: any .tar name reaches the confirmation');
    check(strpos($run('tlaniabackup-20261205103000-ab.tar'), 'confirm:') === 0,
        'previous behaviour: a dated backup name is still accepted');
    check(strpos($run('20170627-125546-1498578946-13.0.192.9-1829244042.tgz'), 'confirm:') === 0,
        'previous behaviour: a FreePBX .tgz backup is still accepted');
    check(strpos($run('20200505214940.tar.aes256'), 'confirm:') === 0, 'T3-02: a cloud .tar.aes256 that the server accepts is no longer refused');
    check($run('RESPALDO.TAR') === 'confirm:MSG-CONFIRM', 'B2-01: the browser accepts a .TAR upload, as the server now does');
    check($run('evil.php') === 'alert:MSG-NAME', 'T3-02: a non-backup file shows the translated name message');
    check(strpos($run('other.tgz'), 'alert:') === 0, 'previous behaviour: an unknown .tgz is still refused');
    check($run('big.tar', 3072 * 1024 * 1024 + 1) === 'alert:MSG-SIZE', 'T3-02: a file over 3 GB shows the translated size message');
}

/* ------------------------------------------------------------------------ */
/* B2-01: el servidor acepta la extensión .tar sin distinguir mayúsculas     */
/* ------------------------------------------------------------------------ */
$ts = mktime(1, 2, 3, 4, 5, 2026);
$generated = 'tlaniabackup-20260405010203-up.tar';
check(backup_restore_upload_target_name('RESPALDO.TAR', $ts) === $generated,
    'B2-01: an upload ending in .TAR is stored as tlaniabackup-<YmdHis>-up.tar');
check(backup_restore_upload_target_name('respaldo.Tar', $ts) === $generated,
    'B2-01: an upload ending in .Tar is stored as tlaniabackup-<YmdHis>-up.tar');
check(backup_restore_upload_target_name('../../x;id.TAR', $ts) === $generated,
    'B2-01: a hostile .TAR upload name gets the generated name');
check(backup_restore_upload_target_name('TLANIABACKUP-20240101010101-AB.TAR', $ts) === $generated,
    'B2-01: an upper-case dated name is stored with the generated lower-case .tar name');
check(backup_restore_upload_target_name('my backup.tar', $ts) === $generated,
    'previous behaviour: a plain .tar upload is still stored as tlaniabackup-<YmdHis>-up.tar');
check(backup_restore_upload_target_name('tlaniabackup-20240101010101-ab.tar', $ts) === 'tlaniabackup-20240101010101-ab.tar',
    'previous behaviour: a dated .tar upload keeps its name');
check(backup_restore_upload_target_name('../../x;id.tar', $ts) === $generated,
    'previous behaviour: a hostile .tar upload name gets the generated name');
foreach (array('evil.php', 'evil.TAR.php', 'other.TGZ', 'x.tarx', '..', '../.TAR') as $bad) {
    check(backup_restore_upload_target_name($bad, $ts) === FALSE,
        "previous behaviour: a non-tar upload ($bad) is still refused");
}

rm_tree($SCRATCH);
if ($failures > 0) {
    print "FAIL: $failures check(s)\n";
    exit(1);
}
print "PASS: all checks\n";
