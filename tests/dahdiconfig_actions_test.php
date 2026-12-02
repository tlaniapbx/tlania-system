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
 * /etc/dahdi, /etc/wanpipe y /etc/modprobe.d/dahdi.conf son de root (root carga con source /etc/dahdi/init.conf desde udev y
 * modprobe lee /etc/dahdi/modules), por lo que la página DAHDI de tlaniaPBX los cambia mediante este auxiliar
 * de root en lugar de escribirlos como el usuario web.
 * Todo valor proviene del usuario web y no es confiable: los nombres de módulo deben coincidir con ^[a-z0-9_]+$
 * y ser nombres de módulo DAHDI conocidos (la lista integrada o un nombre ya presente en el
 * /etc/dahdi/modules propiedad de root), las claves y los valores de opciones no llevan sintaxis de shell ni de modprobe, y quien
 * llama nunca nombra una ruta. Una solicitud rechazada deja todos los archivos como estaban.
 *
 * El auxiliar se carga con TLANIA_HELPER_NO_MAIN y con cada constante de ruta apuntando a un
 * directorio temporal; dahdiconfig_main() se invoca con un argv como lo haría la CLI.
 * Uso: php tests/dahdiconfig_actions_test.php   (termina con 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$fails = 0;
function ok($cond, $desc, $detail = '')
{
    global $fails;
    echo ($cond ? 'PASS' : 'FAIL').": $desc".($cond || $detail === '' ? '' : ' -- '.json_encode($detail))."\n";
    if (!$cond) $fails++;
}

$T = rtrim(sys_get_temp_dir(), '/').'/dahdiconfig-actions-test.'.bin2hex(random_bytes(6));
mkdir($T, 0700);
foreach (array('dahdi', 'modprobe.d', 'bin', 'bin dir;x') as $d) mkdir("$T/$d", 0700);
register_shutdown_function(function () use ($T) {
    exec('rm -rf '.escapeshellarg($T));
});

$me = posix_getpwuid(posix_geteuid());
define('TLANIA_HELPER_NO_MAIN', TRUE);
define('DAHDI_HW_DB', "$T/hardware_detector.db");
define('DAHDI_SYSTEM_CONF', "$T/dahdi/system.conf");
define('DAHDI_MODULES_CONF', "$T/dahdi/modules");
define('DAHDI_MODPROBE_CONF', "$T/modprobe.d/dahdi.conf");
define('WANPIPE_GLOBAL_CONF', "$T/wanpipe/global.conf");
define('DAHDI_GENCONF', "$T/bin/dahdi_genconf");
// un nombre de directorio que una shell dividiría: el auxiliar debe ejecutar dahdi_cfg como argv, nunca como línea de comandos
define('DAHDI_CFG', "$T/bin dir;x/dahdi_cfg");
define('DAHDI_WEB_USER', $me['name']);
// los directorios y archivos de la prueba pertenecen a este usuario: hace el papel de root
define('DAHDI_ROOT_UID', posix_geteuid());
$helper = dirname(__DIR__).'/setup/usr/share/tlania/privileged/dahdiconfig';
// el auxiliar empieza con una línea #!: se incluye sin esa línea
$code = preg_replace('/^#![^\n]*\n/', '', file_get_contents($helper));
file_put_contents("$T/dahdiconfig.php", $code);
require "$T/dahdiconfig.php";

// ejecuta una acción como lo haría la CLI: el estado de salida; lo que imprimió en stderr no se comprueba
function run_action(array $args)
{
    ob_start();
    $r = dahdiconfig_main(array_merge(array('dahdiconfig'), $args));
    ob_end_clean();
    return $r;
}

/* la misma acción en un proceso hijo que espera otro uid como el de root (la prueba no puede crear
 * archivos de otro usuario cuando no se ejecuta como root); el modo "known" imprime los nombres conocidos */
$other_uid = posix_geteuid() === 0 ? 65534 : 0;
$consts = '';
foreach (array('DAHDI_HW_DB', 'DAHDI_SYSTEM_CONF', 'DAHDI_MODULES_CONF', 'DAHDI_MODPROBE_CONF',
    'WANPIPE_GLOBAL_CONF', 'DAHDI_GENCONF', 'DAHDI_CFG', 'DAHDI_WEB_USER') as $c) {
    $consts .= "define('$c', ".var_export(constant($c), TRUE).");\n";
}
file_put_contents("$T/child.php", "<?php\ndefine('TLANIA_HELPER_NO_MAIN', TRUE);\n$consts"
    ."define('DAHDI_ROOT_UID', (int)\$argv[1]);\nrequire ".var_export("$T/dahdiconfig.php", TRUE).";\n"
    ."if (\$argv[2] === 'known') { echo implode(' ', dahdi_known_modules()); exit(0); }\n"
    ."exit(dahdiconfig_main(array_merge(array('dahdiconfig'), array_slice(\$argv, 3))));\n");
function run_child($uid, $mode, array $args = array())
{
    global $T;
    $p = proc_open(array_merge(array(PHP_BINARY, "$T/child.php", (string)$uid, $mode), $args),
        array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', "$T/child.err", 'w')), $pipes);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $r = proc_close($p);
    return array($r, $out, (string)file_get_contents("$T/child.err"));
}

ok(function_exists('dahdiconfig_main'), 'dahdiconfig_main() exists');
foreach (array('dahdi_known_modules', 'action_genconf', 'action_cfg', 'action_writeModules',
    'action_writeModprobe', 'action_writeWanpipe') as $f) {
    ok(function_exists($f), "$f() exists");
}
if ($fails) { echo "FAILED: $fails\n"; exit(1); }

/* ---------- --write-modules ---------- */
$stock = "# list of modules\n#\n\n# Digium TE205P\n# Digium TE405P\nwct4xxp\n\n# Digium TDM2400P\nwctdm24xxp\n\n"
    ."# OpenVox D115P\n#opvxd115\n\n# local driver added by root\nmylocal_drv\n";
file_put_contents(DAHDI_MODULES_CONF, $stock);
chmod(DAHDI_MODULES_CONF, 0644);

ok(in_array('wctdm24xxp', dahdi_known_modules()), 'built-in list knows wctdm24xxp');
ok(in_array('mylocal_drv', dahdi_known_modules()), 'a name already in the root-owned modules file is known');
ok(!in_array('evil', dahdi_known_modules()), 'an unknown name is not known');

$r = run_action(array('--write-modules', 'sys:wctdm24xxp:1', 'sys:wct4xxp:0', 'sys:opvxd115:1',
    'ud:wcopenpci:1', 'sys:mylocal_drv:1'));
$out = file_get_contents(DAHDI_MODULES_CONF);
ok($r === 0, '--write-modules with valid entries succeeds');
ok(strpos($out, "Do NOT edit this file") !== FALSE, 'modules: generated header written');
ok(preg_match('/^#wct4xxp$/m', $out) === 1 && preg_match('/^wct4xxp$/m', $out) === 0, 'modules: wct4xxp disabled');
ok(preg_match('/^opvxd115$/m', $out) === 1 && preg_match('/^#opvxd115$/m', $out) === 0, 'modules: opvxd115 enabled');
ok(strpos($out, "# UserDefined\nwcopenpci\n") !== FALSE, 'modules: new user-defined module added under "# UserDefined"');
ok(strpos($out, "# Digium TDM2400P\nwctdm24xxp\n") !== FALSE, 'modules: comments stay above their module');
ok(strpos($out, 'wctdm24xxp') < strpos($out, 'wct4xxp'), 'modules: written in the requested order');
ok((fileperms(DAHDI_MODULES_CONF) & 0777) === 0644, 'modules: mode 0644');
ok(count(glob("$T/dahdi/.*tlania*")) === 0 && count(glob("$T/dahdi/*")) === 1, 'modules: no temporary file left behind');

$out2 = run_action(array('--write-modules', 'sys:wctdm24xxp:1'));
ok($out2 === 0 && strpos(file_get_contents(DAHDI_MODULES_CONF), 'wct4xxp') === FALSE,
    'modules: a module left out of the list is dropped');

$before = file_get_contents(DAHDI_MODULES_CONF);
foreach (array(
    'sys:wctdm;id:1' => 'shell metacharacter', 'sys:../x:1' => 'path', 'sys:WCTDM:1' => 'upper case',
    'xx:wctdm:1' => 'unknown type', 'sys:wctdm:2' => 'bad state', "sys:wctdm\nevil:1" => 'newline',
    'ud:evil:1' => 'unknown module name', 'sys:wctdm' => 'missing state', '' => 'empty entry',
    'sys:'.str_repeat('a', 65).':1' => 'name too long') as $bad => $why) {
    $r = run_action(array('--write-modules', 'sys:wctdm24xxp:1', $bad));
    ok($r !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before, "modules: refused ($why), file unchanged");
}
ok(run_action(array('--write-modules')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
    'modules: an empty list is refused');

ok(run_action(array('--write-modules', '--reset')) === 0, '--write-modules --reset succeeds');
$reset = file_get_contents(DAHDI_MODULES_CONF);
ok(preg_match('/^wct4xxp$/m', $reset) === 1 && preg_match('/^#opvxd115$/m', $reset) === 1
    && strpos($reset, 'wcopenpci') === FALSE, '--reset writes the built-in stock list');
ok(run_action(array('--write-modules', '--reset', 'sys:wctdm:1')) !== 0, '--reset takes no entries');

// un enlace en el destino se reemplaza, nunca se sigue
file_put_contents("$T/victim", "untouched\n");
unlink(DAHDI_MODULES_CONF);
symlink("$T/victim", DAHDI_MODULES_CONF);
ok(run_action(array('--write-modules', '--reset')) === 0 && !is_link(DAHDI_MODULES_CONF)
    && file_get_contents("$T/victim") === "untouched\n", 'modules: a link at the target is replaced, its target untouched');

/* ---------- --write-modules: cada línea de módulo de un bloque, sin descartar nada en silencio ---------- */
file_put_contents(DAHDI_MODULES_CONF, "# Xorcom Astribank\nxpp\nxpp_usb\n\n# Digium TDM400P\nwctdm   # the old card\n\n"
    ."# spare\n#wcfxo # in the drawer\n");
chmod(DAHDI_MODULES_CONF, 0644);
$r = run_action(array('--write-modules', 'sys:xpp:1', 'sys:xpp_usb:0', 'sys:wctdm:0', 'sys:wcfxo:1'));
$out = file_get_contents(DAHDI_MODULES_CONF);
ok($r === 0 && preg_match('/^xpp$/m', $out) === 1 && preg_match('/^#xpp_usb$/m', $out) === 1
    && preg_match('/^xpp_usb$/m', $out) === 0, 'modules: two module lines in one block are both kept, the second toggled');
ok(strpos($out, "# Xorcom Astribank\nxpp\n") !== FALSE, 'modules: the block comment stays above its first module');
ok(preg_match('/^#wctdm   # the old card$/m', $out) === 1 && preg_match('/^wctdm\b/m', $out) === 0,
    'modules: a line with a trailing comment is a module line, the comment kept verbatim');
ok(strpos($out, "# spare\nwcfxo # in the drawer\n") !== FALSE, 'modules: a disabled line with a trailing comment is enabled, comment kept');
$before = $out;
$r = run_action(array('--write-modules', 'sys:xpp:1', 'sys:wctdm24xxp:1'));
ok($r !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
    'modules: a requested module that cannot be placed (sys, not in the file) fails, file unchanged');
foreach (array("ud:wctdm:1\n" => 'trailing newline', 'ud:e1000e:1' => 'not a DAHDI module') as $bad => $why) {
    ok(run_action(array('--write-modules', $bad)) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
        "modules: refused ($why), file unchanged");
}
foreach (array(array('--write-modules', 'ud:wctdm:1', '--reset'), array('--reset', '--write-modules')) as $bad) {
    ok(run_action($bad) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
        'modules: refused '.json_encode($bad).', file unchanged');
}

// nombres conocidos: solo las líneas activas de un archivo modules propiedad de root, sin escritura de grupo/otros
file_put_contents(DAHDI_MODULES_CONF, "#mycommented_drv\nmyactive_drv # local\n");
ok(in_array('myactive_drv', dahdi_known_modules(), TRUE), 'known: an active line with a trailing comment is known');
ok(!in_array('mycommented_drv', dahdi_known_modules(), TRUE), 'known: a commented line (#name) is not known');
chmod(DAHDI_MODULES_CONF, 0664);
ok(!in_array('myactive_drv', dahdi_known_modules(), TRUE), 'known: a group-writable modules file is not read');
chmod(DAHDI_MODULES_CONF, 0644);
list($rc, $kn) = run_child($other_uid, 'known');
ok($rc === 0 && in_array('wctdm', explode(' ', $kn), TRUE) && !in_array('myactive_drv', explode(' ', $kn), TRUE),
    'known: a modules file not owned by root is not read (built-in names still known)');

// el directorio destino debe ser de root y sin escritura de grupo/otros; nunca un enlace
$before = file_get_contents(DAHDI_MODULES_CONF);
list($rc) = run_child($other_uid, 'run', array('--write-modules', '--reset'));
ok($rc !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before, 'modules: a directory owned by another uid is refused');
list($rc) = run_child($other_uid, 'run', array('--write-modprobe', 'wctdm:opermode=FCC'));
ok($rc !== 0 && !file_exists(DAHDI_MODPROBE_CONF), 'modprobe: a directory owned by another uid is refused');
chmod("$T/dahdi", 0770);
ok(run_action(array('--write-modules', '--reset')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
    'modules: a group-writable directory is refused');
chmod("$T/dahdi", 0700);
rename("$T/dahdi", "$T/dahdi.real");
symlink("$T/dahdi.real", "$T/dahdi");
ok(run_action(array('--write-modules', '--reset')) !== 0 && file_get_contents("$T/dahdi.real/modules") === $before
    && count(glob("$T/dahdi.real/.*tlania*")) === 0, 'modules: /etc/dahdi being a link is refused, nothing written');
unlink("$T/dahdi");
rename("$T/dahdi.real", "$T/dahdi");

/* ---------- --write-modules lee /etc/dahdi/modules solo cuando es de root ---------- */
// un archivo modules que root no posee (o con escritura de grupo/otros, un enlace, un archivo no regular) nunca se
// lee: su texto se "lavaría" en un archivo 0644 de root y sus nombres pasarían a ser conocidos
$web = "# web junk\nlaunder_drv\n\n# Digium TDM400P\nwctdm\n";
file_put_contents(DAHDI_MODULES_CONF, $web);
chmod(DAHDI_MODULES_CONF, 0664);
ok(run_action(array('--write-modules', 'sys:wctdm:1')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $web
    && (fileperms(DAHDI_MODULES_CONF) & 0777) === 0664, 'F1: a group-writable modules file is refused, file unchanged');
chmod(DAHDI_MODULES_CONF, 0666);
ok(run_action(array('--write-modules', 'ud:wctdm:1')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $web,
    'F1: a world-writable modules file is refused, file unchanged');
chmod(DAHDI_MODULES_CONF, 0664);
list($rc, , $err) = run_child(posix_geteuid(), 'run', array('--write-modules', 'sys:wctdm:1'));
ok($rc !== 0 && strpos($err, 'chown root:root') !== FALSE && strpos($err, 'postinst') !== FALSE,
    'F1: the refusal tells the admin to run the postinst / chown root:root');
// el archivo de otro usuario (asterisk en un sistema actualizado); el directorio es de root
if (posix_geteuid() === 0) {
    chmod(DAHDI_MODULES_CONF, 0644);
    chown(DAHDI_MODULES_CONF, 65534);
    ok(run_action(array('--write-modules', 'sys:wctdm:1')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $web
        && fileowner(DAHDI_MODULES_CONF) === 65534, 'F1/P3: a modules file owned by another uid is refused, file unchanged');
    chown(DAHDI_MODULES_CONF, 0);
} else {
    // como usuario normal la prueba no puede poseer un archivo como otro usuario: el proceso hijo espera otro uid como el de root
    chmod(DAHDI_MODULES_CONF, 0644);
    list($rc) = run_child($other_uid, 'run', array('--write-modules', 'sys:wctdm:1'));
    ok($rc !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $web, 'F1/P3: a modules file owned by another uid is refused, file unchanged');
}
unlink(DAHDI_MODULES_CONF);
file_put_contents("$T/victim2", $web);
symlink("$T/victim2", DAHDI_MODULES_CONF);
ok(run_action(array('--write-modules', 'sys:wctdm:1')) !== 0 && is_link(DAHDI_MODULES_CONF)
    && file_get_contents("$T/victim2") === $web, 'F1: a link at the modules file is refused (never read), nothing written');
ok(!in_array('launder_drv', dahdi_known_modules(), TRUE), 'F1: names behind a link are not known');
unlink(DAHDI_MODULES_CONF);
mkdir(DAHDI_MODULES_CONF, 0755);
ok(run_action(array('--write-modules', 'sys:wctdm:1')) !== 0 && is_dir(DAHDI_MODULES_CONF),
    'F1: a modules path that is not a regular file is refused');
rmdir(DAHDI_MODULES_CONF);
ok(run_action(array('--write-modules', 'ud:wctdm:1')) === 0
    && strpos(file_get_contents(DAHDI_MODULES_CONF), "# UserDefined\nwctdm\n") !== FALSE,
    'F1: a missing modules file is written from the request');

/* ---------- --write-modules: módulos locales comentados, "nombre#c", duplicados ---------- */
$local = "# local card\n#mylocal\n\n# notes\n#todo\n\n# Digium TE4\nwct4xxp#legacy\n\n# active local\nmyact\n";
file_put_contents(DAHDI_MODULES_CONF, $local);
chmod(DAHDI_MODULES_CONF, 0644);
$r = run_action(array('--write-modules', 'sys:mylocal:0', 'sys:wct4xxp:1', 'sys:myact:1'));
$out = file_get_contents(DAHDI_MODULES_CONF);
ok($r === 0 && strpos($out, "# local card\n#mylocal\n") !== FALSE,
    'F2: a commented local module (#mylocal) round-trips as sys:mylocal:0');
ok(!in_array('mylocal', dahdi_known_modules(), TRUE), 'F2: a commented local module is still not known (enable-able)');
$before = $out;
foreach (array('sys:mylocal:1' => 'enable a commented local module', 'ud:mylocal:1' => 'enable it as ud',
    'sys:todo:1' => 'enable a "#todo" comment', 'ud:todo:1' => 'enable "#todo" as ud') as $bad => $why) {
    ok(run_action(array('--write-modules', 'sys:wct4xxp:1', $bad)) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
        "F2: refused ($why), file unchanged");
}
ok(run_action(array('--write-modules', 'sys:nothere:0')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
    'F2: disabling a name in neither the built-in list nor the file is refused');
ok(preg_match('/^wct4xxp#legacy$/m', $out) === 1, 'F4: "name#comment" (no space) is module name, comment kept');
ok(run_action(array('--write-modules', 'sys:wct4xxp:0', 'sys:mylocal:0', 'sys:myact:1')) === 0
    && preg_match('/^#wct4xxp#legacy$/m', file_get_contents(DAHDI_MODULES_CONF)) === 1
    && preg_match('/^wct4xxp/m', file_get_contents(DAHDI_MODULES_CONF)) === 0, 'F4: "name#comment" is toggled like a module');
file_put_contents(DAHDI_MODULES_CONF, "ownmod#c\n");
ok(in_array('ownmod', dahdi_known_modules(), TRUE), 'F4: "name#c" in root\'s file makes name known (as DAHDI loads it)');
ok(run_action(array('--write-modules', 'sys:ownmod:1')) === 0
    && preg_match('/^ownmod#c$/m', file_get_contents(DAHDI_MODULES_CONF)) === 1, 'F4: "name#c" with no space round-trips');
$before = file_get_contents(DAHDI_MODULES_CONF);
foreach (array(array('sys:ownmod:1', 'sys:ownmod:0'), array('sys:ownmod:1', 'sys:ownmod:1'),
    array('sys:ownmod:1', 'ud:ownmod:1')) as $dup) {
    ok(run_action(array_merge(array('--write-modules'), $dup)) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
        'F5: repeated module refused '.json_encode($dup).', file unchanged');
}
foreach (array("sys:ownmod:1\n" => 'trailing newline', "sys:ownmod:0\n" => 'trailing newline (disable)',
    "sys:ownmod\n:1" => 'newline in name') as $bad => $why) {
    ok(run_action(array('--write-modules', $bad)) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
        "probe: refused ($why), file unchanged");
}
ok(run_action(array('--write-modules=x')) !== 0 && file_get_contents(DAHDI_MODULES_CONF) === $before,
    'probe: --write-modules=x is refused, file unchanged');
// los bytes CR y NUL en los comentarios de root se transmiten byte por byte
$raw = "# vendor\rnote\0x\nwctdm # a\rb\0c\n\n# tail\r\n";
file_put_contents(DAHDI_MODULES_CONF, $raw);
$r = run_action(array('--write-modules', 'sys:wctdm:0'));
$out = file_get_contents(DAHDI_MODULES_CONF);
ok($r === 0 && strpos($out, "# vendor\rnote\0x\n#wctdm # a\rb\0c\n") !== FALSE,
    'probe: CR/NUL in comments passed through byte for byte');

/* ---------- --write-modprobe ---------- */
file_put_contents(DAHDI_MODPROBE_CONF, "# old\n");
$r = run_action(array('--write-modprobe', 'wctdm24xxp:opermode=FCC', 'wctdm24xxp:alawoverride=1',
    'wcte13xp:default_linemode=e1', 'wctdm24xxp:neonmwi_level=-12'));
$mp = file_get_contents(DAHDI_MODPROBE_CONF);
ok($r === 0, '--write-modprobe with valid entries succeeds');
ok(strpos($mp, "options wctdm24xxp opermode=FCC alawoverride=1 neonmwi_level=-12\n") !== FALSE,
    'modprobe: one options line per module, in order');
ok(strpos($mp, "options wcte13xp default_linemode=e1\n") !== FALSE, 'modprobe: second module line');
ok(strpos($mp, 'Do NOT edit this file') !== FALSE && strpos($mp, '# old') === FALSE, 'modprobe: header, old content replaced');
ok((fileperms(DAHDI_MODPROBE_CONF) & 0777) === 0644, 'modprobe: mode 0644');
ok(run_action(array('--write-modprobe')) === 0
    && strpos(file_get_contents(DAHDI_MODPROBE_CONF), 'options') === FALSE, 'modprobe: no entries writes only the header');

run_action(array('--write-modprobe', 'wctdm24xxp:opermode=FCC'));
$before = file_get_contents(DAHDI_MODPROBE_CONF);
foreach (array(
    'evil:opermode=FCC' => 'unknown module', 'wctdm24xxp:opermode=FCC;reboot' => 'shell metacharacter in value',
    "wctdm24xxp:opermode=FCC\ninstall wctdm24xxp /bin/sh" => 'newline (an "install" line)',
    'wctdm24xxp:opermode=a b' => 'space in value', 'wctdm24xxp:Opermode=FCC' => 'upper-case key',
    'wctdm24xxp:opermode=' => 'empty value', 'wctdm24xxp:=FCC' => 'empty key', 'wctdm24xxp' => 'no key=value',
    'wctdm24xxp:opermode=$(id)' => 'command substitution', "wctdm:a=b\n" => 'trailing newline', 'wctdm24xxp:opermode=/etc/x' => 'path in value') as $bad => $why) {
    $r = run_action(array('--write-modprobe', 'wctdm24xxp:alawoverride=1', $bad));
    ok($r !== 0 && file_get_contents(DAHDI_MODPROBE_CONF) === $before, "modprobe: refused ($why), file unchanged");
}

/* ---------- --write-wanpipe ---------- */
ok(run_action(array('--write-wanpipe', 'yes', 'T1')) === 0 && !file_exists(dirname(WANPIPE_GLOBAL_CONF)),
    'wanpipe: without /etc/wanpipe (wanpipe not installed) nothing is created');
mkdir(dirname(WANPIPE_GLOBAL_CONF), 0700);
ok(run_action(array('--write-wanpipe', 'yes', 'E1')) === 0
    && file_get_contents(WANPIPE_GLOBAL_CONF) === "WANPIPE_WITH_DIGIUM=TRUE\nWANPIPE_GLOBAL_CFG=DAHDI\nWANPIPE_GLOBAL_FE_MEDIA=E1",
    'wanpipe: DAHDI mode writes global.conf');
file_put_contents(WANPIPE_GLOBAL_CONF, "WANPIPE_WITH_DIGIUM=TRUE\nWANPIPE_GLOBAL_CFG=DAHDI\nOTHER=1\n");
ok(run_action(array('--write-wanpipe', 'no')) === 0 && file_get_contents(WANPIPE_GLOBAL_CONF) === "OTHER=1\n",
    'wanpipe: leaving DAHDI mode removes only the DAHDI lines');
$before = file_get_contents(WANPIPE_GLOBAL_CONF);
foreach (array(array('yes', 'X1'), array('yes'), array('maybe', 'T1'), array('no', 'T1'),
    array('yes', "T1\nWANPIPE_X=1"), array('yes', "T1\nx")) as $bad) {
    ok(run_action(array_merge(array('--write-wanpipe'), $bad)) !== 0 && file_get_contents(WANPIPE_GLOBAL_CONF) === $before,
        'wanpipe: refused '.json_encode($bad).', file unchanged');
}

/* ---------- --genconf ---------- */
ok(run_action(array('--genconf')) !== 0, 'genconf: dahdi_genconf missing -> failure');
// dahdi_genconf sustituto: como el real, escribe un archivo temporal y lo renombra a su lugar
file_put_contents(DAHDI_GENCONF, "#!/bin/sh\n[ \"\$1\" = system ] || exit 3\n"
    ."printf 'span=1,1,0,esf,b8zs\\n' > ".escapeshellarg(DAHDI_SYSTEM_CONF.'.tmp')." && mv "
    .escapeshellarg(DAHDI_SYSTEM_CONF.'.tmp').' '.escapeshellarg(DAHDI_SYSTEM_CONF)."\n");
chmod(DAHDI_GENCONF, 0755);
ok(run_action(array('--genconf')) === 0, 'genconf: runs dahdi_genconf system');
ok(file_get_contents(DAHDI_SYSTEM_CONF) === "span=1,1,0,esf,b8zs\n", 'genconf: system.conf regenerated');
ok(fileowner(DAHDI_SYSTEM_CONF) === posix_getpwnam(DAHDI_WEB_USER)['uid'], 'genconf: system.conf handed to the web user');
ok(run_action(array('--genconf', 'extra')) !== 0, 'genconf: takes no arguments');
ok(run_action(array('--genconf=x')) !== 0, 'genconf: --genconf=x is refused');
file_put_contents(DAHDI_GENCONF, "#!/bin/sh\nexit 1\n");
ok(run_action(array('--genconf')) !== 0, 'genconf: a dahdi_genconf failure is reported');
// un enlace plantado en system.conf nunca recibe chown
file_put_contents(DAHDI_GENCONF, "#!/bin/sh\nexit 0\n");
unlink(DAHDI_SYSTEM_CONF);
symlink("$T/victim", DAHDI_SYSTEM_CONF);
ok(run_action(array('--genconf')) !== 0, 'genconf: system.conf being a link is refused (never chowned)');

/* ---------- --cfg: dahdi_cfg como root, argumentos fijos ---------- */
// la página ejecutaba /usr/sbin/dahdi_cfg como el usuario web, lo que falla en silencio cuando
// /dev/dahdi/ctl no es escribible por él; el auxiliar lo ejecuta solo con argumentos fijos
unlink(DAHDI_SYSTEM_CONF);
file_put_contents(DAHDI_SYSTEM_CONF, "span=1,1,0,esf,b8zs\n");
$cfglog = "$T/cfg.argv";
$cfgrc = "$T/cfg.rc";
@unlink($cfglog);
list($rc, $o, $e) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc !== 0 && !file_exists($cfglog) && strpos($e, 'dahdi_cfg is not installed') !== FALSE,
    'cfg: dahdi_cfg missing -> failure with a message');
// dahdi_cfg sustituto: registra su argv (uno por línea) y termina con el código de cfg.rc
file_put_contents(DAHDI_CFG, "#!/bin/sh\n: > ".escapeshellarg($cfglog)."\nfor a in \"\$@\"; do printf '%s\\n' \"\$a\" >> "
    .escapeshellarg($cfglog)."; done\nrc=\$(cat ".escapeshellarg($cfgrc).")\n"
    ."[ \"\$rc\" = 0 ] || echo \"DAHDI_SPANCONFIG failed on span 1: No such device or address (6)\" >&2\nexit \$rc\n");
chmod(DAHDI_CFG, 0755);
file_put_contents($cfgrc, "0\n");
list($rc, $o, $e) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc === 0, 'cfg: dahdi_cfg success -> exit 0');
ok(file_exists($cfglog) && file_get_contents($cfglog) === "-c\n".DAHDI_SYSTEM_CONF."\n",
    'cfg: exact argv "-c <system.conf>", run without a shell (path with a space and ;)', file_exists($cfglog) ? file_get_contents($cfglog) : '');
ok(strpos($o, 'OK') === 0 && strpos($o, 'dahdi_cfg') !== FALSE, 'cfg: a short OK message on stdout');
ok(file_get_contents(DAHDI_SYSTEM_CONF) === "span=1,1,0,esf,b8zs\n", 'cfg: system.conf only read, not changed');
file_put_contents($cfgrc, "5\n");
list($rc, $o, $e) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc === 5, 'cfg: the exit code of dahdi_cfg is propagated', "rc=$rc");
ok(strpos($e, 'ERR: dahdi_cfg') === 0 && strpos($e, '5') !== FALSE && strpos($e, 'No such device or address') !== FALSE,
    'cfg: failure message names the exit code and the last error line of dahdi_cfg', $e);
ok(substr_count(trim($e), "\n") === 0 && strlen($e) < 400, 'cfg: the failure message is short (one line)', $e);
file_put_contents($cfgrc, "0\n");
foreach (array(array('--cfg', 'extra'), array('--cfg', '-c', '/etc/shadow'), array('--cfg', '/tmp/x.conf'),
    array('--cfg=x'), array('--cfg', '--genconf'), array('--cfg', '--reset')) as $bad) {
    @unlink($cfglog);
    list($rc) = run_child(posix_geteuid(), 'run', $bad);
    ok($rc !== 0 && !file_exists($cfglog), 'cfg: refused '.json_encode($bad).', dahdi_cfg not run');
}
// se requieren /etc/dahdi propiedad de root y un system.conf regular (es el archivo del usuario web por diseño)
@unlink($cfglog);
list($rc) = run_child($other_uid, 'run', array('--cfg'));
ok($rc !== 0 && !file_exists($cfglog), 'cfg: /etc/dahdi owned by another uid -> refused, dahdi_cfg not run');
chmod("$T/dahdi", 0770);
list($rc) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc !== 0 && !file_exists($cfglog), 'cfg: group-writable /etc/dahdi -> refused, dahdi_cfg not run');
chmod("$T/dahdi", 0700);
unlink(DAHDI_SYSTEM_CONF);
symlink("$T/victim", DAHDI_SYSTEM_CONF);
list($rc) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc !== 0 && !file_exists($cfglog), 'cfg: system.conf being a link -> refused, dahdi_cfg not run');
unlink(DAHDI_SYSTEM_CONF);
list($rc, , $e) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc !== 0 && !file_exists($cfglog) && strpos($e, 'system.conf') !== FALSE, 'cfg: missing system.conf -> refused, dahdi_cfg not run');
file_put_contents(DAHDI_SYSTEM_CONF, "span=1,1,0,esf,b8zs\n");
chmod(DAHDI_SYSTEM_CONF, 0644);
list($rc) = run_child(posix_geteuid(), 'run', array('--cfg'));
ok($rc === 0 && file_exists($cfglog), 'cfg: system.conf owned by the web user (asterisk) is accepted');

/* ---------- dispatch ---------- */
ok(run_action(array()) !== 0, 'no action: failure');

echo $fails ? "FAILED: $fails\n" : "ALL PASS\n";
exit($fails ? 1 : 0);
