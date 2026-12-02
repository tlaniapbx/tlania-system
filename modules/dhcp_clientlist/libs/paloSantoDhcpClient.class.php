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
  | Issabel version 1.5-9                                                |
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
  $Id: paloSantoDhcpClient.class.php, Thu 20 May 2021 09:04:46 AM EDT, nicolas@issabel.com
*/
class paloSantoDhcpClienList {
    var $_DB;
    var $errMsg;

    function __construct(&$pDB)
    {
        // Se recibe como parámetro una referencia a una conexión paloDB
        if (is_object($pDB)) {
            $this->_DB =& $pDB;
            $this->errMsg = $this->_DB->errMsg;
        } else {
            $dsn = (string)$pDB;
            $this->_DB = new paloDB($dsn);

            if (!$this->_DB->connStatus) {
                $this->errMsg = $this->_DB->errMsg;
                // debo llenar alguna variable de error
            } else {
                // debo llenar alguna variable de error
            }
        }
    }


    /**
     * Lista las concesiones DHCP de Kea DHCPv4. Los archivos de concesiones memfile solo son
     * legibles por root/kea, por lo que los vuelca el helper dhcpconfig.
     *
     * @return array    concesiones indexadas desde 1 (iphost, macaddress, hostname,
     *                  date_starts, date_ends, estado de enlace)
     */
    function getDhcpClientList()
    {
        $this->errMsg = '';
        $pipes = NULL;
        $proc = @proc_open(array('/usr/bin/tlania-helper', 'dhcpconfig', '--dumpleases'), array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ), $pipes);
        if (!is_resource($proc)) {
            $this->errMsg = 'Failed to run tlania-helper';
            return array();
        }
        $csv = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($proc) != 0) {
            $this->errMsg = trim((string)$err);
            return array();
        }
        return self::parseKeaLeases((string)$csv, time());
    }

    /**
     * Analiza el CSV de concesiones memfile DHCPv4 de Kea (uno o más archivos concatenados en
     * orden de carga, cada uno con su línea de cabecera). Las columnas se localizan por la
     * cabecera: address,hwaddr,client_id,valid_lifetime,expire,subnet_id,
     * fqdn_fwd,fqdn_rev,hostname,state,... El archivo es de solo anexado, por lo que la
     * última entrada de una dirección prevalece; valid_lifetime 0 marca una concesión eliminada.
     * state: 0 por defecto, 1 rechazada, 2 expirada-recuperada.
     *
     * @param   string  $csv    contenido del CSV
     * @param   int     $now    hora UNIX actual
     *
     * @return  array   concesiones indexadas desde 1
     */
    static function parseKeaLeases($csv, $now)
    {
        $byAddress = array();
        $cols = NULL;
        foreach (preg_split('/\r?\n/', $csv) as $line) {
            if (trim($line) == '') continue;
            $f = str_getcsv($line, ',', '"', '');
            if ($f[0] == 'address') {
                $cols = array_flip($f);
                continue;
            }
            if (is_null($cols) || !isset($cols['hwaddr'], $cols['valid_lifetime'], $cols['expire'])) continue;
            $address = $f[$cols['address']];
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) continue;
            $get = function ($k) use ($f, $cols) {
                return (isset($cols[$k]) && isset($f[$cols[$k]])) ? $f[$cols[$k]] : '';
            };
            // La última entrada prevalece; la dirección conserva su primera posición
            $byAddress[$address] = array(
                'hwaddr'    =>  $get('hwaddr'),
                'valid'     =>  (int)$get('valid_lifetime'),
                'expire'    =>  (int)$get('expire'),
                'hostname'  =>  $get('hostname'),
                'state'     =>  (int)$get('state'),
            );
        }

        $data = array();
        $i = 0;    // Por compat, la lista empieza desde 1
        foreach ($byAddress as $address => $l) {
            if ($l['valid'] == 0) continue;     // concesión eliminada
            if ($l['state'] == 1) {
                $sState = 'declined';
            } elseif ($l['state'] == 0 && $l['expire'] > $now) {
                $sState = 'active';
            } else {
                $sState = 'free';
            }
            $data[++$i] = array(
                'iphost'        =>  $address,
                'macaddress'    =>  preg_match('/^[[:xdigit:]]{2}(:[[:xdigit:]]{2}){5}$/', $l['hwaddr']) ? strtolower($l['hwaddr']) : '',
                'hostname'      =>  preg_match('/^[A-Za-z0-9._-]{1,253}$/', $l['hostname']) ? $l['hostname'] : '',
                'date_starts'   =>  date('Y/m/d H:i:s', $l['expire'] - $l['valid']),
                'date_ends'     =>  date('Y/m/d H:i:s', $l['expire']),
                'binding state' =>  $sState,
            );
        }
        return $data;
    }

    function getDhcpClientListById($id)
    {
        $result = array();
        $id = ctype_digit((string)$id) ? (int)$id : 0;
        $arrResult = $this->getDhcpClientList();

        if ($id >= 1 && $id <= count($arrResult)) {
            $result = $arrResult[$id];
            if (!isset($result['date_ends']) || $result['date_ends'] == '') $result['date_ends'] = 'never';
        }

        return $result;
    }
}
?>
