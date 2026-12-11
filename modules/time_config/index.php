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
  $Id: index.php, Thu 08 Jul 2021 05:40:56 PM EDT, nicolas@issabel.com
*/
require_once "libs/misc.lib.php";

function _moduleContent(&$smarty, $module_name)
{
    //include module files
    include_once "libs/paloSantoForm.class.php" ;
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



    $smarty->assign("TIME_TITULO",_tr("Date and Time Configuration"));
    $smarty->assign("INDEX_HORA_SERVIDOR",_tr("Current Datetime"));
    $smarty->assign("TIME_NUEVA_FECHA",_tr("New Date"));
    $smarty->assign("TIME_NUEVA_HORA",_tr("New Time"));
    $smarty->assign("TIME_NUEVA_ZONA",_tr("New Timezone"));
    $smarty->assign("INDEX_ACTUALIZAR",_tr("Apply changes"));
    $smarty->assign("TIME_MSG_1", _tr("The change of date and time can concern important  system processes.").'  '._tr("Are you sure you wish to continue?"));

    $oForm = new paloForm($smarty, time_config_form_fields());

	// Zonas horarias ofrecidas: columna 3 de /usr/share/zoneinfo/zone.tab. El
	// helper privilegiado dateconfig valida la elección de nuevo y la aplica
	// con timedatectl.
	$listaZonas = time_config_zone_list('/usr/share/zoneinfo/zone.tab');

	$sZonaActual = get_default_timezone();  // <-- requiere framework >= 2.5.0-6

	if (isset($_POST['Actualizar'])) {
//		print '<pre>';print_r($_POST);print '</pre>';

        $date = getParameter("date");
        $date = translateDate((string)$date);
        $date = explode("-",$date);
        $month = "";
        $year = "";
        $day = "";

        if(isset($date[0]) && isset($date[1]) && isset($date[2])){
            $month = $date[1];
            $day = $date[2];
            $year = $date[0];
        }
		// Validación básica
		$listaVars = array(
	//		'ServerDate_Year'	=>	'^[[:digit:]]{4}$',
	//		'ServerDate_Month'	=>	'^[[:digit:]]{1,2}$',
	//		'ServerDate_Day'	=>	'^[[:digit:]]{1,2}$',
			'ServerDate_Hour'	=>	'^[[:digit:]]{1,2}$',
			'ServerDate_Minute'	=>	'^[[:digit:]]{1,2}$',
			'ServerDate_Second'	=>	'^[[:digit:]]{1,2}$',
		);
		$bValido = TRUE;
		foreach ($listaVars as $sVar => $sReg) {
			if (!isset($_POST[$sVar]) || !is_string($_POST[$sVar]) || !preg_match("/$sReg/", $_POST[$sVar])) {
				$bValido = FALSE;
			}
		}
        if(!preg_match('/^[[:digit:]]{4}$/',$year))
            $bValido = FALSE;
        if(!preg_match('/^[[:digit:]]{1,2}$/',$month))
            $bValido = FALSE;
        if(!preg_match('/^[[:digit:]]{1,2}$/',$day))
            $bValido = FALSE;
		if ($bValido && !checkdate($month, $day, $year)) $bValido = FALSE;

		// Validación de zona horaria nueva
		$sZonaNueva = isset($_POST['TimeZone']) ? $_POST['TimeZone'] : $sZonaActual;
		if (!is_array($listaZonas) || !in_array($sZonaNueva, $listaZonas, TRUE)) $sZonaNueva = $sZonaActual;

		if (!$bValido) {
			// Fecha u hora no válida: el mensaje se traduce con _tr() desde lang/es.lang.
			$smarty->assign("mb_message", _tr('Date not valid'));
		} else {
            /* En caso de cambiar la zona horaria, el cambio debe de hacerse
             * DESPUÉS de setear la hora, porque el usuario espera que la hora
             * mostrada luego del cambio salte por la cantidad adecuada según
             * el cambio de zona. */
            /* El reloj solo se ajusta cuando el administrador cambió los campos de fecha
             * u hora (configurar_hora=1, establecido por javascript.js):
             * ajustarlo desactiva la sincronización NTP. Cambiar solo la
             * zona horaria mantiene NTP como está. */
            if ($bValido && time_config_time_requested($_POST)) {
                $fecha = sprintf('%04d-%02d-%02d %02d:%02d:%02d',
                    $year, $month, $day, $_POST['ServerDate_Hour'],
                    $_POST['ServerDate_Minute'], $_POST['ServerDate_Second']);
                $output = $ret_val = NULL;
                exec('/usr/bin/tlania-helper dateconfig --datetime '.escapeshellarg($fecha).' 2>&1',
                    $output, $ret_val);

                if ($ret_val == 0) {
                    $smarty->assign('mb_message', _tr('System time changed successfully'));
                } else {
                    $smarty->assign('mb_message', _tr('System time can not be changed')." - <br/>".implode('<br/>', array_map('htmlspecialchars', $output)));
                    $bValido = FALSE;
                }
            }

            if ($bValido && $sZonaNueva != $sZonaActual) {
                $sComando = '/usr/bin/tlania-helper dateconfig'.
                    ' --timezone '.escapeshellarg($sZonaNueva).
                    ' 2>&1';
                $output = $ret = NULL;
                exec($sComando, $output, $ret);
                if ($ret != 0) {
                    $smarty->assign('mb_message', _tr('Failed to change timezone').' - '.implode('<br/>', array_map('htmlspecialchars', $output)));
                    $bValido = FALSE;
                } else {
                    $sZonaActual = $sZonaNueva;
                    $smarty->assign('mb_message', _tr('System time changed successfully'));

                    // Actualizar zona horaria para date()
                    date_default_timezone_set($sZonaActual);
                }
			}
		}
	}
    $sContenido = '';

    $smarty->assign("CURRENT_DATETIME", time_config_js_datetime(time()));
    $smarty->assign('LISTA_ZONAS', $listaZonas);
    $smarty->assign('ZONA_ACTUAL', $sZonaActual);
    $smarty->assign("icon","modules/$module_name/images/system_preferences_datetime.png");
    // El campo envía la abreviatura del mes en inglés, como espera translateDate()
	$sContenido .= $oForm->fetchForm("$local_templates_dir/time.tpl", _tr('Date and Time Configuration'),
        array_merge($_POST, array('date' => date('d M Y'))));
	return $sContenido;
}

/* A-14: «Nueva Fecha» es el campo DATE de paloForm, como en Vacaciones: muestra el mes
 * en el idioma activo («09 dic 2026») y envía la abreviatura en inglés («09 Dec 2026»). */
function time_config_form_fields()
{
    return array(
        'date' => array(
            'LABEL'                  => _tr('New Date'),
            'REQUIRED'               => 'no',
            'INPUT_TYPE'             => 'DATE',
            'INPUT_EXTRA_PARAM'      => array('FORMAT' => '%d %b %Y'),
            'VALIDATION_TYPE'        => 'text',
            'VALIDATION_EXTRA_PARAM' => '',
        ),
    );
}

/* Columna 3 (TZ) de zone.tab más UTC, ordenada; NULL cuando el archivo no se puede
 * leer. zone.tab solo lista zonas geográficas, por lo que se añade UTC (el valor por defecto de EL10)
 * para que se pueda seleccionar. zone.tab está separado por tabuladores, no es CSV: se dividen
 * las líneas en lugar de usar fgetcsv(). */
function time_config_zone_list($sZoneTab)
{
    $lines = @file($sZoneTab, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === FALSE) return NULL;
    $listaZonas = array();
    foreach ($lines as $line) {
        if ($line === '' || $line[0] == '#') continue;
        $tupla = explode("\t", $line);
        if (count($tupla) >= 3 && $tupla[2] !== '') $listaZonas[] = $tupla[2];
    }
    if (!in_array('UTC', $listaZonas, TRUE)) $listaZonas[] = 'UTC';
    sort($listaZonas);
    return $listaZonas;
}

/* Argumentos para el constructor Date() de javascript (el mes empieza en 0) */
function time_config_js_datetime($timestamp)
{
    return date('Y', $timestamp).','.((int)date('n', $timestamp) - 1).','.date('d,H,i,s', $timestamp);
}

/* TRUE cuando el formulario pide ajustar el reloj (campo de fecha u hora modificado) */
function time_config_time_requested($post)
{
    return isset($post['configurar_hora']) && $post['configurar_hora'] === '1';
}
