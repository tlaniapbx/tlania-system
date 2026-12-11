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
 * Ayuda en línea en español. El visor de ayuda del framework (help/frameRight.php) carga
 * help/<idioma>.hlp del módulo y, si no existe, help/en.hlp; con el idioma «es» el usuario debe
 * ver una ayuda completa en español. Para cada directorio help/ del repositorio se verifica:
 *   - que existe es.hlp;
 *   - que su texto visible (sin etiquetas, comentarios HTML ni marcadores Smarty) no contiene
 *     frases típicas de la ayuda en inglés ni los nombres de las marcas anteriores;
 *   - que no es un esbozo: tiene al menos la mitad de las palabras del texto de en.hlp;
 *   - que cada imagen que cita existe en images/ del módulo y no es una captura en inglés (hlp_*);
 *   - que cada imagen que cita es una captura de Tlania: REUSE.toml la atribuye a Tlania
 *     (tlaniapbx@gmail.com) y no a los autores de las capturas heredadas;
 *   - que el texto trata al usuario de «usted», sin tuteo ni voseo (help_informal_form()): ni
 *     pronombres y verbos de «tú»/«vos» (tu, tus, contigo, vos, puedes, debes, tienes, quieres,
 *     deseas, necesitas, haz, asegúrate, podés, elegí, seleccioná, ingresá…) ni imperativos de
 *     «tú» al inicio de una oración o de un texto entre comillas (Selecciona, Ingresa, Escribe,
 *     Presiona, Pulsa, Elige, Introduce, Verifica, Comprueba, Revisa, Intenta, Usa, Agrega, Añade,
 *     Cambia, Guarda, Configura, Consulta, Vuelve, Espera, Recuerda, Contacta, Haz, Marca, Abre,
 *     Sube, Descarga, Elimina, Borra, Llena, Completa, Arrastra, Suelta).
 *
 * Uso: php tests/help_es_test.php   (termina con 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);

$top = dirname(__DIR__);
$fails = 0;
function check($name, $ok, $detail = '')
{
    global $fails;
    echo ($ok ? 'PASS' : 'FAIL').": $name".((!$ok && $detail !== '') ? " -- $detail" : '')."\n";
    if (!$ok) $fails++;
}

/* Texto que el usuario lee: sin comentarios HTML, marcadores Smarty ni etiquetas. */
function help_visible_text($html)
{
    $html = preg_replace('/<!--.*?-->/s', ' ', $html);
    $html = preg_replace('/\{[^{}]*\}/', ' ', $html);
    $html = preg_replace('/<[^>]*>/', ' ', $html);
    return html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function help_word_count($text)
{
    return count(preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
}

/* Palabras y frases frecuentes en la ayuda heredada en inglés, y nombres que no deben aparecer. */
$FORBIDDEN = array('click', 'the', 'this module', 'this option', 'figure', 'allows', 'you', 'your',
    'button', 'select', 'caller', 'which', 'will', 'here', 'Is' . 'sabel', 'Ela' . 'stix', 'Ela' . 'six');

/* Titular que REUSE.toml asigna a cada ruta (la última anotación que la cita gana). */
function reuse_holders($file)
{
    $holders = array();
    if (!is_file($file)) return $holders;
    foreach (preg_split('/^\[\[annotations\]\]\s*$/m', file_get_contents($file)) as $block) {
        if (!preg_match('/^path\s*=\s*(\[[^\]]*\]|"[^"]*")/m', $block, $p)) continue;
        $who = preg_match('/^SPDX-FileCopyrightText\s*=\s*(.+)$/m', $block, $c) ? $c[1] : '';
        preg_match_all('/"([^"]+)"/', $p[1], $paths);
        foreach ($paths[1] as $path) $holders[$path] = $who;
    }
    return $holders;
}
$HOLDERS = reuse_holders($top.'/REUSE.toml');

/* Primera forma de tuteo o voseo del texto, o NULL. Los imperativos solo cuentan al inicio de una
   oración o tras una comilla de apertura (p. ej. la casilla "Selecciona todas las opciones"), para
   no confundirlos con la tercera persona ("la casilla marca todo"). */
function help_informal_form($text)
{
    $w = '(?<![\p{L}\p{N}_])';
    $e = '(?![\p{L}\p{N}_])';
    $words = 'vos|tenés|podés|querés|sabés|debés|hacé|elegí|seleccioná|ingresá|presioná|escribí|verificá|'
           . 'asegurate|asegúrate|haz|puedes|debes|tienes|quieres|deseas|necesitas|tú|tu|tus|contigo';
    if (preg_match("/$w($words)$e/iu", $text, $m)) return $m[1];
    $imper = 'Selecciona|Ingresa|Escribe|Presiona|Pulsa|Elige|Introduce|Verifica|Comprueba|Revisa|Intenta|'
           . 'Usa|Agrega|Añade|Cambia|Guarda|Configura|Consulta|Vuelve|Espera|Recuerda|Contacta|Haz|'
           . 'Marca|Abre|Sube|Descarga|Elimina|Borra|Llena|Completa|Arrastra|Suelta';
    if (preg_match("/(?:^|[.!?¡¿:]\s+|[\"«“(]\s*)($imper)$e/u", $text, $m)) return $m[1];
    return NULL;
}

$dirs = glob($top.'/{modules/*,*}/help', GLOB_BRACE | GLOB_ONLYDIR);
check('the repository has help directories', count($dirs) > 0);

foreach ($dirs as $dir) {
    $rel = substr($dir, strlen($top) + 1);
    $es = "$dir/es.hlp";
    if (!is_file($es)) {
        check("$rel/es.hlp exists", FALSE);
        continue;
    }
    $html = file_get_contents($es);
    $text = help_visible_text($html);

    $found = array();
    foreach ($FORBIDDEN as $w) {
        if (preg_match('/(?<![\p{L}\p{N}_])'.preg_quote($w, '/').'(?![\p{L}\p{N}_])/iu', $text))
            $found[] = $w;
    }
    check("$rel/es.hlp has no English help phrases nor previous brand names", count($found) == 0,
        implode(', ', $found));

    $form = help_informal_form(trim($text));
    check("$rel/es.hlp addresses the user as «usted»", $form === NULL, "informal form «{$form}»");

    if (is_file("$dir/en.hlp")) {
        $nEs = help_word_count($text);
        $nEn = help_word_count(help_visible_text(file_get_contents("$dir/en.hlp")));
        check("$rel/es.hlp is a full translation", $nEs * 2 >= $nEn, "$nEs words vs $nEn in en.hlp");
    }

    preg_match_all('/<img[^>]*\bsrc="[^"]*\/images\/([^"]+)"/i', $html, $m);
    foreach ($m[1] as $img) {
        $path = dirname($dir).'/images/'.$img;
        check("$rel/es.hlp image $img exists", is_file($path));
        check("$rel/es.hlp image $img is not an English screenshot", !preg_match('/^(.*\/)?hlp_/', $img));
        $key = substr($path, strlen($top) + 1);
        $holder = isset($HOLDERS[$key]) ? $HOLDERS[$key] : '';
        check("$rel/es.hlp image $img is a Tlania screenshot", strpos($holder, 'tlaniapbx@gmail.com') !== FALSE,
            $holder === '' ? 'not in REUSE.toml' : $holder);
    }
}

echo ($fails == 0) ? "OK\n" : "$fails FAIL\n";
exit($fails == 0 ? 0 : 1);
