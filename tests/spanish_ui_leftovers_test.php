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
 * Textos de la interfaz que seguían en inglés con el idioma español:
 *  - el botón «Trace» de Ping y Tracepath (modules/ping/lang/es.lang lo dejaba igual);
 *  - el botón «Save» del span en el Detector de Hardware (literal en listPorts.tpl, sin _tr);
 *  - las entradas de menú «Dashboard» y «Ping & Tracepath», que index.php traduce con el
 *    catálogo del framework y los archivos modules/<módulo>/langmenu/<idioma>.lang.
 * Cada entrada del menu.xml de este repositorio debe tener una traducción distinta de la clave en un
 * langmenu/es.lang propio o en el catálogo del framework (clon hermano ../tlania-framework o
 * /var/www/html/lang/es.lang); sin catálogo del framework, lo que falte aquí se reporta como SKIP.
 * El inglés no cambia: ningún langmenu/en.lang ni lang/en.lang tocado altera su texto.
 *
 * Uso: php tests/spanish_ui_leftovers_test.php   (termina con 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);

$top = dirname(__DIR__);
$fails = 0; $skips = 0;
function check($name, $ok, $detail = '')
{
    global $fails;
    echo ($ok ? 'ok' : 'FAIL').": $name".($ok || $detail === '' ? '' : " -- $detail")."\n";
    if (!$ok) $fails++;
}

/* clave => texto de un catálogo PHP ($arrLang, $arrLangModule o $arrLangMenu) */
function catalog($file)
{
    if (!is_file($file)) return NULL;
    unset($GLOBALS['arrLang'], $GLOBALS['arrLangModule'], $GLOBALS['arrLangMenu']);
    $arrLang = $arrLangModule = $arrLangMenu = NULL;
    include $file;
    $out = array();
    foreach (array($GLOBALS['arrLang'] ?? NULL, $GLOBALS['arrLangModule'] ?? NULL, $GLOBALS['arrLangMenu'] ?? NULL,
                   $arrLang, $arrLangModule, $arrLangMenu) as $a) {
        if (is_array($a)) $out = $a + $out;
    }
    unset($GLOBALS['arrLang'], $GLOBALS['arrLangModule'], $GLOBALS['arrLangMenu']);
    return $out;
}

function translated($catalog, $key)
{
    return is_array($catalog) && isset($catalog[$key]) && trim($catalog[$key]) !== '' && $catalog[$key] !== $key;
}

// botón «Trace» de Ping y Tracepath
$ping_es = catalog("$top/modules/ping/lang/es.lang");
$ping_en = catalog("$top/modules/ping/lang/en.lang");
check('ping es.lang translates Trace', translated($ping_es, 'Trace'), 'Trace => '.var_export($ping_es['Trace'] ?? NULL, TRUE));
check('ping en.lang keeps Trace in English', ($ping_en['Trace'] ?? NULL) === 'Trace');

// botón «Save» del span en el Detector de Hardware
$tpl = file_get_contents("$top/modules/hardware_detector/themes/default/listPorts.tpl");
check('hardware_detector listPorts.tpl has no literal Save button', !preg_match('/value\s*=\s*["\']Save["\']/', $tpl));
check('hardware_detector listPorts.tpl uses the translated SAVE label',
      preg_match('/value\s*=\s*["\']\{\$SAVE\}["\'][^>]*saveSpanConfiguration/', $tpl) === 1);
check('hardware_detector index.php assigns SAVE through _tr',
      strpos(file_get_contents("$top/modules/hardware_detector/index.php"), '$smarty->assign("SAVE", _tr("Save"));') !== FALSE);

// entradas de menú: langmenu/es.lang propios más el catálogo del framework
$menu_es = array();
foreach (glob("$top/modules/*/langmenu/es.lang") as $f) $menu_es = catalog($f) + $menu_es;
$fw = NULL;
$common = trim((string)shell_exec('git -C '.escapeshellarg($top).' rev-parse --path-format=absolute --git-common-dir 2>/dev/null'));
foreach (array("$top/../tlania-framework", ($common !== '' ? dirname($common).'/../tlania-framework' : ''), '/var/www/html') as $base) {
    if ($base === '') continue;
    foreach (array("$base/framework/html/lang/es.lang", "$base/lang/es.lang") as $f) {
        if ($fw === NULL && is_file($f)) $fw = catalog($f);
    }
}

$xml = simplexml_load_file("$top/menu.xml");
$own = array('Dashboard', 'Ping & Tracepath');   // traducidas por los langmenu de este repositorio
foreach ($xml->xpath("//menuitem") as $item) {
    $desc = (string)$item['desc'];
    if (translated($menu_es, $desc)) {
        check("menu entry '$desc' is translated", TRUE);
    } elseif (in_array($desc, $own, TRUE)) {
        check("menu entry '$desc' is translated by a langmenu/es.lang of this repository", FALSE);
    } elseif ($fw === NULL) {
        echo "SKIP: menu entry '$desc' (framework catalog not found)\n"; $skips++;
    } else {
        check("menu entry '$desc' is translated", translated($fw, $desc), 'missing from the framework catalog');
    }
}
foreach (glob("$top/modules/*/langmenu/en.lang") as $f) {
    foreach (catalog($f) as $k => $v) check("English langmenu keeps '$k'", $k === $v);
}

echo $fails ? "$fails FAIL ($skips SKIP)\n" : "PASS ($skips SKIP)\n";
exit($fails ? 1 : 0);
