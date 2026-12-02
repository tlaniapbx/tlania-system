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
 * Soporte de pruebas (no es una prueba): la capa de plataforma de Tlania del checkout hermano
 * ../tlania-config_helpers, como en el espacio de trabajo y en el CI deb13.
 *
 *   tp_load($conf)                  pruebas en proceso: carga la clase y selecciona un archivo de datos
 *   tp_conf($conf)                  ruta de un archivo de datos: 'debian13' (distribuido) o 'el10' (fixture)
 *   tp_bootstrap($dir, $conf, $map) pruebas en subproceso (patrón Sandbox): un archivo que carga la
 *                                   clase, selecciona el archivo de datos y aplica overrides por clave;
 *                                   una copia del auxiliar tiene su literal '/usr/share/tlania/libs/TlaniaPlatform.class.php'
 *                                   reemplazado por esta ruta
 *   tp_sh()                         ruta de platform.sh (auxiliares de shell)
 *
 * La capa es de solo lectura para este repositorio: nunca se copia al árbol.
 */
function tp_layer_root()
{
    $root = dirname(__DIR__, 2).'/tlania-config_helpers';
    if (!is_file("$root/platform/TlaniaPlatform.class.php") || !is_file("$root/platform/platform.sh")) {
        fwrite(STDERR, "FAIL: the platform layer is missing: expected the sibling checkout $root "
            ."(platform/TlaniaPlatform.class.php, platform/platform.sh) next to this repository\n");
        exit(1);
    }
    return $root;
}

function tp_class() { return tp_layer_root().'/platform/TlaniaPlatform.class.php'; }
function tp_sh() { return tp_layer_root().'/platform/platform.sh'; }

function tp_conf($conf = 'debian13')
{
    $root = tp_layer_root();
    $path = ($conf === 'el10')
        ? "$root/tests/fixtures/platform.d/test-el10.conf"
        : "$root/platform/platform.d/$conf.conf";
    if (!is_file($path)) {
        fwrite(STDERR, "FAIL: platform data file $path not found in the sibling checkout\n");
        exit(1);
    }
    return $path;
}

function tp_load($conf = 'debian13', array $override = array())
{
    require_once tp_class();
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf($conf);
    $GLOBALS['TLANIA_PLATFORM'] = $override;
}

/* Valor de una clave en un archivo de datos, leído con la propia capa (valores esperados de las pruebas) */
function tp_value($conf, $key)
{
    require_once tp_class();
    $map = TlaniaPlatform::parseFile(tp_conf($conf), 1000);
    return $map[$key];
}

function tp_bootstrap($dir, $conf = 'debian13', array $override = array(), $name = 'platform-bootstrap.php')
{
    $path = rtrim($dir, '/').'/'.$name;
    file_put_contents($path, "<?php\nrequire_once ".var_export(tp_class(), TRUE).";\n"
        ."\$GLOBALS['TLANIA_PLATFORM_FILE'] = ".var_export(tp_conf($conf), TRUE).";\n"
        ."\$GLOBALS['TLANIA_PLATFORM'] = ".var_export($override, TRUE).";\n");
    return $path;
}
