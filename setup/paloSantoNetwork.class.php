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
 * SPDX-FileCopyrightText: Copyright (c) 2021 Issabel Foundation
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 0.5                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2021 Issabel Foundation                                |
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
  $Id: paloSantoNetwork.class.php, Thu 20 May 2021 09:05:10 AM EDT, nicolas@issabel.com
*/

class paloNetwork
{
    var $errMsg;

    /* Programas y archivos externos. Se pueden sobrescribir en los tests. */
    public static $paths = array(
        'ip'        => '/usr/sbin/ip',
        'nmcli'     => '/usr/bin/nmcli',
        'helper'    => '/usr/bin/tlania-helper',
        'sysfs'     => '/sys/class/net',
        'resolv'    => '/etc/resolv.conf',
        'hostname'  => '/proc/sys/kernel/hostname',
        'hosts'     => '/etc/hosts',
    );

    // Constructor
    function __construct()
    {
        $this->errMsg = "";
    }

    /**
     * Ejecuta un programa con un arreglo argv (sin shell). El primer elemento es una
     * clave de self::$paths. Devuelve array(código de salida, stdout, stderr).
     */
    private static function runCommand(array $argv)
    {
        $argv[0] = self::$paths[$argv[0]];
        $pipes = NULL;
        $proc = @proc_open($argv, array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ), $pipes);
        if (!is_resource($proc)) return array(127, '', '');
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return array(proc_close($proc), (string)$out, (string)$err);
    }

    private static function runJson(array $argv)
    {
        list($ret, $out) = self::runCommand($argv);
        if ($ret != 0) return array();
        $data = json_decode($out, TRUE);
        return is_array($data) ? $data : array();
    }

    private static function prefixToMask($bits)
    {
        $bits = (int)$bits;
        if ($bits <= 0) return '0.0.0.0';
        if ($bits > 32) $bits = 32;
        return long2ip((0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF);
    }

    // Divide una línea terse de nmcli (-t -e yes): ':' separa, '\' escapa
    private static function splitTerse($line)
    {
        $fields = array();
        $cur = '';
        $len = strlen($line);
        for ($i = 0; $i < $len; $i++) {
            $c = $line[$i];
            if ($c == '\\' && $i + 1 < $len) {
                $cur .= $line[++$i];
            } elseif ($c == ':') {
                $fields[] = $cur;
                $cur = '';
            } else {
                $cur .= $c;
            }
        }
        $fields[] = $cur;
        return $fields;
    }

    /* Los perfiles de NetworkManager definen cómo un DEVICE obtiene su dirección IPv4
     * (ipv4.method). Esto lista, para cada dispositivo con un perfil (el
     * activo, o uno enlazado por connection.interface-name), TRUE cuando el
     * método es "auto" (DHCP). */
    private static function listar_bootproto_interfases()
    {
        $iflist = array();
        list($ret, $out) = self::runCommand(array('nmcli', '-t', '-e', 'yes', '-f', 'NAME,UUID,TYPE,DEVICE', 'connection', 'show'));
        if ($ret != 0) return $iflist;
        foreach (explode("\n", $out) as $line) {
            if (trim($line) == '') continue;
            $f = self::splitTerse($line);
            if (count($f) < 4 || $f[2] == 'loopback') continue;
            if (!preg_match('/^[0-9a-fA-F-]{36}$/', $f[1])) continue;
            $dev = $f[3];
            if ($dev == '') {
                list($r, $o) = self::runCommand(array('nmcli', '-g', 'connection.interface-name', 'connection', 'show', 'uuid', $f[1]));
                $dev = ($r == 0) ? trim($o) : '';
            }
            if ($dev == '' || (isset($iflist[$dev]) && $f[3] == '')) continue;
            list($r, $o) = self::runCommand(array('nmcli', '-g', 'ipv4.method', 'connection', 'show', 'uuid', $f[1]));
            if ($r == 0) $iflist[$dev] = (trim($o) == 'auto');
        }
        return $iflist;
    }

    /**
     * Procedimiento para obtener información sobre las interfases de red del
     * sistema. Actualmente se listan las interfases de tipo Ethernet y las
     * localhost. Para cada interfaz de red se crea una entrada cuya clave es
     * el nombre de la interfaz, y el valor es un arreglo con los siguientes
     * elementos:
     *  Name        : 'Ethernet' o 'Loopback'. Si se identifica la interfaz
     *                como un alias de otra interfaz, se la marca como
     *                Ethernet X Alias Y
     *  Type        : Tipo de configuración de red: static dhcp ...
     *  HW_info     : Información de hardware sobre la interfaz. Sólo para Ethernet.
     *  HWaddr      : MAC de la interfaz Ethernet
     *  Inet Addr   : IPv4 asignada a la interfaz de red
     *  Mask        : Máscara IPv4 asignada a la intefaz de red
     *  Running     : 'Yes' si la interfaz está activa
     *  RX packets  : Número de paquetes recibidos
     *  RX bytes    : Número de bytes recibidos
     *  TX packets  : Número de paquetes enviados
     *  TX bytes    : Número de bytes enviados
     *
     * Los datos provienen de `ip -j addr show` (JSON) y de los perfiles de NetworkManager.
     *
     * @return array    Lista de interfases de red
     */
    static function obtener_interfases_red()
    {
        $interfases = array();
        $alias = array();

        foreach (self::runJson(array('ip', '-j', 'addr', 'show')) as $link) {
            if (!isset($link['ifname'], $link['link_type'])) continue;
            if (!in_array($link['link_type'], array('ether', 'loopback'))) continue;
            $if_actual = $link['ifname'];
            if (!preg_match('/^[[:alnum:]\._-]+$/', $if_actual)) continue;
            $flags = isset($link['flags']) ? $link['flags'] : array();
            // Una tarjeta presente que no está conectada informa el estado DOWN
            $bUp = in_array('UP', $flags) && !(isset($link['operstate']) && $link['operstate'] == 'DOWN');
            $interfases[$if_actual] = array(
                'Name'          =>  (($link['link_type'] == 'ether') ? $if_actual : 'Loopback'),
                'Link'          =>  $link['link_type'],
                'Type'          =>  NULL,
                'HW_info'       =>  NULL,
                'HWaddr'        =>  isset($link['address']) ? $link['address'] : NULL,
                'Inet Addr'     =>  NULL,
                'Mask'          =>  NULL,
                'Running'       =>  $bUp ? 'Yes' : NULL,
                'RX packets'    =>  0,
                'RX bytes'      =>  0,
                'TX packets'    =>  0,
                'TX bytes'      =>  0,
            );

            /* La IP sin etiqueta de alias es la IP de la interfaz. Otras IPs
             * (etiqueta eth0:N) definen alias de la interfaz. */
            if (!isset($link['addr_info']) || !is_array($link['addr_info'])) continue;
            foreach ($link['addr_info'] as $addr) {
                if (!isset($addr['family'], $addr['local'], $addr['prefixlen']) || $addr['family'] != 'inet') continue;
                $label = isset($addr['label']) ? $addr['label'] : $if_actual;
                $sMaskIP = self::prefixToMask($addr['prefixlen']);
                if ($label == $if_actual || strpos($label, $if_actual.':') !== 0) {
                    if (is_null($interfases[$if_actual]['Inet Addr'])) {
                        $interfases[$if_actual]['Inet Addr'] = $addr['local'];
                        $interfases[$if_actual]['Mask'] = $sMaskIP;
                    }
                } elseif (preg_match('/^[[:alnum:]\._-]+:(\d+)$/', $label, $regs)) {
                    $alias[$label] = array(
                        'Name'          =>  $interfases[$if_actual]['Name'].' Alias '.$regs[1],
                        'Type'          =>  NULL,
                        'HWaddr'        =>  $interfases[$if_actual]['HWaddr'],
                        'Inet Addr'     =>  $addr['local'],
                        'Mask'          =>  $sMaskIP,
                        'Running'       =>  $interfases[$if_actual]['Running'],
                    );
                }
            }
        }

        /* Para cada interfaz física, se leen las estadísticas de bytes y
         * paquetes transmitidos y recibidos, así como el controlador del
         * dispositivo de red. */
        $sysfs = self::$paths['sysfs'];
        foreach (array_keys($interfases) as $if_actual) {
            $fuentes = array(
                'RX packets'    =>  "$sysfs/$if_actual/statistics/rx_packets",
                'RX bytes'      =>  "$sysfs/$if_actual/statistics/rx_bytes",
                'TX packets'    =>  "$sysfs/$if_actual/statistics/tx_packets",
                'TX bytes'      =>  "$sysfs/$if_actual/statistics/tx_bytes",
            );
            foreach ($fuentes as $k => $p) {
                if (is_readable($p))
                    $interfases[$if_actual][$k] = trim(file_get_contents($p));
            }

            // Nombre del controlador del dispositivo de red
            if (is_link("$sysfs/$if_actual/device/driver")) {
                $interfases[$if_actual]['HW_info'] = basename(readlink("$sysfs/$if_actual/device/driver"));
            }
        }
        $interfases = array_merge($interfases, $alias);

        // Tipo de interfaz según el perfil de NetworkManager (ipv4.method)
        $if_tipo = self::listar_bootproto_interfases();
        foreach (array_keys($interfases) as $if_actual) {
            $interfases[$if_actual]['Type'] = (isset($if_tipo[$if_actual]) && $if_tipo[$if_actual]) ? 'dhcp' : 'static';
        }

        return $interfases;
    }

    // Es decir que no se incluye "lo" ni interfases virtuales
    static function obtener_interfases_red_fisicas()
    {
        $arrInterfasesRedPreliminar = self::obtener_interfases_red();

        // Selecciono solo las interfases de red fisicas
        $arrInterfasesRed=array();
        $hideNic=array();
        foreach($arrInterfasesRedPreliminar as $nombreReal => $arrData) {
            if(preg_match("/^dummy/",$nombreReal)) continue;
            if(preg_match("/\./",$nombreReal)) {
                // si es vlan, ocultar la NIC padre/real
                $parts = preg_split("/\./",$nombreReal);
                $hideNic[] = $parts[0];
            }
            if (isset($arrData['Link']) && $arrData['Link'] == 'ether')
                $arrInterfasesRed[$nombreReal]=$arrData;
        }
        foreach($hideNic as $nic) {
            unset($arrInterfasesRed[$nic]);
        }

        return $arrInterfasesRed;
    }

    /**
     * Procedimiento para interrogar la configuración general de red del
     * sistema.
     *
     * @return array arreglo con los siguientes valores:
     *      dns:        arreglo con 0 o más DNS asignados
     *      host:       nombre de host para el sistema
     *      gateway:    El gateway predeterminado asignado para el sistema
     *      gateway_dev: dispositivo del gateway predeterminado
     */
    /* FQDN for the short name $sHost from /etc/hosts (the first name of a line that also lists $sHost,
     * when that name starts with "$sHost."); $sHost itself when there is none. */
    private static function fqdnFromHosts($sHost)
    {
        $sPath = isset(self::$paths['hosts']) ? self::$paths['hosts'] : '';
        if ($sPath === '' || !is_readable($sPath)) return $sHost;
        foreach (preg_split('/\R/', (string)file_get_contents($sPath)) as $sLine) {
            $sLine = trim(preg_replace('/#.*$/', '', $sLine));
            $names = preg_split('/\s+/', $sLine);
            if (count($names) < 3) continue;
            // Host names are case-insensitive (RFC 4343).
            $bListed = FALSE;
            foreach (array_slice($names, 2) as $sName) {
                if (strcasecmp($sName, $sHost) == 0) $bListed = TRUE;
            }
            if ($bListed && stripos($names[1], $sHost.'.') === 0) return $names[1];
        }
        return $sHost;
    }

    static function obtener_configuracion_red()
    {
        $arrResult = array(
            'dns'         =>  array(),
            'host'        =>  NULL,
            'gateway'     =>  NULL,
            'gateway_dev' =>  NULL,
        );

        //- Hostname
        if (is_readable(self::$paths['hostname']))
            $arrResult['host'] = trim(file_get_contents(self::$paths['hostname']));
        /* Debian keeps the short name in the hostname and the FQDN in /etc/hosts (127.0.1.1 pbx.example.com pbx);
         * the edit form and netconfig require a FQDN, so complete a short name from there. */
        if (is_string($arrResult['host']) && $arrResult['host'] !== '' && strpos($arrResult['host'], '.') === FALSE)
            $arrResult['host'] = self::fqdnFromHosts($arrResult['host']);

        //- Default gateway: `ip -j route show default`
        foreach (self::runJson(array('ip', '-j', 'route', 'show', 'default')) as $route) {
            if (isset($route['gateway'], $route['dev']) && filter_var($route['gateway'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $arrResult['gateway'] = $route['gateway'];
                $arrResult['gateway_dev'] = $route['dev'];
                break;
            }
        }

        //- DNS del dispositivo de la puerta de enlace según lo informado por NetworkManager
        if (!is_null($arrResult['gateway_dev'])) {
            list($ret, $out) = self::runCommand(array('nmcli', '-t', '-f', 'IP4.DNS', 'device', 'show', $arrResult['gateway_dev']));
            if ($ret == 0) foreach (explode("\n", $out) as $linea) {
                $regs = NULL;
                if (preg_match('/^IP4\.DNS(\[\d+\])?:(\S+)$/', trim($linea), $regs)
                    && filter_var($regs[2], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
                    $arrResult['dns'][] = $regs[2];
            }
        }
        //- Alternativa: resolv.conf generado por NetworkManager
        if (count($arrResult['dns']) == 0 && is_readable(self::$paths['resolv'])) {
            foreach (file(self::$paths['resolv']) as $linea) {
                $regs = NULL;
                if (preg_match('/^nameserver\s+(\S+)/', $linea, $regs)) $arrResult['dns'][] = $regs[1];
            }
        }
        return $arrResult;
    }

    // Ejecuta tlania-helper con un arreglo argv; establece errMsg ante un fallo
    private function runHelper(array $args)
    {
        $this->errMsg = '';
        list($ret, $out, $err) = self::runCommand(array_merge(array('helper'), $args));
        if ($ret != 0) {
            $this->errMsg = trim($err.$out);
            if ($this->errMsg == '') $this->errMsg = 'tlania-helper failed';
            return FALSE;
        }
        return TRUE;
    }

    /**
     * Procedimiento para escribir la configuracin de red del sistema en los
     * archivos de configuración, a partir del arreglo indicado en el parámetro.
     * El arreglo indicado en el parámetro debe de tener los siguientes
     * elementos:
     *      $arreglo["host"]        Nombre simbolico del sistema
     *      $arreglo["dns_ip_1"]    DNS primario de la maquina
     *      $arreglo["dns_ip_2"]    DNS secundario de la maquina
     *      $arreglo["gateway_ip"]  IP del gateway asociado a la interfaz externa
     *      $arreglo["gateway_dev"] (opcional) dispositivo del gateway
     *  La función devuelve TRUE en caso de éxito, FALSE en caso de error.
     *
     * @param   mixed   $config_red Nueva configuración deseada de la red
     *
     * @return  bool    TRUE en éxito, FALSE en error
     */
    function escribir_configuracion_red_sistema($config_red)
    {
        $args = array('netconfig', '--genconf');
        if (isset($config_red['gateway_dev']) && $config_red['gateway_dev'] != '') {
            $args[] = '--gateway-dev'; $args[] = (string)$config_red['gateway_dev'];
        }
        $args[] = '--host'; $args[] = (string)$config_red['host'];
        $args[] = '--gateway'; $args[] = (string)$config_red['gateway_ip'];
        $args[] = '--dns1'; $args[] = (string)$config_red['dns_ip_1'];
        if (isset($config_red['dns_ip_2']) && $config_red['dns_ip_2'] != '') {
            $args[] = '--dns2'; $args[] = (string)$config_red['dns_ip_2'];
        }
        return $this->runHelper($args);
    }

    /**
     * Procedimiento para escribir la configuración de red de una interfaz
     * Ethernet específica.
     *
     * @param   string  $dev    Dispositivo de red a modificar: eth0
     * @param   string  $tipo   Una de las cadenas: static dhcp
     * @param   string  $ip     (opcional)  IP a asignar en caso static
     * @param   string  $mask   (opcional)  Máscara a asignar en caso static
     *
     * @return  bool    TRUE en éxito, FALSE en error
     */
    function escribirConfiguracionInterfaseRed($dev, $tipo, $ip="", $mask="")
    {
        $args = array('netconfig', '--ifconf', '--device', (string)$dev, '--bootproto', (string)$tipo);
        if ($tipo == 'static') {
            if ($ip != '') { $args[] = '--ipaddr'; $args[] = (string)$ip; }
            if ($mask != '') { $args[] = '--netmask'; $args[] = (string)$mask; }
        }
        return $this->runHelper($args);
    }

    /**
     * Calcula la dirección de red IPv4 dada la dirección de host IPv4 y los bits de la máscara.
     * Función que devuelve la dirección de red de la ip dada para la máscara dada
     *
     * @param string     $ip         Dirección de host IPv4 en notación decimal con puntos
     * @param string     $mask       Número de bits de la máscara de red
     *
     * @return string    Dirección de red IPv4 calculada
     */
    static function getNetAdress($ip, $mask)
    {
        $octetos_ip = explode('.', $ip);
        $octetos_net = array(0, 0, 0, 0);
        if ($mask <= 0 || $mask > 32) return NULL;
        for ($k = 0; $k < 4 && $mask; $k++) {
            $octetmask = ($mask >= 8) ? 8 : $mask;
            $mask -= $octetmask;
            $octetos_net[$k] = (int)$octetos_ip[$k] & ((0xFF << (8 - $octetmask)) & 0xFF);
        }
        return implode('.', $octetos_net);
    }

    /**
     * Cuenta el número de bits activos de una máscara de red y devuelve la cuenta:
     * 255.255.128.0 => 17
     * Esto asume que la máscara de red está bien formada.
     *
     * @param string    $mask   Máscara IP en notación decimal con puntos
     *
     * @return int      Número de bits activos de la máscara
     */
    static function maskToDecimalFormat($mask)
    {
        $mask = explode(".", $mask);
        $decimal = 0;
        foreach($mask as $octeto) {
            $octeto = (int)$octeto & 0xFF;
            while (($octeto & 0x80) != 0) {
                $octeto = ($octeto << 1) & 0xFF;
                $decimal++;
            }
        }
        return $decimal;
    }
}
?>
