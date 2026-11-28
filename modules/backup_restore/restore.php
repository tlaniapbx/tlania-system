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
 * SPDX-FileCopyrightText: Copyright (c) 2023 Issabel Foundation
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5.0.0                                                |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2023 Issabel Foundation                                |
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
include_once "$documentRoot/modules/$module_name/configs/default.conf.php";
session_name("tlaniaSession");
session_start();
$tlania_user = (isset($_SESSION["tlania_user"]))?$_SESSION["tlania_user"]:null;
$pDB = new paloDB("sqlite3:////var/www/db/acl.db");
$pACL = new paloACL($pDB);
$isUserAuth = $pACL->isUserAuthorized($tlania_user,"access",$module_name);
unset($_SESSION);
session_commit();
if(!$isUserAuth) { die('Unauthorized'); }

$backup_dir = $arrConfModule['dir'];
include_once "$documentRoot/modules/$module_name/libs/backupFiles.lib.php";

echo "<html><head></head><body>";

if (isset($_REQUEST['filename'])) {
    $filename = (string)$_REQUEST['filename'];
    if (backup_restore_resolve($backup_dir, $filename) !== FALSE) {
        echo "<div style='font-family: \"Lucida Console\", Monaco, monospace'>";
        $padSize = (int)ini_get('output_buffering');

        // solo argv: el helper valida el nombre de nuevo como root
        $proc = proc_open(
            array('/usr/bin/tlania-helper', 'migration', $filename),
            array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1)),
            $pipes);
        if (is_resource($proc)) {
            while (($line = fgets($pipes[1])) !== FALSE) {
                $line = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
                if (preg_match("/^Error/i", $line)) {
                    $line = '<span style="color:red;">'.$line.'</span>';
                }
                echo str_pad("$line<br>", $padSize);
                if (ob_get_level() > 0) ob_flush();
                flush();
            }
            fclose($pipes[1]);
            if (proc_close($proc) != 0) echo "Error!\n";
        } else {
            echo "Error!\n";
        }

        echo "</div>";
        echo "<script>window.parent.document.getElementById('loader').style.display='none';window.parent.document.getElementById('check').style.display='block';parent.clearInterval(parent.pepe);</script>";

    } else {
        echo htmlspecialchars($filename, ENT_QUOTES, 'UTF-8')." is not a file";
    }
}
echo "</body></html>";
