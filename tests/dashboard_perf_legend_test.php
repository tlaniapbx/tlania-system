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
 * SIS-040 (registro de fallas de la interfaz, tlania-docs): en el Panel de control, la leyenda de
 * «Gráfico de Rendimiento» (Llam. Sim., Uso CPU, Uso mem.) se dibujaba dentro del área de la gráfica,
 * en la esquina superior derecha (posición «ne» de Flot), encima de las curvas. La leyenda va ahora en
 * su propio contenedor, debajo de la gráfica.
 *
 * Se llama a Applet_PerformanceGraphic::handleJSON_getContent() con un paloSampler de prueba (tres
 * líneas sin muestras) y se revisa el HTML que devuelve.
 *
 * Uso: php tests/dashboard_perf_legend_test.php
 */
error_reporting(E_ALL);
$failures = 0;
function check($name, $cond, $detail = '')
{
    global $failures;
    print ($cond ? 'PASS' : 'FAIL')." $name".(!$cond && $detail !== '' ? " -- $detail" : '')."\n";
    if (!$cond) $failures++;
}
function _tr($s) { return $s; }
class Services_JSON { function encode($v) { return json_encode($v); } }

$TMP = rtrim(sys_get_temp_dir(), '/').'/dashboard_perf_legend_test.'.getmypid().'.'.bin2hex(random_bytes(4));
mkdir("$TMP/libs", 0700, TRUE);
register_shutdown_function(function () use ($TMP) {
    @unlink("$TMP/libs/paloSantoSampler.class.php"); @rmdir("$TMP/libs"); @rmdir($TMP);
});
file_put_contents("$TMP/libs/paloSantoSampler.class.php", '<?php
class paloSampler {
    function getGraphLinesById($id) { return array(
        array("id" => 1, "name" => "Sim. calls", "color" => "#00cc00", "line_type" => 1),
        array("id" => 2, "name" => "CPU usage (%)", "color" => "#3da8fb", "line_type" => 1),
        array("id" => 3, "name" => "Memory usage (MB)", "color" => "#cb4b4b", "line_type" => 1)); }
    function getGraphById($id) { return array("name" => "Simultaneous calls, memory and CPU"); }
    function deleteDataBeforeThisTimestamp($t) { return TRUE; }
    function getSamplesByLineId($id) { return array(); }
}');
$arrConf = array('basePath' => $TMP);
require dirname(__DIR__).'/modules/dashboard/applets/PerformanceGraphic/index.php';

$applet = new Applet_PerformanceGraphic();
$smarty = NULL;
ob_start();
$out = $applet->handleJSON_getContent($smarty, 'dashboard', array());
ob_end_clean();
$resp = json_decode($out, TRUE);
$html = is_array($resp) && isset($resp['html']) ? $resp['html'] : '';
check('the applet returns its HTML', $html !== '', substr((string)$out, 0, 200));

check('the plot keeps its 442x240 placeholder',
    strpos($html, "<div style='width:442px;height:240px;' id='dashboard-applet-performancegraph'></div>") !== FALSE);
$plotPos = strpos($html, "id='dashboard-applet-performancegraph'");
$legendPos = strpos($html, "id='dashboard-applet-performancegraph-legend'");
check('a legend container follows the plot', $legendPos !== FALSE && $plotPos !== FALSE && $legendPos > $plotPos);
check('Flot draws the legend in that container, not over the plot',
    preg_match("/legend:\s*\{[^}]*container:\s*'#dashboard-applet-performancegraph-legend'/s", $html) === 1);
check('the three series are listed on one row', preg_match('/legend:\s*\{[^}]*noColumns:\s*3/s', $html) === 1);

print $failures === 0 ? "RESULT: all passed\n" : "RESULT: $failures failed\n";
exit($failures === 0 ? 0 : 1);
