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
 * Contrato de cerrojos entre tlania-import (tlania-framework, TlaniaImport::exclusive()) y backupengine
 * (be_import_running(), be_backup_lock_try()). backupengine no ve el proceso de la importación: solo sabe que corre
 * porque no puede tomar /run/tlania-import.lock compartido. Esta prueba usa el código real de los dos lados (el clon
 * hermano ../tlania-framework, o TLANIA_FRAMEWORK_DIR) con el mismo directorio de cerrojos y comprueba que coinciden
 * en la ruta y el tipo de cerrojo:
 *
 *  1. Una importación o reversión (exclusive(TRUE)): be_import_running() es TRUE y el cerrojo de respaldo está tomado.
 *  2. Un análisis (exclusive(FALSE), --dry-run): be_import_running() es FALSE y el cerrojo de respaldo está libre.
 *  3. Con un respaldo en curso (cerrojo de respaldo de backupengine) la importación se rechaza; el análisis no.
 *  4. Con tlania-import.lock exclusivo de otro proceso (otra importación), exclusive()
 *     se rechaza tanto para importar como para analizar.
 *
 * Ejecución: php tests/import_lock_contract_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$fails = 0;

function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
    /* be_run() (aquí, desde be_import_running) pasa el flujo STDERR de PHP al hijo y PHP lleva el descriptor a la
     * posición de ese flujo; con stdout y stderr en el mismo archivo (CI: > log 2>&1) eso reescribiría las líneas ya
     * impresas. Se lleva la posición de STDERR al final (en una tubería falla sin efecto). */
    @fseek(STDERR, 0, SEEK_END);
}

function rmTree($path)
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $e) if ($e != '.' && $e != '..') rmTree("$path/$e");
    rmdir($path);
}

$FW = getenv('TLANIA_FRAMEWORK_DIR') ?: dirname($REPO).'/tlania-framework';
$CLASS = "$FW/additionals/usr/share/tlania/import/TlaniaImport.class.php";
if (!is_file($CLASS)) {
    print "FAIL: $CLASS is missing: expected the sibling checkout tlania-framework (or TLANIA_FRAMEWORK_DIR)\n";
    exit(1);
}

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-import-lock-contract-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });
$run = "$SCRATCH/run";
mkdir($run, 0700);

/* backupengine sin main (como lo carga tlaniaimport); su línea #! no se imprime. systemctl es /bin/false: ninguna
 * unidad está activa, solo cuentan los cerrojos */
define('TLANIA_HELPER_NO_MAIN', TRUE);
$sBe = file_get_contents("$PRIV/backupengine");
ok(strpos($sBe, "'/usr/bin/systemctl'") !== FALSE, "backupengine: expected literal '/usr/bin/systemctl' to stub");
file_put_contents("$SCRATCH/backupengine", str_replace("'/usr/bin/systemctl'", "'/bin/false'", $sBe));
ob_start();
require "$SCRATCH/backupengine";
ob_end_clean();
require $CLASS;
$GLOBALS['BE_SECRET_BASE'] = $run;

ok(be_backup_lock() === "$run/tlania-backup.lock", 'backupengine keeps the backup lock in $BE_SECRET_BASE');

// un TlaniaImport sin constructor: exclusive() solo usa $BE_SECRET_BASE, be_open_private_file y be_backup_lock_try
$newImport = function () {
    return (new ReflectionClass('TlaniaImport'))->newInstanceWithoutConstructor();
};
// exclusive() en un objeto propio: el mensaje del rechazo, o '' si tomó los cerrojos (se conservan en el objeto)
$exclusive = function ($imp, $bChanges) {
    try {
        $imp->exclusive($bChanges);
        return '';
    } catch (TlaniaImportRefused $e) {
        return $e->getMessage();
    }
};
// TRUE si otro proceso (aquí otra descripción de archivo abierta) puede tomar el cerrojo de respaldo ahora
$backupLockFree = function () {
    $h = be_backup_lock_try();
    if ($h === FALSE) return FALSE;
    flock($h, LOCK_UN);
    fclose($h);
    return TRUE;
};

// 1. importación o reversión
$imp = $newImport();
$r = $exclusive($imp, TRUE);
ok($r === '', 'tlania-import takes its locks for an import ('.$r.')');
ok(is_file("$run/tlania-import.lock") && (fileperms("$run/tlania-import.lock") & 0777) == 0600,
    'tlania-import.lock is a root-only file in the same directory as the backup lock');
ok(be_import_running() === TRUE, 'backupengine sees the import running (be_import_running)');
ok($backupLockFree() === FALSE, 'backupengine cannot take the backup lock during an import');
unset($imp);
gc_collect_cycles();
ok(be_import_running() === FALSE && $backupLockFree() === TRUE, 'both locks are released when the import ends');

// 2. análisis (--dry-run)
$imp = $newImport();
$r = $exclusive($imp, FALSE);
ok($r === '', 'tlania-import takes the shared lock for an analysis ('.$r.')');
ok(be_import_running() === FALSE, 'backupengine does not count an analysis as an import');
ok($backupLockFree() === TRUE, 'an analysis does not hold the backup lock');
$imp2 = $newImport();
ok($exclusive($imp2, FALSE) === '', 'two analyses run at once');
$imp3 = $newImport();
$r = $exclusive($imp3, TRUE);
ok($r !== '' && strpos($r, 'an import is already running') !== FALSE, 'an import is refused during an analysis ('.$r.')');
unset($imp, $imp2, $imp3);
gc_collect_cycles();

// 3. un respaldo de backupengine en curso
$hBackup = be_backup_lock_try();
ok($hBackup !== FALSE, 'backupengine takes the backup lock');
$imp = $newImport();
$r = $exclusive($imp, TRUE);
ok($r !== '' && strpos($r, 'a backup is running') !== FALSE, 'an import is refused while a backup runs ('.$r.')');
unset($imp);
gc_collect_cycles();
ok(be_import_running() === FALSE, 'the refused import leaves no import lock behind');
$imp = $newImport();
ok($exclusive($imp, FALSE) === '', 'an analysis runs while a backup runs');
unset($imp);
gc_collect_cycles();
flock($hBackup, LOCK_UN);
fclose($hBackup);

// 4. otra importación (tlania-import.lock exclusivo de otro proceso)
$h = fopen("$run/tlania-import.lock", 'c');
flock($h, LOCK_EX);
foreach (array(TRUE => 'an import', FALSE => 'an analysis') as $b => $what) {
    $imp = $newImport();
    $r = $exclusive($imp, (bool)$b);
    ok($r !== '' && strpos($r, 'an import is already running') !== FALSE, "$what is refused while another import runs ($r)");
    unset($imp);
}
flock($h, LOCK_UN);
fclose($h);

echo ($fails ? "FAILED: $fails check(s)\n" : "OK\n");
exit($fails ? 1 : 0);
