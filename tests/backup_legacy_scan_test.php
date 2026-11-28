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
 * Tras restaurar en Asterisk 21+ un respaldo de una instalación anterior (EL8), los dispositivos y
 * troncales tech=sip quedan en la base sin ningún endpoint PJSIP y el dialplan custom que llama a
 * Macro()/MacroExit() deja de funcionar, y el restore no decía nada (se vio en la VM al restaurar un
 * respaldo sintético estilo EL8: la extensión 7950 sin endpoint y 7970 -> Macro()). El post-restore
 * ahora avisa con líneas "WARN:" y no reescribe nada.
 *
 * Ejecutar: php tests/backup_legacy_scan_test.php   (exit 1 si falla)
 * Opcional: BACKUPENGINE=/ruta/al/backupengine
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
define('TLANIA_HELPER_NO_MAIN', TRUE);
$ENGINE = getenv('BACKUPENGINE') ?: dirname(__DIR__).'/setup/usr/share/tlania/privileged/backupengine';
$failures = 0;
function check($ok, $label)
{
    global $failures;
    print ($ok ? 'PASS' : 'FAIL').": $label\n";
    if (!$ok) $failures++;
}
ob_start();
require $ENGINE;
ob_end_clean();
if (!function_exists('be_legacy_dialplan_findings') || !function_exists('be_legacy_sip_messages')) {
    print "FAIL: the legacy scanner functions do not exist\n";
    exit(1);
}

$d = sys_get_temp_dir().'/legacyscan.'.getmypid();
mkdir($d);
file_put_contents("$d/extensions_custom.conf", implode("\n", array(
    '[macro-legacy-greet]',
    'exten => s,1,Answer()',
    'exten => s,n,MacroExit()',
    '[from-internal-custom]',
    'exten => 7970,1,Macro(legacy-greet)',
    'exten => 7971,1,Set(X=${MACRO_CONTEXT})',
    '; exten => 7972,1,Macro(commented-out)',
    'exten => 7973,1,NoCDR()   ; trailing comment',
    'exten => 7974,1,Gosub(sub-ok,s,1)',
    '')));
file_put_contents("$d/sip_custom.conf", "[general]\nbindport=5060\n");
file_put_contents("$d/pjsip_custom.conf", "exten => 1,1,Macro(in-pjsip-custom)\n");
file_put_contents("$d/extensions.conf", "exten => 1,1,Macro(not-a-custom-file)\n");

$plain = function ($f) { return @file_get_contents($f); };
$f = be_legacy_dialplan_findings($d, $plain);
$joined = implode("\n", $f);
check(strpos($joined, 'extensions_custom.conf:3: exten => s,n,MacroExit()') !== false, 'MacroExit() is reported with file and line');
check(strpos($joined, 'extensions_custom.conf:5: exten => 7970,1,Macro(legacy-greet)') !== false, 'Macro(...) is reported');
check(strpos($joined, 'MACRO_CONTEXT') !== false, '${MACRO_CONTEXT} is reported');
check(strpos($joined, 'NoCDR()') !== false, 'NoCDR() is reported even with a trailing comment');
check(strpos($joined, 'pjsip_custom.conf:1') !== false, 'every *_custom.conf is scanned, not just extensions_custom.conf');
check(strpos($joined, 'commented-out') === false, 'a commented line is not reported');
check(strpos($joined, 'sub-ok') === false, 'Gosub is not reported');
check(strpos($joined, 'not-a-custom-file') === false, 'files that are not *_custom.conf are not scanned');
check(file_get_contents("$d/extensions_custom.conf") !== '' && strpos(file_get_contents("$d/extensions_custom.conf"), 'Macro(legacy-greet)') !== false, 'nothing is rewritten');
check(be_legacy_dialplan_findings("$d/no-such-dir", $plain) === array(), 'a missing directory gives no findings and no error');

class ScanPDO
{
    public $counts;
    public function __construct($c) { $this->counts = $c; }
    public function query($sql)
    {
        preg_match('/asterisk\.(\w+)/', $sql, $m);
        return new ScanStmt($this->counts[$m[1]]);
    }
}
class ScanStmt { private $n; public function __construct($n) { $this->n = $n; } public function fetchColumn() { return $this->n; } }

$sip = function ($conn) { return implode("\n", be_legacy_sip_messages('asterisk/as_db', $conn)); };
$out = $sip(new ScanPDO(array('devices' => 2, 'trunks' => 1)));
check(strpos($out, 'WARN: asterisk/as_db: 2 device(s) and 1 trunk(s) use tech=sip') !== false, 'sip devices and trunks are counted in the warning');
check(strpos($out, 'chan_sip does not exist') !== false, 'the warning says why they will not work');
check($sip(new ScanPDO(array('devices' => 0, 'trunks' => 0))) === '', 'no sip warning when there are no sip devices or trunks');
check($sip(NULL) === '', 'without a database there is no sip warning and no error');
$out = implode("\n", be_legacy_dialplan_messages('asterisk/as_config_files', $d, $plain));
check(strpos($out, 'WARN: asterisk/as_config_files: custom dialplan uses a removed Asterisk API, port it by hand: extensions_custom.conf:3') !== false, 'dialplan findings are warnings of the config files component');

// el escaneo del dialplan va en el post-restore de los archivos de /etc/asterisk (ya restaurados), no en el de la base
$src = file_get_contents($ENGINE);
preg_match('/function postrestore_as_db\b.*?\n}\n/s', $src, $m1);
preg_match('/function postrestore_as_config_files\b.*?\n}\n/s', $src, $m2);
check(isset($m2[0]) && strpos($m2[0], 'be_legacy_dialplan_messages') !== false, 'postrestore_as_config_files scans the restored dialplan');
check(isset($m1[0]) && strpos($m1[0], 'be_legacy_sip_messages') !== false && strpos($m1[0], 'be_legacy_dialplan_messages') === false, 'postrestore_as_db only counts the sip devices (the files are restored later)');

array_map('unlink', glob("$d/*"));
rmdir($d);
print $failures ? "$failures FAILED\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
