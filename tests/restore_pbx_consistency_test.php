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
 * Restaurar el respaldo de la misma máquina deja la PBX como estaba (T6-14, T6-15).
 *
 * T6-14: los enlaces simbólicos de /etc/asterisk (pjsip.conf, extensions.conf... hacia el árbol de
 * módulos) sobreviven a un respaldo y su restauración con el código real de backupComponent_dir y
 * restoreComponent_dir; un respaldo antiguo sin esos enlaces, o con el archivo desreferenciado, no
 * borra ni reemplaza los enlaces del sistema.
 * T6-15: después de restaurar, la contraseña de asteriskuser en MariaDB y la de los archivos de
 * configuración (AMPDBPASS de /etc/amportal.conf) coinciden; la clave del AMI (amiadminpwd) no se
 * usa como contraseña de la base de datos.
 *
 * Todo ocurre en una raíz falsa en un directorio temporal; runuser/setsid son stubs que ejecutan el
 * comando como el usuario actual; MariaDB es un PDO falso que registra las sentencias.
 *
 * Ejecutar: php tests/restore_pbx_consistency_test.php
 * Opcional: BACKUPENGINE=/ruta/a/backupengine para probar otra copia.
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
$failures = 0;

function check($bCondition, $sLabel)
{
    global $failures;
    print ($bCondition ? 'PASS' : 'FAIL').": $sLabel\n";
    if (!$bCondition) $failures++;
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

class ExitException extends Exception {}
function error_exit($sMsg, $errorcode = 1)
{
    throw new ExitException($sMsg);
}

// Ejecuta $fn sin mostrar lo que imprime; devuelve su resultado
function quiet($fn)
{
    ob_start();
    try {
        $r = $fn();
    } catch (ExitException $e) {
        $r = 'exit';
    }
    ob_end_clean();
    return $r;
}

/* PDO de root falso: registra cada sentencia; ninguna consulta devuelve filas */
class LogPDO
{
    public $log = array();
    public function quote($s) { return "'".addslashes($s)."'"; }
    public function setAttribute($a, $v) { return TRUE; }
    public function exec($sql) { $this->log[] = $sql; return 0; }
    public function query($sql) { $this->log[] = $sql; return new LogStmt(); }
}
class LogStmt
{
    public function fetchColumn() { return 0; }
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-restore-pbx-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
print "scratch: $SCRATCH\n";
$ME = posix_getpwuid(posix_geteuid())['name'];

$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != \"--\" ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
foreach (array('runuser', 'setsid') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

ob_start();
require_once $ENGINE;
ob_end_clean();

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;

/* ------------------------------------------------------------------------ */
/* T6-14: enlaces simbólicos de /etc/asterisk                                */
/* ------------------------------------------------------------------------ */
$R = "$SCRATCH/root";
$ETC = "$R/etc/asterisk";
$MOD = "$R/var/www/html/admin/modules";
$links = array(
    'pjsip.conf'      => "$MOD/core/etc/pjsip.conf",
    'extensions.conf' => "$MOD/core/etc/extensions.conf",
    'iax.conf'        => "$MOD/core/etc/iax.conf",
    'logger.conf'     => "$MOD/core/etc/logger.conf",
    'res_odbc.conf'   => "$MOD/cdr/etc/res_odbc.conf",
);

function make_live()
{
    global $R, $ETC, $MOD, $links;
    rm_tree($R);
    mkdir($ETC, 0770, TRUE);
    foreach ($links as $sName => $sTarget) {
        if (!is_dir(dirname($sTarget))) mkdir(dirname($sTarget), 0755, TRUE);
        file_put_contents($sTarget, "; module copy of $sName\n");
        symlink($sTarget, "$ETC/$sName");
    }
    file_put_contents("$ETC/sip_custom.conf", "; live custom\n");
    file_put_contents("$ETC/manager.conf", "[admin]\nsecret = x\n");
}

function links_intact()
{
    global $ETC, $links;
    clearstatcache();
    foreach ($links as $sName => $sTarget) {
        if (!is_link("$ETC/$sName") || readlink("$ETC/$sName") !== $sTarget) return FALSE;
    }
    return TRUE;
}

function module_copies_intact()
{
    global $links;
    foreach ($links as $sName => $sTarget) {
        if (@file_get_contents($sTarget) !== "; module copy of $sName\n") return FALSE;
    }
    return TRUE;
}

$comp = array('type' => 'dir', 'parentdir' => "$R/etc", 'dirname' => 'asterisk', 'backupfile' => 'etc.asterisk.tgz');
$work = "$SCRATCH/backup";
mkdir($work, 0700);

// Respaldo con el código real
make_live();
$r = quiet(function () use ($comp, $work) { return backupComponent_dir('asterisk/as_config_files', $comp, $work); });
check($r === TRUE && is_file("$work/etc.asterisk.tgz"), 'T6-14: backupComponent_dir creates etc.asterisk.tgz');
$sErr = NULL;
$listed = array();
foreach (be_tar_list("$work/etc.asterisk.tgz", $sErr) ?: array() as $e) $listed[be_tar_normalize($e['raw'])] = $e['type'];
check(isset($listed['asterisk/pjsip.conf']) && $listed['asterisk/pjsip.conf'] === 'l'
    && isset($listed['asterisk/extensions.conf']) && $listed['asterisk/extensions.conf'] === 'l',
    'T6-14: the backup stores the links of /etc/asterisk as symlinks (not dereferenced)');

// Restauración del mismo respaldo sobre el mismo sistema
file_put_contents("$ETC/sip_custom.conf", "; changed after the backup\n");
$r = quiet(function () use ($comp, $work) { return restoreComponent_dir('asterisk/as_config_files', $comp, $work); });
check($r === TRUE, 'T6-14: restoring the same machine backup succeeds');
check(links_intact(), 'T6-14: every symlink of /etc/asterisk survives the round trip with the same target');
check(module_copies_intact(), 'T6-14: the module files the links point to are untouched');
check(@file_get_contents("$ETC/sip_custom.conf") === "; live custom\n", 'T6-14: regular files are restored from the backup');

// Respaldo antiguo: el enlace guardado como archivo regular (desreferenciado) y otros enlaces ausentes
make_live();
$stage = "$SCRATCH/legacy-stage";
mkdir("$stage/asterisk", 0770, TRUE);
file_put_contents("$stage/asterisk/pjsip.conf", "; dereferenced old copy\n");
file_put_contents("$stage/asterisk/sip_custom.conf", "; legacy custom\n");
$legacy = "$SCRATCH/legacy";
mkdir($legacy, 0700);
$out = NULL;
be_run(array('tar', '-C', $stage, '-czf', "$legacy/etc.asterisk.tgz", 'asterisk'), $out);
$r = quiet(function () use ($comp, $legacy) { return restoreComponent_dir('asterisk/as_config_files', $comp, $legacy); });
check($r === TRUE, 'T6-14: a legacy archive without the links restores');
check(links_intact(), 'T6-14: a legacy archive (links missing or dereferenced) does not remove or replace the existing links');
check(module_copies_intact(), 'T6-14: a dereferenced file in a legacy archive is never written through the link');
check(@file_get_contents("$ETC/sip_custom.conf") === "; legacy custom\n", 'T6-14: legacy regular files are restored');
check(!file_exists("$ETC/manager.conf"), 'T6-14: regular files missing from the archive are still removed (replace semantics kept)');

/* ------------------------------------------------------------------------ */
/* T6-15: la contraseña de asteriskuser y la de los archivos coinciden       */
/* ------------------------------------------------------------------------ */
$GLOBALS['BE_PASSWD_PATH'] = "$SCRATCH/tlania.conf";
file_put_contents("$SCRATCH/tlania.conf", "mysqlrootpwd=R00t\namiadminpwd=AmiSecret1\n");
$GLOBALS['BE_AMPORTAL_PATH'] = "$SCRATCH/amportal.conf";
file_put_contents("$SCRATCH/amportal.conf", "AMPDBHOST=localhost\nAMPDBUSER=asteriskuser\nAMPDBPASS=DbSecret2\nAMPMGRPASS=AmiSecret1\n");
$dummy = array();

$fake = new LogPDO();
$GLOBALS['rootconn'] = $fake;
$r = quiet(function () use (&$dummy) { return postrestore_mysql_db('system/mysql_db', $dummy, '/nonexistent'); });
$sql = implode("\n", $fake->log);
check($r === TRUE, 'T6-15: postrestore_mysql_db succeeds');
check(preg_match("/^ALTER USER IF EXISTS 'asteriskuser'@'localhost' IDENTIFIED BY 'DbSecret2'$/m", $sql) === 1,
    'T6-15: asteriskuser gets AMPDBPASS of amportal.conf (the password TlaniaPBX connects with)');
check(strpos($sql, 'AmiSecret1') === FALSE, 'T6-15: the AMI password is never set as the database password');

// Sistema heredado sin AMPDBPASS en amportal.conf: la contraseña de tlania.conf, como antes
file_put_contents("$SCRATCH/amportal.conf", "AMPDBHOST=localhost\n");
$fake = new LogPDO();
$GLOBALS['rootconn'] = $fake;
quiet(function () use (&$dummy) { return postrestore_mysql_db('system/mysql_db', $dummy, '/nonexistent'); });
check(preg_match("/^ALTER USER IF EXISTS 'asteriskuser'@'localhost' IDENTIFIED BY 'AmiSecret1'$/m", implode("\n", $fake->log)) === 1,
    'T6-15: without AMPDBPASS in amportal.conf asteriskuser keeps the previous behaviour (amiadminpwd)');
$GLOBALS['rootconn'] = NULL;

// Archivos de /etc/asterisk que guardan contraseñas: la de la base de datos y la del AMI por separado
file_put_contents("$SCRATCH/amportal.conf", "AMPDBPASS=DbSecret2\n");
make_live();
file_put_contents("$ETC/res_mysql.conf", "[general]\ndbuser = asteriskuser\ndbpass = old\n");
file_put_contents("$ETC/cdr_mysql.conf", "[global]\npassword = old\n");
file_put_contents("$ETC/extensions_additional.conf", "[globals]\nAMPDBPASS = old\nAMPMGRPASS = old\n");
file_put_contents("$ETC/manager.conf", "[general]\n[admin]\nsecret = old\n");
check(function_exists('be_restore_config_passwords'), 'T6-15: backupengine exposes be_restore_config_passwords()');
if (function_exists('be_restore_config_passwords')) {
    quiet(function () use ($ETC) { return be_restore_config_passwords('asterisk/as_config_files', $ETC, load_keys()); });
    check(strpos(file_get_contents("$ETC/res_mysql.conf"), "dbpass = DbSecret2\n") !== FALSE
        && strpos(file_get_contents("$ETC/cdr_mysql.conf"), "password = DbSecret2\n") !== FALSE
        && strpos(file_get_contents("$ETC/extensions_additional.conf"), "AMPDBPASS =DbSecret2\n") !== FALSE,
        'T6-15: database passwords in /etc/asterisk are the AMPDBPASS of amportal.conf');
    check(strpos(file_get_contents("$ETC/manager.conf"), "secret = AmiSecret1\n") !== FALSE
        && strpos(file_get_contents("$ETC/extensions_additional.conf"), "AMPMGRPASS =AmiSecret1\n") !== FALSE,
        'T6-15: AMI secrets in /etc/asterisk are still the amiadminpwd of tlania.conf');
    check(links_intact() && module_copies_intact(), 'T6-15: the links of /etc/asterisk are left alone');
}

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "OK: all checks passed\n";
    exit(0);
}
print "FAILED: $failures check(s); scratch kept in $SCRATCH\n";
exit(1);
