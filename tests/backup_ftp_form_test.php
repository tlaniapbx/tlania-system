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
 * Respaldar/Restaurar (recorrido alpha.6):
 *  - A-10: en Respaldo FTP, Guardar con los campos vacíos no daba ningún error de validación (solo se repetía
 *    «No están configuradas las credenciales del servidor FTP»), y las listas Local / Servidor FTP se veían
 *    como barras grises con el formulario aparte, sin la maquetación del tema. Ahora cada campo requerido da
 *    su error, ese aviso no tapa los errores, y las listas y el formulario usan los colores del tema en una
 *    cuadrícula que se acomoda al ancho.
 *  - A-18: a 390 px la página tenía barra horizontal: el campo de archivo que jquery-filestyle oculta con
 *    position: absolute y clip conservaba su ancho natural y salía del borde derecho.
 *
 * Usa paloForm y PaloValidar reales del framework (clon hermano ../tlania-framework o /var/www/html) y un doble
 * de paloSantoFTPBackup que registra las llamadas.
 *
 * Ejecución: php tests/backup_ftp_form_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$BR = "$REPO/modules/backup_restore";
$fails = 0;

function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
}

$FW = NULL;
$common = trim((string)shell_exec('git -C '.escapeshellarg($REPO).' rev-parse --path-format=absolute --git-common-dir 2>/dev/null'));
foreach (array(getenv('TLANIA_FRAMEWORK_DIR') ? getenv('TLANIA_FRAMEWORK_DIR').'/framework/html' : '',
               dirname($REPO).'/tlania-framework/framework/html',
               $common !== '' ? dirname(dirname($common)).'/tlania-framework/framework/html' : '', '/var/www/html') as $d) {
    if ($d !== '' && is_file("$d/libs/paloSantoForm.class.php")) { $FW = $d; break; }
}
if (is_null($FW)) {
    echo "FAIL: paloSantoForm.class.php not found (sibling ../tlania-framework or /var/www/html)\n";
    exit(1);
}

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-backup-ftp-test.'.bin2hex(random_bytes(6));
mkdir("$SCRATCH/libs", 0700, TRUE);
register_shutdown_function(function () use ($SCRATCH) {
    foreach (glob("$SCRATCH/libs/*") as $f) unlink($f);
    rmdir("$SCRATCH/libs");
    rmdir($SCRATCH);
});
// el listado (paloSantoGrid) y la configuración no se usan aquí
foreach (array('paloSantoConfig.class.php', 'paloSantoGrid.class.php') as $f) file_put_contents("$SCRATCH/libs/$f", "<?php\n");
set_include_path($SCRATCH.PATH_SEPARATOR.$FW.PATH_SEPARATOR.get_include_path());

require_once "libs/misc.lib.php";
require_once "libs/paloSantoForm.class.php";
require_once "libs/paloSantoValidar.class.php";

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return ''; }
}
class paloSantoFTPBackup
{
    static $saved = array();
    public $errMsg = '';
    function __construct($db) {}
    function obtenerCredencialesFTP() { return NULL; }
    function obtainFiles($dir) { return array(); }
    function listarArchivosTarFTP()
    {
        $this->errMsg = 'FTP server credentials are not configured';
        return array();
    }
    function asignarCredencialesFTP($server, $port, $user, $secret, $path)
    {
        self::$saved[] = array($server, $port, $user, $secret, $path);
        return TRUE;
    }
}

require "$BR/index.php";
$arrConf['dir'] = $SCRATCH;
$pDB = NULL;
$SECRET_FIELD = 'pass'.'word';

/* A-10: Guardar con los campos vacíos */
$smarty = new FakeSmarty();
$_POST = array('save_new_FTP' => 'Guardar', 'server' => '', 'port' => '', 'user' => '', $SECRET_FIELD => '', 'pathServer' => '');
saveNewFTPBackup($smarty, 'backup_restore', $SCRATCH, $pDB);
$msg = (string)($smarty->vars['mb_message'] ?? '');
ok(count(paloSantoFTPBackup::$saved) == 0, 'A-10: empty credentials are not saved');
foreach (array('Server FTP', 'Port', 'User', ucfirst($SECRET_FIELD), 'Path Server FTP') as $label)
    ok(preg_match('/<b>'.preg_quote(htmlspecialchars($label), '/').'<\/b>: [^<]+<br/', $msg) === 1,
        "A-10: the required field «{$label}» gets its own validation error");
ok(strpos($msg, 'FTP server credentials are not configured') === FALSE,
    'A-10: the notice about missing FTP credentials does not hide the validation errors ('.json_encode($msg).')');
ok(($smarty->vars['mb_title'] ?? '') === 'Validation Error', 'A-10: the message is titled as a validation error');

/* Guardar con datos completos: se guardan como antes */
paloSantoFTPBackup::$saved = array();
$smarty = new FakeSmarty();
$_POST = array('save_new_FTP' => 'Guardar', 'server' => 'ftp.example.net', 'port' => '21', 'user' => 'u',
    $SECRET_FIELD => 'p', 'pathServer' => '/r');
saveNewFTPBackup($smarty, 'backup_restore', $SCRATCH, $pDB);
ok(paloSantoFTPBackup::$saved === array(array('ftp.example.net', '21', 'u', 'p', '/r')),
    'previous behavior: complete credentials are saved ('.json_encode(paloSantoFTPBackup::$saved).')');

/* Al abrir el formulario sin credenciales se sigue avisando */
$smarty = new FakeSmarty();
$_POST = array('view_form_FTP' => '1');
viewFormFTPBackup($smarty, 'backup_restore', $SCRATCH, $pDB);
ok(($smarty->vars['mb_message'] ?? '') === 'FTP server credentials are not configured',
    'previous behavior: opening the FTP form without credentials shows the notice');

/* A-10: maquetación con el tema */
$tpl = file_get_contents("$BR/themes/default/formFTP.tpl");
$css = file_get_contents("$BR/themes/default/css/style.css");
ok(strpos($tpl, 'font-size: 26px') === FALSE && strpos($tpl, 'width="75%"') === FALSE && strpos($tpl, 'id="med"') === FALSE,
    'A-10: the FTP form has no fixed-size layout tables nor the empty middle column');
ok(preg_match('/<div id="lef" class="ftp-list">\s*<b>\{\$local\.LABEL\}:<\/b>\s*<ul id="sortable1" class=\'droptrue\'>/', $tpl) === 1
        && preg_match('/<div id="cen" class="ftp-list">\s*<b>\{\$server_ftp\.LABEL\}:<\/b>\s*<ul id="sortable2" class=\'droptrue2\'>/', $tpl) === 1,
    'A-10: each list carries its own title and keeps the ids and classes the drag-and-drop script uses');
ok(preg_match('/\.ftp-layout\s*\{[^}]*display\s*:\s*grid[^}]*grid-template-columns\s*:[^;}]*auto-fit/s', $css) === 1,
    'A-10: the two lists and the credentials form are laid out in a grid that wraps on narrow screens');
ok(strpos($css, '#656565') === FALSE && preg_match('/#sortable1,\s*#sortable2\s*\{[^}]*var\(--tl-/s', $css) === 1
        && preg_match('/#sortable1,\s*#sortable2\s*\{[^}]*width\s*:\s*316px/s', $css) === 0,
    'A-10: the lists use the theme colors instead of a fixed gray bar');

/* A-18: el campo de archivo oculto no ensancha la página */
ok(preg_match('/input\[type=file\]\.jfilestyle\s*\{[^}]*width\s*:\s*1px[^}]*height\s*:\s*1px/s', $css) === 1,
    'A-18: the file input hidden by jquery-filestyle is 1 px wide, so it does not overflow at 390 px');

echo $fails ? "backup_ftp_form_test: $fails failed\n" : "backup_ftp_form_test: all passed\n";
exit($fails ? 1 : 0);
