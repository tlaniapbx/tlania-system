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
 * La imagen de espera de los applets del escritorio (appletgrid.tpl) debe venir de un tema que
 * instala la distribución. Los temas tania* ya no se instalan: la imagen sale del tema tlania
 * (paquete tlania-theme). Si el repositorio tlania-theme está junto a este (o TLANIA_THEME_DIR
 * apunta a su carpeta themes/), también se comprueba que el archivo exista.
 * Uso: php tests/dashboard_wait_image_test.php
 */
$fails = 0;
function check($name, $ok, $detail = '')
{
    global $fails;
    echo ($ok ? 'PASS' : 'FAIL').": $name".($ok || $detail === '' ? '' : " -- $detail")."\n";
    if (!$ok) $fails++;
}

$repo = dirname(__DIR__);
$tpl = file_get_contents("$repo/modules/dashboard/themes/default/appletgrid.tpl");
preg_match_all("#<img src='(/themes/[^']+)'#", $tpl, $m);
check('the applet columns have a wait image', count($m[1]) === 2, count($m[1]).' found');
foreach ($m[1] as $src) {
    check("$src comes from the tlania theme", strpos($src, '/themes/tlania/') === 0);
}
$themes = getenv('TLANIA_THEME_DIR') ?: "$repo/../tlania-theme/setup/var/www/html/themes";
if (is_dir($themes)) {
    foreach (array_unique($m[1]) as $src) {
        check("$src exists in tlania-theme", is_file($themes.substr($src, strlen('/themes'))));
    }
} else {
    echo "SKIP: tlania-theme not found next to this repository\n";
}

echo $fails === 0 ? "RESULT: all passed\n" : "RESULT: $fails failed\n";
exit($fails === 0 ? 0 : 1);
