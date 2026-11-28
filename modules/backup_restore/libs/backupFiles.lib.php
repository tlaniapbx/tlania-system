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
 * SPDX-FileCopyrightText: Copyright (c) 2026 Issabel Foundation
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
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
 * Manejo de nombres de archivos de backup del módulo backup_restore. Los nombres de backup provienen
 * de subidas, campos de formulario y listados de directorio, por lo que aquí se validan
 * antes de usarlos como rutas, y los archivos comprimidos solo se leen mediante
 * comandos dados como arreglos argv (sin shell).
 */

define('BACKUP_RESTORE_NAME_REGEX', '/^[A-Za-z0-9][A-Za-z0-9._-]*\.(tar|tgz|tar\.gz|tar\.aes256)$/');

// TRUE cuando $sName es un nombre simple de archivo de backup seguro para usar dentro del directorio de backups
function backup_restore_is_valid_name($sName)
{
    return is_string($sName) && strlen($sName) <= 255
        && preg_match(BACKUP_RESTORE_NAME_REGEX, $sName) === 1;
}

/**
 * Convierte el nombre, proporcionado por el cliente, de un backup subido en un nombre de archivo seguro:
 * se descartan las partes de directorio, los caracteres fuera de [A-Za-z0-9._-] pasan a '_',
 * se eliminan los puntos/guiones/guiones bajos iniciales. Devuelve FALSE cuando el resultado
 * no es un nombre de backup (extensión incorrecta o nombre base vacío).
 */
function backup_restore_sanitize_upload_name($sName)
{
    if (!is_string($sName)) return FALSE;
    $sName = basename(str_replace('\\', '/', $sName));
    $sName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $sName);
    $sName = ltrim($sName, '._-');
    return backup_restore_is_valid_name($sName) ? $sName : FALSE;
}

/* Tarballs de backupengine: los nuevos se llaman tlaniabackup-<YmdHis>-xx.tar; restaurar
 * acepta también los de Issabel 5 con el mismo formato (decisión L11; el mapa de rutas
 * de su contenido es la tarea T7.9). */
define('BACKUP_RESTORE_ENGINE_NAME_REGEX', '/^(?:tlaniabackup|issabelbackup)-\d{14}-\w{2}\.tar$/D');

// TRUE cuando $sName es un tarball de backupengine (Tlania o Issabel 5)
function backup_restore_is_engine_name($sName)
{
    return backup_restore_is_valid_name($sName) && preg_match(BACKUP_RESTORE_ENGINE_NAME_REGEX, $sName) === 1;
}

// TRUE cuando el formulario de restauración acepta $sName: backups de backupengine y
// backups de la nube ya descifrados (cloudbackup-<YmdHis>-de.tar)
function backup_restore_is_restorable_name($sName)
{
    return backup_restore_is_engine_name($sName)
        || (backup_restore_is_valid_name($sName) && preg_match('/^cloudbackup-\d{14}-\w{2}\.tar$/D', $sName) === 1);
}

/**
 * TRUE cuando $sName sigue una de las nomenclaturas que la lista de backups puede restaurar,
 * migrate or delete: Tlania/Issabel 5/Elastix/cloud backups
 * (tlaniabackup-YYYYmmddHHMMSS-xx.tar), los backups de FreePBX
 * (YYYYmmdd-HHMMSS-....tgz) y los backups cifrados en la nube
 * (YYYYmmddHHMMSS....tar.aes256).
 */
function backup_restore_is_managed_name($sName)
{
    return backup_restore_is_valid_name($sName) && (
        backup_restore_is_restorable_name($sName) ||
        preg_match('/^elastixbackup-\d{14}-\w{2}\.tar$/D', $sName) === 1 ||
        preg_match('/^\d{8}-\d{6}-/', $sName) === 1 ||
        preg_match('/^\d{14}[A-Za-z0-9._-]*\.tar\.aes256$/D', $sName) === 1);
}

/**
 * Nombre con el que se almacena un backup subido: el nombre del cliente saneado
 * cuando ya sigue una nomenclatura gestionada; en caso contrario, un .tar simple pasa a ser
 * tlaniabackup-<YmdHis>-up.tar para poder restaurarlo y eliminarlo desde
 * la GUI. Devuelve FALSE para cualquier otra cosa.
 */
function backup_restore_upload_target_name($sClientName, $iTimestamp = NULL)
{
    $sName = backup_restore_sanitize_upload_name($sClientName);
    if ($sName === FALSE) return FALSE;
    if (backup_restore_is_managed_name($sName)) return $sName;
    if (substr($sName, -4) !== '.tar') return FALSE;
    return 'tlaniabackup-'.date('YmdHis', is_null($iTimestamp) ? time() : (int)$iTimestamp).'-up.tar';
}

/**
 * Devuelve la ruta real del backup $sName dentro de $sDir, o FALSE cuando el nombre es
 * inválido, no existe, es un enlace simbólico o se resuelve fuera de $sDir.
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
 * Ejecuta un comando dado como arreglo argv, sin shell. Devuelve el código de salida;
 * stdout se almacena en $sOutput (stderr se descarta salvo que $bMergeStderr).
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

/* FX-64: the GUI restore runs as the transient unit tlania-restore started by the root helper
 * (backupengine --restore --detach), so the web request returns at once instead of running into
 * Apache's Timeout (HTTP 504). The options go as argv only; backupengine validates them again as
 * root before starting the unit. Returns the helper exit code; $sOutput holds its messages. */
function backup_restore_start_restore($sBackupFile, $sBackupDir, $sComponents, &$sOutput)
{
    return backup_restore_run(array('/usr/bin/tlania-helper', 'backupengine', '--restore', '--detach',
        '--backupfile', $sBackupFile, '--tmpdir', $sBackupDir, '--components', $sComponents), $sOutput, TRUE);
}

/* State of the last detached restore from backupengine --restore-status:
 * array('state' => running|ok|failed|none|unknown, 'output' => log text) */
function backup_restore_restore_status()
{
    $sOutput = '';
    $ret = backup_restore_run(array('/usr/bin/tlania-helper', 'backupengine', '--restore-status'), $sOutput);
    $regs = NULL;
    if ($ret != 0 || !preg_match('/^STATE (running|ok|failed|none)\n?/', (string)$sOutput, $regs)) {
        return array('state' => 'unknown', 'output' => '');
    }
    return array('state' => $regs[1], 'output' => (string)substr($sOutput, strlen($regs[0])));
}

// Contenido de $sMember dentro del archivo comprimido $sArchive, o '' cuando no se puede leer
function backup_restore_tar_member($sArchive, $sMember)
{
    $sOutput = '';
    $ret = backup_restore_run(array('tar', '-xOf', $sArchive, '--', $sMember), $sOutput);
    return ($ret == 0) ? $sOutput : '';
}

/* Logical package names recorded in the versions.xml manifest of every backup (the same list
 * as backupengine's writeInstalledPackagesManifest) */
function backup_restore_manifest_packages()
{
    return array('asterisk', 'dahdi', 'wanpipe-util', 'tlaniaPBX',
        'tlania', 'tlania-pbx', 'tlania-email_admin', 'tlania-agenda',
        'tlania-fax', 'tlania-vtigercrm', 'tlania-a2billing',
        'tlania-sugarcrm-addon');
}

/**
 * Installed versions with the manifest ids: id => array('version' => ..., 'release' => ...),
 * absent packages as 'Package not installed' (string kept untranslated, as in the manifest).
 * The query is bin.pkg_query of the platform layer (dpkg-query -W, argv only) for the package
 * each logical name maps to (pkg.<name>); only the "installed" state counts. A Debian version is
 * split at its last "-" (epoch kept in the version, release empty for a native package), the
 * same rule as backupengine.
 */
function backup_restore_installed_versions()
{
    if (!class_exists('TlaniaPlatform', FALSE)) require_once 'libs/TlaniaPlatform.class.php';
    $packageList = backup_restore_manifest_packages();
    $found = array();
    try {
        $map = array();
        foreach ($packageList as $sLogical) $map[TlaniaPlatform::pkg($sLogical)] = $sLogical;
        $sOutput = '';
        backup_restore_run(array_merge(array(TlaniaPlatform::get('bin.pkg_query'), '-W', '-f',
            '${db:Status-Status} ${Package} ${Version}\n', '--'), array_keys($map)), $sOutput);
        foreach (explode("\n", (string)$sOutput) as $s) {
            $fields = explode(' ', trim($s));
            if (count($fields) != 3 || $fields[0] !== 'installed' || !isset($map[$fields[1]]) || $fields[2] === '') continue;
            $p = strrpos($fields[2], '-');
            $found[$map[$fields[1]]] = ($p === FALSE)
                ? array('version' => $fields[2], 'release' => '')
                : array('version' => substr($fields[2], 0, $p), 'release' => substr($fields[2], $p + 1));
        }
    } catch (RuntimeException $e) {
        // platform layer unreadable: every package reads as not installed
    }

    // installed packages first, then the absent ones (the order of the previous rpm report)
    $arrPro = array();
    foreach ($packageList as $sPackage) {
        if (!isset($found[$sPackage])) continue;
        // Esto es necesario por compatibilidad con la implementación de backup anterior
        $arrPro[($sPackage == 'tlaniaPBX') ? 'tlaniapbx' : $sPackage] = $found[$sPackage];
    }
    foreach ($packageList as $sPackage) {
        if (!isset($found[$sPackage]))
            $arrPro[$sPackage] = array('version' => 'Package not installed', 'release' => 'Package not installed');
    }
    return $arrPro;
}

/* versions.xml content of a backup -> id => array('version', 'release'); NULL when unreadable.
 * Manifests written on EL (rpm release such as 1.el10) and on Debian read the same way. */
function backup_restore_versions_xml($sVersions)
{
    if (!is_string($sVersions) || $sVersions === '') return NULL;
    $xmlDoc = new DOMDocument();
    if (!@$xmlDoc->loadXML($sVersions)) return NULL;
    $arrPrograms = NULL;
    foreach ($xmlDoc->documentElement->getElementsByTagName('program') as $optionGeneral) {
        $arrPrograms[$optionGeneral->getAttribute('id')] = array(
            'version' => $optionGeneral->getAttribute('ver'),
            'release' => $optionGeneral->getAttribute('rel'));
    }
    return $arrPrograms;
}

/**
 * Compares the installed versions with those of the backup to warn about possible
 * inconsistencies: id => "version-release" (installed) for every package whose version
 * differs or is missing from the backup.
 */
function backup_restore_compare_versions($versionList_current, $versionList_torestore)
{
    $errors = array();
    foreach ($versionList_current as $key => $value) {
        if (!isset($versionList_torestore[$key]) || !isset($versionList_torestore[$key]['version']) ||
            !isset($versionList_torestore[$key]['release']) ||
            $versionList_torestore[$key]['version'] != $versionList_current[$key]['version'] ||
            $versionList_torestore[$key]['release'] != $versionList_current[$key]['release']) {

            $errors[$key] = $versionList_current[$key]['version']. "-" .$versionList_current[$key]['release'];
        }
    }
    return $errors;
}
?>
