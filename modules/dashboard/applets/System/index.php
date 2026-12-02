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

require_once dirname(__DIR__, 2).'/libs/DashboardImap.class.php';

// NOTA: a este applet se saca una subclase en Applet_Emails
class Applet_System
{
    /* Cliente IMAP del servidor de correo local (la suite de pruebas lo reemplaza) */
    protected function imapClient()
    {
        return new DashboardImap();
    }

    function handleJSON_getContent($smarty, $module_name, $appletlist)
    {
        /* Se cierra la sesión para quitar el candado sobre la sesión y permitir
         * que otras operaciones ajax puedan funcionar. */
        $tlaniauser = $_SESSION['tlania_user'];
        session_commit();
        
        $respuesta = array(
            'status'    =>  'success',
            'message'   =>  '(no message)',
        );

        global $arrConf;

        /* IMAP se habla sobre un socket (DashboardImap): php-imap no está en Debian 13. El
         * servidor de correo (email_admin/cyrus) no necesita estar instalado. */
        if (!file_exists("{$arrConf['tlania_dbdir']}/email.db")) {
            $respuesta['status'] = 'error';
            $respuesta['message'] = _tr('Email service not installed');
        }
        if ($respuesta['status'] == 'error') {
            $json = new Services_JSON();
            Header('Content-Type: application/json');
            return $json->encode($respuesta);
        }

        // Leer credenciales a partir del usuario y el perfil asociado
        $dbAcl = new paloDB($arrConf["tlania_dsn"]["acl"]);
        $pACL  = new paloACL($dbAcl);
        $userId  = $pACL->getIdUser($tlaniauser);
        $mailCred = $this->leerPropiedadesWebmail($dbAcl, $userId);
        if (!is_array($mailCred) || !isset($mailCred['login'], $mailCred['domain'])) {
        	$respuesta['status'] = 'error';
            $respuesta['message'] = _tr("You don't have a webmail account");
        } elseif (!$this->_checkEmailPassword(
            "{$mailCred['login']}@{$mailCred['domain']}",
            isset($mailCred['password']) ? $mailCred['password'] : '')) {
            $respuesta['status'] = 'error';
            $respuesta['message'] = "{$mailCred['login']}@{$mailCred['domain']} "._tr("does not exist locally or password is incorrect");
        } else {
            $imap = $this->imapClient();
            if (!$imap->login("{$mailCred['login']}@{$mailCred['domain']}",
                isset($mailCred['password']) ? $mailCred['password'] : '')) {
                $respuesta['status'] = 'error';
                $respuesta['message'] = _tr('Imap: Connection error');
            } else {
                $this->leerInformacionImap($smarty, $module_name, $imap, $respuesta);
                $imap->logout();
            }
        }
        
        $json = new Services_JSON();
        Header('Content-Type: application/json');
        return $json->encode($respuesta);
    }

    protected function leerInformacionImap($smarty, $module_name, $imap, &$respuesta)
    {
        $quotainfo = $imap->quotaRoot('INBOX');
        if (!is_array($quotainfo) || !isset($quotainfo['limit'], $quotainfo['usage'])) {
            $respuesta['html'] = _tr('Quota information not available');
            return;
        }
        $respuesta['html'] =
            _tr('Quota asigned')." $quotainfo[limit] KB<br/>\n".
            _tr('Quota Used')." $quotainfo[usage] KB<br/>\n".
            _tr('Quota free space')." ".(string)($quotainfo['limit'] - $quotainfo['usage']) . " KB";
    }

    private function leerPropiedadesWebmail($pDB, $idUser)
    {
        // Obtener la información del usuario con respecto al perfil "default" del módulo "webmail"
        $sPeticionPropiedades = 
            'SELECT pp.property, pp.value '.
            'FROM acl_profile_properties pp, acl_user_profile up, acl_resource r '.
            'WHERE up.id_user = ? '.
                'AND up.profile = "default" '.
                'AND up.id_profile = pp.id_profile '.
                'AND up.id_resource = r.id '.
                'AND r.name = "webmail"';
        $listaPropiedades = array();
        $tabla = $pDB->fetchTable($sPeticionPropiedades, FALSE, array($idUser));
        if ($tabla === FALSE) {
            return NULL;
        } else {
            foreach ($tabla as $tupla) {
                $listaPropiedades[$tupla[0]] = $tupla[1];
            }
        }
        return $listaPropiedades;
    }
   
    private function _checkEmailPassword($email, $password)
    {
        global $arrConf;

        // email_admin (cyrus) puede no estar instalado
        $sDBFile = "{$arrConf['tlania_dbdir']}/email.db";
        if (!file_exists($sDBFile)) return FALSE;
        $pDB = new paloDB("sqlite3:///$sDBFile");

        $tupla = $pDB->getFirstRowQuery(
            'SELECT password FROM accountuser WHERE username = ?',
            TRUE, array($email));
        if (!is_array($tupla)) return FALSE;
        if (count($tupla) <= 0) return FALSE;
        return ($password == $tupla['password']);
    }
}
?>