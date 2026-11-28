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
  $Id: index.php, Mon 06 May 2024 02:01:22 PM EDT, nicolas@issabel.com
*/

function _moduleContent(&$smarty, $module_name) {
//include module files
    include_once "modules/$module_name/configs/default.conf.php";

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);
    //ruta de la carpeta de plantillas personalizadas
    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir=(isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];
    $smarty->assign("icon","modules/$module_name/images/system_shutdown.png");
    $smarty->assign("title",_tr("Shutdown"));
    if(isset($_POST['submit_accept'])) {
        $ipaddr = $_SERVER['REMOTE_ADDR'];
        $user = isset($_SESSION['tlania_user']) ? $_SESSION['tlania_user'] : 'unknown';
        $mode = isset($_POST['shutdown_mode']) ? $_POST['shutdown_mode'] : '';
        $cmd = shutdown_command($mode);
        $smarty->assign("SHUTDOWN_PROGRESS", _tr("Shutdown in progress"));
        $smarty->assign("MSG_LINK", _tr("Continue"));
        if (is_null($cmd)) {
            $smarty->assign("SHUTDOWN_MSG", _tr("Invalid mode"));
        } else {
            $halt = ($mode == '1');
            writeLOG("audit.log", "SHUTDOWN $user: User $user requested ".($halt ? 'SHUTDOWN' : 'RESTART')." from $ipaddr.");
            if (shutdown_run($cmd) !== 0) {
                $smarty->assign("SHUTDOWN_MSG", $halt
                    ? _tr("There was a problem sending the shutdown signal.")
                    : _tr("There was a problem sending the reboot signal."));
            } else {
                $smarty->assign("SHUTDOWN_MSG", $halt
                    ? _tr("Your system in shutting down now. Please, try again later.")
                    : _tr("The reboot signal has been sent correctly."));
            }
        }
        $salida = $smarty->fetch("file:$local_templates_dir/shutdown_in_progress.tpl");
    } else {
        $smarty->assign("ACCEPT", _tr("Accept"));
        $smarty->assign("CONFIRM_CONTINUE", _tr("Are you sure you wish to continue?"));
        $smarty->assign("HALT", _tr("Halt"));
        $smarty->assign("REBOOT", _tr("Reboot"));
        $salida = $smarty->fetch("file:$local_templates_dir/shutdown.tpl");
    }

    return $salida;
}

/* argv para apagar ('1') o reiniciar ('2') en un minuto, NULL para cualquier otro modo.
 * shutdown lo programa por sí mismo (systemd-logind), de modo que la página se sirve antes de que
 * el sistema se apague; /sbin/shutdown es la ruta que el sudoers del framework
 * permite ejecutar al usuario asterisk. */
function shutdown_command($mode)
{
    $flags = array('1' => '-h', '2' => '-r');
    if (!is_string($mode) || !isset($flags[$mode])) return NULL;
    return array('/usr/bin/sudo', '-n', '/sbin/shutdown', $flags[$mode], '+1');
}

/* Ejecuta un arreglo argv sin shell; devuelve su estado de salida */
function shutdown_run(array $cmd)
{
    $p = proc_open($cmd, array(0 => array('file', '/dev/null', 'r'),
        1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
    if (!is_resource($p)) return -1;
    return proc_close($p);
}
