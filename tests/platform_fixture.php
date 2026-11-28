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
 * Test support (not a test): the Tlania platform layer (T14.1, D42) from the sibling checkout
 * ../tlania-config_helpers, as in the workspace and in the deb13 CI.
 *
 *   tp_load($conf)                  in-process tests: load the class and select a data file
 *   tp_conf($conf)                  path of a data file: 'debian13' (shipped) or 'el10' (fixture)
 *   tp_bootstrap($dir, $conf, $map) subprocess tests (Sandbox pattern): a file that loads the
 *                                   class, selects the data file and applies per-key overrides;
 *                                   a helper copy has its '/usr/share/tlania/libs/TlaniaPlatform.class.php'
 *                                   literal replaced by this path
 *   tp_sh()                         path of platform.sh (shell helpers)
 *
 * The layer is read-only for this repository: it is never copied into the tree.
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

/* Value of a key in a data file, read with the layer itself (expected values of the tests) */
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
