<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-23.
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
  $Id: index.php, Thu 22 Feb 2024 03:17:28 PM EST, nicolas@issabel.com
*/
include_once "libs/paloSantoConfig.class.php";
include_once "libs/paloSantoGrid.class.php";
include_once dirname(__FILE__)."/libs/backupFiles.lib.php";

function _moduleContent(&$smarty, $module_name)
{
//include tlania framework
    include_once "libs/paloSantoValidar.class.php";
    include_once "libs/misc.lib.php";
    include_once "libs/paloSantoForm.class.php";
    include_once "modules/$module_name/libs/paloSantoFTPBackup.class.php";

    //include module files
    include_once "modules/$module_name/configs/default.conf.php";

    load_language_module($module_name);

    //global variables
    global $arrConf;
    global $arrConfModule;
    $arrConf = array_merge($arrConf,$arrConfModule);
    //conexion resource
    $pDB = new paloDB($arrConf['dsn_conn_database']);

    //ruta de la carpeta de plantillas personalizadas
    $base_dir=dirname($_SERVER['SCRIPT_FILENAME']);
    $templates_dir=(isset($arrConf['templates_dir']))?$arrConf['templates_dir']:'themes';
    $local_templates_dir="$base_dir/modules/$module_name/".$templates_dir.'/'.$arrConf['theme'];

    $dir_backup = $arrConf["dir"];

    $accion = getAction();
    $content = "";
    switch($accion)
    {
        case 'delete_backup': //BOTON DE BORRAR BACKUP "ELIMINAR"
            $content = delete_backup($smarty, $module_name, $local_templates_dir, $dir_backup, $pDB);
            break;
        case 'backup': //BOTON "RESPALDAR"
            $content = backup_form($smarty, $local_templates_dir, $module_name);
            break;
        case 'submit_restore': //BOTON DE RESTAURAR, lleva a la ventana de seleccion para restaurar
            $content = restore_form($smarty, $local_templates_dir, $dir_backup, $module_name);
            break;
        case 'submit_decrypt': //BOTON DE Decrypt
            $content = decrypt_form($smarty, $local_templates_dir, $dir_backup, $module_name);
            break;
        case 'process_backup':
            $content = process_backup($smarty, $local_templates_dir, $module_name);
            break;
        case 'process_restore':
            $content = process_restore($smarty, $local_templates_dir, $dir_backup, $module_name);
            break;
        case 'restore_status':
            $content = restore_status();
            break;
        case 'submit_import': // botón «Importar» de un respaldo de Issabel 5: primero el análisis
            $content = import_form($smarty, $local_templates_dir, $dir_backup, $module_name);
            break;
        case 'process_import':
            $content = process_import($smarty, $local_templates_dir, $dir_backup, $module_name);
            break;
        case 'import_status':
            $content = import_status();
            break;
        case 'download_file':
            $content = downloadBackup($smarty, $module_name, $local_templates_dir, $dir_backup);
            break;

/******************************* PARA FTP BACKUP ***************************************/
        case "save_new_FTP":
            $content = saveNewFTPBackup($smarty, $module_name, $local_templates_dir, $pDB);
            break;
        case "view_form_FTP":
            $content = viewFormFTPBackup($smarty, $module_name, $local_templates_dir, $pDB);
            break;
        case 'uploadFTPServer':
            $content = file_upload_FTPServer($module_name, $pDB);
            break;
        case 'downloadFTPServer':
            $content = file_download_FTPServer($module_name, $pDB);
            break;
/***************************************************************************************/
          case "detail":
            $content = viewDetail($smarty, $module_name, $local_templates_dir, $dir_backup);
            break;
/******************************* PARA BACKUP AUTOMATICO ********************************/
        case "automatic":
            $content = automatic_backup($smarty, $module_name, $local_templates_dir, $dir_backup,$pDB,"1");
            break;
/******************************* PARA BORRADO AUTOMATICO BACKUP ********************************/
        case "automatic_del":
            $content = automatic_backup($smarty, $module_name, $local_templates_dir, $dir_backup,$pDB,"2");
            break;
/***************************************************************************************/
        case "uploadbk":
            upload_backup_file($smarty, $dir_backup); 
            $content = report_backup_restore($smarty, $module_name, $local_templates_dir, $dir_backup, $pDB);
            break;
        default:
            $content = report_backup_restore($smarty, $module_name, $local_templates_dir, $dir_backup, $pDB);
            break;
    }

    return $content;
}

function report_backup_restore($smarty, $module_name, $local_templates_dir, $dir_backup, &$pDB)
{
    $total_archivos = array_reverse(array_map('basename', glob("$dir_backup/*.{tar,tgz,aes256}",GLOB_BRACE)));

    // Paginacion
    $limit = 10;
    $total = count($total_archivos);
    $oGrid = new paloSantoGrid($smarty);
    $oGrid->setLimit($limit);
    $oGrid->setTotal($total);
    $offset = $oGrid->calculateOffset();
    $end    = $oGrid->getEnd();

    $nombre_archivos = array_slice($total_archivos, $offset, $limit);
    //Fin Paginacion

    // obtencion de parametros desde la base
    $pFTPBackup = new paloSantoFTPBackup($pDB);
    $_DATA = $pFTPBackup->getStatusAutomaticBackupById(1);
    if(count($_DATA)==0){
        $_DATA['status'] = "DISABLED";
    }
    $_DATADEL = $pFTPBackup->getStatusAutomaticBackupById(2);
    if(count($_DATADEL)==0){
        $_DATADEL['status'] = "DISABLED";
    }


    $arrData = null;

    if(is_array($nombre_archivos) && $total>0){
        foreach($nombre_archivos as $key => $nombre_archivo) {

            // Respaldo de Tlania por restaurar; los demás (Issabel 5, Issabel 4, Elastix...) solo muestran un aviso
            $sKind = 'restore';
            $decrypt = FALSE;

            $dirarchi = backup_restore_resolve($dir_backup, $nombre_archivo);
            if($dirarchi !== FALSE) {
                $sKind = backup_restore_file_kind($dirarchi);
                $decrypt = (preg_match("/\d{4}\d{2}\d{2}\d{2}\d{2}\d{2}.*.aes256/",$nombre_archivo) === 1);
            }
            
            $nombre_html = htmlspecialchars($nombre_archivo, ENT_QUOTES, 'UTF-8');
            $arrTmp = array();
            $arrTmp[0] = "<input type='checkbox' name='chk[".$nombre_html."]' id='chk[".$nombre_html."]'/>";
            $arrTmp[1] = "<a href='?menu=$module_name&action=download_file&file_name=".rawurlencode($nombre_archivo)."&rawmode=yes'>$nombre_html</a>";
            $fecha="";
            // se parsea el archivo para obtener la fecha
            if(preg_match("/\w*-\d{4}\d{2}\d{2}\d{2}\d{2}\d{2}-\w{2}\.\w*/",$nombre_archivo)){ //tlaniabackup-20110720122759-p7.tar
                $arrMatchFile = preg_split("/-/",$nombre_archivo);
                $data  = $arrMatchFile[1];
                $fecha = substr($data,-8,2)."/".substr($data,-10,2)."/".substr($data,0,4)." ".substr($data,-6,2).":".substr($data,-4,2 ).":".substr($data,-2,2);
                $id    = $arrMatchFile[1]."-".$arrMatchFile[2];
            }
            // Si es backup de FPBX
            if(preg_match("/\w*\d{4}\d{2}\d{2}-\d{2}\d{2}\d{2}-\.*/",$nombre_archivo)){ //20170627-125546-1498578946-13.0.192.9-1829244042.tgz
                $arrMatchFile = preg_split("/-/",$nombre_archivo);
                $data  = $arrMatchFile[0].$arrMatchFile[1];
                $fecha = substr($data,-8,2)."/".substr($data,-10,2)."/".substr($data,0,4)." ".substr($data,-6,2).":".substr($data,-4,2 ).":".substr($data,-2,2);
                $id    = $arrMatchFile[1]."-".$arrMatchFile[2];
            }
            // Si es Cloud Backup
            if(preg_match("/\d{4}\d{2}\d{2}\d{2}\d{2}\d{2}.*.aes256/",$nombre_archivo)){ //20200505214940.tar.aes256
                $arrMatchFile = explode(".",$nombre_archivo);
                $data  = $arrMatchFile[0];
                $fecha = substr($data,-8,2)."/".substr($data,-10,2)."/".substr($data,0,4)." ".substr($data,-6,2).":".substr($data,-4,2 ).":".substr($data,-2,2);
                $id    = $arrMatchFile[1]."-".$arrMatchFile[2];
            }

            $arrTmp[2] = $fecha;
            $arrTmp[3] = backup_restore_list_action($nombre_html, $sKind, $decrypt);
            $arrData[] = $arrTmp;
        }
    }

    $arrGrid = array("title"    => _tr('Backup List'),
                     "url"      => array('menu' => $module_name),
                     "icon"     => "/modules/$module_name/images/system_backup_restore.png",
                     "width"    => "99%",
                     "start"    => ($total==0) ? 0 : $offset + 1,
                     "end"      => $end,
                     "total"    => $total,
                     "columns"  => array(0 => array("name"      => ""),
                                         1 => array("name"      => _tr('Name Backup')),
                                         2 => array("name"      => _tr('Date')),
                                         3 => array("name"      => _tr('Action')),
                                    )
                    );
    $time = $_DATA['status'];
    $deltime = $_DATADEL['status'];

    $smarty->assign("FILE_UPLOAD", _tr('File Upload'));
    $smarty->assign("AUTOMATIC", _tr('AUTOMATIC'));
    $smarty->assign("UPLOAD", _tr('Upload'));
    $smarty->assign("FTP_BACKUP", _tr('FTP Backup'));
    $oGrid->addNew("backup",_tr("Backup"));
    $oGrid->deleteList(_tr("Are you sure you wish to delete backup (s)?"),'delete_backup',_tr("Delete"));
    $oGrid->customAction("view_form_FTP",_tr("FTP Backup"), "cloud");
    $oGrid->addHTMLAction("<input name='upload_backup_file' type=file class='jfilestyle' data-input='false' data-buttonText='".htmlspecialchars(_tr('Upload'), ENT_QUOTES, 'UTF-8')."'"
        ." data-msg-name='".htmlspecialchars(_tr('Select a backup file (.tar). A .tar whose name does not follow tlaniabackup-YYYYMMDDhhmmss-xx.tar is stored as tlaniabackup-<date>-up.tar'), ENT_QUOTES, 'UTF-8')."'"
        ." data-msg-size='".htmlspecialchars(_tr('The maximum allowed backup file size is 3 GB'), ENT_QUOTES, 'UTF-8')."'"
        ." data-msg-confirm='".htmlspecialchars(_tr('Do you want to upload this backup file?'), ENT_QUOTES, 'UTF-8')."'"
        ." onchange='return confirm_upload(this)'> ");

    $backupIntervals = array(
        'DISABLED'  =>  _tr('DISABLED'),
        'DAILY'     =>  _tr('DAILY'),
        'MONTHLY'   =>  _tr('MONTHLY'),
        'WEEKLY'    =>  _tr('WEEKLY'),
    );
    $deleteIntervals = array(
        'DISABLED'  =>  _tr('DISABLED'),
        '1'     =>  "1 "._tr('DAY'),
        '7'   =>  "7 "._tr('DAYS'),
        '30'    =>  "30 "._tr('DAYS'),
        '60'    =>  "60 "._tr('DAYS'),
        '120'    => "120 ". _tr('DAYS'),
        '365'    => "365 ". _tr('DAYS'),
    );

    $oGrid->addComboAction("time",_tr("AUTOMATIC"),$backupIntervals,$time,'automatic');
    $oGrid->addComboAction("deltime",_tr("DELETEB"),$deleteIntervals,$deltime,'automatic_del');
    $contenidoModulo = $oGrid->fetchGrid($arrGrid, $arrData);

    return $contenidoModulo;
}

function automatic_backup($smarty, $module_name, $local_templates_dir, $dir_backup, &$pDB, $id)
{
    if ($id == 1) {  // respaldo automático
       $time = getParameter("time");
    } elseif ($id == 2) {   //auto del backups
       $time = getParameter("deltime");
    }

    //si hay datos en la base de datos
    $pFTPBackup = new paloSantoFTPBackup($pDB);
    $result = $pFTPBackup->getStatusAutomaticBackupById($id);
    // un arreglo vacío significa que todavía no hay ninguna fila (array() != "" es TRUE)
    if(is_array($result) && count($result) > 0)
        $pFTPBackup->updateStatus($id,$time);
    else
        $pFTPBackup->insertStatus($id,$time);
        if ($id == 2 && $time != "DISABLED") {
            backup_restore_notice_success($smarty, _tr('SUCCESSFUL').". "._tr('EVERYDAYBACKUP')." ".$time." "._tr('WILLBEDELETED'));
        } elseif ( $id == 1) {
            backup_restore_notice_success($smarty, _tr('SUCCESSFUL').". "._tr('NOHEAVYCONTENT'));
        } else { 
           backup_restore_notice_success($smarty, _tr('SUCCESSFUL'));
        }
    $pFTPBackup->createCronFile($id,$time);

    return report_backup_restore($smarty, $module_name, $local_templates_dir, $dir_backup, $pDB);
}

function downloadBackup($smarty, $module_name, $local_templates_dir, $dir_backup)
{
    $bArchivoValido = TRUE;

    $file_name = getParameter("file_name");
    if (basename($file_name) != $file_name) {
        $bArchivoValido = FALSE;
    } elseif (!backup_restore_is_engine_name($file_name)) {
        $bArchivoValido = FALSE;
    }

    if ($bArchivoValido) {
        if (file_exists("$dir_backup/$file_name")) {
            header("Cache-Control: private");
            header("Pragma: cache");
            header('Content-Type: application/octet-stream');
            header("Content-Length: ".filesize("$dir_backup/$file_name"));
            header("Content-Disposition: attachment; filename=$file_name");

            readfile("$dir_backup/$file_name");
        } else {
            header("HTTP/1.1 404 Not Found");
            print "File not found";
        }
    } else {
        header("HTTP/1.1 403 Forbidden");
        print "Invalid file";
    }
}

function delete_backup($smarty, $module_name, $local_templates_dir, $dir_backup, &$pDB)
{
    // cualquier respaldo listado con un nombre seguro se elimina, tenga o no fecha en el nombre (T3-03)
    $archivos_borrar = (isset($_POST['chk']) && is_array($_POST['chk'])) ? array_keys($_POST['chk']) : array();
    $messages = array(
        'none'    => 'There are not backup file selected',
        'invalid' => 'Invalid files selected to delete',
        'error'   => 'Error when deleting backup file',
    );
    $sResult = backup_restore_delete_files($dir_backup, $archivos_borrar);
    if (isset($messages[$sResult])) $smarty->assign('mb_message', _tr($messages[$sResult]));
    return report_backup_restore($smarty, $module_name, $local_templates_dir, $dir_backup, $pDB);
}

function form_general($smarty, $local_templates_dir, $arrBackupOptions, $module_name)
{
    $smarty->assign("PROCESS",_tr('Process'));
    $smarty->assign("LBL_TODOS", _tr('Select All options'));
    $smarty->assign("TODO_FAX", _tr('Select all in this section'));
    $smarty->assign("TODO_EMAIL", _tr('Select all in this section'));
    $smarty->assign("TODO_ENDPOINT", _tr('Select all in this section'));
    $smarty->assign("TODO_ASTERISK", _tr('Select all in this section'));
    $smarty->assign("TODO_OTROS", _tr('Select all in this section'));
    $smarty->assign("TODO_OTROS_NEW", _tr('Select all in this section'));
    $smarty->assign("BACK", _tr('Cancel'));
    $smarty->assign("WARNING", _tr('This process could take several minutes'));

    /*****************/
    $smarty->assign("FAX", _tr('Fax'));
    $smarty->assign("EMAIL", _tr('Email'));
    $smarty->assign("ENDPOINT", _tr('Endpoint'));
    $smarty->assign("ASTERISK", _tr('Asterisk'));
    $smarty->assign("OTROS", _tr('Others'));
    $smarty->assign("OTROS_NEW", _tr('Others new'));
    /*****************/

    $smarty->assign("backup_fax", $arrBackupOptions['fax']);
    $smarty->assign("backup_email", $arrBackupOptions['email']);
    $smarty->assign("backup_endpoint", $arrBackupOptions['endpoint']);
    $smarty->assign("backup_asterisk", $arrBackupOptions['asterisk']);
    $smarty->assign("backup_otros", $arrBackupOptions['otros']);
    $smarty->assign("backup_otros_new", $arrBackupOptions['otros_new']);

    $smarty->assign("module", $module_name);
    return $smarty->fetch("$local_templates_dir/backup.tpl");
}

function backup_form($smarty, $local_templates_dir, $module_name)
{
    $arrBackupOptions = Array_Options();

    $smarty->assign("title", _tr('Backup'));
    $smarty->assign("OPTION_URL", "backup");

    return form_general($smarty, $local_templates_dir, $arrBackupOptions, $module_name);
}

function decrypt_form($smarty, $local_templates_dir, $path_backup, $module_name)
{
    global $arrConf;
    $pDB = new paloDB($arrConf['dsn_conn_database']);
    $smarty->assign("module", $module_name);
    $filename = isset($_REQUEST['filename']) ? (string)$_REQUEST['filename'] : '';
    if(isset($_POST["submit_decrypt"]) && is_array($_POST["submit_decrypt"])) {
        $arr = array_keys($_POST["submit_decrypt"]);
        $filename = $arr[0];
    }
    $backup_dir = $arrConf['dir'];
    $smarty->assign("BACKUP_FILE", $filename);
    $smarty->assign("PASSPHRASE", _tr("Passphrase"));
    $smarty->assign("DECRYPT_HELP", _tr("Decrypt Desc"));
    $smarty->assign("PROCESS", _tr("Process"));
    $smarty->assign("BACK", _tr("Cancel"));
    //$smarty->assign("ERROR_MSG", _tr("Un error por aqui"));
    //$smarty->assign("mb_message", _tr("Un error por aqui"));
    if(isset($_POST["dodecrypt"])) {
        if (isset($_REQUEST['passphrase']) && isset($_REQUEST['filename'])){
            $sName = (string)$_REQUEST['filename'];
            $filename = backup_restore_resolve($backup_dir, $sName);

            if ($filename !== FALSE && preg_match('/\.tar\.aes256$/', $sName)) {
                $fileout  = basename($filename, ".tar.aes256");
                $fileout  = $backup_dir."/cloudbackup-".$fileout."-de.tar";

                /* La frase de contraseña pasa por stdin, nunca por argv, donde
                 * cualquier usuario local podría leerla con ps. */
                $proc = proc_open(
                    array('/usr/bin/openssl', 'aes-256-cbc', '-d', '-in', $filename,
                        '-out', $fileout, '-pass', 'stdin'),
                    array(0 => array('pipe', 'r'), 1 => array('file', '/dev/null', 'w'),
                        2 => array('file', '/dev/null', 'w')),
                    $pipes);
                $error = TRUE;
                if (is_resource($proc)) {
                    fwrite($pipes[0], (string)$_REQUEST['passphrase']."\n");
                    fclose($pipes[0]);
                    $error = (proc_close($proc) != 0);
                }
                if ($error) {
                    if (file_exists($fileout)) unlink($fileout);
                    $smarty->assign("mb_message", _tr("Error!"));
                } else {
                    unlink($filename);
                    return report_backup_restore($smarty, $module_name, $local_templates_dir, $backup_dir, $pDB);
                }
            } else {
                $smarty->assign("mb_message", htmlspecialchars($sName, ENT_QUOTES, 'UTF-8')._tr("is not a file"));
            }
        }
    }

    return $smarty->fetch("$local_templates_dir/decrypt.tpl");
}


function restore_form($smarty, $local_templates_dir, $path_backup, $module_name)
{
    $arrBackupOptions = Array_Options("disabled='disabled'");

    if(isset($_POST["submit_restore"]) && is_array($_POST["submit_restore"])) {
        $arr = array_keys($_POST["submit_restore"]);
        $archivo_post = $arr[0];
    } else {
      $archivo_post = isset($_POST["backup_file"])?$_POST["backup_file"]:"";
    }
    $archivo_post = basename($archivo_post);

    if (!backup_restore_is_restorable_name($archivo_post)) {
        Header("Location: ?menu=$module_name");
        return NULL;
    }
    // solo respaldos de Tlania (R-27): un respaldo ajeno vuelve a la lista, que muestra el aviso
    $sReal = backup_restore_resolve($path_backup, $archivo_post);
    if ($sReal !== FALSE && backup_restore_file_kind($sReal) !== 'restore') {
        Header("Location: ?menu=$module_name");
        return NULL;
    }

    $output = $retval = NULL;
    $sOptions = backup_restore_tar_member("$path_backup/$archivo_post", 'backup/a_options.xml');
    $xmlDoc = new DOMDocument();
    if ($sOptions !== '' && @$xmlDoc->loadXML($sOptions))
    {

        //copio el archivo en memoria
        $root = $xmlDoc->documentElement;//apunto a el tag raiz

        $optionsList = $root->getElementsByTagName("options");
        foreach($optionsList as $optionGeneral) {
            $attributeID = $optionGeneral->getAttribute("id");
            $option = $optionGeneral->getElementsByTagName("option");
            foreach($option as $value) {
                // Los componentes que Tlania ya no ofrece se omiten (ver Array_Options)
                if (isset($arrBackupOptions[$attributeID][$value->nodeValue]))
                    $arrBackupOptions[$attributeID][$value->nodeValue]["disable"] = "";
            }
        }
    }

    $smarty->assign("BACKUP_FILE", $archivo_post);
    $smarty->assign("title", _tr("Restore"). ": $archivo_post");
    $smarty->assign("OPTION_URL", "restore");
    list($versionList_current, $versionList_torestore, $compare) =
        runPackageVersionCompare($path_backup, $smarty, $archivo_post);

    if (!is_null($compare) && count($compare) > 0) {
        $pag = '"?menu='.$module_name.'&action=detail&rawmode=yes&file_name='.$archivo_post.'"';
        $outMessage = _tr('Warning')." <a href='javascript:popup_dif($pag);'>"._tr('details').'</a>';
        $smarty->assign('mb_message', $outMessage);
    }

    return form_general($smarty, $local_templates_dir, $arrBackupOptions, $module_name);
}

function process_backup($smarty, $local_templates_dir, $module_name)
{
    // Recolectar las claves conocidas seleccionadas
    $opcionesBackup = Array_Options();
    $clavesBackup = array();
    foreach($opcionesBackup as $opcionBackup) {
        $clavesBackup = array_merge($clavesBackup, array_keys($opcionBackup));
    }
    $clavesSeleccion = array_intersect($clavesBackup, array_keys($_POST));

    // Sin componentes marcados no hay nada que respaldar: se avisa en lugar de
    // ejecutar el motor de respaldo, que generaba un archivo vacío y anunciaba éxito.
    if (count($clavesSeleccion) <= 0) {
        $smarty->assign('ERROR_MSG', _tr('Choose an option to backup'));
        return backup_form($smarty, $local_templates_dir, $module_name);
    }

    // Ejecución del comando en sí
    $sArchivoBackup = 'tlaniabackup-'.date('YmdHis').'-'.substr(session_id(), 0, 1).substr(session_id(), -1, 1).'.tar';
    $sDirBackup = '/var/www/backup';
    $sOpcionesBackup = implode(',', $clavesSeleccion);
    $sOutput = '';
    $retval = backup_restore_run(array('/usr/bin/tlania-helper', 'backupengine', '--backup',
        '--backupfile', $sArchivoBackup, '--tmpdir', $sDirBackup,
        '--components', $sOpcionesBackup), $sOutput, TRUE);
    $output = explode("\n", rtrim($sOutput, "\n"));
    if ($retval == 0) {
        $smarty->assign('ERROR_MSG', _tr('Backup Complete!').': '.$sArchivoBackup);
    } elseif (in_array('ERR: a backup is already running', $output, TRUE)) {
        // R-29: backupengine rechaza un segundo respaldo mientras otro está en curso
        $smarty->assign('ERROR_MSG', _tr('Another backup is already running. Wait for it to finish and try again.'));
    } elseif (in_array('ERR: a restore is running', $output, TRUE)) {
        // respaldo y restauración se excluyen: hay una restauración en curso
        $smarty->assign('ERROR_MSG', _tr('A restore is running. Wait for it to finish and try again.'));
    } elseif (in_array('ERR: an import is running', $output, TRUE)) {
        // la importación de un respaldo de Issabel 5 excluye respaldos y restauraciones
        $smarty->assign('ERROR_MSG', _tr('An import is running. Wait for it to finish and try again.'));
    } else {
        $sMensaje = _tr('Could not generate backup file').': '.$sArchivoBackup.'<br/>'.
            _tr('Output follows: ').'<br/><br/>'.
            implode("<br/>\n", array_map("htmlspecialchars", $output));
        $smarty->assign('ERROR_MSG', $sMensaje);
    }

    return backup_form($smarty, $local_templates_dir, $module_name);
}

function process_restore($smarty, $local_templates_dir, $path_backup, $module_name)
{
    $smarty->assign("module", $module_name);

    // Recolectar las claves conocidas seleccionadas
    $opcionesBackup = Array_Options();
    $clavesBackup = array();
    foreach ($opcionesBackup as $opcionBackup) {
        $clavesBackup = array_merge($clavesBackup, array_keys($opcionBackup));
    }
    $clavesSeleccion = array_intersect($clavesBackup, array_keys($_POST));

    if (count($clavesSeleccion) <= 0) {
        $smarty->assign('ERROR_MSG', _tr('Choose an option to restore'));
    } elseif (!isset($_POST['backup_file']) || trim($_POST['backup_file']) == '') {
        $smarty->assign('ERROR_MSG', _tr("Backup file path can't be empty"));
    } elseif (backup_restore_resolve($path_backup, (string)$_POST['backup_file']) === FALSE) {
        $smarty->assign('ERROR_MSG', _tr("File doesn't exist"));
    } else {
        // Ejecución del comando en sí
        // la restauración se ejecuta desacoplada (unidad transitoria); la página consulta restore_status
        $sOpcionesBackup = implode(',', $clavesSeleccion);
        $sOutput = '';
        $retval = backup_restore_start_restore((string)$_POST['backup_file'], $path_backup,
            $sOpcionesBackup, $sOutput);
        $output = explode("\n", rtrim($sOutput, "\n"));
        if ($retval == 0) {
            $smarty->assign('ERROR_MSG', '<div id="restore_status" data-status-url="?menu='.
                htmlspecialchars(rawurlencode($module_name), ENT_QUOTES, 'UTF-8').'&amp;action=restore_status&amp;rawmode=yes"'.
                ' data-lost-message="'.htmlspecialchars(_tr('The restore status could not be read: the session may have expired or the server is unavailable. Reload the page.'), ENT_QUOTES, 'UTF-8').'">'.
                _tr('Restore in progress. This page shows the result when it finishes; it may take several minutes.').
                '</div>');
        } elseif (in_array('ERR: a backup is running', $output, TRUE)) {
            // respaldo y restauración se excluyen: hay un respaldo en curso
            $smarty->assign('ERROR_MSG', _tr('A backup is running. Wait for it to finish and try again.'));
        } elseif (in_array('ERR: an import is running', $output, TRUE)) {
            // la importación de un respaldo de Issabel 5 excluye respaldos y restauraciones
            $smarty->assign('ERROR_MSG', _tr('An import is running. Wait for it to finish and try again.'));
        } else {
            $sMensaje = _tr('Could not restore from backup file').': '.htmlspecialchars($_POST['backup_file'], ENT_QUOTES, 'UTF-8').'<br/>'.
                _tr('Output follows: ').'<br/><br/>'.
                implode("<br/>\n", array_map("htmlspecialchars", $output));
            $smarty->assign('ERROR_MSG', $sMensaje);
        }
    }
    return restore_form($smarty, $local_templates_dir, $path_backup, $module_name);
}

/* Estado JSON de la última restauración desacoplada para el sondeo de backup.tpl */
function restore_status()
{
    $status = backup_restore_restore_status();
    switch ($status['state']) {
    case 'ok':
        $sMessage = _tr('Restore Complete!');
        break;
    case 'failed':
        $output = explode("\n", rtrim($status['output'], "\n"));
        $sMessage = _tr('Could not restore from backup file').'<br/>'._tr('Output follows: ').'<br/><br/>'.
            implode("<br/>\n", array_map(function ($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }, $output));
        break;
    case 'running':
        $sMessage = _tr('Restore in progress. This page shows the result when it finishes; it may take several minutes.');
        break;
    case 'none':
        $sMessage = _tr('No restore has been started');
        break;
    default:
        $sMessage = _tr('Could not read the restore status');
        break;
    }
    if (!headers_sent()) header('Content-Type: application/json');
    return json_encode(array('state' => $status['state'], 'message' => $sMessage));
}

/* Importación de un respaldo de Issabel 5 (T16). El botón «Importar» de la lista inicia el análisis
 * (tlania-import --dry-run, no cambia nada) y muestra su informe; la importación se ofrece solo cuando el análisis
 * del mismo archivo terminó bien. Ambos corren desacoplados (unidad tlania-import-web); la página consulta
 * import_status. */
/* $bPoll FALSE cuando no se inició nada (inicio rechazado): la página no consulta el estado, que sería el de la
 * ejecución anterior y reemplazaría el motivo del rechazo */
function import_page($smarty, $local_templates_dir, $module_name, $sBackupFile, $sMessage, $bPoll = TRUE)
{
    $smarty->assign('title', _tr('Import Issabel 5 backup').': '.$sBackupFile);
    $smarty->assign('BACKUP_FILE', htmlspecialchars($sBackupFile, ENT_QUOTES, 'UTF-8'));
    $smarty->assign('IMPORT_MESSAGE', $sMessage);
    $smarty->assign('STATUS_URL', $bPoll ? '?menu='.rawurlencode($module_name).'&action=import_status&rawmode=yes' : '');
    $smarty->assign('LOST_MESSAGE', _tr('The import status could not be read: the session may have expired or the server is unavailable. Reload the page.'));
    $smarty->assign('INTRO', _tr('The backup is analyzed first and nothing is changed until you press Import now. The import replaces the configuration, extensions, trunks, voicemail, recordings and call records of this system with those of the backup; Asterisk is stopped while it runs.'));
    $smarty->assign('LBL_KEEP_ADMIN', _tr('Keep the admin password of this system'));
    $smarty->assign('LBL_IMPORT_NOW', _tr('Import now'));
    $smarty->assign('LBL_CONFIRM', _tr('Import this backup now? The configuration of this system will be replaced.'));
    $smarty->assign('LBL_REIMPORT', _tr('Yes, import it again'));
    $smarty->assign('LBL_REPORT', _tr('Report'));
    $smarty->assign('BACK', _tr('Back'));
    $smarty->assign('module_name', htmlspecialchars($module_name, ENT_QUOTES, 'UTF-8'));
    return $smarty->fetch("$local_templates_dir/import.tpl");
}

// mensaje de un inicio rechazado por el auxiliar o por la comprobación previa (escapado)
function import_start_message($sOutput)
{
    $lines = explode("\n", rtrim((string)$sOutput, "\n"));
    $has = function ($sPrefix) use ($lines) {
        foreach ($lines as $s) if (strncmp($s, $sPrefix, strlen($sPrefix)) == 0) return TRUE;
        return FALSE;
    };
    if ($has('ERR: an import is already')) return _tr('An import is already running');
    if ($has('ERR: a restore is running')) return _tr('A restore is running. Wait for it to finish and try again.');
    if ($has('ERR: a backup is running')) return _tr('A backup is running. Wait for it to finish and try again.');
    return _tr('Could not start the import').'<br/>'.implode("<br/>\n", array_map(function ($s) {
        return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }, $lines));
}

/* Un respaldo que ya se importó en este sistema (o del que no se puede saber): aviso de advertencia con la hora de la
 * importación y REIMPORT para que import.tpl pida la casilla «Sí, importar de nuevo». Devuelve TRUE cuando importar
 * exige esa confirmación. $sPrefix va delante del aviso (el motivo de un inicio rechazado). */
function import_reimport_notice($smarty, $sBackupFile, $sPrefix = '')
{
    $rec = backup_restore_import_recorded($sBackupFile);
    if ($rec['state'] === 'no') return FALSE;
    if ($rec['state'] === 'yes') {
        $sWhen = ($rec['finished'] !== '') ? date('Y-m-d H:i', strtotime($rec['finished'])) : '?';
        $sMessage = sprintf(_tr('This backup was already imported on this system (finished %s). Importing it again replaces everything changed since then: extensions, trunks, voicemail, call records and the rest of the configuration.'), $sWhen);
    } else {
        $sMessage = _tr('Could not check whether this backup was already imported on this system. If it was, importing it again replaces everything changed since then.');
    }
    backup_restore_notice_warning($smarty, ($sPrefix !== '' ? $sPrefix.' ' : '').$sMessage);
    $smarty->assign('REIMPORT', TRUE);
    return TRUE;
}

function import_form($smarty, $local_templates_dir, $path_backup, $module_name)
{
    $arr = (isset($_POST['submit_import']) && is_array($_POST['submit_import'])) ? array_keys($_POST['submit_import']) : array();
    $sFile = count($arr) ? basename((string)$arr[0]) : '';
    $sReal = backup_restore_is_valid_name($sFile) ? backup_restore_resolve($path_backup, $sFile) : FALSE;
    if ($sReal === FALSE || backup_restore_file_kind($sReal) !== 'import') {
        Header("Location: ?menu=$module_name");
        return NULL;
    }
    import_reimport_notice($smarty, $sFile);
    $sOutput = '';
    $ret = backup_restore_start_import($sFile, $path_backup, 'analyze', FALSE, $sOutput);
    return import_page($smarty, $local_templates_dir, $module_name, $sFile,
        ($ret == 0) ? _tr('Analysis in progress. It may take several minutes for a large backup.') : import_start_message($sOutput),
        $ret == 0);
}

function process_import($smarty, $local_templates_dir, $path_backup, $module_name)
{
    $sFile = isset($_POST['backup_file']) ? basename((string)$_POST['backup_file']) : '';
    $sReal = backup_restore_is_valid_name($sFile) ? backup_restore_resolve($path_backup, $sFile) : FALSE;
    if ($sReal === FALSE || backup_restore_file_kind($sReal) !== 'import') {
        Header("Location: ?menu=$module_name");
        return NULL;
    }
    // la importación solo sigue a un análisis correcto de este mismo archivo
    if (!backup_restore_import_ready(backup_restore_import_status(), $sFile)) {
        return import_page($smarty, $local_templates_dir, $module_name, $sFile, _tr('Analyze the backup before importing it'));
    }
    // un respaldo ya importado solo se importa otra vez con la casilla «Sí, importar de nuevo» (comprobada aquí)
    $bConfirmed = isset($_POST['reimport_confirm']) && $_POST['reimport_confirm'] === 'yes';
    if (!$bConfirmed && import_reimport_notice($smarty, $sFile,
            _tr('Nothing was started: check Yes, import it again to import this backup once more.'))) {
        return import_page($smarty, $local_templates_dir, $module_name, $sFile, _tr('Analysis finished: every precondition is met. Review the report below (what is imported, adapted or not imported) and then press Import now.'));
    }
    $sOutput = '';
    $ret = backup_restore_start_import($sFile, $path_backup, 'import', !empty($_POST['keep_admin_password']), $sOutput);
    return import_page($smarty, $local_templates_dir, $module_name, $sFile,
        ($ret == 0) ? _tr('Import in progress. Asterisk is stopped and calls drop until it finishes; with many call records it may take a long time.') : import_start_message($sOutput),
        $ret == 0);
}

/* Estado JSON de la última importación para el sondeo de import.tpl: estado, modo, archivo, mensaje, informe
 * (escapado) y ready (el análisis de ese archivo terminó bien: se ofrece «Importar ahora») */
function import_status()
{
    $st = backup_restore_import_status();
    $sMode = $st['mode'];
    switch ($st['state']) {
    case 'running':
        $sMessage = ($sMode === 'import')
            ? _tr('Import in progress. Asterisk is stopped and calls drop until it finishes; with many call records it may take a long time.')
            : _tr('Analysis in progress. It may take several minutes for a large backup.');
        break;
    case 'ok':
        $sMessage = ($sMode === 'import')
            ? _tr('Import finished. Review the report below; the report and the restore point are in /var/lib/tlania/import.')
            : _tr('Analysis finished: every precondition is met. Review the report below (what is imported, adapted or not imported) and then press Import now.');
        break;
    case 'failed':
        $sMessage = ($sMode === 'import')
            ? _tr('The import failed: see the report below. Press Import now again to continue from the failed step, or undo it with tlania-import --rollback.')
            : _tr('The analysis refused the backup: see the report below. Nothing was changed.');
        break;
    case 'none':
        $sMessage = _tr('No import has been started');
        break;
    default:
        $sMessage = _tr('Could not read the import status');
        break;
    }
    if (!headers_sent()) header('Content-Type: application/json');
    return json_encode(array('state' => $st['state'], 'mode' => $sMode, 'file' => $st['file'], 'message' => $sMessage,
        'output' => htmlspecialchars($st['output'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        'ready' => backup_restore_import_ready($st, $st['file'])));
}

function Array_Options($disabled="")
{
    $arrBackupOptions = array(
        "asterisk"      =>  array(
            "as_db"             =>  array("desc"=>_tr('Database')),
            "as_config_files"   =>  array("desc"=>_tr('Configuration Files')),
            "as_monitor"        =>  array("desc"=>_tr('Monitors')."  "._tr('(Heavy Content)')),
            "as_voicemail"      =>  array("desc"=>_tr('Voicemails')."  "._tr('(Heavy Content)')),
            "as_sounds"         =>  array("desc"=>_tr('Sounds')),
            "as_mohmp3"         =>  array("desc"=>_tr('MOH')),
            "as_dahdi"          =>  array("desc"=>_tr('DAHDI Configuration')),
        ),
        "fax"           =>  array(
            "fx_db"             =>  array("desc"=>_tr('Database')),
            "fx_pdf"            =>  array("desc"=>_tr('PDF')),
        ),
        "email"         =>  array(
            "em_db"             =>  array("desc"=>_tr('Database')),
            "em_mailbox"        =>  array("desc"=>_tr('Mailbox')),
        ),
        "endpoint"      =>  array(
            "ep_db"             =>  array("desc"=>_tr('Database')),
            "ep_config_files"   =>  array("desc"=>_tr('Configuration Files')),
        ),
        /* Tlania no incluye Call Center CE, Asternic, FOP2, SugarCRM, VtigerCRM ni
         * A2Billing: sus componentes (callcenter_db, asternic_db, FOP2_settings_db,
         * sugar_db, vtiger_db, a2billing_db) ya no se ofrecen en la interfaz. */
        "otros"         =>  array(
            "mysql_db"          =>  array("desc"=>_tr('Mysql Database')),
            "menus_permissions" =>  array("desc"=>_tr('Menus and Permissions'))
        ),
       "otros_new"      =>  array(
            "calendar_db"       =>  array("desc"=>_tr('Calendar  Database')),
            "address_db"        =>  array("desc"=>_tr('Address Book Database')),
            "conference_db"     =>  array("desc"=>_tr('Conference  Database')),
            /* eop_db respalda control_panel_design.db, el diseño del Panel del Operador. */
            "eop_db"            =>  array("desc"=>_tr('Operator Panel')),
        ),
    );
    foreach (array_keys($arrBackupOptions) as $k1) {
        foreach (array_keys($arrBackupOptions[$k1]) as $k2) {
            $arrBackupOptions[$k1][$k2]['check'] = '';
            $arrBackupOptions[$k1][$k2]['msg'] = '';
            $arrBackupOptions[$k1][$k2]['disable'] = "$disabled";
        }
    }

    return $arrBackupOptions;
}

/* ------------------------------------------------------------------------------- */
/* FUNCIONS PARA EL BACKUP*/
/* ------------------------------------------------------------------------------- */


/* ------------------------------------------------------------------------------- */
/* FUNCIONS PARA EL RESTORE*/
/* ------------------------------------------------------------------------------- */

function runPackageVersionCompare($path_backup, $smarty, $backup_file)
{
    //verificar que existe el archivo de respaldo
    $path_file_backup = "$path_backup/$backup_file";
    if (empty($backup_file)) {
        $smarty->assign('ERROR_MSG', _tr("Backup file path can't be empty"));
        return NULL;
    }
    if (!backup_restore_is_restorable_name($backup_file)) {
        $smarty->assign('ERROR_MSG', _tr('Invalid backup filename'));
        return NULL;
    }
    if (!file_exists($path_file_backup)) {
        $smarty->assign('ERROR_MSG', _tr("File doesn't exist"));
        return NULL;
    }

    $versionList_current = getVersionPrograms_SYSTEM();
    $versionList_torestore = getVersionPrograms_XML($path_file_backup);
    if (is_null($versionList_torestore)) {
        $smarty->assign("mb_message", _tr('no_file_xml'));
        return NULL;
    }
    $compare = comparePackageVersions($versionList_current, $versionList_torestore);
    return array($versionList_current, $versionList_torestore, $compare);
}

function boxAlert($smarty, $local_templates_dir, $versionList_current, $versionList_torestore, $compare)
{
    $packagereport = array();
    foreach($compare as $key => $value) {
        $tupla = array(
            'desc'              =>  _tr($key),
            'name'              =>  $key,
            'version_current'   =>  '',
            'version_backup'    =>  '',
        );

        if (!isset($versionList_torestore[$key]['version']) || !isset($versionList_torestore[$key]['release']) ||
            $versionList_torestore[$key]['version'] == $versionList_torestore[$key]['release']){
            $tupla['version_backup'] = "<span style='font-style: italic; color: red;'>"._tr("Package not installed")."</span>";
        } else {
            $tupla['version_backup'] = $versionList_torestore[$key]['version']."-".$versionList_torestore[$key]['release'];
        }

        $tupla['version_current'] = $versionList_current[$key]['version']."-".$versionList_current[$key]['release'];
        if ($versionList_current[$key]['version'] == $versionList_current[$key]['release']){
            $tupla['version_current'] = "<span style='font-style: italic; color: red;'>"._tr("Package not installed")."</span>";
        }

        $packagereport[] = array_merge($tupla, getValueofBackupOption($key));
    }
    $smarty->assign(array(
        'warning_details'   =>  _tr('warning_details'),
        'programs'          =>  _tr('programs'),
        'Package'           =>  _tr('Package'),
        'Version'           =>  _tr('Version'),
        'local_version'     =>  _tr('local_version'),
        'external_version'  =>  _tr('external_version'),
        'Options_Backup'    =>  _tr('Options Backup'),
        'Endpoint'          =>  _tr('Endpoint'),
        'Fax'               =>  _tr('Fax'),
        'Email'             =>  _tr('Email'),
        'Asterisk'          =>  _tr('Asterisk'),
        'Others'            =>  _tr('Others'),
        'Others_new'        =>  _tr('Others new'),
        'packagereport'     =>  $packagereport,
    ));
    return $smarty->fetch("$local_templates_dir/versionCompareDetail.tpl");
}

function getValueofBackupOption($valueOp)
{
    $arrayOptions = array(
        "endpoint" => array("tlania-pbx"),
        "fax" => array("tlania-fax"),
        "email" => array("tlania","tlania-email_admin"),
        "asterisk" => array("asterisk","dahdi","wanpipe-util","tlaniapbx","tlania"),
        "otros" => array("tlania-vtigercrm","tlania-a2billing","tlania","tlania-pbx","tlania-sugarcrm-addon"),
        "otros_new" => array("tlania-pbx","tlania-agenda")
    );
    $arrayResult = array();
    foreach($arrayOptions as $key => $value) {
        $arrayResult[$key] = in_array($valueOp, $value) ? 'x' : '';
    }
    return $arrayResult;
}

function showMessageAlert($arr){
    $version = "";
    foreach($arr as $key => $value){
        $version .= "$key => version ".$arr[$key]['version']." release ".$arr[$key]['release']."\n";
    }
    return $version;
}

function viewDetail($smarty, $module_name, $local_templates_dir, $path_backup)
{
    $htmlForm = '';
    $backup_file = getParameter("file_name");
    list($versionList_current, $versionList_torestore, $compare) =
        runPackageVersionCompare($path_backup, $smarty, $backup_file);
    if (!is_null($compare)) {
        $htmlForm = boxAlert($smarty, $local_templates_dir, $versionList_current, $versionList_torestore, $compare);
    }
    return $htmlForm;
}

// Versiones instaladas con los ids del manifiesto (bin.pkg_query de la capa de plataforma; libs/backupFiles.lib.php)
function getVersionPrograms_SYSTEM()
{
    return backup_restore_installed_versions();
}

function getVersionPrograms_XML($path_file_backup)
{
    return backup_restore_versions_xml(backup_restore_tar_member($path_file_backup, 'backup/versions.xml'));
}

/**
 * Procedimiento para comparar las listas de versiones entre lo instalado
 * actualmente y lo que se va a restarar, para avisar de posibles
 * inconsistencias (backup_restore_compare_versions).
 *
 * @return  array   Lista (posiblemente vacía) de diferencias de versiones
 */
function comparePackageVersions($versionList_current, $versionList_torestore)
{
    return backup_restore_compare_versions($versionList_current, $versionList_torestore);
}

/************************  FUNCIONES PARA FTP BACKUP ***********************************/
function viewFormFTPBackup($smarty, $module_name, $local_templates_dir, &$pDB, $bShowListError = TRUE)
{
    global $arrConf;

    // Variables estáticas
    $smarty->assign(array(
        'SAVE'              =>  _tr('Save'),
        'EDIT'              =>  _tr('Edit'),
        'CANCEL'            =>  _tr('Cancel'),
        'UPLOAD'            =>  _tr('Upload'),
        'DOWNLOAD'          =>  _tr('Download'),
        'TITLE'             =>  _tr('TITLE'),
        'REQUIRED_FIELD'    =>  _tr('Required field'),
        'icon'              =>  "modules/$module_name/images/system_backup_restore.png",
        'module_name'       =>  $module_name,
    ));

    $pFTPBackup = new paloSantoFTPBackup($pDB);

    // Datos a mostrar en el formulario de credenciales del servidor
    $ftpcred = array(
        'server'        =>  '',
        'port'          =>  21,
        'user'          =>  '',
        'password'      =>  '',
        'pathServer'    =>  '/',
    );
    $dbcred = $pFTPBackup->obtenerCredencialesFTP();

    if (is_array($dbcred)) {
        foreach (array_keys($ftpcred) as $k) {
            if (isset($dbcred[$k])) $ftpcred[$k] = $dbcred[$k];
        }
    }

    foreach (array_keys($ftpcred) as $k) {
        if (isset($_POST[$k])) $ftpcred[$k] = $_POST[$k];
    }

    // Listado de archivos local y remoto
    $smarty->assign('local_files', $pFTPBackup->obtainFiles($arrConf['dir']));
    $smarty->assign('remote_files', $pFTPBackup->listarArchivosTarFTP());
    if ($bShowListError && $pFTPBackup->errMsg != '') $smarty->assign('mb_message', $pFTPBackup->errMsg);

    $oForm = new paloForm($smarty, createFieldForm());
    $htmlForm = $oForm->fetchForm("$local_templates_dir/formFTP.tpl", _tr('FTP Backup'), $ftpcred);
    return "<form  method='POST' style='margin-bottom:0;' action='?menu=$module_name'>".$htmlForm."</form>";
}

function saveNewFTPBackup($smarty, $module_name, $local_templates_dir, &$pDB)
{
    $pFTPBackup = new paloSantoFTPBackup($pDB);

    $oForm = new paloForm($smarty, createFieldForm());
    if(!$oForm->validateForm($_POST)){
        // Validación básica, no vacío y VALIDATION_TYPE
        $smarty->assign("mb_title", _tr('Validation Error'));
        $arrErrores = $oForm->arrErroresValidacion;
        // A-10: un renglón por campo, con el motivo del error
        $strErrorMsg = "<b>"._tr('The following fields contain errors').":</b><br/>";
        if (is_array($arrErrores) && count($arrErrores) > 0) {
            foreach ($arrErrores as $sCampo => $arrError) {
                $strErrorMsg .= "<b>".htmlspecialchars($sCampo, ENT_QUOTES, 'UTF-8')."</b>: "
                    .htmlspecialchars($arrError['mensaje'], ENT_QUOTES, 'UTF-8')."<br/>";
            }
        }
        $smarty->assign("mb_message", $strErrorMsg);
        // el aviso de credenciales sin configurar no reemplaza los errores de validación
        return viewFormFTPBackup($smarty, $module_name, $local_templates_dir, $pDB, FALSE);
    } else {
        $server = getParameter("server");
        $port = getParameter("port");
        $user = getParameter("user");
        $password = getParameter("password");
        $path = getParameter("pathServer");

        //deben estar llenos todos los campos
        if ($server &&  $port &&  $user  &&  $password &&  $path) {
            $r = $pFTPBackup->asignarCredencialesFTP($server, $port, $user, $password, $path);
            if (!$r) $smarty->assign("mb_message", $pFTPBackup->errMsg);
        } else
            $smarty->assign("mb_message", _tr('Error to save'));
    }
    return viewFormFTPBackup($smarty, $module_name, $local_templates_dir, $pDB);
}
/*****************************************************************************************/
/*************** FUNCIONES PARA HACER UN BACKUP/RESTORE A UN SERVIDOR FTP ****************/

function file_upload_FTPServer($module_name, &$pDB)
{
    $file    = getParameter('file');
    $lista   = getParameter('lista'); //identifica en que lista se hace el drop

    $array = obtainList($file);
    if($lista == 'droptrue2' && $array[0] == 'out')
        return _tr('Error Drag Drop');
    if(!$array[1])
        return _tr('Error Drag Drop');
    $pFTPBackup = new paloSantoFTPBackup($pDB);
    $r = $pFTPBackup->enviarArchivoFTP($array[1]);
    if (!$r)
        return $pFTPBackup->errMsg;
    return _tr('Successfully uploaded').' '.$array[1];
}

function file_download_FTPServer($module_name, &$pDB)
{
    $file    = getParameter('file');
    $lista   = getParameter('lista'); //identifica en que lista se hace el drop

    $array = obtainList($file);
    if($lista == 'droptrue' && $array[0] == 'inn')
        return _tr('Error Drag Drop');
    if(!$array[1])
        return _tr('Error Drag Drop');
    $pFTPBackup = new paloSantoFTPBackup($pDB);
    $r = $pFTPBackup->recibirArchivoFTP($array[1]);
    if (!$r)
        return $pFTPBackup->errMsg;
    return _tr('Successfully written').' '.$array[1];
}

function obtainList($fileString)
{
    $partes = explode("_", $fileString);
    return array(
        $partes[0], // tipo de acción: 'inn'
        $partes[1]  // nombre real del archivo
    );
}
/******************************************************************************************/

function createFieldForm()
{
    $arrFields = array(
        "server"   => array(
            "LABEL"                  => _tr("Server FTP"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "port"   => array(
            "LABEL"                  => _tr("Port"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "user"   => array(
            "LABEL"                  => _tr("User"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "password"   => array(
            "LABEL"                  => _tr("Password"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "PASSWORD",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "local"   => array(
            "LABEL"                  => _tr("Local"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "server_ftp"   => array(
            "LABEL"                  => _tr("Server FTP"),
            "REQUIRED"               => "no",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        "pathServer"   => array(
            "LABEL"                  => _tr("Path Server FTP"),
            "REQUIRED"               => "yes",
            "INPUT_TYPE"             => "TEXT",
            "INPUT_EXTRA_PARAM"      => "",
            "VALIDATION_TYPE"        => "text",
            "VALIDATION_EXTRA_PARAM" => ""
            ),
        );
    return $arrFields;
}

function getAction()
{
    if      (isset($_POST["delete_backup"])) return "delete_backup";
    else if (isset($_POST["backup"])) return "backup";
    else if (isset($_POST["uploadbk"])) return "uploadbk";
    else if (isset($_POST["submit_restore"])) return "submit_restore";
    else if (isset($_POST["submit_decrypt"])) return "submit_decrypt";
    else if (isset($_POST["submit_import"]) && is_array($_POST["submit_import"])) return "submit_import";
    else if (isset($_POST["process_import"])) return "process_import";
    else if (isset($_POST["dodecrypt"])) return "submit_decrypt";
    else if (isset($_POST["process"]) && $_POST["option_url"]=="backup")  return  "process_backup";
    else if (isset($_POST["process"]) && $_POST["option_url"]=="restore") return  "process_restore";

/******************************* PARA FTP BACKUP *************************************/
    else if (isset($_POST["upload"])) return "upload";
    else if (getParameter("action")=="download_file") return "download_file";
    else if (getParameter("action")=="restore_status") return "restore_status";
    else if (getParameter("action")=="import_status") return "import_status";
    else if (isset($_POST["ftp_backup"])) return "ftp_backup";
    else if (isset($_POST["save_new_FTP"])) return "save_new_FTP";
    else if (isset($_POST["view_form_FTP"])) return "view_form_FTP";
/************************* POPUP DE DETALES DE FTP_BACKUP ****************************/
    else if (getParameter("action")=="detail") return "detail";
/****************************** PARA BACKUP AUTOMATICO ********************************/
    else if (isset($_POST["automatic"])) return "automatic";
    else if (isset($_POST["automatic_del"])) return "automatic_del";
/**************************************************************************************/
/****************************** PARA EL CONTROL AJAX **********************************/
    else if (getParameter("action") == "uploadFTPServer") return "uploadFTPServer";
    else if (getParameter("action") == "downloadFTPServer") return "downloadFTPServer";
/**************************************************************************************/
    else return "report_backup_restore";

}


function upload_backup_file($smarty, $dir_backup) {

    if(!$_FILES) {
        return;
    }

    if(isset($_FILES['upload_backup_file']['error']) && $_FILES['upload_backup_file']['error'] == 0) {  //Update successful
        if(!(isset($_FILES['upload_backup_file']['size'])) || $_FILES['upload_backup_file']['size'] > 3072*1024*1024) { //Max file size 3 GB
            $smarty->assign("mb_message",_tr("Backup file too big"));
            return;
        }

        // nunca guardar la subida con el nombre bruto proporcionado por el cliente; las subidas
        // .tar simples reciben el nombre tlaniabackup-<YmdHis>-up.tar que aceptan las
        // acciones de restaurar y eliminar
        $sName = backup_restore_upload_target_name($_FILES['upload_backup_file']['name']);
        if ($sName === FALSE) {
            $smarty->assign("mb_message",_tr("Invalid backup filename"));
            return;
        }
        if (file_exists($dir_backup."/".$sName) || is_link($dir_backup."/".$sName)) {
            $smarty->assign("mb_message",_tr("Problem moving the uploaded file"));
            return;
        }
        if (!move_uploaded_file($_FILES['upload_backup_file']['tmp_name'], $dir_backup."/".$sName)) {
            $smarty->assign("mb_message",_tr("Problem moving the uploaded file"));
            return;
        }

        backup_restore_notice_success($smarty, _tr("Upload successfully"));

    } else {

        if(isset($_FILES['upload_backup_file']['error'])) {
            switch($_FILES['upload_backup_file']['error']) {
                case 1:
                    $smarty->assign("mb_message",_tr("The file was larger than the server space 3 GB!"));
                    break;
                case 2:
                    $smarty->assign("mb_message",_tr("The file was larger than the browser's limit"));
                    break;
                case 3:
                    $smarty->assign("mb_message",_tr("The file was only partially uploaded"));
                    break;
                case 4:
                    $smarty->assign("mb_message",_tr("Can not find uploaded file"));
                    break;
                case 5:
                    $smarty->assign("mb_message",_tr("Failed to write to the temporary folder"));
                    break;
                case 6:
                    $smarty->assign("mb_message",_tr("Failed to write to the temporary folder"));
                    break;
            }
        }
    }
}
?>
