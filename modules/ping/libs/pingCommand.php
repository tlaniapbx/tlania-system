<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-19.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2017 Issabel Foundation
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0.0                                                |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2017 Issabel Foundation                                |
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
  | The Initial Developer is Issabel Foundation                          |
  +----------------------------------------------------------------------+
*/

/**
 * Valida un destino de ping/tracepath: una dirección IPv4/IPv6 o un nombre
 * de host RFC 1123. Las comillas simples circundantes (enviadas por versiones anteriores del
 * módulo) se aceptan y se eliminan. Devuelve el host o NULL.
 */
function ping_validate_host($sHost)
{
    if (!is_string($sHost)) return NULL;
    $sHost = trim($sHost);
    if (strlen($sHost) >= 2 && $sHost[0] == "'" && substr($sHost, -1) == "'")
        $sHost = substr($sHost, 1, -1);
    if ($sHost === '' || strlen($sHost) > 253) return NULL;
    if (filter_var($sHost, FILTER_VALIDATE_IP) !== FALSE) return $sHost;
    foreach (explode('.', $sHost) as $label) {
        if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $label)) return NULL;
    }
    return $sHost;
}

/**
 * Construye el argv (sin shell) para un diagnóstico de red. Las opciones son fijas;
 * el host se pasa tras "--" para que nunca pueda interpretarse como una opción.
 *
 * @param string $sSend 'ping' o 'tracepath'
 * @param string $sHost host de destino
 *
 * @return array|NULL argv, o NULL si la petición es inválida
 */
function ping_build_command($sSend, $sHost)
{
    $sHost = ping_validate_host($sHost);
    if (is_null($sHost)) return NULL;
    switch ($sSend) {
    case 'ping':
        return array('/usr/bin/ping', '-c', '4', '--', $sHost);
    case 'tracepath':
        return array('/usr/bin/tracepath', '--', $sHost);
    }
    return NULL;
}
?>
