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
 * Pruebas de la unidad de hora/mantenimiento de tlania-system: los helpers
 * privilegiados dateconfig, rchkconfig, tlania_apt y betachannel, y los
 * módulos time_config, shutdown, currency y applet_admin.
 *
 * Capa de plataforma: los auxiliares cargan /usr/share/tlania/libs/TlaniaPlatform.class.php;
 * cada sandbox reemplaza ese literal por un bootstrap que carga el checkout hermano
 * ../tlania-config_helpers y selecciona debian13.conf o el fixture de EL10 (tests/platform_fixture.php).
 *
 * Los helpers se ejecutan como root mediante tlania-helper y llaman a rutas absolutas de binarios
 * (/usr/bin/timedatectl, /usr/bin/systemctl, /usr/bin/dnf ...). Cada
 * prueba copia el helper a un directorio temporal, apunta esas rutas a un
 * stub que registra su argv y ejecuta la copia con el PHP CLI.
 *
 * Uso: php tests/time_maint_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
$fails = 0;
require_once __DIR__.'/platform_fixture.php';
define('PLATFORM_CLASS', '/usr/share/tlania/libs/TlaniaPlatform.class.php');
tp_layer_root();

$SCRATCH = rtrim(sys_get_temp_dir(), '/').'/system-time-maint-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
register_shutdown_function(function () use ($SCRATCH) { rmTree($SCRATCH); });

function ok($cond, $desc)
{
    global $fails;
    if ($cond) {
        echo "PASS: $desc\n";
    } else {
        echo "FAIL: $desc\n";
        $fails++;
    }
}

function rmTree($path)
{
    if (is_link($path) || is_file($path)) { unlink($path); return; }
    if (!is_dir($path)) return;
    foreach (scandir($path) as $e) if ($e != '.' && $e != '..') rmTree("$path/$e");
    rmdir($path);
}

/* Un sandbox: binarios stub que registran su argv, más una copia de un helper. */
class Sandbox
{
    public $dir;
    public $log;

    function __construct($name)
    {
        global $SCRATCH;
        $this->dir = "$SCRATCH/$name";
        mkdir($this->dir, 0700, TRUE);
        mkdir("$this->dir/bin");
        $this->log = "$this->dir/calls.log";
    }

    // Binario stub: registra "name\0arg1\0arg2...\n", imprime <name>.out, termina con <name>.rc
    function stub($name)
    {
        $path = "$this->dir/bin/$name";
        $script = "#!/bin/bash\n".
            "{ printf '%s' ".escapeshellarg($name)."; for a in \"\$@\"; do printf '\\0%s' \"\$a\"; done; printf '\\n'; } >> ".escapeshellarg($this->log)."\n".
            "[ -f ".escapeshellarg("$path.out")." ] && cat ".escapeshellarg("$path.out")."\n".
            "[ -f ".escapeshellarg("$path.rc")." ] && exit \$(cat ".escapeshellarg("$path.rc").")\n".
            "exit 0\n";
        file_put_contents($path, $script);
        chmod($path, 0755);
        return $path;
    }

    function stubOutput($name, $out) { file_put_contents("$this->dir/bin/$name.out", $out); }
    function stubExit($name, $rc) { file_put_contents("$this->dir/bin/$name.rc", "$rc"); }

    // Copiar un helper reemplazando las rutas literales entre comillas
    function helper($src, array $replace, $dstName = NULL)
    {
        $code = file_get_contents($src);
        foreach ($replace as $from => $to) {
            if (strpos($code, "'$from'") === FALSE) {
                ok(FALSE, basename($src).": expected literal '$from' to stub");
            }
            $code = str_replace("'$from'", var_export($to, TRUE), $code);
        }
        $dst = "$this->dir/".(is_null($dstName) ? basename($src) : $dstName);
        file_put_contents($dst, $code);
        return $dst;
    }

    function calls()
    {
        if (!file_exists($this->log)) return array();
        $r = array();
        foreach (explode("\n", rtrim(file_get_contents($this->log), "\n")) as $line) {
            if ($line !== '') $r[] = explode("\0", $line);
        }
        return $r;
    }

    function reset() { if (file_exists($this->log)) unlink($this->log); }
}

// Ejecuta un script PHP con argv; devuelve array(rc, stdout, stderr)
function runPhp($script, array $args)
{
    $cmd = array_merge(array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $script), $args);
    $p = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($p);
    return array($rc, $out, $err);
}

function noPhpMessages($err) { return !preg_match('/(Deprecated|Warning|Notice|Fatal error|Parse error):/', $err); }

/* ------------------------------------------------------------------ */
/* dateconfig                                                          */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('dateconfig');
$zi = "$sb->dir/zoneinfo";
mkdir("$zi/America", 0755, TRUE);
file_put_contents("$zi/America/Guayaquil", "TZif-guayaquil");
file_put_contents("$zi/UTC", "TZif-utc");
symlink('/etc/passwd', "$zi/Evil");
mkdir("$sb->dir/php");
$postfix = "$sb->dir/postfix-etc";
$dcStubs = array(
    '/usr/bin/timedatectl'      => $sb->stub('timedatectl'),
    '/usr/bin/systemd-run'      => $sb->stub('systemd-run'),
    '/usr/share/zoneinfo'       => $zi,
    '/var/spool/postfix/etc'    => $postfix,
);
// Archivo de datos de Debian 13; solo se redirige a la sandbox la ruta del ini
$dc = $sb->helper("$PRIV/dateconfig", $dcStubs + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13',
    array('file.php_timezone_ini' => "$sb->dir/php/tlania-timezone.ini"))));
// Fixture de EL10 con sus propios datos (diferencial del comportamiento anterior)
$dcEl = $sb->helper("$PRIV/dateconfig", $dcStubs + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'el10',
    array('file.php_timezone_ini' => "$sb->dir/php/timezone.ini"), 'platform-el10.php')), 'dateconfig-el10');

list($rc, $out, $err) = runPhp($dc, array('--timezone', 'America/Guayaquil'));
$calls = $sb->calls();
ok($rc === 0, "dateconfig --timezone: exit 0 ($err)");
ok(noPhpMessages($err), 'dateconfig --timezone: no PHP messages');
ok(isset($calls[0]) && $calls[0] === array('timedatectl', 'set-timezone', 'America/Guayaquil'),
    'dateconfig --timezone: timedatectl set-timezone America/Guayaquil');
$ntpTouched = FALSE;
foreach ($calls as $c) if ($c[0] == 'timedatectl' && in_array('set-ntp', $c)) $ntpTouched = TRUE;
ok(!$ntpTouched, 'dateconfig --timezone: NTP setting left alone');
ok(@file_get_contents("$sb->dir/php/tlania-timezone.ini") === "date.timezone='America/Guayaquil'\n",
    'dateconfig --timezone: PHP date.timezone written to file.php_timezone_ini');
ok(!file_exists("$postfix/localtime"), 'dateconfig --timezone: no postfix chroot copy without /var/spool/postfix/etc');
$reload = NULL;
foreach ($calls as $c) if ($c[0] == 'systemd-run') $reload = $c;
ok($reload === array('systemd-run', '--quiet', '--collect', '--on-active=5', '/usr/bin/systemctl',
        'try-reload-or-restart', tp_value('debian13', 'unit.php_fpm').'.service'),
    'dateconfig --timezone: schedules a reload of unit.php_fpm ('.json_encode($reload).')');
ok(tp_value('debian13', 'unit.php_fpm') !== 'php-fpm', 'dateconfig: the Debian unit differs from the EL10 one (php8.4-fpm)');

// Fixture de EL10: mismas llamadas y contenido de archivo que antes de la capa de plataforma
$sb->reset();
list($rc, $out, $err) = runPhp($dcEl, array('--timezone', 'America/Guayaquil'));
$calls = $sb->calls();
ok($rc === 0 && noPhpMessages($err) && @file_get_contents("$sb->dir/php/timezone.ini") === "date.timezone='America/Guayaquil'\n"
    && $calls[0] === array('timedatectl', 'set-timezone', 'America/Guayaquil')
    && end($calls) === array('systemd-run', '--quiet', '--collect', '--on-active=5', '/usr/bin/systemctl',
        'try-reload-or-restart', 'php-fpm.service'),
    'dateconfig (EL10 data): php-fpm.service reload and timezone.ini as before ('.json_encode($calls).')');

mkdir($postfix);
$sb->reset();
list($rc, $out, $err) = runPhp($dc, array('--timezone=UTC'));
ok($rc === 0 && @file_get_contents("$postfix/localtime") === 'TZif-utc',
    'dateconfig --timezone=UTC: postfix chroot localtime refreshed when the chroot exists');

$sb->reset();
list($rc, $out, $err) = runPhp($dc, array('--datetime', '2026-03-04 05:06:07'));
$calls = $sb->calls();
ok($rc === 0, "dateconfig --datetime: exit 0 ($err)");
ok($calls === array(
        array('timedatectl', 'show', '-p', 'NTP', '--value'),
        array('timedatectl', 'set-ntp', 'false'),
        array('timedatectl', 'set-time', '2026-03-04 05:06:07')),
    'dateconfig --datetime: records the NTP state, set-ntp false then set-time');

/* set-time falla: vuelve el estado previo de NTP (en la ejecución en vivo chronyd quedó
 * deshabilitado). El stub imprime $NTP_STATE para "show" y hace fallar set-time. */
$tdStub = "$sb->dir/bin/timedatectl";
$tdOrig = file_get_contents($tdStub);
file_put_contents($tdStub, "#!/bin/bash\n".
    "{ printf '%s' timedatectl; for a in \"\$@\"; do printf '\\0%s' \"\$a\"; done; printf '\\n'; } >> ".escapeshellarg($sb->log)."\n".
    "case \"\$1\" in show) printf '%s\\n' \"\$NTP_STATE\" ;; set-time) exit 1 ;; esac\nexit 0\n");
foreach (array('yes' => TRUE, 'no' => FALSE, '' => TRUE) as $state => $restore) {
    $sb->reset();
    putenv("NTP_STATE=$state");
    list($rc, $out, $err) = runPhp($dc, array('--datetime', '2026-03-04 05:06:07'));
    $calls = $sb->calls();
    // NTP ya "no": no se llama a set-ntp false (deshabilitaría un
    // chronyd habilitado pero que no se está ejecutando), por lo que no hace falta restaurar nada
    $expected = array(array('timedatectl', 'show', '-p', 'NTP', '--value'));
    if ($restore) $expected[] = array('timedatectl', 'set-ntp', 'false');
    $expected[] = array('timedatectl', 'set-time', '2026-03-04 05:06:07');
    if ($restore) $expected[] = array('timedatectl', 'set-ntp', 'true');
    ok($rc !== 0 && $calls === $expected && noPhpMessages($err),
        'dateconfig --datetime: set-time failure with NTP '.json_encode($state)
        .($restore ? ' turns NTP back on' : ' leaves NTP off').' and exits non-zero ('.json_encode($calls).')');
}
putenv('NTP_STATE');
file_put_contents($tdStub, $tdOrig);

foreach (array(
        array('--datetime', '2026-02-30 10:00:00'),
        array('--datetime', '2026-03-04 05:06:07; id'),
        array('--datetime', "2026-03-04 05:06:07\n"),
        array('--timezone', '../../../etc/passwd'),
        array('--timezone', 'America/Guayaquil;id'),
        array('--timezone', '-h'),
        array('--timezone', 'Nope/Zone'),
        array('--timezone', 'Evil'),
        array('--timezone', 'America'),
        array('--bogus'),
        array(),
    ) as $args) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($dc, $args);
    ok($rc !== 0 && $sb->calls() === array(), 'dateconfig rejects '.json_encode($args).' without running anything');
}

$sb->reset();
$sb->stubExit('timedatectl', 1);
list($rc, $out, $err) = runPhp($dc, array('--timezone', 'UTC'));
ok($rc !== 0, 'dateconfig: timedatectl failure is reported');
@unlink("$sb->dir/bin/timedatectl.rc");

/* ------------------------------------------------------------------ */
/* rchkconfig                                                          */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('rchkconfig');
$rkStub = array('/usr/bin/systemctl' => $sb->stub('systemctl'));
$rk = $sb->helper("$PRIV/rchkconfig", $rkStub + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13')));
$rkEl = $sb->helper("$PRIV/rchkconfig", $rkStub + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'el10', array(),
    'platform-el10.php')), 'rchkconfig-el10');
// un archivo de datos que no existe: toda entrada rechazada debe seguir rechazándose antes de leer la capa
$rkBroken = $sb->helper("$PRIV/rchkconfig", $rkStub + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13',
    array(), 'platform-broken.php')), 'rchkconfig-broken');
file_put_contents("$sb->dir/platform-broken.php", str_replace(tp_conf('debian13'), "$sb->dir/missing.conf",
    file_get_contents("$sb->dir/platform-broken.php")));
// nombres web (entrada sin cambios) -> unidades de Debian de la capa
foreach (array(
        array(array('--level', '3', 'asterisk', 'on'), array('systemctl', 'enable', 'asterisk.service')),
        array(array('--level', '3', 'mysqld', 'off'), array('systemctl', 'disable', 'mariadb.service')),
        array(array('enable', 'mariadb'), array('systemctl', 'enable', 'mariadb.service')),
        array(array('enable', 'httpd'), array('systemctl', 'enable', 'apache2.service')),
        array(array('--level', '3', 'apache2', 'on'), array('systemctl', 'enable', 'apache2.service')),
        array(array('disable', 'postfix'), array('systemctl', 'disable', 'postfix.service')),
        array(array('enable', 'prosody'), array('systemctl', 'enable', 'prosody.service')),
        array(array('is-enabled', 'openfire'), array('systemctl', 'is-enabled', 'openfire.service')),
        array(array('is-enabled', 'hylafax'), array('systemctl', 'is-enabled', 'hylafax.service')),
        array(array('is-enabled', 'tlaniadialer'), array('systemctl', 'is-enabled', 'tlaniadialer.service')),
    ) as $t) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($rk, $t[0]);
    ok($rc === 0 && $sb->calls() === array($t[1]) && noPhpMessages($err),
        'rchkconfig (Debian) '.implode(' ', $t[0]).' -> '.implode(' ', $t[1]));
}
// Fixture de EL10: la asignación anterior, sin cambios
foreach (array(
        array(array('--level', '3', 'asterisk', 'on'), array('systemctl', 'enable', 'asterisk.service')),
        array(array('--level', '3', 'mysqld', 'off'), array('systemctl', 'disable', 'mariadb.service')),
        array(array('enable', 'httpd'), array('systemctl', 'enable', 'httpd.service')),
        array(array('is-enabled', 'tlaniadialer'), array('systemctl', 'is-enabled', 'tlaniadialer.service')),
    ) as $t) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($rkEl, $t[0]);
    ok($rc === 0 && $sb->calls() === array($t[1]) && noPhpMessages($err),
        'rchkconfig (EL10 data) '.implode(' ', $t[0]).' -> '.implode(' ', $t[1]));
}
foreach (array(
        array('enable', 'sshd'), array('enable', 'ssh'), array('--level', '9', 'asterisk', 'on'),
        array('--level', '3', 'asterisk', 'maybe'), array('mask', 'asterisk'), array('enable', '--now'),
        array('enable', 'apache2.service'), array('enable', 'httpd', 'x'), array('enable', 'tlania-firewall'), array(),
    ) as $args) {
    foreach (array('Debian' => $rk, 'broken layer' => $rkBroken) as $what => $script) {
        $sb->reset();
        list($rc, $out, $err) = runPhp($script, $args);
        ok($rc !== 0 && $sb->calls() === array() && strpos($err, 'platform') === FALSE,
            "rchkconfig ($what) rejects ".json_encode($args).' before reading the layer');
    }
}
$sb->reset();
list($rc, $out, $err) = runPhp($rkBroken, array('enable', 'httpd'));
ok($rc !== 0 && $sb->calls() === array() && noPhpMessages($err) && strpos($err, 'unit.apache') !== FALSE,
    'rchkconfig: an unreadable platform layer fails naming the key, runs nothing ('.trim($err).')');

/* ------------------------------------------------------------------ */
/* tlania_apt (reemplaza a ryum)                                   */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('tlania_apt');
/* stub de apt-get: registra argv más DEBIAN_FRONTEND; el estado de salida de "update", de una simulación
 * (que imprime sim.out) y de cualquier otra cosa se lee de update.rc, sim.rc, apt.rc (el auxiliar
 * da a apt-get su propio entorno, por lo que el stub no puede leer el de la prueba) */
file_put_contents("$sb->dir/bin/apt-get", "#!/bin/bash\n".
    "{ printf '%s' apt-get; printf '\\0FRONTEND=%s' \"\$DEBIAN_FRONTEND\"; for a in \"\$@\"; do printf '\\0%s' \"\$a\"; done; printf '\\n'; } >> ".escapeshellarg($sb->log)."\n".
    "for a in \"\$@\"; do case \"\$a\" in update) echo 'Hit:1 http://example tlania-13-testing InRelease'; exit \$(cat ".escapeshellarg("$sb->dir/update.rc")." 2>/dev/null || echo 0) ;; -s) cat ".escapeshellarg("$sb->dir/sim.out")." 2>/dev/null; exit \$(cat ".escapeshellarg("$sb->dir/sim.rc")." 2>/dev/null || echo 0) ;; esac; done\n".
    "exit \$(cat ".escapeshellarg("$sb->dir/apt.rc")." 2>/dev/null || echo 0)\n");
chmod("$sb->dir/bin/apt-get", 0755);
$sb->stub('dpkg-query');
$aptMap = array('bin.pkg_manager' => "$sb->dir/bin/apt-get", 'bin.pkg_query' => "$sb->dir/bin/dpkg-query");
$ta = $sb->helper("$PRIV/tlania_apt", array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13', $aptMap)));
$aptGet = array('apt-get', 'FRONTEND=noninteractive', '-q', '-o', 'DPkg::Lock::Timeout=120', '-y',
    '-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold');
$aptSim = array('apt-get', 'FRONTEND=noninteractive', '-q', '-o', 'DPkg::Lock::Timeout=120', '-s', 'upgrade', '--with-new-pkgs');
$dpkgList = array('dpkg-query', '-W', '-f', '${Package} ${Version} ${db:Status-Status}\n', '--');
foreach (array(
        array(array('install', 'tlania-pbx'), array(array_merge($aptGet, array('install', '--', 'tlania-pbx')))),
        array(array('upgrade', 'tlaniapbx'), array(array_merge($aptGet, array('install', '--only-upgrade', '--', 'tlaniapbx')))),
        array(array('upgrade', 'tlania-email-admin'), array(array_merge($aptGet, array('install', '--only-upgrade', '--', 'tlania-email-admin')))),
        array(array('list'), array(array_merge($dpkgList, array('tlania*')))),
        array(array('list', 'tlania-pbx'), array(array_merge($dpkgList, array('tlania-pbx')))),
    ) as $t) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($ta, $t[0]);
    ok($rc === 0 && $sb->calls() === $t[1] && noPhpMessages($err),
        'tlania_apt '.implode(' ', $t[0]).' -> '.json_encode($sb->calls()));
}
// check-update: apt-get update y después una actualización simulada cuyas líneas Inst se restringen a tlania*
$checkCalls = array(array('apt-get', 'FRONTEND=noninteractive', '-q', '-o', 'DPkg::Lock::Timeout=120', 'update'), $aptSim);
file_put_contents("$sb->dir/sim.out", "Reading package lists...\nInst libfoo1 [1.0-1] (1.0-2 Debian:13.2/stable [amd64])\nConf libfoo1 (1.0-2 Debian:13.2/stable [amd64])\n");
$sb->reset();
list($rc, $out, $err) = runPhp($ta, array('check-update'));
ok($rc === 0 && $out === '' && $sb->calls() === $checkCalls && noPhpMessages($err),
    'tlania_apt check-update: only non-Tlania upgrades -> exit 0, nothing listed ('.json_encode(array($rc, $out, $sb->calls())).')');
file_put_contents("$sb->dir/sim.out", "Inst libfoo1 [1.0-1] (1.0-2 Debian:13.2/stable [amd64])\n"
    ."Inst tlania-pbx [5.0.0-1] (5.0.0-2 Tlania:tlania-13-testing [all])\nInst tlaniapbx [2.11.0-1] (2.11.0-3 Tlania:tlania-13-testing [all])\n"
    ."Conf tlania-pbx (5.0.0-2 Tlania:tlania-13-testing [all])\n");
$sb->reset();
list($rc, $out, $err) = runPhp($ta, array('check-update'));
ok($rc === 100 && $out === "tlania-pbx 5.0.0-1 5.0.0-2\ntlaniapbx 2.11.0-1 2.11.0-3\n" && $sb->calls() === $checkCalls,
    'tlania_apt check-update: Tlania upgrades listed, exit 100 computed by the helper ('.json_encode(array($rc, $out)).')');
foreach (array('update.rc' => 'apt-get update', 'sim.rc' => 'the simulated upgrade') as $rcFile => $what) {
    file_put_contents("$sb->dir/$rcFile", "100");
    $sb->reset();
    list($rc, $out, $err) = runPhp($ta, array('check-update'));
    ok($rc === 1 && $out === '' && strpos($err, 'ERR:') !== FALSE,
        "tlania_apt check-update: apt-get exit 100 from $what is an error (exit 1), never 'updates available'");
    unlink("$sb->dir/$rcFile");
}
file_put_contents("$sb->dir/apt.rc", "100");
$sb->reset();
list($rc, $out, $err) = runPhp($ta, array('install', 'tlania-pbx'));
ok($rc === 100, 'tlania_apt install: the apt-get exit status is passed through');
unlink("$sb->dir/apt.rc");
foreach (array(
        array('install', 'vim'), array('install', 'tlania-pbx=5.0.0-1'), array('install', '-tlania'),
        array('install', '--allow-unauthenticated'), array('install', 'tlania-pbx.deb'), array('install', 'tlania/pbx'),
        array('install', './tlania-pbx_5.0.0-1_all.deb'), array('install', 'TlaniaPBX'), array('install', 'tlania*'),
        array('install', 'tlania pbx'), array('install', "tlania-pbx\n"), array('install', 'tlania-pbx', 'vim'),
        array('install'), array('update', 'tlania-pbx'), array('remove', 'tlania-pbx'), array('reinstall', 'tlania-pbx'),
        array('upgrade'), array('check-update', 'x'), array('list', 'tlania-pbx', 'x'), array('list', 'vim'),
        array('list', 'tlania*'), array(),
        // apt 3.0 lee un '-' final como "remove", un '+' final como "install" y los nombres con
        // '.', '+', '?', '*' como patrones: 'apt-get install -- less-' elimina less (medido)
        array('install', 'tlania-framework-'), array('upgrade', 'tlaniapbx-'), array('install', 'tlaniapbx+'),
        array('install', 'tlania.'), array('install', 'tlania-pbx.'), array('install', 'tlania--pbx'),
        array('install', 'tlania-'), array('list', 'tlania-framework-'),
    ) as $args) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($ta, $args);
    ok($rc !== 0 && $sb->calls() === array() && noPhpMessages($err), 'tlania_apt rejects '.json_encode($args).' without running anything');
}
ok(!file_exists("$PRIV/ryum") && !file_exists("$PRIV/repoconfig"), 'ryum and repoconfig (dnf, /etc/yum.repos.d) are gone');

/* ------------------------------------------------------------------ */
/* betachannel (campo Enabled: deb822 del bloque apt.testing_suite)       */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('betachannel');
$sources = "$sb->dir/sources.list.d/tlania.sources";
mkdir(dirname($sources));
$suite = tp_value('debian13', 'apt.testing_suite');
$bc = $sb->helper("$PRIV/betachannel", array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13',
    array('file.apt_sources' => $sources))));
$stable = "# Tlania repositories\nTypes: deb\nURIs: https://repo.example/tlania\nSuites: tlania-13\nComponents: main\n"
    ."Signed-By: /usr/share/keyrings/tlania-archive-keyring.gpg\nEnabled: no\n";
$testingOff = "Types: deb\r\nURIs: https://repo.example/tlania\r\nSuites: $suite\r\nComponents: main\r\nEnabled: no\r\n"
    ."Signed-By: /usr/share/keyrings/tlania-archive-keyring.gpg\r\n";
$file = $stable."\n".$testingOff;
file_put_contents($sources, $file);
chmod($sources, 0640);
$other = "$sb->dir/sources.list.d/debian.sources";
file_put_contents($other, "Types: deb\nURIs: http://deb.debian.org/debian\nSuites: trixie\nComponents: main\n");
list($rc, $out, $err) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "disabled\n" && noPhpMessages($err), 'betachannel --status: Enabled: no reads as disabled');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
$after = file_get_contents($sources);
ok($rc === 0 && $out === '' && noPhpMessages($err)
    && $after === $stable."\n".str_replace("Enabled: no\r\n", "Enabled: yes\r\n", $testingOff),
    "betachannel --enable: only the Enabled: field of the $suite stanza changes ($err)");
ok((fileperms($sources) & 0777) === 0640, 'betachannel: file mode kept by the atomic replace');
ok(count(glob("$sb->dir/sources.list.d/*")) === 2 && $sb->calls() === array(), 'betachannel: no temporary file left, no program run');
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "enabled\n", 'betachannel --status: enabled');
$ino = fileinode($sources);
list($rc, $out) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === $after && fileinode($sources) === $ino,
    'betachannel --enable again: idempotent, file not rewritten');
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $file, 'betachannel --disable: back to the original bytes');
list($rc) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $file, 'betachannel --disable again: idempotent');
ok(file_get_contents($other) === "Types: deb\nURIs: http://deb.debian.org/debian\nSuites: trixie\nComponents: main\n",
    'betachannel: foreign sources file untouched');
// un bloque sin Enabled: está habilitado (valor predeterminado de deb822); --disable agrega el campo solo a ese bloque
$noField = $stable."\nTypes: deb\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\n";
file_put_contents($sources, $noField);
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "enabled\n", 'betachannel --status: stanza without Enabled: is enabled');
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $noField."Enabled: no\n", "betachannel --disable: Enabled: no added to the stanza ($err)");
// missing stanza / missing file: --disable already holds, --enable fails, --status disabled
foreach (array('stanza' => $stable, 'file' => NULL) as $what => $content) {
    if (is_null($content)) unlink($sources); else file_put_contents($sources, $content);
    list($rc, $out) = runPhp($bc, array('--status'));
    ok($rc === 0 && $out === "disabled\n", "betachannel --status: missing $what reads as disabled");
    list($rc, $out, $err) = runPhp($bc, array('--disable'));
    ok($rc === 0 && (is_null($content) ? !file_exists($sources) : file_get_contents($sources) === $content),
        "betachannel --disable: missing $what is already disabled, nothing written");
    list($rc, $out, $err) = runPhp($bc, array('--enable'));
    ok($rc !== 0 && strpos($err, "The Tlania beta repository ($suite) is not configured on this system") !== FALSE
        && (is_null($content) ? !file_exists($sources) : file_get_contents($sources) === $content),
        "betachannel --enable: missing $what is reported ($err)");
}
// archivo mal formado: se rechaza, nunca se reescribe
foreach (array("Types: deb\nthis line has no colon\nSuites: $suite\nEnabled: no\n", "Types: deb\nSuites: $suite\nEnabled: no\nEnabled: yes\n") as $bad) {
    file_put_contents($sources, $bad);
    foreach (array('--enable', '--disable') as $action) {
        list($rc, $out, $err) = runPhp($bc, array($action));
        ok($rc !== 0 && file_get_contents($sources) === $bad && strpos($err, 'malformed') !== FALSE,
            "betachannel $action: malformed file refused and left alone (".json_encode($bad).')');
    }
    list($rc, $out) = runPhp($bc, array('--status'));
    ok($rc === 0 && $out === "disabled\n", 'betachannel --status: malformed file reads as disabled');
}
// un enlace simbólico en lugar del archivo no se sigue
file_put_contents("$sb->dir/target", $testingOff);
unlink($sources);
symlink("$sb->dir/target", $sources);
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc !== 0 && is_link($sources) && file_get_contents("$sb->dir/target") === $testingOff, 'betachannel: refuses a symlinked sources file');
unlink($sources);
$sb->reset();
foreach (array(array(), array('--enable', '--disable'), array('--bogus')) as $args) {
    list($rc, $out, $err) = runPhp($bc, $args);
    ok($rc !== 0 && $out === '' && strpos($err, 'No action specified') !== FALSE, 'betachannel rejects '.json_encode($args));
}

// El tlania.sources distribuido (tlania-release) como fixture; su bloque deb-src
// de la suite de pruebas permanece idéntico byte a byte, solo cambia el bloque binario (Types: deb)
$shipped = file_get_contents(__DIR__.'/fixtures/tlania.sources');
$shippedOff = preg_replace('/(Suites: '.preg_quote($suite, '/').'\n(?:[^\n]+\n)*?)Enabled: yes\n/', '${1}Enabled: no'."\n", $shipped, 1);
ok(substr_count($shipped, "Suites: $suite\n") === 2 && $shippedOff !== $shipped
    && substr_count($shippedOff, "Enabled: no\n") === substr_count($shipped, "Enabled: no\n") + 1,
    'fixture: the shipped tlania.sources has a deb and a deb-src stanza of the testing suite');
file_put_contents($sources, $shipped);
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "enabled\n", 'betachannel --status: shipped file reads as enabled');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === $shipped, "betachannel --enable on the shipped file: nothing changes, deb-src stays disabled ($err)");
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $shippedOff, "betachannel --disable on the shipped file: only the binary stanza changes ($err)");
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "disabled\n", 'betachannel --status: shipped file after --disable');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === $shipped, "betachannel --disable then --enable: the shipped bytes again ($err)");
// un bloque solo de fuentes de la suite de pruebas por sí solo no es el canal
$srcOnly = "Types: deb-src\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\nEnabled: no\n";
file_put_contents($sources, $srcOnly);
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc !== 0 && file_get_contents($sources) === $srcOnly && strpos($err, 'not configured') !== FALSE,
    'betachannel --enable: a deb-src-only stanza is not the channel and is left alone');
// "Types: deb deb-src" incluye el tipo binario: es el canal
$both = "Types: deb deb-src\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\nEnabled: no\n";
file_put_contents($sources, $both);
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === str_replace('Enabled: no', 'Enabled: yes', $both),
    "betachannel --enable: a 'Types: deb deb-src' stanza is the channel ($err)");

// "Enabled:" leído como lo lee apt 3.0.4 (StringToBool: strtol base 0 sobre el
// valor completo, su entero en {0,1}; si no, no/false/without/off/disable son falsos, cualquier otra cosa verdadera),
// cada escritura medida con apt-get update --print-uris en debian:13
// un "valor|lectura de apt" por línea (una tabla, no literales de PHP: '0x0' debe seguir siendo una cadena)
$aptTable = <<<'EOT'
yes|true
no|false
true|true
false|false
1|true
0|false
on|true
off|false
with|true
without|false
enable|true
disable|false
YES|true
No|false
Off|false
DISABLE|false
Without|false
00|false
0x0|false
0X0|false
-0|false
+0|false
000000|false
0b0|false
0x00000000000000000000|false
4294967296|false
0x100000000|false
-4294967296|false
-9223372036854775808|false
-99999999999999999999|false
+1|true
2|true
-1|true
01|true
0x1|true
010|true
4294967297|true
-4294967295|true
0x100000001|true
9223372036854775807|true
9223372036854775808|true
99999999999999999999|true
18446744073709551616|true
08|true
0x|true
0xg|true
0o0|true
+-0|true
1e0|true
0 0|true
foo|true
|true
EOT;
$aptBool = array();
foreach (explode("\n", $aptTable) as $row) {
    list($v, $b) = explode('|', $row);
    $aptBool[] = array($v, $b === 'true');
}
foreach ($aptBool as $row) {
    list($v, $bApt) = $row;
    $text = "Types: deb\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\nEnabled: $v\n";
    file_put_contents($sources, $text);
    list($rc, $out) = runPhp($bc, array('--status'));
    $okStatus = ($rc === 0 && $out === ($bApt ? "enabled\n" : "disabled\n"));
    list($rc1, , $err1) = runPhp($bc, array($bApt ? '--enable' : '--disable'));
    $okSame = ($rc1 === 0 && file_get_contents($sources) === $text);
    list($rc2, , $err2) = runPhp($bc, array($bApt ? '--disable' : '--enable'));
    $okFlip = ($rc2 === 0 && file_get_contents($sources) === str_replace("Enabled: $v\n", 'Enabled: '.($bApt ? 'no' : 'yes')."\n", $text));
    ok($okStatus && $okSame && $okFlip, "betachannel: 'Enabled: $v' is ".($bApt ? 'true' : 'false')
        ." as in apt (status ".trim($out).", same-state action leaves the bytes, the other one writes ".($bApt ? 'no' : 'yes').") $err1$err2");
}

// un "Enabled:" plegado (línea de continuación) está mal formado: se rechaza, sin tocarlo
foreach (array("Enabled:\n yes\n", "Enabled: no\n yes\n", "Enabled: yes\n\tno\n") as $folded) {
    $text = "Types: deb\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\n$folded";
    file_put_contents($sources, $text);
    foreach (array('--enable', '--disable') as $action) {
        list($rc, $out, $err) = runPhp($bc, array($action));
        ok($rc !== 0 && file_get_contents($sources) === $text && strpos($err, 'malformed') !== FALSE && strpos($err, 'Enabled') !== FALSE,
            "betachannel $action: folded Enabled: refused, file untouched (".json_encode($folded).")");
    }
}
// otros campos todavía pueden estar plegados (deb822): un Components: plegado se acepta
$foldedOk = "Types: deb\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main\n contrib\nEnabled: no\n";
file_put_contents($sources, $foldedOk);
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === str_replace('Enabled: no', 'Enabled: yes', $foldedOk),
    "betachannel --enable: a folded Components: field is still accepted ($err)");

// una lista Suites: que contiene la suite de pruebas cuenta; un bloque que además
// incluye otra suite (la estable) nunca se conmuta, pues eso la conmutaría también
$multi = "Types: deb\nURIs: https://repo.example/tlania\nSuites: tlania-13 $suite\nComponents: main\nEnabled: no\n";
file_put_contents($sources, $multi);
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "disabled\n", 'betachannel --status: a multi-suite stanza with the testing suite is the channel');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc !== 0 && file_get_contents($sources) === $multi && strpos($err, 'tlania-13') !== FALSE && strpos($err, 'not configured') === FALSE,
    "betachannel --enable: refuses to toggle a stanza that also carries tlania-13 ($err)");
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $multi, 'betachannel --disable: a multi-suite stanza already disabled needs no change');
$multiOn = str_replace('Enabled: no', 'Enabled: yes', $multi);
file_put_contents($sources, $multiOn);
list($rc, $out) = runPhp($bc, array('--status'));
ok($rc === 0 && $out === "enabled\n", 'betachannel --status: an enabled multi-suite stanza reads as enabled');
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc !== 0 && file_get_contents($sources) === $multiOn, "betachannel --disable: refuses a multi-suite stanza ($err)");
// una lista Suites: plegada en dos líneas se lee completa
$foldedSuites = "Types: deb\nURIs: https://repo.example/tlania\nSuites:\n $suite\nComponents: main\nEnabled: no\n";
file_put_contents($sources, $foldedSuites);
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === str_replace('Enabled: no', 'Enabled: yes', $foldedSuites),
    "betachannel --enable: a folded Suites: field is read whole ($err)");
// los fines de línea se conservan: CRLF sigue siendo CRLF y no se agrega un salto final cuando el archivo no lo tiene
$crlfNoEol = "Types: deb\r\nURIs: https://repo.example/tlania\r\nSuites: $suite\r\nComponents: main";
file_put_contents($sources, $crlfNoEol);
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $crlfNoEol."\r\nEnabled: no",
    'betachannel --disable: CRLF file without a final newline gets "\r\nEnabled: no", no bare LF, no final newline ('
    .json_encode(file_get_contents($sources)).')');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && file_get_contents($sources) === $crlfNoEol."\r\nEnabled: yes", 'betachannel --enable: the same file keeps CRLF and no final newline');
$lfNoEol = "Types: deb\nURIs: https://repo.example/tlania\nSuites: $suite\nComponents: main";
file_put_contents($sources, $lfNoEol);
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $lfNoEol."\nEnabled: no", 'betachannel --disable: LF file without a final newline gets "\nEnabled: no"');
$crlfEol = "Types: deb\r\nURIs: https://repo.example/tlania\r\nSuites: $suite\r\nComponents: main\r\n";
file_put_contents($sources, $crlfEol);
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && file_get_contents($sources) === $crlfEol."Enabled: no\r\n", 'betachannel --disable: CRLF file with a final newline gets "Enabled: no\r\n"');
unlink($sources);

/* ------------------------------------------------------------------ */
/* módulos (solo funciones; la GUI se cubre con la ejecución en vivo)        */
/* ------------------------------------------------------------------ */
$stubLibs = "$SCRATCH/libs-stub";
mkdir("$stubLibs/libs", 0700, TRUE);
foreach (array('misc.lib.php', 'paloSantoForm.class.php', 'paloSantoGrid.class.php', 'paloSantoDB.class.php', 'paloSantoJSON.class.php') as $f) {
    file_put_contents("$stubLibs/libs/$f", "<?php\n");
}
set_include_path($stubLibs.PATH_SEPARATOR.get_include_path());

// Los módulos definen funciones con los mismos nombres (_moduleContent, getAction,
// createFieldForm): cargar cada uno en su propio proceso PHP
function runModuleCheck($code)
{
    global $SCRATCH, $stubLibs, $REPO;
    $f = "$SCRATCH/check-".bin2hex(random_bytes(4)).'.php';
    file_put_contents($f, "<?php\nset_include_path(".var_export($stubLibs, TRUE).");\n".
        "\$REPO = ".var_export($REPO, TRUE).";\nfunction _tr(\$s) { return \$s; }\n".$code);
    return runPhp($f, array());
}

list($rc, $out, $err) = runModuleCheck(<<<'PHP'
require "$REPO/modules/time_config/index.php";
$tab = tempnam(sys_get_temp_dir(), 'zt');
file_put_contents($tab, "# comment\nEC\t-0210-07950\tAmerica/Guayaquil\nUS\t+404251-0740023\tAmerica/New_York\tEastern \"quoted\\\" note\nAQ\t-7750+16636\tAntarctica/McMurdo\n");
$z = time_config_zone_list($tab);
unlink($tab);
echo json_encode($z), "\n";
echo time_config_js_datetime(mktime(5, 6, 7, 3, 4, 2026)), "\n";
echo json_encode(array(time_config_time_requested(array('configurar_hora' => '1')),
    time_config_time_requested(array('configurar_hora' => '0')), time_config_time_requested(array()))), "\n";
PHP);
$lines = explode("\n", $out);
ok($rc === 0 && noPhpMessages($err), "time_config: functions load clean under E_ALL ($err)");
ok(($lines[0] ?? '') === '["America\/Guayaquil","America\/New_York","Antarctica\/McMurdo","UTC"]',
    'time_config: zone.tab list sorted, comments skipped, UTC selectable (not in zone.tab)');
ok(($lines[1] ?? '') === '2026,2,04,05,06,07', 'time_config: JS Date() arguments without strftime (month 0-based)');
ok(($lines[2] ?? '') === '[true,false,false]', 'time_config: the time is only set when the user changed it');

list($rc, $out, $err) = runModuleCheck(<<<'PHP'
require "$REPO/modules/shutdown/index.php";
echo json_encode(array(shutdown_command('1'), shutdown_command('2'), shutdown_command('3; id'))), "\n";
PHP);
ok($rc === 0 && noPhpMessages($err)
    && trim($out) === '[["\/usr\/bin\/sudo","-n","\/sbin\/shutdown","-h","+1"],["\/usr\/bin\/sudo","-n","\/sbin\/shutdown","-r","+1"],null]',
    "shutdown: halt/reboot argv through the sudoers /sbin/shutdown entry, invalid mode rejected ($out$err)");

list($rc, $out, $err) = runModuleCheck(<<<'PHP'
require "$REPO/modules/currency/libs/paloSantoCurrency.class.php";
class FakeDB {
    public $errMsg = '';
    public $queries = array();
    public $rows = FALSE;
    function fetchTable($q, $c = FALSE, $p = NULL) { $this->queries[] = array($q, $p); return $this->rows; }
    function genQuery($q, $p = NULL) { $this->queries[] = array($q, $p); return TRUE; }
}
$db = new FakeDB();
$c = new paloSantoCurrency($db);
$c->SaveOrUpdateCurrency("x'); DROP TABLE settings; --");
$db->rows = array(array('key' => 'currency', 'value' => '$'));
$c->SaveOrUpdateCurrency('€');
echo json_encode($db->queries), "\n";
PHP);
ok($rc === 0 && noPhpMessages($err) && strpos($out, 'DROP TABLE') !== FALSE
    && !preg_match('/"(INSERT|UPDATE)[^"]*DROP/', $out) && strpos($out, '["\u20ac"]') !== FALSE,
    "currency: value passed as a bound parameter ($out$err)");

list($rc, $out, $err) = runModuleCheck(<<<'PHP'
require "$REPO/modules/applet_admin/index.php";
echo json_encode(array(applet_admin_selected_ids(array()),
    applet_admin_selected_ids(array('chkdau_3' => 'on', 'save_new' => 'Save', 'chkdau_7' => 'on', 'chkdau_x' => 'on')))), "\n";
PHP);
ok($rc === 0 && noPhpMessages($err) && trim($out) === '[[],["3","7"]]',
    "applet_admin: selected applet ids, empty when none ($out$err)");

echo "----\n";
if ($fails > 0) {
    echo "$fails check(s) failed\n";
    exit(1);
}
echo "all checks passed\n";
