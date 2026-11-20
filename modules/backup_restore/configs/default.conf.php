<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 0.8                                                  |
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
  $Id: default.conf.php,v 1.1.1.1 2007/03/23 00:13:58 elandivar Exp $ */
global $arrConfModule;
global $arrConf;
$arrConfModule['module_name'] = 'backuplist';
$arrConfModule['templates_dir'] = 'themes';
$arrConfModule['dir']     = '/var/www/backup';
// restore.php carga este archivo sin la configuración del framework
$arrConfModule['dsn_conn_database'] = 'sqlite3:///'.
    ((is_array($arrConf) && isset($arrConf['issabel_dbdir'])) ? $arrConf['issabel_dbdir'] : '/var/www/db').'/FTP.db';

?>
