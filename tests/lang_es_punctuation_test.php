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
 * Signos de exclamación e interrogación en español (QA beta1, NEW-04): en cada es.lang del repositorio,
 * toda frase que termina en «!» o «?» debe abrir con «¡» o «¿» («Respaldo Completado!» →
 * «¡Respaldo completado!»). No cuentan los signos que no cierran una frase: los de las direcciones web,
 * las marcas de formato como «[!]» y los que van entre símbolos (por ejemplo la lista «.&-@=_!<>»).
 *
 * Uso: php tests/lang_es_punctuation_test.php   (termina con 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);

$top = dirname(__DIR__);
$fails = 0; $files = 0;

/* clave => texto de un catálogo PHP ($arrLang, $arrLangModule o $arrLangMenu) */
function catalog($file)
{
    $arrLang = $arrLangModule = $arrLangMenu = NULL;
    unset($GLOBALS['arrLang'], $GLOBALS['arrLangModule'], $GLOBALS['arrLangMenu']);
    include $file;
    $out = array();
    foreach (array($arrLang, $arrLangModule, $arrLangMenu, $GLOBALS['arrLang'] ?? NULL,
                   $GLOBALS['arrLangModule'] ?? NULL, $GLOBALS['arrLangMenu'] ?? NULL) as $a) {
        if (is_array($a)) $out = $a + $out;
    }
    unset($GLOBALS['arrLang'], $GLOBALS['arrLangModule'], $GLOBALS['arrLangMenu']);
    return $out;
}

/* Cantidad de «!» o «?» que cierran una frase: después de una letra, cifra o paréntesis */
function closing($text, $mark)
{
    $plain = strip_tags(html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
    $text = preg_replace('#https?://\S+|\[/?!\]#u', '', $plain) ?? $plain;
    return preg_match_all('/[\p{L}\p{N})»"\']'.preg_quote($mark, '/').'/u', $text);
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($top, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $path = $f->getPathname();
    $rel = substr($path, strlen($top) + 1);
    if ($f->getFilename() !== 'es.lang' || preg_match('#^(\.git|\.claude|debian/tlania-[^/]+|tests|ci-out)/#', $rel)) continue;
    $files++;
    foreach (catalog($path) as $key => $text) {
        if (!is_string($text)) continue;
        foreach (array('!' => '¡', '?' => '¿') as $close => $open) {
            if (closing($text, $close) > substr_count($text, $open)) {
                echo "FAIL: $rel: \"$key\" => \"$text\" lacks «{$open}»\n";
                $fails++;
            }
        }
    }
}
if ($files == 0) { echo "FAIL: no es.lang found\n"; $fails++; }

echo $fails ? "lang_es_punctuation_test: $fails failed\n" : "lang_es_punctuation_test: all passed ($files catalogs)\n";
exit($fails ? 1 : 0);
