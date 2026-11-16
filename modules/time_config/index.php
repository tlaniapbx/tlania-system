<?php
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

    //folder path for custom templates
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

    $arrForm = array(
    );
    $oForm = new paloForm($smarty, $arrForm);

	// Timezones offered: column 3 of /usr/share/zoneinfo/zone.tab. The
	// privileged dateconfig helper validates the choice again and applies it
	// with timedatectl.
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
			// TODO: internacionalizar
			$smarty->assign("mb_message", _tr('Date not valid'));
		} else {
            /* En caso de cambiar la zona horaria, el cambio debe de hacerse
             * DESPUÉS de setear la hora, porque el usuario espera que la hora
             * mostrada luego del cambio salte por la cantidad adecuada según
             * el cambio de zona. */
            /* The clock is only set when the administrator changed the date
             * or time fields (configurar_hora=1, set by javascript.js):
             * setting it turns NTP synchronization off. Changing only the
             * timezone keeps NTP as it is. */
            if ($bValido && time_config_time_requested($_POST)) {
                $fecha = sprintf('%04d-%02d-%02d %02d:%02d:%02d',
                    $year, $month, $day, $_POST['ServerDate_Hour'],
                    $_POST['ServerDate_Minute'], $_POST['ServerDate_Second']);
                $output = $ret_val = NULL;
                exec('/usr/bin/issabel-helper dateconfig --datetime '.escapeshellarg($fecha).' 2>&1',
                    $output, $ret_val);

                if ($ret_val == 0) {
                    $smarty->assign('mb_message', _tr('System time changed successfully'));
                } else {
                    $smarty->assign('mb_message', _tr('System time can not be changed')." - <br/>".implode('<br/>', array_map('htmlspecialchars', $output)));
                    $bValido = FALSE;
                }
            }

            if ($bValido && $sZonaNueva != $sZonaActual) {
                $sComando = '/usr/bin/issabel-helper dateconfig'.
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
    // English month abbreviation, as translateDate() and the datepicker expect
    $smarty->assign("CURRENT_DATE", date('d M Y'));
    $smarty->assign("icon","modules/$module_name/images/system_preferences_datetime.png");
	$sContenido .= $oForm->fetchForm("$local_templates_dir/time.tpl", _tr('Date and Time Configuration'), $_POST);
	return $sContenido;
}

/* Column 3 (TZ) of zone.tab plus UTC, sorted; NULL when the file cannot be
 * read. zone.tab only lists geographic zones, so UTC (the EL10 default) is
 * added for it to be selectable. zone.tab is tab separated, not CSV: split
 * lines instead of fgetcsv(). */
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

/* Arguments for the javascript Date() constructor (month is 0-based) */
function time_config_js_datetime($timestamp)
{
    return date('Y', $timestamp).','.((int)date('n', $timestamp) - 1).','.date('d,H,i,s', $timestamp);
}

/* TRUE when the form asks to set the clock (date or time field changed) */
function time_config_time_requested($post)
{
    return isset($post['configurar_hora']) && $post['configurar_hora'] === '1';
}
