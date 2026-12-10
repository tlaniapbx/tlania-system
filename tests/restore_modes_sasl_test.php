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
 * Modos de archivo y entradas SASL en una restauración (T6-07, T6-08).
 *
 * T6-07: un respaldo y su restauración con el código real (backupComponent_dir y
 * restoreComponent_dir) conservan el modo de cada archivo de /etc/asterisk: phpagi.conf y los
 * demás archivos con secretos siguen 0640/0660 en lugar de quedar legibles por todos, version
 * sigue 0460 y los directorios backup y keys siguen 0770 (VT6: pasaban a 0660 y 0775); los bits
 * setuid/setgid y la escritura para otros se siguen quitando.
 * T6-08: sin base sasldb2 no hay nada que borrar y saslpasswd2 no se ejecuta; con la base, solo se
 * borran las entradas que existen (saslpasswd2 -d de una entrada ausente escribe un error
 * DB_NOTFOUND en el diario).
 *
 * runuser/setsid/sasldblistusers2 son stubs; todo ocurre en un directorio temporal.
 *
 * Ejecutar: php tests/restore_modes_sasl_test.php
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

function mode_of($p)
{
    clearstatcache();
    return fileperms($p) & 07777;
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-restore-modes-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
print "scratch: $SCRATCH\n";
$ME = posix_getpwuid(posix_geteuid())['name'];

$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != \"--\" ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
// sasldblistusers2 -f DB: registra su argv e imprime el contenido de DB.list
file_put_contents("$stubDir/sasldblistusers2", "#!/bin/bash\nprintf 'ARGV %s\\n' \"\$*\" >> \"$SCRATCH/lister.log\"\n"
    ."[ \"\$1\" = -f ] && cat \"\$2.list\"\n");
file_put_contents("$stubDir/saslpasswd2", "#!/bin/bash\nprintf 'ARGV %s\\n' \"\$*\" >> \"$SCRATCH/saslpasswd2.log\"\n");
foreach (array('runuser', 'setsid', 'sasldblistusers2', 'saslpasswd2') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

ob_start();
require_once $ENGINE;
ob_end_clean();

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);

/* ------------------------------------------------------------------------ */
/* T6-07: modos de /etc/asterisk                                             */
/* ------------------------------------------------------------------------ */
umask(0022);
$ETC = "$SCRATCH/root/etc/asterisk";
mkdir($ETC, 0770, TRUE);
$modes = array(
    'phpagi.conf'          => 0640,     // secreto del AMI (tlaniaPBX #102)
    'manager.conf'         => 0640,
    'voicemail.conf'       => 0660,
    'pjsip_additional.conf'=> 0660,
    'asterisk.conf'        => 0644,
    'only_owner.conf'      => 0600,
    'hook.sh'              => 0750,
);
foreach ($modes as $sName => $iMode) {
    file_put_contents("$ETC/$sName", "; $sName\n");
    chmod("$ETC/$sName", $iMode);
}
// paquete de Tlania: version 0460 y los directorios backup y keys 0770 (VT6, T6-07)
file_put_contents("$ETC/version", "5.0\n");
chmod("$ETC/version", 0460);
$dirModes = array('backup' => 0770, 'keys' => 0770, 'open' => 0755, 'private' => 0700,
    'wide' => 0777, 'sgid' => 02770);
foreach ($dirModes as $sName => $iMode) {
    mkdir("$ETC/$sName");
    file_put_contents("$ETC/$sName/file.conf", "x\n");
    chmod("$ETC/$sName/file.conf", 0640);
    chmod("$ETC/$sName", $iMode);
}
file_put_contents("$ETC/world.conf", "w\n");
chmod("$ETC/world.conf", 0666);
file_put_contents("$ETC/suid.sh", "#!/bin/sh\n");
chmod("$ETC/suid.sh", 04755);

$comp = array('type' => 'dir', 'parentdir' => "$SCRATCH/root/etc", 'dirname' => 'asterisk', 'backupfile' => 'etc.asterisk.tgz');
$work = "$SCRATCH/backup";
mkdir($work, 0700);
$r = quiet(function () use ($comp, $work) { return backupComponent_dir('asterisk/as_config_files', $comp, $work); });
check($r === TRUE, 'T6-07: backupComponent_dir creates etc.asterisk.tgz');
// después del respaldo el sistema cambia: la restauración debe volver a los modos guardados
foreach (array_keys($modes) as $sName) chmod("$ETC/$sName", 0600);
$r = quiet(function () use ($comp, $work) { return restoreComponent_dir('asterisk/as_config_files', $comp, $work); });
check($r === TRUE, 'T6-07: the restore succeeds');
foreach ($modes as $sName => $iMode) {
    check(is_file("$ETC/$sName") && mode_of("$ETC/$sName") === $iMode,
        sprintf('T6-07: %s keeps mode %04o from the archive (got %04o)', $sName, $iMode, @mode_of("$ETC/$sName")));
}
check(is_file("$ETC/version") && mode_of("$ETC/version") === 0460,
    sprintf('T6-07: version keeps mode 0460 from the archive, no write bit added for its owner (got %04o)', @mode_of("$ETC/version")));
$dirExpect = array('backup' => 0770, 'keys' => 0770, 'open' => 0755, 'private' => 0700,
    'wide' => 0775, 'sgid' => 0770);
foreach ($dirExpect as $sName => $iMode) {
    check(is_dir("$ETC/$sName") && mode_of("$ETC/$sName") === $iMode
        && is_file("$ETC/$sName/file.conf") && mode_of("$ETC/$sName/file.conf") === 0640,
        sprintf('T6-07: directory %s restored with mode %04o and its content (got %04o)', $sName, $iMode, @mode_of("$ETC/$sName")));
}
check(mode_of("$ETC/phpagi.conf") & 0007 ? FALSE : TRUE, 'T6-07: the AMI secret in phpagi.conf is not readable by others');
check(mode_of("$ETC/world.conf") === 0664, 'previous behaviour: the world-write bit is still dropped (0666 -> 0664)');
check(mode_of("$ETC/suid.sh") === 0755, 'previous behaviour: setuid is still dropped (04755 -> 0755)');

/* ------------------------------------------------------------------------ */
/* T6-08: entradas de sasldb2                                                */
/* ------------------------------------------------------------------------ */
$GLOBALS['BE_EMAIL_SASLDB'] = "$SCRATCH/sasldb2";
$GLOBALS['BE_EMAIL_TOOLS'] = array('sasldblistusers2' => "$stubDir/sasldblistusers2",
    'saslpasswd2' => "$stubDir/saslpasswd2");
check(function_exists('be_email_sasl_entries'), 'T6-08: backupengine exposes be_email_sasl_entries()');
if (function_exists('be_email_sasl_entries')) {
    $e = be_email_sasl_entries();
    check($e === array(), 'T6-08: without sasldb2 there are no SASL entries to delete');
    check(!is_file("$SCRATCH/lister.log"), 'T6-08: without sasldb2 no SASL tool is run');

    file_put_contents("$SCRATCH/sasldb2", "DB\n");
    file_put_contents("$SCRATCH/sasldb2.list", "alice@example.com: userPassword\ncyrus@example.com: userPassword\n");
    $e = be_email_sasl_entries();
    check(is_array($e) && isset($e['alice@example.com']) && isset($e['cyrus@example.com']) && count($e) == 2,
        'T6-08: the existing entries are read from sasldblistusers2');
    check(strpos(@file_get_contents("$SCRATCH/lister.log"), "ARGV -f $SCRATCH/sasldb2") !== FALSE,
        'T6-08: sasldblistusers2 reads the configured sasldb2 (-f)');

    // una base que no se puede listar: NULL, quien llama borra como antes
    $GLOBALS['BE_EMAIL_TOOLS']['sasldblistusers2'] = "$SCRATCH/missing-tool";
    $e = quiet(function () { return be_email_sasl_entries(); });
    check($e === NULL, 'previous behaviour: when the entries cannot be listed the caller deletes as before');
}
check(!is_file("$SCRATCH/saslpasswd2.log"), 'T6-08: listing the entries never runs saslpasswd2');

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "OK: all checks passed\n";
    exit(0);
}
print "FAILED: $failures check(s); scratch kept in $SCRATCH\n";
exit(1);
