<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5.0.0                                                |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2026 Issabel Foundation                                |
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
*/

/*
 * Backup file name handling for the backup_restore module. Backup names come
 * from uploads, form fields and directory listings, so they are validated here
 * before they are used as paths, and archives are only ever read through
 * commands given as argv arrays (no shell).
 */

define('BACKUP_RESTORE_NAME_REGEX', '/^[A-Za-z0-9][A-Za-z0-9._-]*\.(tar|tgz|tar\.gz|tar\.aes256)$/');

// TRUE when $sName is a plain backup file name safe to use inside the backup dir
function backup_restore_is_valid_name($sName)
{
    return is_string($sName) && strlen($sName) <= 255
        && preg_match(BACKUP_RESTORE_NAME_REGEX, $sName) === 1;
}

/**
 * Turn the client-supplied name of an uploaded backup into a safe file name:
 * directory parts are dropped, characters outside [A-Za-z0-9._-] become '_',
 * leading dots/dashes/underscores are removed. Returns FALSE when the result
 * is not a backup name (wrong extension or empty base name).
 */
function backup_restore_sanitize_upload_name($sName)
{
    if (!is_string($sName)) return FALSE;
    $sName = basename(str_replace('\\', '/', $sName));
    $sName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $sName);
    $sName = ltrim($sName, '._-');
    return backup_restore_is_valid_name($sName) ? $sName : FALSE;
}

/**
 * TRUE when $sName follows one of the namings the backup list can restore,
 * migrate or delete: Issabel/Elastix/cloud backups
 * (issabelbackup-YYYYmmddHHMMSS-xx.tar), FreePBX backups
 * (YYYYmmdd-HHMMSS-....tgz) and encrypted cloud backups
 * (YYYYmmddHHMMSS....tar.aes256).
 */
function backup_restore_is_managed_name($sName)
{
    return backup_restore_is_valid_name($sName) && (
        preg_match('/^(issabel|elastix|cloud)backup-\d{14}-\w{2}\.tar$/D', $sName) === 1 ||
        preg_match('/^\d{8}-\d{6}-/', $sName) === 1 ||
        preg_match('/^\d{14}[A-Za-z0-9._-]*\.tar\.aes256$/D', $sName) === 1);
}

/**
 * Name under which an uploaded backup is stored: the sanitised client name
 * when it already follows a managed naming, otherwise a plain .tar becomes
 * issabelbackup-<YmdHis>-up.tar so that it can be restored and deleted from
 * the GUI. Returns FALSE for anything else.
 */
function backup_restore_upload_target_name($sClientName, $iTimestamp = NULL)
{
    $sName = backup_restore_sanitize_upload_name($sClientName);
    if ($sName === FALSE) return FALSE;
    if (backup_restore_is_managed_name($sName)) return $sName;
    if (substr($sName, -4) !== '.tar') return FALSE;
    return 'issabelbackup-'.date('YmdHis', is_null($iTimestamp) ? time() : (int)$iTimestamp).'-up.tar';
}

/**
 * Return the real path of backup $sName inside $sDir, or FALSE when the name is
 * invalid, missing, a symlink, or resolves outside $sDir.
 */
function backup_restore_resolve($sDir, $sName)
{
    if (!backup_restore_is_valid_name($sName)) return FALSE;
    $sRealDir = realpath($sDir);
    if ($sRealDir === FALSE) return FALSE;
    $sPath = $sRealDir.'/'.$sName;
    if (is_link($sPath) || !is_file($sPath)) return FALSE;
    $sReal = realpath($sPath);
    return ($sReal !== FALSE && dirname($sReal) === $sRealDir) ? $sReal : FALSE;
}

/**
 * Run a command given as an argv array without a shell. Returns the exit code;
 * stdout is stored in $sOutput (stderr is discarded unless $bMergeStderr).
 */
function backup_restore_run(array $command, &$sOutput = NULL, $bMergeStderr = FALSE)
{
    $descriptors = array(
        0 => array('file', '/dev/null', 'r'),
        1 => array('pipe', 'w'),
        2 => $bMergeStderr ? array('redirect', 1) : array('file', '/dev/null', 'w'),
    );
    $proc = proc_open($command, $descriptors, $pipes);
    if (!is_resource($proc)) {
        $sOutput = '';
        return -1;
    }
    $sOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return proc_close($proc);
}

// Contents of $sMember inside tarball $sArchive, or '' when it cannot be read
function backup_restore_tar_member($sArchive, $sMember)
{
    $sOutput = '';
    $ret = backup_restore_run(array('tar', '-xOf', $sArchive, '--', $sMember), $sOutput);
    return ($ret == 0) ? $sOutput : '';
}
?>
