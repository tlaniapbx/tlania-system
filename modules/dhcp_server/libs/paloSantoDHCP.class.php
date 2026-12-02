<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-21.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 1.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2006 Palosanto Solutions S. A.                         |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
  | The Initial Developer of the Original Code is PaloSanto Solutions    |
  +----------------------------------------------------------------------+
  $Id: paloSantoDHCP.class.php,v 1.1 2008/01/04 10:39:57 bmacias Exp $ */

include_once("libs/paloSantoDB.class.php");

/* Clase que implementa DHCP Server (Kea DHCPv4 mediante el helper dhcpconfig) */
class PaloSantoDHCP
{
    var $errMsg = '';

    /**
     * Ejecuta tlania-helper dhcpconfig con un arreglo argv (sin shell).
     * Devuelve array(código de salida, stdout, stderr).
     */
    private function runHelper(array $args)
    {
        return self::runCommand(array_merge(array('/usr/bin/tlania-helper', 'dhcpconfig'), $args));
    }

    private static function runCommand(array $argv)
    {
        $pipes = NULL;
        $proc = @proc_open($argv, array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ), $pipes);
        if (!is_resource($proc)) return array(127, '', 'Failed to run '.$argv[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return array(proc_close($proc), (string)$out, (string)$err);
    }

    private static function splitIP($sKeyPrefix, $sIP)
    {
        $ip = (is_string($sIP) && filter_var($sIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
            ? explode('.', $sIP) : array('', '', '', '');
        $r = array();
        for ($i = 0; $i < 4; $i++) $r[$sKeyPrefix.($i + 1)] = $ip[$i];
        return $r;
    }

    function getConfigurationDHCP()
    {
        $this->errMsg = '';
        $arrConfigurationDHCP = NULL;
        list($ret, $out, $err) = $this->runHelper(array('--dumpconfig'));
        $settings = ($ret == 0) ? json_decode($out, TRUE) : NULL;
        if (!is_array($settings)) {
            $this->errMsg = ($ret == 0 || strpos($err, 'not configured') !== FALSE)
                ? _tr("Could not find IP range")
                : _tr("DHCP configuration reading error: Verify that the DHCP service is installed and try again.");
            return NULL;
        }

        $get = function ($k) use ($settings) { return isset($settings[$k]) ? $settings[$k] : NULL; };
        $arrConfigurationDHCP["IPS_RANGE"] = array_merge(
            self::splitIP('in_ip_ini_', $get('ip_start')),
            self::splitIP('in_ip_fin_', $get('ip_end')));
        $arrConfigurationDHCP["LEASE_TIME"]["in_lease_time"] = is_null($get('lease_time')) ? '7200' : (string)(int)$get('lease_time');
        $arrConfigurationDHCP["GATEWAY"] = self::splitIP('in_gw_', $get('gateway'));
        $arrConfigurationDHCP["GATEWAY_NETMASK"] = self::splitIP('in_gwm_', NULL);
        $arrConfigurationDHCP["WINS"] = self::splitIP('in_wins_', $get('wins'));
        $arrConfigurationDHCP["NEXT"] = self::splitIP('in_next_', $get('next_server'));
        $arrConfigurationDHCP["DNS1"] = self::splitIP('in_dns1_', $get('dns1'));
        $arrConfigurationDHCP["DNS2"] = self::splitIP('in_dns2_', $get('dns2'));
        return $arrConfigurationDHCP;
    }

    // unidad systemd del servidor DHCPv4: unit.dhcp4 de la capa de plataforma (Debian: kea-dhcp4-server)
    static function serviceUnit()
    {
        if (!class_exists('TlaniaPlatform', FALSE)) require_once 'libs/TlaniaPlatform.class.php';
        return TlaniaPlatform::unit('dhcp4');
    }

    function getStatusServiceDHCP()
    {
        list($ret) = self::runCommand(array('/usr/bin/systemctl', 'is-active', '--quiet', self::serviceUnit()));
        return ($ret == 0) ? 'active' : 'desactive';
    }

    private function runAction(array $args)
    {
        $this->errMsg = '';
        list($ret, $out, $err) = $this->runHelper($args);
        if ($ret != 0) {
            $this->errMsg = trim($err.$out);
            return FALSE;
        }
        return TRUE;
    }

    function startServiceDHCP()
    {
        return $this->runAction(array('--start'));
    }

    function stopServiceDHCP()
    {
        return $this->runAction(array('--stop'));
    }

    function calcularIpSubred($ipCualquiera, $mascaraRed)
    {
        if(empty($ipCualquiera) or empty($mascaraRed)) {
            return false;
        }

        $arrLanIp   = explode(".", $ipCualquiera);
        $arrLanMask = explode(".", $mascaraRed);

        $IPSubnetOct1 = (int)$arrLanIp[0]&(int)$arrLanMask[0];
        $IPSubnetOct2 = (int)$arrLanIp[1]&(int)$arrLanMask[1];
        $IPSubnetOct3 = (int)$arrLanIp[2]&(int)$arrLanMask[2];
        $IPSubnetOct4 = (int)$arrLanIp[3]&(int)$arrLanMask[3];
        $strResultado = $IPSubnetOct1 . "." . $IPSubnetOct2 . "." . $IPSubnetOct3 . "." . $IPSubnetOct4;
        return $strResultado;
    }

    function updateFileConfDHCP(
                $ip_gw,
                $ip_gw_nm,
                $ip_wins,
                $ip_dns1,
                $ip_dns2,
                $IPSubnet,
                $conf_red_actual,
                $ip_ini,
                $ip_fin,
                $in_lease_time,
                $ip_next,
                $in_filename)
    {
        // $ip_gw_nm $IPSubnet $conf_red_actual no se usan
        $args = array('--config',
            '--ip-start', (string)$ip_ini,
            '--ip-end', (string)$ip_fin,
            '--lease-time', (string)$in_lease_time);
        $optional = array(
            '--gateway'     => $ip_gw,
            '--wins'        => $ip_wins,
            '--next-server' => $ip_next,
            '--dns1'        => $ip_dns1,
            '--dns2'        => $ip_dns2,
        );
        foreach ($optional as $k => $v) {
            if ($v != '...' && $v != '') { $args[] = $k; $args[] = (string)$v; }
        }
        if ($in_filename != '') { $args[] = '--filename'; $args[] = (string)$in_filename; }
        return $this->runAction($args);
    }
}
?>
