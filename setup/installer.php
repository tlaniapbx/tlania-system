<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 4.0                                                  |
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
*/

/*
 * issabel-system module installer. Every installation step of this module is
 * handled by the RPM scriptlets (issabel-menumerge, issabel-dbprocess), so
 * there is nothing left to do here; the file is kept for module loaders that
 * expect it. It must never run as root.
 *
 * Exit status: 0, or 1 when started as root.
 */

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "installer.php must not run as root; run it as the asterisk user\n");
    exit(1);
}

exit(0);
