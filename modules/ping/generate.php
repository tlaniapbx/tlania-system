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
$module_name=basename(getcwd());
$documentRoot = $_SERVER["DOCUMENT_ROOT"];
include_once "$documentRoot/libs/paloSantoDB.class.php";
include_once "$documentRoot/libs/paloSantoACL.class.php";
session_name("tlaniaSession");
session_start();
$tlania_user = (isset($_SESSION["tlania_user"]))?$_SESSION["tlania_user"]:null;
$pDB = new paloDB("sqlite3:////var/www/db/acl.db");
$pACL = new paloACL($pDB);
$isUserAuth = $pACL->isUserAuthorized($tlania_user,"access",$module_name);
unset($_SESSION);
session_commit();
if(!$isUserAuth) { die('Unauthorized'); }

include_once __DIR__.'/libs/pingCommand.php';

// documento con los colores del tema: el marco no hereda los estilos de la página
echo ping_result_head();
$cmd = ping_build_command((string)($_REQUEST['send'] ?? ''), (string)($_REQUEST['hostname'] ?? ''));
if (is_null($cmd)) {
    echo htmlspecialchars('Invalid request');
    echo ping_result_tail();
    exit;
}

// arreglo argv: sin shell, opciones fijas, host tras "--"
$pipes = NULL;
$proc = proc_open($cmd, array(
    0 => array('file', '/dev/null', 'r'),
    1 => array('pipe', 'w'),
    2 => array('redirect', 1),
), $pipes);
if (!is_resource($proc)) {
    echo htmlspecialchars('Failed to run '.$cmd[0]);
    echo ping_result_tail();
    exit;
}
while (($line = fgets($pipes[1])) !== FALSE) {
    echo htmlspecialchars(rtrim($line, "\n"))."<br>\n";
    if (ob_get_level() > 0) ob_flush();
    flush();
}
fclose($pipes[1]);
proc_close($proc);
echo ping_result_tail();
?>
