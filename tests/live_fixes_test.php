<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
/*
 * Pruebas de regresión de los fallos de la ejecución en vivo de EL10: backups subidos
 * restaurables y eliminables desde la
 * GUI, configuración de backup_restore cargada por restore.php, backup automático
 * desactivado sin dejar un archivo cron vacío, componentes opcionales (DAHDI,
 * faxes, tftpboot, FOP, spool IMAP) omitidos al respaldar y restaurar, y el
 * árbol de trabajo de la restauración eliminado en todas las rutas de salida.
 *
 * Ejecutar: php tests/live_fixes_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. El estado temporal
 * vive en un directorio privado bajo el directorio temporal del sistema y se
 * elimina al final.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$BR = "$REPO/modules/backup_restore";
$failures = 0;

function check($bCondition, $sLabel)
{
    global $failures;
    if ($bCondition) {
        print "PASS: $sLabel\n";
    } else {
        print "FAIL: $sLabel\n";
        $failures++;
    }
}

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    @chmod($d, 0700);
    foreach (scandir($d) as $e) {
        if ($e == '.' || $e == '..') continue;
        rm_tree("$d/$e");
    }
    rmdir($d);
}

// error_exit() del helper lanza una excepción aquí para poder observar una ejecución abortada
class ExitException extends Exception {}
function error_exit($sMsg, $errorcode = 1)
{
    throw new ExitException($sMsg);
}

// Toda advertencia/obsolescencia de PHP lanzada por el código bajo prueba es un fallo.
$phpErrors = array();
set_error_handler(function ($no, $str, $file, $line) use (&$phpErrors) {
    if (!(error_reporting() & $no)) return TRUE;    // silenciado con @
    $phpErrors[] = "$str at $file:$line";
    return TRUE;
});

$SCRATCH = sys_get_temp_dir().'/tlania-live-fixes-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
print "scratch: $SCRATCH\n";

/* ------------------------------------------------------------------------ */
/* 1. backup_restore: nombres de subidas, validador de eliminación, iframe, configuración         */
/* ------------------------------------------------------------------------ */
require_once "$BR/libs/backupFiles.lib.php";
$ts = mktime(1, 2, 3, 4, 5, 2026);
$hasUploadName = function_exists('backup_restore_upload_target_name');
check($hasUploadName, 'backup_restore: upload target name helper exists');
if ($hasUploadName) {
    check(backup_restore_upload_target_name('my backup.tar', $ts) === 'tlaniabackup-20260405010203-up.tar',
        'plain .tar upload is stored as tlaniabackup-<YmdHis>-up.tar');
    check(backup_restore_upload_target_name('../../x;id.tar', $ts) === 'tlaniabackup-20260405010203-up.tar',
        'hostile .tar upload name gets the generated name');
    check(backup_restore_upload_target_name('tlaniabackup-20240101010101-ab.tar', $ts) === 'tlaniabackup-20240101010101-ab.tar',
        'upload already named like a Tlania backup keeps its name');
    check(backup_restore_upload_target_name('elastixbackup-20240101010101-ab.tar', $ts) === 'elastixbackup-20240101010101-ab.tar',
        'Elastix backup upload keeps its name (migration)');
    check(backup_restore_upload_target_name('20170627-125546-1498578946-13.0.192.9-1829244042.tgz', $ts)
        === '20170627-125546-1498578946-13.0.192.9-1829244042.tgz', 'FreePBX backup upload keeps its name');
    check(backup_restore_upload_target_name('20200505214940.tar.aes256', $ts) === '20200505214940.tar.aes256',
        'encrypted cloud backup upload keeps its name');
    check(backup_restore_upload_target_name('other.tgz', $ts) === FALSE, 'unknown .tgz upload is refused');
    check(backup_restore_upload_target_name('evil.php', $ts) === FALSE, 'non-backup upload is still refused');
    // Nombres que acepta el formulario de restauración de la GUI
    check(backup_restore_is_restorable_name(backup_restore_upload_target_name('x.tar', $ts)),
        'generated upload name passes the restore form validation');
    check(backup_restore_is_managed_name(backup_restore_upload_target_name('x.tar', $ts)),
        'generated upload name passes the delete validation');
    check(!backup_restore_is_managed_name('x.tar') && !backup_restore_is_managed_name('../tlaniabackup-20240101010101-ab.tar')
        && !backup_restore_is_managed_name('tlaniabackup-20240101010101-ab.tar;id'),
        'delete validation refuses unmanaged and hostile names');
}
// Los backups nuevos se llaman tlaniabackup-*; restaurar acepta también
// los issabelbackup-* de Issabel 5 (mismo formato de backupengine)
$hasEngineName = function_exists('backup_restore_is_engine_name') && function_exists('backup_restore_is_restorable_name');
check($hasEngineName, 'backup_restore: engine/restorable backup name helpers exist');
if ($hasEngineName) {
    check(backup_restore_is_engine_name('tlaniabackup-20260101010101-ab.tar'), 'engine name: tlaniabackup-* accepted');
    check(backup_restore_is_engine_name('issabelbackup-20240101010101-ab.tar'), 'engine name: Issabel 5 issabelbackup-* accepted');
    check(!backup_restore_is_engine_name('cloudbackup-20240101010101-de.tar'), 'engine name: cloudbackup-* is not an engine backup');
    check(!backup_restore_is_engine_name('xissabelbackup-20240101010101-ab.tar') && !backup_restore_is_engine_name('issabelbackup-2024-ab.tar')
        && !backup_restore_is_engine_name('issabelbackup-20240101010101-ab.tar;id') && !backup_restore_is_engine_name('../issabelbackup-20240101010101-ab.tar'),
        'engine name: prefix anchored, 14-digit stamp, no hostile names');
    foreach (array('tlaniabackup-20260101010101-ab.tar', 'issabelbackup-20240101010101-ab.tar', 'cloudbackup-20240101010101-de.tar') as $n) {
        check(backup_restore_is_restorable_name($n), "restore form accepts $n");
        check(backup_restore_is_managed_name($n), "list/delete accepts $n");
    }
    check(!backup_restore_is_restorable_name('elastixbackup-20240101010101-ab.tar'), 'restore form leaves Elastix backups to the migration');
    check(backup_restore_upload_target_name('issabelbackup-20240101010101-ab.tar', $ts) === 'issabelbackup-20240101010101-ab.tar',
        'Issabel 5 backup upload keeps its name');
}
$indexSrc = file_get_contents("$BR/index.php");
check(preg_match('/\(\^(?:tlania|cloud)[|)]/', $indexSrc) === 0, 'index.php has no own copies of the backup name regex');
check(substr_count($indexSrc, '!backup_restore_is_engine_name($file_name)') === 1
    && substr_count($indexSrc, '!backup_restore_is_restorable_name(') === 2,
    'download uses the engine-name check; restore form and version compare use the restorable-name check');
check(strpos($indexSrc, "backup_restore_upload_target_name(\$_FILES['upload_backup_file']['name'])") !== FALSE,
    'upload handler stores the file under the generated name');
check(preg_match('/function delete_backup_isInvalidFile\(\$file_name\) \{\s*return !backup_restore_is_managed_name\(\$file_name\);/', $indexSrc) === 1,
    'delete handler uses the shared managed-name validation');
check(strpos($indexSrc, '$_SERVER[\'HTTP_HOST\']."/modules/backup_restore/restore.php') === FALSE
    && strpos($indexSrc, '"/modules/backup_restore/restore.php?filename=".rawurlencode($filename)') !== FALSE,
    'migration iframe URL is relative and URL-encodes the backup name');
check(strpos(file_get_contents("$BR/themes/default/migration.tpl"), "src=\"{\$frame_url|escape:'html'}\"") !== FALSE,
    'migration iframe src attribute is quoted and HTML-escaped');

// restore.php incluye la configuración sin el $arrConf del framework
$cfgCheck = "$SCRATCH/cfgcheck.php";
file_put_contents($cfgCheck, "<?php\nerror_reporting(E_ALL);\ninclude ".var_export("$BR/configs/default.conf.php", TRUE).";\n"
    ."echo \$arrConfModule['dsn_conn_database'];\n");
$p = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', $cfgCheck),
    array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
fclose($pipes[1]); fclose($pipes[2]); proc_close($p);
check($out === 'sqlite3:////var/www/db/FTP.db' && trim($err) === '',
    'default.conf.php without $arrConf: default /var/www/db, no PHP messages ('.trim($err).')');

/* ------------------------------------------------------------------------ */
/* 2. backupengine                                                          */
/* ------------------------------------------------------------------------ */
ob_start();
require_once "$PRIV/backupengine";
ob_end_clean();

$ME = posix_getpwuid(posix_geteuid())['name'];
$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);

/* --autobackup: el cron de Debian (nomenclatura de run-parts) ignora los nombres de /etc/cron.d con punto, por lo que el
 * nombre de archivo predeterminado debe cumplir ^[A-Za-z0-9_-]+$ o los respaldos automáticos nunca se ejecutan */
$defaultCron = be_autobackup_cron_file();
check(dirname($defaultCron) === '/etc/cron.d' && preg_match('/^[A-Za-z0-9_-]+$/D', basename($defaultCron)) === 1,
    "autobackup default cron file has a run-parts valid name ($defaultCron)");

/* --autobackup: off elimina el archivo cron en lugar de dejarlo vacío */
mkdir("$SCRATCH/cron.d");
$cron = "$SCRATCH/cron.d/".basename($defaultCron);
$legacyCron = "$SCRATCH/cron.d/automatic_backup.cron";
$GLOBALS['BE_AUTOBACKUP_CRON'] = $cron;
/* el archivo con punto de una versión anterior se migra (se elimina) cuando se escribe el horario */
file_put_contents($legacyCron, "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic\n");
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'weekly')), array()));
check($r === TRUE && !file_exists($legacyCron) && @file_get_contents($cron) === "59 23 * * 7 root /usr/share/tlania/privileged/backupengine --automatic\n",
    'autobackup weekly replaces the legacy dotted cron file with the new one');
file_put_contents($legacyCron, "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic\n");
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'off')), array()));
check($r === TRUE && !file_exists($legacyCron) && !file_exists($cron), 'autobackup off also removes the legacy dotted cron file');
/* un enlace con el nombre heredado se elimina, nunca se sigue */
file_put_contents("$SCRATCH/victim", "keep\n");
symlink("$SCRATCH/victim", $legacyCron);
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'off')), array()));
check($r === TRUE && !is_link($legacyCron) && @file_get_contents("$SCRATCH/victim") === "keep\n",
    'autobackup removes a legacy-named link without touching its target');
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'daily')), array()));
check($r === TRUE && @file_get_contents($cron) === "59 23 * * * root /usr/share/tlania/privileged/backupengine --automatic\n",
    'autobackup daily writes the cron entry');
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'off')), array()));
check($r === TRUE && !file_exists($cron), 'autobackup off removes the cron file (no 0-byte file left)');
$r = action_runAutoBackupAdmin(array(array(array('--autobackup', 'off')), array()));
check($r === TRUE && !file_exists($cron), 'autobackup off without a cron file succeeds');
check(glob("$SCRATCH/cron.d/*") === array(), 'autobackup leaves no temporary file behind');

/* Componentes opcionales: las entradas reales del plan, reubicadas bajo $live */
$live = "$SCRATCH/live";
mkdir("$live/etc/asterisk", 0755, TRUE);
file_put_contents("$live/etc/asterisk/extensions.conf", "[default]\n");
mkdir("$live/var/www/html/admin/modules", 0755, TRUE);
mkdir("$live/var/www/backup", 0755, TRUE);
// las rutas del plan marcadas 'platform' (correo, TFTP) provienen de la capa: datos de Debian 13 del
// checkout hermano ../tlania-config_helpers, resueltos antes de reubicar las entradas
require_once __DIR__.'/platform_fixture.php';
tp_load('debian13');
be_plan_platform();
$realPlan = $BACKUP_PLAN;
function relocated($c, $live)
{
    $c['parentdir'] = $live.rtrim($c['parentdir'], '/');
    if ($c['parentdir'] === $live) $c['parentdir'] = $live.'/';
    return $c;
}
$optional = array(
    'as_dahdi'        => $realPlan['asterisk']['as_dahdi'],
    'fx_pdf'          => $realPlan['fax']['fx_pdf'],
    'ep_config_files' => $realPlan['endpoint']['ep_config_files'],
    'fop_config'      => $realPlan['otros']['fop_config'],
);
foreach ($optional as $k => $g) {
    foreach ($g['components'] as $i => $c) $optional[$k]['components'][$i] = relocated($c, $live);
    unset($optional[$k]['prerestore'], $optional[$k]['postrestore']);
}
$present = array('desc' => 'present', 'components' => array(array('type' => 'dir',
    'parentdir' => "$live/etc", 'dirname' => 'asterisk', 'backupfile' => 'etc.asterisk.tgz')));
$GLOBALS['BACKUP_PLAN'] = array('grp' => array_merge($optional, array('present_comp' => $present)));
$components = implode(',', array_keys($GLOBALS['BACKUP_PLAN']['grp']));

function run_engine($fn, array $opts)
{
    ob_start();
    try {
        $r = $fn(array($opts, array()));
    } catch (ExitException $e) {
        $r = 'exit: '.$e->getMessage();
    }
    ob_end_clean();
    return $r;
}

$outDir = "$live/var/www/backup";
$r = run_engine('action_runBackup', array(array('--backupfile', 'tlaniabackup-20260101010101-ab.tar'),
    array('--tmpdir', $outDir), array('--components', $components)));
check($r === TRUE, 'backup with absent optional components (dahdi, faxes, tftpboot, fop) succeeds (rc 0)');
$tar = "$outDir/tlaniabackup-20260101010101-ab.tar";
$list = array();
if (is_file($tar)) exec('tar -tf '.escapeshellarg($tar), $list);
check(in_array('backup/etc.asterisk.tgz', $list), 'present component is still in the backup');
check(!preg_grep('/etc\.dahdi|faxes|tftpboot|fw_fop/', $list), 'absent optional components add no tarball');
check(count(glob("$SCRATCH/workbase/backup.*")) == 0, 'backup working tree is removed');

/* Restauración: los destinos opcionales ausentes en este sistema se omiten; la restauración
 * continúa con el resto. */
$xml = '<?xml version="1.0"?><raiz><options id="grp">';
foreach (array_keys($GLOBALS['BACKUP_PLAN']['grp']) as $o) $xml .= "<option>$o</option>";
$xml .= '</options></raiz>';
$stage = "$SCRATCH/mk/backup";
mkdir($stage, 0755, TRUE);
file_put_contents("$stage/a_options.xml", $xml);
mkdir("$SCRATCH/mk/src/dahdi", 0755, TRUE);
file_put_contents("$SCRATCH/mk/src/dahdi/system.conf", "span=1\n");
mkdir("$SCRATCH/mk/src/faxes", 0755, TRUE);
mkdir("$SCRATCH/mk/src/tftpboot", 0755, TRUE);
mkdir("$SCRATCH/mk/src/fw_fop", 0755, TRUE);
file_put_contents("$SCRATCH/mk/src/fw_fop/op.cfg", "cfg\n");
exec('tar -C '.escapeshellarg("$SCRATCH/mk/src").' -czf '.escapeshellarg("$stage/etc.dahdi.tgz").' dahdi');
exec('tar -C '.escapeshellarg("$SCRATCH/mk/src").' -czf '.escapeshellarg("$stage/var.www.faxes.tgz").' faxes');
exec('tar -C '.escapeshellarg("$SCRATCH/mk/src").' -czf '.escapeshellarg("$stage/tftpboot.tgz").' tftpboot');
exec('tar -C '.escapeshellarg("$SCRATCH/mk/src").' -czf '.escapeshellarg("$stage/fw_fop.tgz").' fw_fop/op.cfg');
// etc.asterisk.tgz se deja fuera: solo hay partes opcionales en este backup
exec('tar -C '.escapeshellarg("$SCRATCH/mk").' -cf '.escapeshellarg("$outDir/tlaniabackup-20260101010102-ab.tar").' backup');
$GLOBALS['BACKUP_PLAN']['grp']['present_comp']['components'][0]['mustExist'] = 'no';
$r = run_engine('action_runRestore', array(array('--backupfile', 'tlaniabackup-20260101010102-ab.tar'),
    array('--tmpdir', $outDir), array('--components', $components)));
check($r === TRUE, 'restore with optional targets absent on this system succeeds (rc 0)');
check(!file_exists("$live/etc/dahdi") && !file_exists("$live/var/www/faxes") && !file_exists("$live/srv/tftp")
    && !file_exists("$live/tftpboot")
    && !file_exists("$live/var/www/html/admin/modules/fw_fop"), 'absent optional targets are not created by the restore');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'restore working tree is removed');

/* La restauración que rechaza un componente (email) continúa con los demás */
$GLOBALS['BACKUP_PLAN']['grp']['present_comp']['components'][0]['mustExist'] = NULL;
$GLOBALS['BACKUP_PLAN']['grp']['mail_comp'] = array('desc' => 'email', 'restorerefused' => 'email restore is disabled for safety',
    'components' => array());
$xml2 = '<?xml version="1.0"?><raiz><options id="grp"><option>mail_comp</option><option>fop_config</option></options></raiz>';
file_put_contents("$stage/a_options.xml", $xml2);
mkdir("$live/var/www/html/admin/modules/fw_fop");
file_put_contents("$live/var/www/html/admin/modules/fw_fop/op.cfg", "old\n");
exec('tar -C '.escapeshellarg("$SCRATCH/mk").' -cf '.escapeshellarg("$outDir/tlaniabackup-20260101010103-ab.tar").' backup');
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != \"--\" ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
chmod("$stubDir/runuser", 0755); chmod("$stubDir/setsid", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));
$r = run_engine('action_runRestore', array(array('--backupfile', 'tlaniabackup-20260101010103-ab.tar'),
    array('--tmpdir', $outDir), array('--components', 'mail_comp,fop_config')));
check($r === TRUE && @file_get_contents("$live/var/www/html/admin/modules/fw_fop/op.cfg") === "cfg\n",
    'refused email component is skipped with a warning: the other components restore and the restore succeeds');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'restore working tree removed after a partly refused restore');

/* Restauración abortada (manifiesto no válido): árbol de trabajo eliminado */
file_put_contents("$stage/a_options.xml", 'not xml');
exec('tar -C '.escapeshellarg("$SCRATCH/mk").' -cf '.escapeshellarg("$outDir/tlaniabackup-20260101010104-ab.tar").' backup');
$r = run_engine('action_runRestore', array(array('--backupfile', 'tlaniabackup-20260101010104-ab.tar'),
    array('--tmpdir', $outDir), array('--components', 'fop_config')));
check(is_string($r) && strpos($r, 'invalid a_options.xml') !== FALSE, 'restore with an invalid manifest aborts');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'aborted restore removes its working tree');
unlink("$stage/a_options.xml");
exec('tar -C '.escapeshellarg("$SCRATCH/mk").' -cf '.escapeshellarg("$outDir/tlaniabackup-20260101010105-ab.tar").' backup');
$r = run_engine('action_runRestore', array(array('--backupfile', 'tlaniabackup-20260101010105-ab.tar'),
    array('--tmpdir', $outDir), array('--components', 'fop_config')));
check(is_string($r) && strpos($r, 'missing a_options.xml') !== FALSE && count(glob("$SCRATCH/workbase/restore.*")) == 0,
    'restore without a manifest aborts and removes its working tree');

/* El plan real marca los componentes opcionales */
foreach (array(array('asterisk', 'as_dahdi', 0), array('fax', 'fx_pdf', 0), array('endpoint', 'ep_config_files', 0),
        array('otros', 'fop_config', 0), array('email', 'em_mailbox', 0)) as $o) {
    $c = $realPlan[$o[0]][$o[1]]['components'][$o[2]];
    check(isset($c['mustExist'], $c['optional']) && $c['mustExist'] == 'no' && $c['optional'] === TRUE,
        "plan: {$o[0]}/{$o[1]} is optional (mustExist no)");
}

restore_error_handler();
// Los mensajes de los comandos propios del helper (rpm, amportal) son esperables en un
// host de desarrollo; las advertencias de PHP del código bajo prueba no.
$phpErrors = array_values(array_filter($phpErrors, function ($e) { return strpos($e, 'tests/live_fixes_test.php') === FALSE; }));
check(count($phpErrors) == 0, 'no PHP warnings from code under test: '.implode(' | ', $phpErrors));

rm_tree($SCRATCH);
print ($failures > 0) ? "FAILED: $failures check(s)\n" : "ALL PASS\n";
exit($failures > 0 ? 1 : 0);
