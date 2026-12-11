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
 * acepta también los de Issabel 5 con el mismo formato (el mapa de rutas de su contenido
 * lo resuelven los scripts de migración). */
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
 * migrar o eliminar: respaldos de Tlania/Issabel 5/Elastix/nube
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
    // La extensión .tar se acepta sin distinguir mayúsculas, como en el navegador (RESPALDO.TAR):
    // se pasa a minúsculas antes del saneamiento y la validación, que no cambian.
    if (is_string($sClientName)) $sClientName = preg_replace('/\.tar$/iD', '.tar', $sClientName);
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
 * Elimina los respaldos $names del directorio $sDir. Acepta cualquier nombre de respaldo seguro
 * (backup_restore_is_valid_name), con o sin fecha, para que se pueda eliminar todo lo que lista la página.
 * Devuelve 'none' sin selección, 'invalid' (sin borrar nada) cuando algún nombre no es seguro, 'error' cuando
 * un archivo no se pudo eliminar o es un enlace simbólico (que no se sigue ni se borra) y 'ok' en otro caso;
 * un nombre que ya no existe no es un error.
 */
function backup_restore_delete_files($sDir, array $names)
{
    if (count($names) <= 0) return 'none';
    foreach ($names as $sName) {
        if (!backup_restore_is_valid_name($sName)) return 'invalid';
    }
    $sResult = 'ok';
    foreach ($names as $sName) {
        $sPath = $sDir.'/'.$sName;
        if (!file_exists($sPath) && !is_link($sPath)) continue;
        $sReal = backup_restore_resolve($sDir, $sName);
        if ($sReal === FALSE || !unlink($sReal)) $sResult = 'error';
    }
    return $sResult;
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

/* La restauración desde la GUI se ejecuta como la unidad transitoria tlania-restore que inicia el auxiliar de root
 * (backupengine --restore --detach), de modo que la petición web regresa de inmediato en lugar de toparse con el
 * Timeout de Apache (HTTP 504). Las opciones viajan solo como argv; backupengine las valida de nuevo como
 * root antes de iniciar la unidad. Devuelve el código de salida del auxiliar; $sOutput contiene sus mensajes. */
function backup_restore_start_restore($sBackupFile, $sBackupDir, $sComponents, &$sOutput)
{
    // solo respaldos de Tlania (R-27): un respaldo ajeno se rechaza antes de llamar al auxiliar
    $sPath = backup_restore_resolve($sBackupDir, $sBackupFile);
    if ($sPath !== FALSE) {
        $sKind = backup_restore_file_kind($sPath);
        if ($sKind !== 'restore') {
            $sOutput = backup_restore_kind_message($sKind);
            return 1;
        }
    }
    return backup_restore_run(array('/usr/bin/tlania-helper', 'backupengine', '--restore', '--detach',
        '--backupfile', $sBackupFile, '--tmpdir', $sBackupDir, '--components', $sComponents), $sOutput, TRUE);
}

/* Estado de la última restauración desacoplada, según backupengine --restore-status:
 * array('state' => running|ok|failed|none|unknown, 'output' => texto del registro) */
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

/* Importación de un respaldo de Issabel 5 (T16): el auxiliar de root tlaniaimport ejecuta tlania-import como la unidad
 * transitoria tlania-import-web, primero el análisis ('analyze', tlania-import --dry-run, no cambia nada) y después,
 * solo tras un análisis correcto del mismo archivo, la importación ('import'). El nombre viaja solo como argv; el
 * auxiliar lo valida de nuevo como root. Devuelve el código de salida del auxiliar; $sOutput contiene sus mensajes. */
function backup_restore_start_import($sBackupFile, $sBackupDir, $sMode, $bKeepAdmin, &$sOutput)
{
    $sOutput = '';
    if (!in_array($sMode, array('analyze', 'import'), TRUE) || !backup_restore_is_valid_name($sBackupFile)
        || preg_match('/\.tar$/', $sBackupFile) !== 1) {
        $sOutput = _tr('Invalid backup filename');
        return 1;
    }
    $sPath = backup_restore_resolve($sBackupDir, $sBackupFile);
    if ($sPath === FALSE) {
        $sOutput = _tr("File doesn't exist");
        return 1;
    }
    $sKind = backup_restore_file_kind($sPath);
    if ($sKind !== 'import') {
        $sOutput = ($sKind === 'restore') ? _tr('This is a Tlania backup: restore it') : backup_restore_kind_message($sKind);
        return 1;
    }
    $argv = array('/usr/bin/tlania-helper', 'tlaniaimport', '--start', $sMode, '--file', $sBackupFile);
    if ($sMode === 'import' && $bKeepAdmin) $argv[] = '--keep-admin-password';
    return backup_restore_run($argv, $sOutput, TRUE);
}

/* Estado de la última importación desde la GUI, según tlaniaimport --status: array('state' => running|ok|failed|
 * none|unknown, 'mode' => analyze|import|'', 'file' => nombre|'', 'output' => texto del registro) */
function backup_restore_import_status()
{
    $sOutput = '';
    $ret = backup_restore_run(array('/usr/bin/tlania-helper', 'tlaniaimport', '--status'), $sOutput);
    $regs = NULL;
    if ($ret != 0 || !preg_match('/^STATE (running|ok|failed|none)\nMODE (analyze|import|)\nFILE ([A-Za-z0-9._-]*)\n?/',
            (string)$sOutput, $regs)) {
        return array('state' => 'unknown', 'mode' => '', 'file' => '', 'output' => '');
    }
    return array('state' => $regs[1], 'mode' => $regs[2], 'file' => $regs[3], 'output' => (string)substr($sOutput, strlen($regs[0])));
}

/* ¿Ya se importó $sBackupFile en este sistema?, según tlaniaimport --imported (el estado de tlania-import, solo de
 * root): array('state' => yes|no|unknown, 'finished' => hora UTC ISO 8601 o ''). Una respuesta ilegible es unknown. */
function backup_restore_import_recorded($sBackupFile)
{
    $sOutput = '';
    if (!backup_restore_is_valid_name($sBackupFile)) return array('state' => 'unknown', 'finished' => '');
    $ret = backup_restore_run(array('/usr/bin/tlania-helper', 'tlaniaimport', '--imported', '--file', $sBackupFile), $sOutput);
    $regs = NULL;
    if ($ret != 0 || !preg_match('/^IMPORTED (yes|no|unknown)\n(?:FINISHED ([0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z)\n)?$/D',
            (string)$sOutput, $regs)) {
        return array('state' => 'unknown', 'finished' => '');
    }
    return array('state' => $regs[1], 'finished' => isset($regs[2]) ? $regs[2] : '');
}

/* aviso de advertencia: la caja de mensajes del tema con el estilo de advertencia (mb_type warning) */
function backup_restore_notice_warning($smarty, $sMessage)
{
    $smarty->assign('mb_message', $sMessage);
    $smarty->assign('mb_type', 'warning');
}

/* aviso de éxito: la caja de mensajes del tema con el estilo de éxito (mb_type, tlania-theme _common/index.tpl:
 * success|info|warning|danger; sin mb_type la caja por omisión, la de los errores) */
function backup_restore_notice_success($smarty, $sMessage)
{
    $smarty->assign('mb_message', $sMessage);
    $smarty->assign('mb_type', 'success');
}

/* TRUE cuando el último análisis de $sBackupFile terminó bien (solo entonces se ofrece y se acepta la importación) o
 * cuando su importación falló: tlania-import continúa desde el paso fallido con el mismo respaldo */
function backup_restore_import_ready(array $status, $sBackupFile)
{
    if ($status['file'] === '' || $status['file'] !== $sBackupFile) return FALSE;
    return ($status['state'] === 'ok' && $status['mode'] === 'analyze') || ($status['state'] === 'failed' && $status['mode'] === 'import');
}

// Contenido de $sMember dentro del archivo comprimido $sArchive, o '' cuando no se puede leer
function backup_restore_tar_member($sArchive, $sMember)
{
    $sOutput = '';
    $ret = backup_restore_run(array('tar', '-xOf', $sArchive, '--', $sMember), $sOutput);
    return ($ret == 0) ? $sOutput : '';
}

/* Nombres lógicos de paquete registrados en el manifiesto versions.xml de cada respaldo (la misma lista
 * que writeInstalledPackagesManifest de backupengine) */
function backup_restore_manifest_packages()
{
    return array('asterisk', 'dahdi', 'wanpipe-util', 'tlaniaPBX',
        'tlania', 'tlania-pbx', 'tlania-email_admin', 'tlania-agenda',
        'tlania-fax', 'tlania-vtigercrm', 'tlania-a2billing',
        'tlania-sugarcrm-addon');
}

/**
 * Versiones instaladas con los ids del manifiesto: id => array('version' => ..., 'release' => ...),
 * los paquetes ausentes como 'Package not installed' (cadena que no se traduce, igual que en el manifiesto).
 * La consulta es bin.pkg_query de la capa de plataforma (dpkg-query -W, solo argv) para el paquete
 * al que se asigna cada nombre lógico (pkg.<nombre>); solo cuenta el estado "installed". Una versión de Debian
 * se divide en su último "-" (la época permanece en la versión, la release queda vacía en un paquete nativo), con la
 * misma regla que backupengine.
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
        // capa de plataforma ilegible: todos los paquetes se leen como no instalados
    }

    // primero los paquetes instalados y después los ausentes (el orden del reporte rpm anterior)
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

/* Contenido de versions.xml de un respaldo -> id => array('version', 'release'); NULL cuando es ilegible.
 * Los manifiestos escritos en EL (release de rpm como 1.el10) y en Debian se leen igual. */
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

/* Qué hace Respaldar/Restaurar con un respaldo según su backup/versions.xml ($sVersions) y el ./manifest de
 * un respaldo de FreePBX ($sManifest). Esta versión restaura solo respaldos de Tlania (decisión R-27):
 *   'restore'      respaldo de Tlania (programa tlaniapbx), o sin un manifiesto legible con programas
 *   'import'       respaldo de Issabel 5 (PBX con el identificador anterior, 2.12 o posterior): la central se
 *                  migra con tlania-export y tlania-import, no se restaura aquí
 *   'unsupported'  Issabel 4, Elastix, FreePBX o cualquier otro sistema */
function backup_restore_backup_kind($sVersions, $sManifest)
{
    if (preg_match('/pbx_framework_version/', (string)$sManifest)) return 'unsupported';
    $xml = (!is_string($sVersions) || $sVersions === '') ? FALSE : @simplexml_load_string($sVersions);
    if ($xml === FALSE || !isset($xml->program)) return 'restore';
    $programs = array();
    foreach ($xml->program as $program) $programs[(string)$program['id']] = (string)$program['ver'];
    if (isset($programs['tlaniapbx'])) return 'restore';
    $sOldPbx = 'is'.'sabelpbx';
    if (isset($programs[$sOldPbx]) && !isset($programs['freepbx']) && !isset($programs['elastix'])) {
        $sVersion = implode('.', array_slice(explode('.', $programs[$sOldPbx]), 0, 2));
        if (version_compare($sVersion, '2.12', '>=')) return 'import';
    }
    return 'unsupported';
}

// backup_restore_backup_kind() del tarball de respaldo $sPath
function backup_restore_file_kind($sPath)
{
    return backup_restore_backup_kind(backup_restore_tar_member($sPath, 'backup/versions.xml'),
        backup_restore_tar_member($sPath, './manifest'));
}

// Aviso de un respaldo que no se restaura aquí ('' para un respaldo de Tlania)
function backup_restore_kind_message($sKind)
{
    if ($sKind === 'import') return _tr('Issabel 5 backup: use Import');
    if ($sKind === 'unsupported') return _tr('Unsupported backup: this version only restores Tlania backups');
    return '';
}

/* Celda de acción de la lista de respaldos: «Restaurar» (o «Desencriptar» para un respaldo cifrado de la
 * nube) para un respaldo de Tlania; «Importar» para un respaldo de Issabel 5; para los demás, el aviso sin botón.
 * $sNameHtml ya viene escapado. */
function backup_restore_list_action($sNameHtml, $sKind, $bDecrypt)
{
    if ($sKind === 'import') return "<input type='submit' name='submit_import[".$sNameHtml."]' value='"._tr('Import')."' class='button' />";
    if ($sKind !== 'restore') return htmlspecialchars(backup_restore_kind_message($sKind), ENT_QUOTES, 'UTF-8');
    if ($bDecrypt) return "<input type='submit' name='submit_decrypt[".$sNameHtml."]' value='"._tr('Decrypt')."' class='button' />";
    return "<input type='submit' name='submit_restore[".$sNameHtml."]' value='"._tr('Restore')."' class='button' />";
}

/**
 * Compara las versiones instaladas con las del respaldo para advertir de posibles
 * inconsistencias: id => "versión-release" (instalada) para cada paquete cuya versión
 * difiere o falta en el respaldo.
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
