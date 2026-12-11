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
 * A-14 (recorrido alpha.6): en Fecha/Hora el campo «Nueva Fecha» mostraba el mes en inglés («09 Dec 2026»),
 * mientras que Vacaciones muestra «09 dic 2026». El campo era un datepicker propio del módulo; ahora es el campo
 * DATE de paloForm, el mismo de Vacaciones, que muestra el mes en el idioma activo y sigue enviando la
 * abreviatura inglesa («09 Dec 2026») que lee translateDate().
 *
 * Usa paloForm real del framework (clon hermano ../tlania-framework o /var/www/html) con su catálogo es.lang.
 *
 * Ejecución: php tests/time_config_date_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$TC = "$REPO/modules/time_config";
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
    if ($d !== '' && is_file("$d/libs/paloSantoForm.class.php") && is_file("$d/lang/es.lang")) { $FW = $d; break; }
}
if (is_null($FW)) {
    echo "FAIL: paloSantoForm.class.php not found (sibling ../tlania-framework or /var/www/html)\n";
    exit(1);
}
set_include_path($FW.PATH_SEPARATOR.get_include_path());

require_once "libs/misc.lib.php";
require_once "libs/paloSantoForm.class.php";
require "$TC/index.php";

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return ''; }
}

function renderDate($lang)
{
    global $FW, $arrLang;
    $arrLang = array();
    if ($lang == 'es') include "$FW/lang/es.lang";
    $smarty = new FakeSmarty();
    $fields = function_exists('time_config_form_fields') ? time_config_form_fields() : array();
    $oForm = new paloForm($smarty, $fields);
    $oForm->fetchForm('/dev/null', 'Date and Time Configuration', array('date' => '09 Dec 2026'));
    return isset($smarty->vars['date']['INPUT']) ? $smarty->vars['date']['INPUT'] : '';
}

/* A-14: en español el campo muestra «09 dic 2026» y envía «09 Dec 2026» */
$html = renderDate('es');
ok(preg_match('/<input type="text" value="09 dic 2026"/', $html) === 1,
    'A-14: the New Date field shows the month in Spanish (09 dic 2026)');
ok(preg_match('/<input type="hidden" name="date" value="09 Dec 2026" data-tlania-date="1"/', $html) === 1,
    'A-14: the field still posts the English month that translateDate() reads');
ok(translateDate('09 Dec 2026') === '2026-12-09', 'previous behavior: translateDate() reads the posted value');

/* en inglés el campo queda como antes */
$html = renderDate('en');
ok(preg_match('/<input type="text" name="date" value="09 Dec 2026"/', $html) === 1,
    'previous behavior: in English the field shows and posts 09 Dec 2026');

/* el módulo ya no crea su propio datepicker en inglés y sigue marcando el cambio de fecha */
$tpl = file_get_contents("$TC/themes/default/time.tpl");
$js = file_get_contents("$TC/themes/default/js/javascript.js");
ok(strpos($tpl, 'id="datepicker"') === FALSE && strpos($tpl, '{$date.INPUT}') !== FALSE,
    'A-14: the template uses the paloForm DATE field');
ok(strpos($js, '.datepicker(') === FALSE, 'A-14: the module script does not create a second datepicker');
ok(preg_match('/\$\("input\[name=\'date\'\], select\[name\^=\'ServerDate_\'\]"\)\.on\(\'change\'/', $js) === 1,
    'previous behavior: changing the date still marks the clock to be set');

echo $fails ? "time_config_date_test: $fails failed\n" : "time_config_date_test: all passed\n";
exit($fails ? 1 : 0);
