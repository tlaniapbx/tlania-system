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
 * A-02 (recorrido alpha.6): en Servidor DHCP, «Activar DHCP» con el formulario vacío recargaba la página sin
 * ningún mensaje e intentaba arrancar el servicio. Ahora «Activar DHCP» valida el formulario igual que
 * «Guardar/Actualizar», guarda la configuración, arranca el servicio y muestra el resultado (éxito o error),
 * también cuando systemctl no falla pero el servicio no queda activo.
 *
 * Los objetos del framework y de la plataforma (Smarty, paloForm, paloNetwork, PaloSantoDHCP) se sustituyen por
 * dobles que registran las llamadas; PaloValidar es la clase real del framework (clon hermano ../tlania-framework
 * o /var/www/html instalado).
 *
 * Ejecución: php tests/dhcp_server_start_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
// header("Location: …") del módulo: la salida se retiene para que no haya cabeceras ya enviadas
ob_start();

$REPO = dirname(__DIR__);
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
    if ($d !== '' && is_file("$d/libs/paloSantoValidar.class.php")) { $FW = $d; break; }
}
if (is_null($FW)) {
    echo "FAIL: paloSantoValidar.class.php not found (sibling ../tlania-framework or /var/www/html)\n";
    exit(1);
}

function _tr($s) { return $s; }
require_once "$FW/libs/paloSantoValidar.class.php";

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
}
class FakeForm
{
    public $fetched = 0;
    function fetchForm($tpl, $title, $values) { $this->fetched++; return 'FORM'; }
}
class paloNetwork
{
    function obtener_interfases_red()
    {
        return array('lo'   => array('Inet Addr' => '127.0.0.1', 'Mask' => '255.0.0.0'),
                     'eth0' => array('Inet Addr' => '192.168.1.10', 'Mask' => '255.255.255.0'));
    }
}
class PaloSantoDHCP
{
    static $calls = array();
    static $status = 'desactive';
    static $startOk = TRUE;
    static $activeAfterStart = TRUE;
    public $errMsg = '';
    function startServiceDHCP()
    {
        self::$calls[] = 'start';
        if (self::$startOk) { if (self::$activeAfterStart) self::$status = 'active'; return TRUE; }
        $this->errMsg = 'Job failed';
        return FALSE;
    }
    function stopServiceDHCP() { self::$calls[] = 'stop'; return TRUE; }
    function getStatusServiceDHCP() { return self::$status; }
    function updateFileConfDHCP()
    {
        self::$calls[] = array_merge(array('config'), array_slice(func_get_args(), 7, 3));
        return TRUE;
    }
    function calcularIpSubred($ip, $mask)
    {
        $a = explode('.', $ip); $m = explode('.', $mask);
        $r = array();
        for ($i = 0; $i < 4; $i++) $r[] = (int)($a[$i] ?? 0) & (int)($m[$i] ?? 0);
        return implode('.', $r);
    }
}

require "$REPO/modules/dhcp_server/index.php";

function dhcpPost($extra = array())
{
    $p = array();
    foreach (array('in_ip_ini_', 'in_ip_fin_', 'in_dns1_', 'in_dns2_', 'in_wins_', 'in_gw_', 'in_next_') as $k)
        for ($i = 1; $i <= 4; $i++) $p[$k.$i] = '';
    $p['in_lease_time'] = '';
    return array_merge($p, $extra);
}
function validPost($extra = array())
{
    return dhcpPost(array_merge(array(
        'in_ip_ini_1' => '192', 'in_ip_ini_2' => '168', 'in_ip_ini_3' => '1', 'in_ip_ini_4' => '100',
        'in_ip_fin_1' => '192', 'in_ip_fin_2' => '168', 'in_ip_fin_3' => '1', 'in_ip_fin_4' => '200',
        'in_lease_time' => '7200'), $extra));
}
function reset_dhcp($status = 'desactive', $startOk = TRUE)
{
    PaloSantoDHCP::$calls = array();
    PaloSantoDHCP::$status = $status;
    PaloSantoDHCP::$startOk = $startOk;
    PaloSantoDHCP::$activeAfterStart = TRUE;
}

/* A-02: «Activar DHCP» con el formulario vacío */
reset_dhcp();
$smarty = new FakeSmarty(); $form = new FakeForm();
$_POST = dhcpPost(array('in_iniciar' => 'Activar DHCP'));
$html = serviceStartDHCP($smarty, 'dhcp_server', '/tpl', $form);
ok(!in_array('start', PaloSantoDHCP::$calls, TRUE) && count(PaloSantoDHCP::$calls) == 0,
    'A-02: Start with an empty form neither saves nor starts the service ('.json_encode(PaloSantoDHCP::$calls).')');
$msg = $smarty->vars['mb_message'] ?? '';
ok(($smarty->vars['mb_title'] ?? '') === 'The following fields contain errors'
        && strpos($msg, '<b>Start range of IPs</b>') !== FALSE && strpos($msg, '<b>Time of client refreshment</b>') !== FALSE,
    'A-02: Start with an empty form shows the same validation errors as Save ('.json_encode($msg).')');
ok($html === 'FORM' && $form->fetched == 1, 'A-02: the form is shown again with the errors instead of a redirect');

/* misma salida que Guardar con el mismo formulario */
reset_dhcp();
$smartySave = new FakeSmarty();
$_POST = dhcpPost(array('in_actualizar_conf_red' => 'Guardar'));
serviceUpdateDHCP($smartySave, 'dhcp_server', '/tpl', $form);
ok(($smartySave->vars['mb_message'] ?? NULL) === $msg && count(PaloSantoDHCP::$calls) == 0,
    'previous behavior: Save with an empty form shows those errors and saves nothing');

/* A-02: «Activar DHCP» con datos válidos guarda, arranca y lo dice */
reset_dhcp();
$smarty = new FakeSmarty(); $form = new FakeForm();
$_POST = validPost(array('in_iniciar' => 'Activar DHCP'));
$html = serviceStartDHCP($smarty, 'dhcp_server', '/tpl', $form);
ok(PaloSantoDHCP::$calls === array(array('config', '192.168.1.100', '192.168.1.200', '7200'), 'start'),
    'A-02: Start with a valid form saves the configuration and then starts the service ('.json_encode(PaloSantoDHCP::$calls).')');
ok(($smarty->vars['mb_message'] ?? '') === 'The DHCP service was started' && $html === 'FORM',
    'A-02: a successful start is reported on the page ('.json_encode($smarty->vars['mb_message'] ?? NULL).')');
ok(($smarty->vars['SERVICE_STARING'] ?? NULL) === TRUE, 'A-02: the page shows the service as active after the start');

/* A-02: systemctl no falla, pero el servicio no queda activo (en la VM: «unmet condition check») */
reset_dhcp();
PaloSantoDHCP::$activeAfterStart = FALSE;
$smarty = new FakeSmarty(); $form = new FakeForm();
$_POST = validPost(array('in_iniciar' => 'Activar DHCP'));
$html = serviceStartDHCP($smarty, 'dhcp_server', '/tpl', $form);
ok(strpos($smarty->vars['mb_message'] ?? '', "The Service dhcpd can't start") === 0 && $html === 'FORM',
    'A-02: a start that leaves the service inactive is reported as an error ('.json_encode($smarty->vars['mb_message'] ?? NULL).')');

/* A-02: el auxiliar falla al arrancar */
reset_dhcp('desactive', FALSE);
$smarty = new FakeSmarty(); $form = new FakeForm();
$_POST = validPost(array('in_iniciar' => 'Activar DHCP'));
$html = serviceStartDHCP($smarty, 'dhcp_server', '/tpl', $form);
ok(($smarty->vars['mb_message'] ?? '') === "The Service dhcpd can't start<br>Job failed" && $html === 'FORM',
    'previous behavior: a failed start shows the helper error ('.json_encode($smarty->vars['mb_message'] ?? NULL).')');

/* Guardar con datos válidos: guarda y redirige, como antes */
reset_dhcp();
$smarty = new FakeSmarty(); $form = new FakeForm();
$_POST = validPost(array('in_actualizar_conf_red' => 'Guardar'));
$html = serviceUpdateDHCP($smarty, 'dhcp_server', '/tpl', $form);
ok(PaloSantoDHCP::$calls === array(array('config', '192.168.1.100', '192.168.1.200', '7200')) && $html === ''
        && !isset($smarty->vars['mb_message']),
    'previous behavior: Save with a valid form saves without starting the service ('.json_encode(PaloSantoDHCP::$calls).')');

/* El mensaje nuevo está en el catálogo en español */
$arrLangModule = array();
include "$REPO/modules/dhcp_server/lang/es.lang";
ok(($arrLangModule['The DHCP service was started'] ?? '') === 'El servicio DHCP se inició',
    'A-02: es.lang translates the success message');

echo $fails ? "dhcp_server_start_test: $fails failed\n" : "dhcp_server_start_test: all passed\n";
exit($fails ? 1 : 0);
