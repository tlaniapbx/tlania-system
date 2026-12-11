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
 * Formulario de respaldo de modules/backup_restore:
 *  - SIS-006: un respaldo sin componentes marcados no llama al auxiliar y avisa que hay que
 *    elegir una opción (antes generaba un archivo vacío y anunciaba éxito); con componentes
 *    marcados el respaldo se pide como antes.
 *  - SIS-007: la lista no ofrece componentes de productos que Tlania no incluye (Call Center CE,
 *    Asternic, FOP2, SugarCRM, VtigerCRM, A2Billing) y conserva los demás; el formulario de
 *    restauración de un respaldo que sí los trae no crea casillas sin nombre.
 *  - SIS-003: la barra de acciones del listado crece y alinea sus controles; la hoja del módulo
 *    ya no anula márgenes y rellenos de toda la página.
 *
 * Ejecución: php tests/backup_form_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$BR = "$REPO/modules/backup_restore";
$fails = 0;

function ok($cond, $desc)
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc\n";
    if (!$cond) $fails++;
}

function rmTree($path)
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $e) if ($e != '.' && $e != '..') rmTree("$path/$e");
    rmdir($path);
}

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-backup-form-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });

// Auxiliar simulado: registra sus argumentos, uno por línea separados por NUL
$log = "$SCRATCH/calls.log";
$helper = "$SCRATCH/bin/tlania-helper";
mkdir("$SCRATCH/bin", 0700);
file_put_contents($helper, "#!/bin/bash\n{ printf 'tlania-helper'; for a in \"\$@\"; do printf '\\0%s' \"\$a\"; done; printf '\\n'; } >> "
    .escapeshellarg($log)."\nexit 0\n");
chmod($helper, 0755);

function calls($log)
{
    $r = array();
    if (!file_exists($log)) return $r;
    foreach (explode("\n", rtrim(file_get_contents($log), "\n")) as $line) if ($line !== '') $r[] = explode("\0", $line);
    return $r;
}

// Copia del módulo con la ruta del auxiliar sustituida
$mod = "$SCRATCH/web/modules/backup_restore";
mkdir("$mod/libs", 0700, TRUE);
foreach (array('index.php', 'libs/backupFiles.lib.php') as $f)
    file_put_contents("$mod/$f", str_replace("'/usr/bin/tlania-helper'", var_export($helper, TRUE), file_get_contents("$BR/$f")));
mkdir("$SCRATCH/web/libs", 0700, TRUE);
foreach (array('paloSantoConfig.class.php', 'paloSantoGrid.class.php') as $f) file_put_contents("$SCRATCH/web/libs/$f", "<?php\n");
// sin capa de plataforma: los paquetes se leen como ausentes
file_put_contents("$SCRATCH/web/libs/TlaniaPlatform.class.php",
    "<?php class TlaniaPlatform { static function pkg(\$s) { throw new RuntimeException('x'); }"
    ." static function get(\$s) { throw new RuntimeException('x'); } }\n");

class FakeSmarty
{
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return ''; }
}
function _tr($s) { return $s; }

chdir("$SCRATCH/web");
set_include_path("$SCRATCH/web".PATH_SEPARATOR.get_include_path());
require "$mod/index.php";

/* SIS-006 */
$smarty = new FakeSmarty();
$_POST = array('process' => 'Process', 'option_url' => 'backup');
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
ok(count(calls($log)) == 0, 'SIS-006: a backup with no component selected runs no helper');
ok(isset($smarty->vars['ERROR_MSG']) && $smarty->vars['ERROR_MSG'] === 'Choose an option to backup',
    'SIS-006: a backup with no component selected asks to choose an option ('
    .json_encode(isset($smarty->vars['ERROR_MSG']) ? $smarty->vars['ERROR_MSG'] : NULL).')');
$arrLangModule = array();
include "$BR/lang/es.lang";
ok(isset($arrLangModule['Choose an option to backup']) && $arrLangModule['Choose an option to backup'] === 'Seleccione una opción para respaldar',
    'SIS-006: es.lang translates the message');

@unlink($log);
$smarty = new FakeSmarty();
$_POST = array('process' => 'Process', 'as_db' => 'on', 'em_mailbox' => 'on');
process_backup($smarty, "$SCRATCH/tpl", 'backup_restore');
$c = calls($log);
ok(count($c) == 1 && array_slice($c[0], 0, 3) === array('tlania-helper', 'backupengine', '--backup')
        && end($c[0]) === 'as_db,em_mailbox',
    'previous behavior: a backup with components selected asks the helper for those components ('.json_encode($c).')');
ok(isset($smarty->vars['ERROR_MSG']) && strpos($smarty->vars['ERROR_MSG'], 'Backup Complete!') === 0,
    'previous behavior: a successful backup reports Backup Complete!');

/* SIS-007 */
$keys = array();
foreach (Array_Options() as $group => $opts) foreach (array_keys($opts) as $k) $keys[] = $k;
$foreign = array('callcenter_db', 'asternic_db', 'FOP2_settings_db', 'sugar_db', 'vtiger_db', 'a2billing_db');
ok(count(array_intersect($foreign, $keys)) == 0,
    'SIS-007: the backup form offers no component of products Tlania does not ship ('.implode(',', array_intersect($foreign, $keys)).')');
$kept = array('as_db', 'as_config_files', 'as_monitor', 'as_voicemail', 'as_sounds', 'as_mohmp3', 'as_dahdi',
    'fx_db', 'fx_pdf', 'em_db', 'em_mailbox', 'ep_db', 'ep_config_files', 'mysql_db', 'menus_permissions',
    'calendar_db', 'address_db', 'conference_db', 'eop_db');
ok(array_values(array_diff($kept, $keys)) === array(), 'SIS-007: every Tlania component is still offered ('
    .implode(',', array_diff($kept, $keys)).')');

// Un respaldo antiguo con callcenter_db: el formulario de restauración no crea una casilla sin nombre
$backupDir = "$SCRATCH/backup";
mkdir("$backupDir/stage/backup", 0700, TRUE);
file_put_contents("$backupDir/stage/backup/a_options.xml",
    '<?xml version="1.0"?><options_backup><options id="asterisk"><option>as_db</option></options>'
    .'<options id="otros"><option>callcenter_db</option></options></options_backup>');
$backupName = 'tlaniabackup-20240101010101-ab.tar';
exec('tar -C '.escapeshellarg("$backupDir/stage").' -cf '.escapeshellarg("$backupDir/$backupName").' backup', $o, $rc);
$smarty = new FakeSmarty();
$_POST = array('backup_file' => $backupName);
@restore_form($smarty, "$SCRATCH/tpl", $backupDir, 'backup_restore');
$otros = isset($smarty->vars['backup_otros']) ? $smarty->vars['backup_otros'] : NULL;
ok(is_array($otros) && !isset($otros['callcenter_db']),
    'SIS-007: restoring a backup with a removed component shows no nameless checkbox');
$ast = isset($smarty->vars['backup_asterisk']) ? $smarty->vars['backup_asterisk'] : NULL;
ok(is_array($ast) && $ast['as_db']['disable'] === '' && $ast['as_config_files']['disable'] !== '',
    'previous behavior: restore enables only the components present in the backup');

$arrLangModule = array();
include "$BR/lang/es.lang";
ok(isset($arrLangModule['Upload']) && $arrLangModule['Upload'] === 'Subir'
        && strpos(file_get_contents("$BR/index.php"), "data-buttonText='Upload'") === FALSE,
    'the upload button label goes through the language catalog');

/* SIS-003 */
$css = file_get_contents("$BR/themes/default/css/style.css");
ok(!preg_match('/(^|\})\s*\*\s*\{\s*padding\s*:\s*0/', $css),
    'SIS-003: the module stylesheet does not reset padding and margin of the whole page');
ok(preg_match('/\.neo-table-header-row\s*\{[^}]*display\s*:\s*flex[^}]*flex-wrap\s*:\s*wrap[^}]*height\s*:\s*auto/s', $css) === 1,
    'SIS-003: the action bar grows and wraps its controls instead of a fixed height');
ok(preg_match('/\.neo-table-header-row-filter\s*\{[^}]*align-items\s*:\s*center/s', $css) === 1,
    'SIS-003: each list is aligned with its button');

/* QA-024: «Crear un respaldo…» mostraba dos cuadros titulados «Otros» de alturas distintas, el segundo más abajo, y
 * las casillas pegadas al borde. Los seis cuadros van en una cuadrícula CSS (misma altura por fila, sin alturas
 * fijas ni filas de relleno) y el segundo grupo tiene su propio título. */
$tpl = file_get_contents("$BR/themes/default/backup.tpl");
ok(!preg_match('/height="(100|270)px"/', $tpl) && strpos($tpl, '<tr><td>&nbsp;</td></tr>') === FALSE,
    'QA-024: the option boxes have no fixed heights nor filler rows');
ok(preg_match_all('/<div class="backup-box">/', $tpl) === 6 && strpos($tpl, '<div class="backup-grid">') !== FALSE,
    'QA-024: the six option boxes are laid out in a grid');
foreach (array('endpoint', 'fax', 'email', 'asterisk', 'others', 'others_new') as $t)
    ok(preg_match('/<table id="table_'.$t.'" class="backup-options">/', $tpl) === 1,
        "QA-024: table_$t keeps its id (the select-all scripts use it)");
ok(strpos($tpl, '<span></td>') === FALSE, 'QA-024: no unclosed span in the Fax box');
ok(preg_match('/\.backup-grid\s*\{[^}]*display\s*:\s*grid[^}]*grid-template-columns\s*:\s*repeat\(3,/s', $css) === 1
        && preg_match('/\.backup-box\s*\{[^}]*padding\s*:/s', $css) === 1,
    'QA-024: the grid has three columns and the boxes have inner padding');
$php = file_get_contents("$BR/index.php");
ok(strpos($php, '$smarty->assign("OTROS_NEW", _tr(\'Others new\'));') !== FALSE,
    'QA-024: the second group uses its own title');
$arrLangModule = array();
include "$BR/lang/es.lang";
ok(($arrLangModule['Others'] ?? '') === 'Otros' && ($arrLangModule['Others new'] ?? '') === 'Agenda, conferencias y Panel del Operador',
    'QA-024: es titles «Otros» and «Agenda, conferencias y Panel del Operador»');

/* SIS-007 (QA beta1): la casilla «EOP» respalda control_panel_design.db, el diseño del Panel del Operador que
 * Tlania instala. Se conserva el componente eop_db (respaldos y restauraciones anteriores lo usan), pero se
 * nombra como el menú: «Panel del Operador». */
$opts = Array_Options();
ok(isset($opts['otros_new']['eop_db']) && $opts['otros_new']['eop_db']['desc'] === _tr('Operator Panel'),
    'SIS-007: the eop_db component is still offered, labeled Operator Panel ('
    .json_encode($opts['otros_new']['eop_db']['desc'] ?? NULL).')');
ok(($arrLangModule['Operator Panel'] ?? '') === 'Panel del Operador',
    'SIS-007: es.lang names the component «Panel del Operador», like the menu');
ok(strpos($arrLangModule['Others new'], 'EOP') === FALSE, 'SIS-007: no group title says EOP');
$arrLangModule = array();
include "$BR/lang/en.lang";
ok(($arrLangModule['Operator Panel'] ?? '') === 'Operator Panel'
        && ($arrLangModule['Others new'] ?? '') === 'Calendar, conferences and Operator Panel',
    'SIS-007: en.lang says Operator Panel instead of EOP');

/* NEW-04 (QA beta1): los avisos de fin de respaldo y de restauración abren con «¡» */
$arrLangModule = array();
include "$BR/lang/es.lang";
ok(($arrLangModule['Backup Complete!'] ?? '') === '¡Respaldo completado!'
        && ($arrLangModule['Restore Complete!'] ?? '') === '¡Proceso de restauración completado!',
    'NEW-04: «¡Respaldo completado!» and «¡Proceso de restauración completado!»');

/* T3-34 (validación beta1): al hacer clic en el texto «Seleccionar todas las opciones» no se marcaba nada, porque
 * el texto iba en un <strong> suelto, sin <label for> que lo ligue a su casilla. Ahora cada texto de «seleccionar
 * todo» (global y por cuadro) es la etiqueta de su casilla, que conserva su manejador onClick, de modo que el clic
 * en el texto o en la casilla hace lo mismo; las casillas individuales siguen con VerificarCheck. */
$selectAll = array('backup_total' => array('LBL_TODOS', 'ChequearTodos\\(this\\);'));
foreach (array('endpoint' => 'ENDPOINT', 'fax' => 'FAX', 'email' => 'EMAIL', 'asterisk' => 'ASTERISK',
               'others' => 'OTROS', 'others_new' => 'OTROS_NEW') as $t => $var)
    $selectAll["backup_$t"] = array("TODO_$var", "ChequearTabla\\(this, 'table_$t'\\);");
foreach ($selectAll as $id => $info) {
    list($var, $handler) = $info;
    ok(preg_match('/<label for="'.$id.'">\\s*<strong>\\s*\\{\\$'.$var.'\\}<\\/strong>\\s*<\\/label>/', $tpl) === 1,
        "T3-34: the text {\$$var} is the label of checkbox #$id, so clicking it toggles the checkbox");
    ok(preg_match('/<INPUT type="checkbox" name="'.$id.'" id="'.$id.'" onClick="?'.$handler.'"?>/', $tpl) === 1,
        "T3-34: checkbox #$id keeps its select-all handler");
}
ok(preg_match_all('/onClick="VerificarCheck\\(this, \'backup_[a-z_]+\'\\);"/', $tpl) === 6,
    'T3-34: each individual option still calls VerificarCheck for its box');

echo $fails ? "backup_form_test: $fails failed\n" : "backup_form_test: all passed\n";
exit($fails ? 1 : 0);
