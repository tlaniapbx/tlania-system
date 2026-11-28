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
  | Issabel version 0.5                                                  |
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
  $Id: index.php,v 1.1 2007/01/09 23:49:36 alex Exp $
*/
require_once dirname(__DIR__, 2).'/libs/DashboardHelper.class.php';

class Applet_TelephonyHardware
{
    function handleJSON_getContent($smarty, $module_name, $appletlist)
    {
        /* Se cierra la sesión para quitar el candado sobre la sesión y permitir
         * que otras operaciones ajax puedan funcionar. */
        session_commit();
        
        $respuesta = array(
            'status'    =>  'success',
            'message'   =>  '(no message)',
        );

        // DAHDI todavía no tiene paquete para EL10 (D6): sin herramientas no hay hardware de telefonía
        $bDahdi = is_executable('/usr/sbin/dahdi_hardware');
        // Solo detección local: el registro de tarjetas en el webservice del proyecto original se eliminó (Tlania T3.4)
        $smarty->assign(array(
            'LABEL_CARD_NOT_FOUND'  =>  $bDahdi ? _tr('Cards no found') : _tr('No telephony hardware detected'),
        ));

        // Listar las tarjetas visibles por el sistema (sólo DAHDI)
        $tarjetas = array();
        $output = '';
        if ($bDahdi) DashboardHelper::runCommand(array('/usr/sbin/dahdi_hardware'), $output);
        $lineas = array_filter(explode("\n", (string)$output), 'strlen');
        $db = (count($lineas) > 0) ? $this->_getdb() : NULL;
        foreach ($lineas as $s) {
            $regs = NULL;
            if (preg_match('/([a-z0-9\:\.\-\_]*)\s+([a-z0-9\:\.\-\_\+]*)\s+([a-z0-9\:\.\-\_]*) (.*)/', $s, $regs)) {
                $cardinfo = array(
                    'index'     => count($tarjetas) + 1,
                    'hwd'       => $regs[1],
                    'module'    => $regs[2],
                    'vendor'    => $regs[3],
                    'card'      => $regs[4],
                    'num_serie' => '',
                );
                
                $tupla = $db->getFirstRowQuery(
                    'SELECT num_serie FROM car_system WHERE hwd = ? AND data = ?',
                    TRUE, array($cardinfo['hwd'], $cardinfo['card']));
                if (is_array($tupla) && count($tupla) > 0) {
                	$cardinfo['num_serie'] = $tupla['num_serie'];
                } else {
                	$db->genQuery(
                        'INSERT INTO car_system (hwd, module, vendor, num_serie, data) '.
                        'VALUES (?, ?, ?, "", ?)',
                        array($cardinfo['hwd'], $cardinfo['module'], $cardinfo['vendor'], $cardinfo['card']));
                }
                $tarjetas[] = $cardinfo;
            }            
        }
        $smarty->assign('telephonycards', $tarjetas);

        $local_templates_dir = dirname($_SERVER['SCRIPT_FILENAME'])."/modules/$module_name/applets/TelephonyHardware/tpl";
        $respuesta['html'] = $smarty->fetch("$local_templates_dir/telephonyhardware.tpl");
    
        $json = new Services_JSON();
        Header('Content-Type: application/json');
        return $json->encode($respuesta);
    }
    
    private function _getdb()
    {
    	global $arrConf;
        return new paloDB("sqlite3:///{$arrConf['tlania_dbdir']}/hardware_detector.db");
    }
}
?>
