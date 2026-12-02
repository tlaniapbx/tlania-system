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
 * SPDX-FileCopyrightText: Copyright (c) 2006 Palosanto Solutions S. A.
 * SPDX-FileCopyrightText: The Initial Developer of the Original Code is PaloSanto Solutions
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2017 Issabel Foundation                                |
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
  $Id: index.php, Tue 19 Sep 2023 02:42:39 PM EDT, nicolas@issabel.com
*/

require_once dirname(__DIR__, 2).'/libs/DashboardHelper.class.php';

class Applet_ProcessesStatus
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

        $smarty->assign(array(
            'sMsgStart'         => _tr('Start process'),
            'sMsgStop'          => _tr('Stop process'),
            'sMsgRestart'       => _tr('Restart process'),
            'sMsgActivate'      => _tr('Enable process'),
            'sMsgDeactivate'    => _tr('Disable process'),
        ));

        $listaIconos = array(
            'Asterisk'  =>  'icon_pbx.png',
            'OpenFire'  =>  'icon_im.png',
            'Prosody'   =>  'icon_im.png',
            'Hylafax'   =>  'icon_fax.png',
            'Postfix'   =>  'icon_email.png',
            'MySQL'     =>  'icon_db.png',
            'Apache'    =>  'icon_www.png',
            'Dialer'    =>  'icon_headphones.png',
        );
        $sIconoDesconocido = 'system.png';

        $arrServices = $this->getStatusServices();
        foreach (array_keys($arrServices) as $sServicio) {
            switch ($arrServices[$sServicio]['status_service']) {
            case 'OK':
                $arrServices[$sServicio]['status_desc'] = _tr('Running');
                $arrServices[$sServicio]['status_color'] = '#006600';
                break;
            case 'Shutdown':
                $arrServices[$sServicio]['status_desc'] = _tr('Not running');
                $arrServices[$sServicio]['status_color'] = '#880000';
                break;
            default:
                $arrServices[$sServicio]['status_desc'] = _tr('Not installed');
                $arrServices[$sServicio]['status_color'] = '#000088';
                break;
            }
            $arrServices[$sServicio]['status_desc'] = strtoupper($arrServices[$sServicio]['status_desc']);
            $arrServices[$sServicio]['icon'] = isset($listaIconos[$sServicio]) ? $listaIconos[$sServicio] : $sIconoDesconocido;
            $arrServices[$sServicio]['name_service'] = _tr($arrServices[$sServicio]['name_service']);
            $arrServices[$sServicio]['status_service_icon'] = (in_array($arrServices[$sServicio]['status_service'], array('OK', 'Shutdown'))) ? 'icon_arrowdown.png' : 'icon_arrowdown-disabled.png';
            $arrServices[$sServicio]['pointer_style'] = (in_array($arrServices[$sServicio]['status_service'], array('OK', 'Shutdown'))) ? 'pointer' : '';
        }
        $smarty->assign('services', $arrServices);

        $local_templates_dir = dirname($_SERVER['SCRIPT_FILENAME'])."/modules/$module_name/applets/ProcessesStatus/tpl";
        $respuesta['html'] = $smarty->fetch("$local_templates_dir/process_status.tpl");
    
        $json = new Services_JSON();
        Header('Content-Type: application/json');
        return $json->encode($respuesta);
    }

    function handleJSON_processcontrol_stop($smarty, $module_name, $appletlist)
    {
        return $this->_controlServicio('stop');
    }

    function handleJSON_processcontrol_start($smarty, $module_name, $appletlist)
    {
        return $this->_controlServicio('start');
    }

    function handleJSON_processcontrol_restart($smarty, $module_name, $appletlist)
    {
        return $this->_controlServicio('restart');
    }

    function handleJSON_processcontrol_activate($smarty, $module_name, $appletlist)
    {
        return $this->_controlServicio('on');
    }

    function handleJSON_processcontrol_deactivate($smarty, $module_name, $appletlist)
    {
        return $this->_controlServicio('off');
    }

    private function _controlServicio($sAccion)
    {
        global $arrConf;
        
        $respuesta = array(
            'status'    =>  'success',
            'message'   =>  '(no message)',
        );

        $acciones = array('start', 'restart', 'stop', 'on', 'off');
        if (!isset($_REQUEST['process'])) {
            $respuesta['status'] = 'error';
            $respuesta['message'] = _tr('Invalid request');
        } elseif (!is_string($_REQUEST['process']) ||
            !isset(self::$_serviceList[$_REQUEST['process']])) {
            $respuesta['status'] = 'error';
            $respuesta['message'] = _tr('Invalid service');
        } elseif (!in_array($sAccion, $acciones)) {
            $respuesta['status'] = 'error';
            $respuesta['message'] = _tr('Invalid process action');
        } else {
            $pDBACL = new paloDB($arrConf['tlania_dsn']['acl']);
            if (!empty($pDBACL->errMsg)) {
                $respuesta['status'] = 'error';
                $respuesta['message'] = "ERROR DE DB: $pDBACL->errMsg";
            } else {
                $pACL = new paloACL($pDBACL);
                if (!empty($pACL->errMsg)) {
                    $respuesta['status'] = 'error';
                    $respuesta['message'] = "ERROR DE ACL: $pACL->errMsg";
                } elseif (!$pACL->isUserAdministratorGroup($_SESSION['tlania_user'])) {
                    $respuesta['status'] = 'error';
                    $respuesta['message'] = _tr('Process control restricted to administrators');
                } else {
                    $flag = 0;
                    $sServicio = $_REQUEST['process'];
                    // El nombre de la unidad proviene de la lista fija de arriba, nunca de la petición
                    $sUnit = $this->_unitForService($sServicio);
                    if (($sAccion == 'off') || ($sAccion == 'on')) {
                        DashboardHelper::runCommand(array('/usr/bin/tlania-helper',
                            'rchkconfig', '--level', '3', $sUnit, $sAccion));

                        $arrServices = $this->getStatusServices();
                        $sEstado = isset($arrServices[$sServicio]) ? $arrServices[$sServicio]['status_service'] : 'Not_exists';
                        if ((($sEstado == "Shutdown") && ($sAccion == 'on')) ||
                            (($sEstado == "OK") && ($sAccion == 'off')))
                            $sAccion = ($sAccion == 'off') ? 'stop' : 'start';
                        else
                            $flag = 1;
                    }
                    /* tlania-service (framework) ejecuta systemctl <verbo> <unidad> con los
                     * descriptores adicionales cerrados; sudoers permite exactamente
                     * sudo -n -u root /usr/sbin/tlania-service <unidad> <verbo>. */
                    if ($flag != 1)
                        DashboardHelper::runCommand(array('sudo', '-n', '-u', 'root',
                            '/usr/sbin/tlania-service', $sUnit, $sAccion));
                }
            }
        }
 
        $json = new Services_JSON();
        Header('Content-Type: application/json');
        return $json->encode($respuesta);
    }

    /* Servicios mostrados en el applet: nombre => (unidades candidatas, etiqueta, opcional).
     * Los servicios opcionales se listan solo cuando su unidad está instalada. */
    private static $_serviceList = array(
        'Asterisk'  =>  array(array('asterisk'),            'Telephony Service',         FALSE),
        'OpenFire'  =>  array(array('openfire'),            'Instant Messaging Service', TRUE),
        'Prosody'   =>  array(array('prosody'),             'Instant Messaging Service', TRUE),
        'Hylafax'   =>  array(array('hylafax'),             'Fax Service',               TRUE),
        'Postfix'   =>  array(array('postfix'),             'Email Service',             FALSE),
        'MySQL'     =>  array(array('mariadb', 'mysqld'),   'Database Service',          FALSE),
        'Apache'    =>  array(array('apache2', 'httpd'),    'Web Server',                FALSE),
        'Dialer'    =>  array(array('tlaniadialer'),       'Call Center CE',            TRUE),
    );

    /* Unidad instalada para una clave de servicio, o el nombre del primer candidato. */
    private function _unitForService($sServicio)
    {
        $candidates = self::$_serviceList[$sServicio][0];
        $unit = DashboardHelper::findUnit($candidates);
        return is_null($unit) ? $candidates[0] : $unit;
    }

    private function getStatusServices()
    {
        $installed = array();
        foreach (self::$_serviceList as $key => $info) {
            $unit = DashboardHelper::findUnit($info[0]);
            if (is_null($unit) && $info[2]) continue;
            $installed[$key] = $unit;
        }
        // Solo se muestra un servidor de mensajería instantánea
        if (isset($installed['OpenFire'])) unset($installed['Prosody']);

        $units = array_values(array_filter($installed, 'is_string'));
        $active = DashboardHelper::systemctlQuery('is-active', $units);
        $enabled = DashboardHelper::systemctlQuery('is-enabled', $units);

        $arrSERVICES = array();
        foreach ($installed as $key => $unit) {
            if (is_null($unit)) {
                $status = 'Not_exists';
            } else {
                $state = isset($active[$unit]) ? $active[$unit] : 'unknown';
                $status = in_array($state, array('active', 'reloading', 'activating')) ? 'OK' : 'Shutdown';
            }
            $arrSERVICES[$key] = array(
                'status_service'    =>  $status,
                'activate'          =>  (!is_null($unit) && isset($enabled[$unit]) &&
                    in_array($enabled[$unit], array('enabled', 'enabled-runtime', 'alias'))) ? 1 : 0,
                'name_service'      =>  self::$_serviceList[$key][1],
            );
        }
        return $arrSERVICES;
    }
}
?>
