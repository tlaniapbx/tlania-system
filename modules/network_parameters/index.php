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
 * SPDX-FileCopyrightText: Copyright (c) 2018 Issabel Foundation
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
  | Copyright (c) 2018 Issabel Foundation                                |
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
  $Id: index.php, Thu 15 Nov 2018 09:16:29 AM EST, nicolas@issabel.com
*/
function _moduleContent(&$smarty, $module_name)
{
    include_once "libs/paloSantoForm.class.php";
    include_once "libs/paloSantoNetwork.class.php";
    include_once "libs/paloSantoGrid.class.php";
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

    // Nombres de diccionario para las interfaces VLAN UCS Micro
    $vlan_dictionary = array();
    $vlan_dictionary['eth0.100']='WAN';
    $vlan_dictionary['eth0.200']='LAN';

    $pNet = new paloNetwork();
    $arrEths = $pNet->obtener_interfases_red_fisicas();
    $nics = array();
    foreach($arrEths as $iface=>$idata) {
        $nicname = isset($vlan_dictionary[$idata['Name']])?$vlan_dictionary[$idata['Name']]:$idata['Name'];
        $nics[$iface]=$nicname;
    }

    $arrFormNetwork  = array("host"         => array("LABEL"                  => ""._tr('Host')." (Ex. host.example.com)",
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "domain",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "dns1"         => array("LABEL"                  => _tr("Primary DNS"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "ip",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "dns2"         => array("LABEL"                  => _tr("Secondary DNS"),
                                                     "REQUIRED"               => "no",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "ip",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "gateway"      => array("LABEL"                  => _tr("Default Gateway"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "ip",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "gateway_dev"  => array("LABEL"                  => _tr("Gateway Device"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "SELECT",
                                                     "INPUT_EXTRA_PARAM"      => $nics,
                                                     "VALIDATION_TYPE"        => "text",
                                                     "VALIDATION_EXTRA_PARAM" => ""),

);

    $arrFormInterfase = array("ip"          => array("LABEL"                  => _tr("IP Address"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "ip",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "mask"         => array("LABEL"                  => _tr("Network Mask"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "TEXT",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "mask",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "type"         => array("LABEL"                  => _tr("Interface Type"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "RADIO",
                                                     "INPUT_EXTRA_PARAM"      => array("static" => "Static", "dhcp" => "DHCP"),
                                                     "VALIDATION_TYPE"        => "text",
                                                     "VALIDATION_EXTRA_PARAM" => ""),
                             "dev_id"       => array("LABEL"                  => _tr("Device"),
                                                     "REQUIRED"               => "yes",
                                                     "INPUT_TYPE"             => "HIDDEN",
                                                     "INPUT_EXTRA_PARAM"      => "",
                                                     "VALIDATION_TYPE"        => "ereg",
                                                     "VALIDATION_EXTRA_PARAM" => "^[[:alnum:]\.-]+$"));

    $strReturn ="";
    $arrNetworkData = array('dns1' => '', 'dns2' => '', 'host' => '', 'gateway' => '', 'gateway_dev' => '');


    // MANEJO DE ACCIONES

    if(isset($_POST['edit'])) {

        $arrNetwork = $pNet->obtener_configuracion_red();

        if(is_array($arrNetwork)) {
            $arrNetworkData['dns1'] = isset($arrNetwork['dns'][0])?$arrNetwork['dns'][0]:'';
            $arrNetworkData['dns2'] = isset($arrNetwork['dns'][1])?$arrNetwork['dns'][1]:'';
            $arrNetworkData['host'] = isset($arrNetwork['host'])?$arrNetwork['host']:'';
            $arrNetworkData['gateway'] = isset($arrNetwork['gateway'])?$arrNetwork['gateway']:'';
            $arrNetworkData['gateway_dev'] = isset($arrNetwork['gateway_dev'])?$arrNetwork['gateway_dev']:'';
        }

        $oForm = new paloForm($smarty, $arrFormNetwork);
        $smarty->assign("ETHERNET_INTERFASES_LIST", "");
        $smarty->assign("CANCEL", _tr("Cancel"));
        $smarty->assign("SAVE", _tr("Save"));
        $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
	$smarty->assign("icon","modules/network_parameters/images/system_network_network_parameters.png");
        $strReturn = $oForm->fetchForm("$local_templates_dir/network.tpl", _tr("Network Parameters"), $arrNetworkData);

    } else if(isset($_POST['save_network_changes'])) {

        $oForm = new paloForm($smarty, $arrFormNetwork);

        if($oForm->validateForm($_POST)) {
            $arrNetConf['host'] = trim((string)($_POST['host'] ?? ''));
            $arrNetConf['dns_ip_1'] = trim((string)($_POST['dns1'] ?? ''));
            $arrNetConf['dns_ip_2'] = trim((string)($_POST['dns2'] ?? ''));
            $arrNetConf['gateway_ip'] = trim((string)($_POST['gateway'] ?? ''));
            $arrNetConf['gateway_dev'] = (string)($_POST['gateway_dev'] ?? '');
            // Solo se aceptan los dispositivos ofrecidos en el formulario
            if (!isset($nics[$arrNetConf['gateway_dev']])) $arrNetConf['gateway_dev'] = '';
            if(!$pNet->escribir_configuracion_red_sistema($arrNetConf)) {
                $smarty->assign("mb_title", _tr("ERROR"));
                $smarty->assign("mb_message", nl2br(htmlspecialchars($pNet->errMsg)));
                $smarty->assign("CANCEL", _tr("Cancel"));
                $smarty->assign("SAVE", _tr("Save"));
                $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
                $smarty->assign("ETHERNET_INTERFASES_LIST", "");
                $strReturn=$oForm->fetchForm("$local_templates_dir/network.tpl", _tr("Network Parameters"), $_POST);
            } else {
                header("Location: index.php?menu=network");
            }
        } else {
            // Error
            $smarty->assign("mb_title", _tr("Validation Error"));
            $arrErrores=$oForm->arrErroresValidacion;
            $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br>";
            foreach($arrErrores as $k=>$v) {
                $strErrorMsg .= htmlspecialchars((string)$k).", ";
            }
            $strErrorMsg .= "";
            $smarty->assign("mb_message", $strErrorMsg);
            $smarty->assign("CANCEL", _tr("Cancel"));
            $smarty->assign("SAVE", _tr("Save"));
            $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
            $smarty->assign("ETHERNET_INTERFASES_LIST", "");
            $strReturn=$oForm->fetchForm("$local_templates_dir/network.tpl", _tr("Network Parameters"), $_POST);
        }
	$smarty->assign("icon","modules/network_parameters/images/system_network_network_parameters.png");
        // Se aplasto el boton de grabar los cambios en la red

    } else if(isset($_POST['cancel_interfase_edit'])) {

        header("Location: index.php?menu=network");

    } else if(isset($_POST['save_interfase_changes'])) {

        $oForm = new paloForm($smarty, $arrFormInterfase);

        if($oForm->validateForm($_POST)) {
	    $smarty->assign("icon","modules/network_parameters/images/system_network_network_parameters.png");
            $sDev = (string)($_POST['dev_id'] ?? '');
            $sType = (string)($_POST['type'] ?? '');
            if(!isset($arrEths[$sDev])) {
                $smarty->assign("mb_title", _tr("ERROR"));
                $smarty->assign("mb_message", _tr("Device").": ".htmlspecialchars($sDev));
            } elseif($pNet->escribirConfiguracionInterfaseRed($sDev, $sType, trim((string)($_POST['ip'] ?? '')), trim((string)($_POST['mask'] ?? '')))) {
                header("Location: index.php?menu=network");
            } else {
                $smarty->assign("mb_title", _tr("ERROR"));
                $smarty->assign("mb_message", nl2br(htmlspecialchars($pNet->errMsg)));
                $smarty->assign("CANCEL", _tr("Cancel"));
                $smarty->assign("APPLY_CHANGES", _tr("Apply changes"));
                $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
                $smarty->assign("EDIT_PARAMETERS", _tr("Edit Network Parameters"));
                $smarty->assign("CONFIRM_EDIT", _tr("Are you sure you want to edit network parameters?"));
                $strReturn=$oForm->fetchForm("$local_templates_dir/network_edit_interfase.tpl", ""._tr('Edit Interface')." \"".htmlspecialchars($sDev)."\"", $_POST);
            }
        } else {
            // Error
            $smarty->assign("mb_title", _tr("Validation Error"));
            $arrErrores=$oForm->arrErroresValidacion;
            $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br>";
            foreach($arrErrores as $k=>$v) {
                $strErrorMsg .= htmlspecialchars((string)$k).", ";
            }
            $strErrorMsg .= "";
            $smarty->assign("mb_message", $strErrorMsg);
            $smarty->assign("CANCEL", _tr("Cancel"));
            $smarty->assign("APPLY_CHANGES", _tr("Apply changes"));
            $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
            $smarty->assign("EDIT_PARAMETERS", _tr("Edit Network Parameters"));
	    $smarty->assign("icon","/modules/$module_name/images/system_hardware_detector.png");
            $smarty->assign("CONFIRM_EDIT", _tr("Are you sure you want to edit network parameters?"));
            $strReturn=$oForm->fetchForm("$local_templates_dir/network_edit_interfase.tpl", ""._tr('Edit Interface')." \"Ethernet ??\"", $_POST);
        }
    } else if(isset($_GET['action']) && $_GET['action'] == "editInterfase") {

        $sId = (string)($_GET['id'] ?? '');
        $arrEth = isset($arrEths[$sId]) ? $arrEths[$sId] : array('Name' => '');
        $arrInterfaseData = array('ip' => '', 'mask' => '', 'type' => 'static', 'dev_id' => '');

        if(isset($arrEths[$sId])) {
            $arrInterfaseData['ip'] = (string)$arrEth['Inet Addr'];
            $arrInterfaseData['mask'] = (string)$arrEth['Mask'];
            $arrInterfaseData['type'] = $arrEth['Type'];
            $arrInterfaseData['dev_id'] = $sId;
        }

        $oForm = new paloForm($smarty, $arrFormInterfase);
        $smarty->assign("CANCEL", _tr("Cancel"));
        $smarty->assign("APPLY_CHANGES", _tr("Apply changes"));
        $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
        $smarty->assign("EDIT_PARAMETERS", _tr("Edit Network Parameters"));
	$smarty->assign("icon","/modules/$module_name/images/system_hardware_detector.png");
        $smarty->assign("CONFIRM_EDIT", _tr("Are you sure you want to edit network parameters?"));
        $strReturn = $oForm->fetchForm("$local_templates_dir/network_edit_interfase.tpl", ""._tr('Edit Interface')." \"" . htmlspecialchars((string)$arrEth['Name']) . "\"", $arrInterfaseData);
    } else {
        // SECCION NETWORK PARAMETERS
        $arrNetwork = $pNet->obtener_configuracion_red();
        if(is_array($arrNetwork)) {
            $arrNetworkData['dns1'] = isset($arrNetwork['dns'][0])?$arrNetwork['dns'][0]:'';
            $arrNetworkData['dns2'] = isset($arrNetwork['dns'][1])?$arrNetwork['dns'][1]:'';
            $arrNetworkData['host'] = isset($arrNetwork['host'])?$arrNetwork['host']:'';
            $arrNetworkData['gateway'] = isset($arrNetwork['gateway'])?$arrNetwork['gateway']:'';
            $arrNetworkData['gateway_dev'] = isset($arrNetwork['gateway_dev'])?$arrNetwork['gateway_dev']:'';
        }

        $oForm = new paloForm($smarty, $arrFormNetwork);
        $oForm->setViewMode();

        // SECCION ETHERNET LIST
        $arrData = array();
        $arrEths = $pNet->obtener_interfases_red_fisicas();
        $end = count($arrEths);

        foreach($arrEths as $idEth=>$arrEth) {

            $nicname = isset($vlan_dictionary[$arrEth['Name']])?$vlan_dictionary[$arrEth['Name']]:$arrEth['Name'];
            $arrTmp    = array();
            $arrTmp[0] = "&nbsp;<a href='?menu=network&action=editInterfase&id=".urlencode($idEth)."'>" . htmlspecialchars($nicname) . "</a>";
            $arrTmp[1] = strtoupper((string)$arrEth['Type']);
            $arrTmp[2] = htmlspecialchars((string)$arrEth['Inet Addr']);
            $arrTmp[3] = htmlspecialchars((string)$arrEth['Mask']);
            $arrTmp[4] = htmlspecialchars((string)$arrEth['HWaddr']);
            $arrTmp[5] = htmlspecialchars(isset($arrEth['HW_info'])?(string)$arrEth['HW_info']:''); //- Deberia acotar este campo pues puede ser muy largo
            $arrTmp[6] = ($arrEth['Running']=="Yes" ? "<font color=green>"._tr("Connected")."</font>" : "<font color=red>"._tr("Not Connected")."</font>");
            $arrData[] = $arrTmp;
        }

        $oGrid = new paloSantoGrid($smarty);
        $oGrid->pagingShow(false);

        $arrGrid = array("title"    => _tr("Ethernet Interfaces List"),
                         "icon"     => "/modules/$module_name/images/system_hardware_detector.png",
                         "width"    => "99%",
                         "start"    => "1",
                         "end"      => $end,
                         "total"    => $end,
                         "columns"  => array(0 => array("name"      => _tr("Device"),
                                                        "property1" => ""),
                                             1 => array("name"      => _tr("Type"),
                                                        "property1" => ""),
                                             2 => array("name"      => _tr("IP"),
                                                        "property1" => ""),
                                             3 => array("name"      => _tr("Mask"),
                                                        "property1" => ""),
                                             4 => array("name"      => _tr("MAC Address"),
                                                        "property1" => ""),
                                             5 => array("name"      => _tr("HW Info"),
                                                        "property1" => ""),
                                             6 => array("name"      => _tr("Status"),
                                                        "property1" => "")
                                            ));

        $htmlGrid = $oGrid->fetchGrid($arrGrid, $arrData);
        $smarty->assign("ETHERNET_INTERFASES_LIST", $htmlGrid);
        $smarty->assign("EDIT_PARAMETERS", _tr("Edit Network Parameters"));
        $smarty->assign("REQUIRED_FIELD", _tr("Required field"));
	$smarty->assign("icon","modules/network_parameters/images/system_network_network_parameters.png");
        // DISPLAY
        $strReturn = $oForm->fetchForm("$local_templates_dir/network.tpl", _tr("Network Parameters"), $arrNetworkData);
    }

    return $strReturn;
}
?>
