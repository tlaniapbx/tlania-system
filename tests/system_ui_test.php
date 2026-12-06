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
 * Pantallas del menú Sistema que no seguían el tema de Tlania:
 *  - SIS-004: el resultado de Ping/Tracepath (modules/ping/generate.php, dentro de un marco) es un
 *    documento con los colores del tema elegido en Tlania (oscuro o claro), no los del sistema operativo.
 *  - SIS-005: la pantalla Apagar muestra las opciones como tarjetas del tema y el botón después de ellas,
 *    con los mismos nombres de campo que lee index.php.
 *  - SIS-010: «Último acceso» lleva acento; sin SimplePie (instalación nueva) el applet de noticias no
 *    muestra un aviso de error sino el enlace a las versiones publicadas.
 *
 * Ejecución: php tests/system_ui_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$fails = 0;

function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
}

/* SIS-004 */
$PING = "$REPO/modules/ping";
require_once "$PING/libs/pingCommand.php";
$head = function_exists('ping_result_head') ? ping_result_head() : '';
ok(strpos($head, '<!DOCTYPE html>') === 0 && strpos($head, '<meta charset="utf-8">') !== FALSE,
    'SIS-004: the ping result is a full UTF-8 HTML document');
/* el marco sigue el tema elegido en Tlania (data-tlania-theme de la página o la preferencia guardada),
   no la preferencia del sistema operativo: sin <meta name="color-scheme"> ni fondo transparente */
ok(strpos($head, 'name="color-scheme"') === FALSE && strpos($head, 'transparent') === FALSE,
    'SIS-004: the ping result does not follow the operating system color preference');
ok(strpos($head, "parent.document.documentElement.getAttribute('data-tlania-theme')") !== FALSE
        && strpos($head, "localStorage.getItem('tlania-theme')") !== FALSE,
    'SIS-004: the ping result reads the theme selected in Tlania');
function sis004_rule($css, $sel)
{
    $q = preg_quote($sel, '/');
    if (!preg_match('/(?:^|\})\s*'.$q.'\s*\{([^}]*)\}/', $css, $m)) return array();
    $r = array();
    foreach (array('color-scheme', 'background', 'color') as $p) {
        if (preg_match('/(?:^|;)\s*'.$p.'\s*:\s*([^;]+)/', $m[1], $v)) $r[$p] = trim($v[1]);
    }
    return $r;
}
function sis004_lum($hex)
{
    $l = array();
    foreach (str_split(ltrim($hex, '#'), 2) as $c) {
        $c = hexdec($c) / 255;
        $l[] = $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
    }
    return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
}
function sis004_contrast($a, $b)
{
    $x = sis004_lum($a); $y = sis004_lum($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}
$css = preg_match('/<style>(.*)<\/style>/s', $head, $mm) ? $mm[1] : '';
foreach (array('dark' => 'html', 'light' => 'html[data-tlania-theme="light"]') as $mode => $sel) {
    $r = sis004_rule($css, $sel);
    $okColors = isset($r['background'], $r['color'])
        && preg_match('/^#[0-9a-f]{6}$/i', $r['background']) && preg_match('/^#[0-9a-f]{6}$/i', $r['color']);
    ok($okColors && ($r['color-scheme'] ?? '') === $mode && sis004_contrast($r['background'], $r['color']) >= 7,
        "SIS-004: in the $mode theme the ping result has its own opaque background and readable text");
}
ok(sis004_lum(sis004_rule($css, 'html')['background'] ?? '#ffffff') < 0.1,
    'SIS-004: without the theme script the ping result keeps the default dark theme of Tlania');
ok(function_exists('ping_result_tail') && ping_result_tail() === "</body>\n</html>\n", 'SIS-004: the ping result document is closed');
$gen = file_get_contents("$PING/generate.php");
$posHead = strpos($gen, 'echo ping_result_head();');
ok($posHead !== FALSE && $posHead < strpos($gen, 'ping_build_command(') && $posHead > strpos($gen, "die('Unauthorized')"),
    'SIS-004: generate.php opens the document after the access check and before any output');
ok(substr_count($gen, 'echo ping_result_tail();') == 3, 'SIS-004: generate.php closes the document on every exit path');
ok(ping_build_command('ping', '8.8.8.8') === array('/usr/bin/ping', '-c', '4', '--', '8.8.8.8')
        && is_null(ping_build_command('ping', 'a;b')),
    'previous behavior: the ping command is still built and validated as before');

/* SIS-005 */
$SD = "$REPO/modules/shutdown/themes/default";
$tpl = file_get_contents("$SD/shutdown.tpl");
ok(strpos($tpl, 'class="tabForm"') === FALSE, 'SIS-005: the shutdown page no longer uses the legacy light table');
$posOpt = strpos($tpl, 'name="shutdown_mode" value="1"');
$posBtn = strpos($tpl, 'name="submit_accept"');
ok($posOpt !== FALSE && $posBtn !== FALSE && $posBtn > strpos($tpl, 'name="shutdown_mode" value="2" checked'),
    'SIS-005: the options come first and the button after them; reboot is still the default');
ok(substr_count($tpl, '<label class="shutdown-option">') == 2, 'SIS-005: each option is a clickable label');
ok(strpos($tpl, "onClick=\"return confirmSubmit('{\$CONFIRM_CONTINUE}')\"") !== FALSE,
    'previous behavior: the button still asks for confirmation');
$css = is_file("$SD/css/style.css") ? file_get_contents("$SD/css/style.css") : '';
ok(preg_match('/\.shutdown-option input\[type=radio\]\s*\{[^}]*width:\s*18px[^}]*accent-color:\s*var\(--tl-royal/s', $css) === 1,
    'SIS-005: the radio buttons have a visible size and the theme accent color');
ok(preg_match('/\.shutdown-option\s*\{[^}]*background:\s*var\(--tl-surface-raised/s', $css) === 1,
    'SIS-005: the options use the theme surface instead of a light table');
// La línea siguiente busca la etiqueta de licencia como texto; REUSE no debe leerla como etiqueta del archivo.
// REUSE-IgnoreStart
ok(strpos($css, 'SPDX-License-Identifier: GPL-2.0-or-later') !== FALSE, 'SIS-005: the new stylesheet carries the license header');
// REUSE-IgnoreEnd

/* SIS-010: acento */
$DASH = "$REPO/modules/dashboard";
$arrLangModule = array();
include "$DASH/applets/SystemResources/lang/es.lang";
ok($arrLangModule['Last login: %s from %s'] === 'Último acceso: %s desde %s', 'SIS-010: "Último acceso" has its accent');

/* SIS-010: applet de noticias sin SimplePie */
$TMP = rtrim(sys_get_temp_dir(), '/').'/system-ui-test.'.bin2hex(random_bytes(6));
mkdir($TMP, 0700);
register_shutdown_function(function () use ($TMP) { @rmdir($TMP); });
set_include_path($TMP);    // php-simplepie no se encuentra: instalación nueva
function _tr($s) { return $s; }
class Services_JSON { function encode($x) { return json_encode($x); } }
class paloDB { function __construct($dsn) {} }
class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return 'fetched:'.basename($t); }
}
$GLOBALS['fakeSettings'] = array();
function get_key_settings($db, $k) { return isset($GLOBALS['fakeSettings'][$k]) ? $GLOBALS['fakeSettings'][$k] : ''; }
function set_key_settings($db, $k, $v) { $GLOBALS['fakeSettings'][$k] = $v; return TRUE; }
$arrConf = array('tlania_dsn' => array('settings' => 'sqlite3:///dev/null'));
$_SERVER['SCRIPT_FILENAME'] = "$TMP/index.php";
require_once "$DASH/applets/News/index.php";
ok(!class_exists('SimplePie', FALSE), 'SIS-010: the test runs without SimplePie');

function news_nosp($channel)
{
    $GLOBALS['fakeSettings'] = array('tlania_news_channel' => $channel);
    $sm = new FakeSmarty();
    $r = json_decode(@(new Applet_News())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
    return array($r, $sm);
}
list($r, $sm) = news_nosp('');
ok($r['status'] === 'success' && $r['html'] === 'fetched:rssfeed.tpl' && $sm->vars['NEWS_LIST'] === array(),
    'SIS-010: without SimplePie the news applet renders instead of an error ('.json_encode($r).')');
ok($sm->vars['NO_NEWS'] === 'See the published Tlania releases'
        && $sm->vars['NEWS_LINK'] === 'https://github.com/tlaniapbx/tlania-distro/releases',
    'SIS-010: without SimplePie the applet links to the published releases');
list($r, $sm) = news_nosp('https://example.org/feed.xml');
ok($r['status'] === 'success' && $sm->vars['NEWS_LINK'] === 'https://example.org/feed.xml',
    'SIS-010: without SimplePie an administrator feed is linked as is');
list($r, $sm) = news_nosp('off');
ok($r['status'] === 'success' && $sm->vars['NO_NEWS'] === 'News feed disabled' && empty($sm->vars['NEWS_LINK']),
    'previous behavior: "off" still disables the feed');
list($r, $sm) = news_nosp('ftp://example.org/feed');
ok($r['status'] === 'error' && $r['message'] === 'Invalid news feed URL', 'previous behavior: an invalid feed URL is still an error');
foreach (array('es' => 'Consulte las versiones publicadas de Tlania', 'en' => 'See the published Tlania releases') as $lang => $text) {
    $arrLangModule = array();
    include "$DASH/applets/News/lang/$lang.lang";
    ok(isset($arrLangModule['See the published Tlania releases']) && $arrLangModule['See the published Tlania releases'] === $text,
        "SIS-010: $lang.lang translates the releases link");
}
$rss = file_get_contents("$DASH/applets/News/tpl/rssfeed.tpl");
ok(strpos($rss, '<a href="{$NEWS_LINK|escape:"html"}" target="_blank" rel="noopener">{$NO_NEWS}</a>') !== FALSE,
    'SIS-010: the template renders the link escaped');

echo $fails ? "system_ui_test: $fails failed\n" : "system_ui_test: all passed\n";
exit($fails ? 1 : 0);
