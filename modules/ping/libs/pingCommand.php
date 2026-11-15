<?php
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
 * Validate a ping/tracepath target: an IPv4/IPv6 address or an RFC 1123
 * host name. Surrounding single quotes (sent by older versions of the
 * module) are accepted and removed. Returns the host or NULL.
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
 * Build the argv (no shell) for a network diagnostic. Options are fixed;
 * the host is passed after "--" so it can never be read as an option.
 *
 * @param string $sSend 'ping' or 'tracepath'
 * @param string $sHost target host
 *
 * @return array|NULL argv, or NULL if the request is invalid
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
