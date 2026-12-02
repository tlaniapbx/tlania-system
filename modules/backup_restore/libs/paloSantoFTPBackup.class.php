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
  | Issabel version 4.0.0-1                                              |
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
  $Id: paloSantoFTPBackup.class.php, Fri 28 Feb 2025 02:13:08 PM EST, nicolas@issabel.com
*/

define ('TLANIA_BACKUP_DIR', '/var/www/backup');

class paloSantoFTPBackup {
    private $_DB;
    var $errMsg;

    function __construct(&$pDB)
    {
        // Se recibe como parámetro una referencia a una conexión paloDB
        if (is_object($pDB)) {
            $this->_DB =& $pDB;
            $this->errMsg = $this->_DB->errMsg;
        } else {
            $dsn = (string)$pDB;
            $this->_DB = new paloDB($dsn);

            if (!$this->_DB->connStatus) {
                $this->errMsg = $this->_DB->errMsg;
                // debo llenar alguna variable de error
            } else {
                // debo llenar alguna variable de error
            }
        }
    }

    /**
     * Procedimiento para cargar las credenciales del servidor FTP de la base de
     * datos.
     * 
     * @return  mixed   NULL en error, o tupla de credenciales.
     */
    function obtenerCredencialesFTP()
    {
        $idServidorFTP = 1;
        $paramSQL = array($idServidorFTP);
        $tupla = $this->_DB->getFirstRowQuery(
            'SELECT server, port, user, password, pathServer FROM serverFTP WHERE id = ?',
            TRUE, $paramSQL);
        if (!is_array($tupla)) {
            $tupla = NULL;
            $this->errMsg = _tr('Failed to load FTP server credentials').' - '.$this->_DB->errMsg;
        }
        
        return $tupla;
    }

    /**
     * Procedimiento para guardar un nuevo conjunto de credenciales FTP a la 
     * base de datos.
     * 
     * @param   string  $server     Servidor FTP a contactar para las operaciones
     * @param   string  $port       Puerto FTP para contactar a servidor
     * @param   string  $user       Usuario remoto FTP
     * @param   string  $password   Contraseña del usuario remoto
     * @param   string  $path       Ruta en el servidor FTP para respaldos
     * 
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function asignarCredencialesFTP($server, $port, $user, $password, $path)
    {
        $idServidorFTP = 1;
        $paramSQL = array($idServidorFTP);
        $tupla = $this->_DB->getFirstRowQuery(
            'SELECT COUNT(*) AS N FROM serverFTP WHERE id = ?',
            TRUE, $paramSQL);
        if (!is_array($tupla)) {
            $this->errMsg = $this->_DB->errMsg;
            return FALSE;
        }
        $sql = ($tupla['N'] > 0)
            ? 'UPDATE serverFTP SET server = ?, port = ?, user = ?, '.
                'password = ?, pathServer = ? WHERE id = ?'
            : 'INSERT INTO serverFTP (server, port, user, password, '.
                'pathServer, id) VALUES (?, ?, ?, ?, ?, ?)';
        $paramSQL = array($server, $port, $user, $password, $path, $idServidorFTP);
        $r = $this->_DB->genQuery($sql, $paramSQL);
        if (!$r) $this->errMsg = $this->_DB->errMsg;
        return $r;
    }

    // Abrir la conexión FTP con login y modo pasivo y cambio de directorio
    private function _abrirConexionFTP()
    {
    	$ftpcred = $this->obtenerCredencialesFTP();
        if (!is_array($ftpcred)) return NULL;
        if (count($ftpcred) <= 0) {
            $this->errMsg = _tr('FTP server credentials not set');
            return NULL;
        }
        
        $ftpconn = @ftp_connect($ftpcred['server'], $ftpcred['port']);
        if (!$ftpconn) {
            $this->errMsg = _tr('Error Connection');
        	return NULL;
        }
        if (!ftp_login($ftpconn, $ftpcred['user'], $ftpcred['password'])) {
            $this->errMsg = _tr('Error user_password');
            ftp_close($ftpconn);
        	return NULL;
        }
        if (!ftp_pasv($ftpconn, TRUE)) {
            $this->errMsg = _tr('Failed to set passive mode on FTP');
            ftp_close($ftpconn);
        	return NULL;
        }
        if (!ftp_chdir($ftpconn, $ftpcred['pathServer'])) {
            $this->errMsg = _tr('Failed to change remote FTP directory');
            ftp_close($ftpconn);
            return NULL;
        }
        return $ftpconn;
    }

    /**
     * Procedimiento para enviar un archivo de respaldo al servidor FTP 
     * configurado.
     * 
     * @param   string  $sNombreArchivo Nombre del archivo de respaldo
     * 
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function enviarArchivoFTP($sNombreArchivo)
    {
        // solo nombres simples de archivos de backup: el nombre pasa a ser una ruta local
        if (!is_string($sNombreArchivo) || basename($sNombreArchivo) !== $sNombreArchivo
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(tar|tgz|tar\.gz|tar\.aes256)$/', $sNombreArchivo)) {
            $this->errMsg = _tr('Invalid backup filename');
            return FALSE;
        }
    	$ftpconn = $this->_abrirConexionFTP();
        if (is_null($ftpconn)) return FALSE;
        
        $sRutaLocal = TLANIA_BACKUP_DIR.'/'.$sNombreArchivo;
        $bExito = ftp_put($ftpconn, $sNombreArchivo, $sRutaLocal, FTP_BINARY);
        ftp_close($ftpconn);
        if (!$bExito) $this->errMsg = _tr('Problem uploading').' '.$sNombreArchivo;
        return $bExito;
    }
    
    /**
     * Procedimiento para recibir un archivo de respaldo del servidor FTP 
     * configurado.
     * 
     * @param   string  $sNombreArchivo Nombre del archivo de respaldo
     * 
     * @return  bool    VERDADERO en éxito, FALSO en error
     */
    function recibirArchivoFTP($sNombreArchivo)
    {
        // solo nombres simples de archivos de backup: el nombre pasa a ser una ruta local
        if (!is_string($sNombreArchivo) || basename($sNombreArchivo) !== $sNombreArchivo
            || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(tar|tgz|tar\.gz|tar\.aes256)$/', $sNombreArchivo)) {
            $this->errMsg = _tr('Invalid backup filename');
            return FALSE;
        }
        $ftpconn = $this->_abrirConexionFTP();
        if (is_null($ftpconn)) return FALSE;
        
        $sRutaLocal = TLANIA_BACKUP_DIR.'/'.$sNombreArchivo;
        $bExito = ftp_get($ftpconn, $sRutaLocal, $sNombreArchivo, FTP_BINARY);
        ftp_close($ftpconn);
        if (!$bExito) $this->errMsg = _tr('Problem downloading').' '.$sNombreArchivo;
        return $bExito;
    }

    /**
     * Procedimiento para listar los archivos de respaldo (todos los .tar) del
     * servidor FTP configurado.
     * 
     * @return  mixed   NULL en caso de error, o lista (posiblemente vacía)
     */
    function listarArchivosTarFTP()
    {
        $ftpconn = $this->_abrirConexionFTP();
        if (is_null($ftpconn)) return NULL;
        
        $contents = ftp_nlist($ftpconn, '-la .');
        ftp_close($ftpconn);
        if ($contents === FALSE) {
            $this->errMsg = _tr('Failed to list contents');
        	return NULL;
        }

        $new_list = array();
        foreach ($contents as $fileline) {
            $regs = NULL;
            /* Recolectar nombres de archivo sin espacios que contengan .tar .
             * Aparentemente esto no es necesario ya que $fileline debería tener
             * la totalidad del nombre de archivo, pero da la impresión de que
             * el código anterior se encontró con un caso en que la entrada 
             * tenía información que no era parte del nombre de archivo. */
            if (preg_match('/(\S*\.tar\S*)/', $fileline, $regs)) {
                $new_list[] = $regs[1];
            }
        }
        return $new_list;
    }

    /* AQUÍ SUS FUNCIONES */

    //obtiene lo asrchivos locales
    function obtainFiles($dir){
        $files =  glob($dir."/{*.tar}",GLOB_BRACE);
        $names = array();
        foreach ($files as $ima)
            $names[]=basename($ima);
        return $names;
    }

    ///////////////////////////////

    function getStatusAutomaticBackupById($id)
    {
        $query = "SELECT status FROM automatic_backup WHERE id=$id";

        $result=$this->_DB->getFirstRowQuery($query,true);

        if($result==FALSE){
            $this->errMsg = $this->_DB->errMsg;
            return array();
        }
        return $result;
    }

    function updateStatus($id,$status)
    {
        $query = "UPDATE automatic_backup SET status = ? WHERE id = ?";
        $result = $this->_DB->genQuery($query, array($status,$id));

        if($result==FALSE){
            $this->errMsg = $this->_DB->errMsg;
            return false;
        }
        return true;
    }

    function insertStatus($id,$status)
    {
        $query = "INSERT INTO automatic_backup(id,status) VALUES(?,?);";
        $result=$this->_DB->genQuery($query, array($id,$status));

        if($result==FALSE){
            $this->errMsg = $this->_DB->errMsg;
            return false;
        }
        return true;
    }
    
    // Ejecuta un comando de tlania-helper dado como argv (sin shell); devuelve el código de salida
    private function _runHelper(array $command, &$output)
    {
        $proc = proc_open($command, array(0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'), 2 => array('redirect', 1)), $pipes);
        if (!is_resource($proc)) {
            $output = array();
            return -1;
        }
        $output = explode("\n", rtrim(stream_get_contents($pipes[1]), "\n"));
        fclose($pipes[1]);
        return proc_close($proc);
    }

    function createCronFile($id,$time)
    {
        $output = NULL;
        if ($id == 1) {  //automatic backup
            $time = strtolower((string)$time);
            if (!in_array($time, array('daily', 'monthly', 'weekly'))) $time = 'off';
            $retval = $this->_runHelper(array('/usr/bin/tlania-helper', 'backupengine', '--autobackup', $time), $output);
            if ($retval != 0) {
            	$this->errMsg = _tr('Unabled write file').' - '.implode("\n", $output);
                return FALSE;
            }
            return TRUE;
        } elseif ($id == 2) { //auto delete backups
            if ($time == "DISABLED") {
                $time = 0;
            }
            if (!ctype_digit((string)$time)) {
                $this->errMsg = _tr('Unabled write file');
                return FALSE;
            }
            //crear cron para borrado
            $retval = $this->_runHelper(array('/usr/bin/tlania-helper', 'create_rm_crons', '--backups', (string)$time), $output);
            if ($retval != 0) {
                $this->errMsg = _tr('Unabled write file').' - '.implode("\n", $output);
                return FALSE;
            }
            return TRUE;
        }
        return FALSE;
    }
}
?>
