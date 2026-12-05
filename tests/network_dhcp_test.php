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
 * Pruebas del port a EL10 de red/DHCP del módulo system:
 *  - setup/usr/share/tlania/privileged/netconfig   (nmcli/hostnamectl)
 *  - setup/usr/share/tlania/privileged/dhcpconfig  (Kea DHCPv4)
 *  - setup/paloSantoNetwork.class.php                (lectores de ip -j / nmcli)
 *  - modules/dhcp_clientlist: analizador del CSV de concesiones
 *  - modules/ping: constructor de comandos
 *
 * Los comandos externos se reemplazan por un stub que registra su argv (JSON, una
 * llamada por línea) y responde desde un mapa de fixtures indexado por el argv unido.
 * Ejecutar: php tests/network_dhcp_test.php   (código de salida 1 ante cualquier fallo)
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');
set_error_handler(function ($no, $str, $file, $line) {
    if (!(error_reporting() & $no)) return FALSE;   // silenciado con @
    throw new ErrorException($str, 0, $no, $file, $line);
});

$ROOT = dirname(__DIR__);
$failures = 0;
$passes = 0;
// Capa de plataforma del checkout hermano ../tlania-config_helpers: datos de Debian 13
require_once __DIR__.'/platform_fixture.php';
tp_load('debian13');

function check($cond, $name)
{
    global $failures, $passes;
    if ($cond) { $passes++; echo "PASS: $name\n"; }
    else { $failures++; echo "FAIL: $name\n"; }
}

function rrmdir($d)
{
    if (!is_dir($d)) return;
    foreach (scandir($d) as $f) {
        if ($f == '.' || $f == '..') continue;
        $p = "$d/$f";
        (is_dir($p) && !is_link($p)) ? rrmdir($p) : unlink($p);
    }
    rmdir($d);
}

// ---------------------------------------------------------------- stub setup
$tmp = rtrim(sys_get_temp_dir(), '/').'/tlania-netdhcp-test-'.getmypid();
@mkdir($tmp, 0700, TRUE);
$bin = "$tmp/bin";
@mkdir($bin, 0700);
$stub = <<<'STUB'
<?php
$args = array_slice($argv, 1);   // drop stub.php; $args[0] is the stubbed program
$args[0] = basename($args[0]);
file_put_contents(getenv('STUB_LOG'), json_encode($args)."\n", FILE_APPEND);
$fx = json_decode((string)@file_get_contents(getenv('STUB_FIXTURES')), TRUE);
$key = implode(' ', $args);
if (is_array($fx) && isset($fx[$key])) {
    $r = $fx[$key];
    if (is_string($r)) $r = array('out' => $r);
    if (isset($r['out'])) echo $r['out'];
    if (isset($r['err'])) fwrite(STDERR, $r['err']);
    exit(isset($r['rc']) ? (int)$r['rc'] : 0);
}
exit(0);
STUB;
file_put_contents("$tmp/stub.php", $stub);
foreach (array('nmcli', 'ip', 'hostnamectl', 'systemctl', 'kea-dhcp4', 'tlania-helper', 'restorecon') as $c) {
    file_put_contents("$bin/$c", "#!/bin/sh\nexec ".escapeshellarg(PHP_BINARY).' '.escapeshellarg("$tmp/stub.php")." \"\$0\" \"\$@\"\n");
    chmod("$bin/$c", 0755);
}
// setpriv registra su argv y luego ejecuta el comando que sigue a «--» (como el real)
file_put_contents("$bin/setpriv", "#!/bin/sh\n".escapeshellarg(PHP_BINARY).' '.escapeshellarg("$tmp/stub.php")." \"\$0\" \"\$@\" || exit \$?\n".
    "while [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
chmod("$bin/setpriv", 0755);
putenv("STUB_LOG=$tmp/calls.log");
putenv("STUB_FIXTURES=$tmp/fixtures.json");

function fixtures(array $fx)
{
    global $tmp;
    file_put_contents("$tmp/fixtures.json", json_encode($fx));
    @unlink("$tmp/calls.log");
}
function calls()
{
    global $tmp;
    $r = array();
    if (!file_exists("$tmp/calls.log")) return $r;
    foreach (file("$tmp/calls.log") as $l) $r[] = json_decode($l, TRUE);
    return $r;
}
function called(array $argv)
{
    return in_array($argv, calls(), TRUE);
}
function load_helper($path)
{
    // Los helpers empiezan con una línea #!; descartarla al incluirlos.
    ob_start();
    require_once $path;
    ob_end_clean();
}

$IP_LINK = json_encode(array(
    array('ifindex' => 1, 'ifname' => 'lo', 'flags' => array('LOOPBACK', 'UP', 'LOWER_UP'), 'operstate' => 'UNKNOWN', 'link_type' => 'loopback', 'address' => '00:00:00:00:00:00'),
    array('ifindex' => 2, 'ifname' => 'eth0', 'flags' => array('BROADCAST', 'MULTICAST', 'UP', 'LOWER_UP'), 'operstate' => 'UP', 'link_type' => 'ether', 'address' => '52:54:00:12:34:56'),
    array('ifindex' => 3, 'ifname' => 'eth1', 'flags' => array('BROADCAST', 'MULTICAST'), 'operstate' => 'DOWN', 'link_type' => 'ether', 'address' => '52:54:00:ab:cd:ef'),
));
$IP_ADDR = json_encode(array(
    array('ifindex' => 1, 'ifname' => 'lo', 'flags' => array('LOOPBACK', 'UP', 'LOWER_UP'), 'operstate' => 'UNKNOWN', 'link_type' => 'loopback', 'address' => '00:00:00:00:00:00',
        'addr_info' => array(array('family' => 'inet', 'local' => '127.0.0.1', 'prefixlen' => 8, 'label' => 'lo'))),
    array('ifindex' => 2, 'ifname' => 'eth0', 'flags' => array('BROADCAST', 'MULTICAST', 'UP', 'LOWER_UP'), 'operstate' => 'UP', 'link_type' => 'ether', 'address' => '52:54:00:12:34:56',
        'addr_info' => array(
            array('family' => 'inet', 'local' => '192.168.1.10', 'prefixlen' => 24, 'broadcast' => '192.168.1.255', 'label' => 'eth0'),
            array('family' => 'inet', 'local' => '10.0.0.5', 'prefixlen' => 16, 'label' => 'eth0:1'),
            array('family' => 'inet6', 'local' => 'fe80::1', 'prefixlen' => 64))),
    array('ifindex' => 3, 'ifname' => 'eth1', 'flags' => array('BROADCAST', 'MULTICAST'), 'operstate' => 'DOWN', 'link_type' => 'ether', 'address' => '52:54:00:ab:cd:ef',
        'addr_info' => array()),
));
$NM_CONS = "Wired connection 1:11111111-1111-1111-1111-111111111111:802-3-ethernet:eth0\n".
    "eth1:22222222-2222-2222-2222-222222222222:802-3-ethernet:\n".
    "lo:33333333-3333-3333-3333-333333333333:loopback:lo\n";
$U0 = '11111111-1111-1111-1111-111111111111';
$U1 = '22222222-2222-2222-2222-222222222222';
$baseFx = array(
    'ip -j link show' => $IP_LINK,
    'ip -j addr show' => $IP_ADDR,
    'nmcli -t -e yes -f NAME,UUID,TYPE,DEVICE connection show' => $NM_CONS,
    "nmcli -g connection.interface-name connection show uuid $U1" => "eth1\n",
    "nmcli -g connection.interface-name connection show uuid $U0" => "\n",
    "nmcli -g ipv4.method connection show uuid $U0" => "manual\n",
    "nmcli -g ipv4.method connection show uuid $U1" => "auto\n",
    'ip -j route show default' => json_encode(array(array('dst' => 'default', 'gateway' => '192.168.1.1', 'dev' => 'eth0'))),
    'nmcli -t -f IP4.DNS device show eth0' => "IP4.DNS[1]:8.8.8.8\nIP4.DNS[2]:1.1.1.1\n",
);

// ==================================================================== netconfig
echo "--- netconfig\n";
$etc = "$tmp/etc";
@mkdir($etc, 0700);
file_put_contents("$etc/hosts", "127.0.0.1   localhost localhost.localdomain\n::1 localhost6\n");
file_put_contents("$etc/main.cf", "myhostname = old.example.org\n#mydomain = x\ninet_interfaces = all\n");
$GLOBALS['TLANIA_PRIV_PATHS'] = array(
    'nmcli' => "$bin/nmcli", 'ip' => "$bin/ip", 'hostnamectl' => "$bin/hostnamectl",
    'systemctl' => "$bin/systemctl", 'restorecon' => "$bin/restorecon",
    'hosts' => "$etc/hosts", 'postfix_main' => "$etc/main.cf",
    'kea-dhcp4' => "$bin/kea-dhcp4", 'setpriv' => "$bin/setpriv", 'kea_conf' => "$etc/kea-dhcp4.tlania",
    'kea_legacy_conf' => "$etc/kea-dhcp4.conf",
    'kea_lease_dir' => "$tmp/kea", 'network_db' => "$tmp/network.db",
    'legacy_dhcpd' => array("$etc/dhcpd.conf"), 'tlania_conf' => "$etc/tlania.conf",
    'hostname' => "$etc/hostname-proc",
);
$NETCONFIG = "$ROOT/setup/usr/share/tlania/privileged/netconfig";
$DHCPCONFIG = "$ROOT/setup/usr/share/tlania/privileged/dhcpconfig";

try {
    load_helper($NETCONFIG);
    check(function_exists('nc_action_ifconf'), 'netconfig exposes nc_action_ifconf when included (no main run)');
} catch (Throwable $e) {
    check(FALSE, 'netconfig loads: '.$e->getMessage());
}

if (function_exists('nc_action_ifconf')) {
    // Validación de entrada hostil
    $bad = array(
        array(array('--device', 'eth0;reboot')),
        array(array('--device', '-eth0')),
        array(array('--ipaddr', '192.168.1.256')),
        array(array('--ipaddr', '192.168.1.1 ; id')),
        array(array('--netmask', '255.0.255.0')),
        array(array('--host', 'pbx;id.example.com')),
        array(array('--host', 'localhost')),
        array(array('--host', '-x.example.com')),
        array(array('--dns1', '8.8.8.8,9.9.9.9')),
        array(array('--bootproto', 'manual')),
        array(array('--gateway-dev', 'eth0 eth1')),
    );
    foreach ($bad as $b) {
        $errs = nc_validate_options($b);
        check(count($errs) > 0, 'netconfig rejects '.$b[0][0].'='.json_encode($b[0][1]));
    }
    check(count(nc_validate_options(array(array('--host', 'pbx.example.com'), array('--ipaddr', '10.1.2.3'), array('--netmask', '255.255.252.0'), array('--device', 'eth0.100')))) == 0,
        'netconfig accepts valid host/ip/mask/vlan device');

    // Static interface
    fixtures($baseFx);
    $ok = nc_action_ifconf(array('device' => 'eth0', 'bootproto' => 'static', 'ipaddr' => '192.168.1.20', 'netmask' => '255.255.255.0'));
    check($ok === TRUE, 'ifconf static returns TRUE');
    check(called(array('nmcli', 'connection', 'modify', 'uuid', $U0, 'ipv4.method', 'manual', 'ipv4.addresses', '192.168.1.20/24')),
        'ifconf static: nmcli connection modify uuid ipv4.method manual ipv4.addresses ip/prefix');
    check(called(array('nmcli', 'connection', 'up', 'uuid', $U0)), 'ifconf static: nmcli connection up uuid');

    // Interfaz DHCP (perfil enlazado por interface-name, no activo)
    fixtures($baseFx);
    $ok = nc_action_ifconf(array('device' => 'eth1', 'bootproto' => 'dhcp'));
    check($ok === TRUE, 'ifconf dhcp returns TRUE');
    check(called(array('nmcli', 'connection', 'modify', 'uuid', $U1, 'ipv4.method', 'auto', 'ipv4.addresses', '', 'ipv4.gateway', '')),
        'ifconf dhcp: nmcli connection modify ipv4.method auto, clears addresses/gateway');
    check(called(array('nmcli', 'connection', 'up', 'uuid', $U1)), 'ifconf dhcp: connection up');

    // Un dispositivo ausente en `ip -j link show` se rechaza, nmcli nunca modifica
    fixtures($baseFx);
    $ok = nc_action_ifconf(array('device' => 'eth9', 'bootproto' => 'dhcp'));
    $mod = FALSE;
    foreach (calls() as $c) if ($c[0] == 'nmcli' && isset($c[2]) && $c[2] == 'modify') $mod = TRUE;
    check($ok === FALSE && !$mod, 'ifconf refuses unknown device eth9');

    // Dispositivo sin perfil: se crea un perfil
    $fx = $baseFx;
    $fx['nmcli -t -e yes -f NAME,UUID,TYPE,DEVICE connection show'] = "lo:33333333-3333-3333-3333-333333333333:loopback:lo\n";
    $fx['nmcli -t -e yes -f NAME,UUID,TYPE,DEVICE connection show '] = '';
    fixtures($fx);
    nc_action_ifconf(array('device' => 'eth1', 'bootproto' => 'dhcp'));
    check(called(array('nmcli', 'connection', 'add', 'type', 'ethernet', 'ifname', 'eth1', 'con-name', 'eth1')),
        'ifconf creates an ethernet profile when none exists');

    // General configuration
    fixtures($baseFx);
    $ok = nc_action_genconf(array('host' => 'pbx.example.com', 'gateway' => '192.168.1.1',
        'gateway-dev' => 'eth0', 'dns1' => '8.8.8.8', 'dns2' => '1.1.1.1'));
    check($ok === TRUE, 'genconf returns TRUE');
    check(called(array('nmcli', 'connection', 'modify', 'uuid', $U0, 'ipv4.gateway', '192.168.1.1', 'ipv4.dns', '8.8.8.8,1.1.1.1')),
        'genconf: gateway and DNS set on the gateway device profile');
    check(called(array('nmcli', 'connection', 'up', 'uuid', $U0)), 'genconf: profile re-activated');
    check(called(array('hostnamectl', 'set-hostname', 'pbx.example.com')), 'genconf: hostnamectl set-hostname');
    check(called(array('systemctl', 'try-restart', 'postfix.service')), 'genconf: postfix try-restart');
    $h = file_get_contents("$etc/hosts");
    // Debian layout: the FQDN on 127.0.1.1 (so `hostname -f` gives it), never on 127.0.0.1, where it
    // made `hostname -f` answer "localhost".
    check(strpos($h, "127.0.0.1\tlocalhost localhost.localdomain\n") !== FALSE && strpos($h, '::1 localhost6') !== FALSE,
        'genconf: /etc/hosts 127.0.0.1 line without the hostname, others kept');
    check(strpos($h, "127.0.1.1\tpbx.example.com\tpbx\n") !== FALSE && strpos($h, 'pbx.example.com localhost') === FALSE,
        'genconf: /etc/hosts gets the 127.0.1.1 FQDN line');
    $hostsBefore = $h;
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost old.example.org\n127.0.1.1\told.example.org\told\n::1 localhost6\n");
    check(nc_set_hostname('pbx.example.com') === TRUE, 'nc_set_hostname with an existing 127.0.1.1 line returns TRUE');
    $h = file_get_contents("$etc/hosts");
    check($h === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\n::1 localhost6\n",
        'nc_set_hostname: the old 127.0.1.1 line is replaced, not duplicated');
    // Review R1-001: names on the old 127.0.1.1 line that are not the old host name are kept.
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n127.0.1.1\told.example.org\told\tintranet\n");
    check(nc_set_hostname('pbx.example.com') === TRUE, 'nc_set_hostname with extra aliases returns TRUE');
    check(file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\tintranet\n",
        'nc_set_hostname: extra aliases on the old 127.0.1.1 line are kept');
    // Review R3-001: a hosts file without a 127.0.0.1 line still gets both lines.
    file_put_contents("$etc/hosts", "::1 localhost6\n");
    check(nc_set_hostname('pbx.example.com') === TRUE, 'nc_set_hostname without a 127.0.0.1 line returns TRUE');
    check(file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\n::1 localhost6\n",
        'nc_set_hostname: the localhost and FQDN lines are added when 127.0.0.1 is missing');
    // Review R3-001 (second pass): the old FQDN goes away even when the short name comes first.
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n127.0.1.1\told\told.example.org\tintranet\n");
    check(nc_set_hostname('pbx.example.com') === TRUE
        && file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\tintranet\n",
        'nc_set_hostname: old FQDN dropped when the short name comes first');
    // Review R3-002 (second pass): a second, unrelated 127.0.1.1 line is kept as it was.
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n127.0.1.1\told.example.org\told\n127.0.1.1\tlab\tlab.example.net\n");
    check(nc_set_hostname('pbx.example.com') === TRUE
        && file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\n127.0.1.1\tlab\tlab.example.net\n",
        'nc_set_hostname: a second 127.0.1.1 line is kept unchanged');
    // Second review, R3-001: an indented 127.0.1.1 line is the host line too.
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n  127.0.1.1\told.example.org\told\n");
    check(nc_set_hostname('pbx.example.com') === TRUE
        && file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\n",
        'nc_set_hostname: an indented 127.0.1.1 line is replaced');
    // Third review: an indented 127.0.0.1 line is replaced, not duplicated.
    file_put_contents("$etc/hosts", "\t127.0.0.1\tlocalhost old.example.org\n::1 localhost6\n");
    check(nc_set_hostname('pbx.example.com') === TRUE
        && file_get_contents("$etc/hosts") === "127.0.0.1\tlocalhost localhost.localdomain\n127.0.1.1\tpbx.example.com\tpbx\n::1 localhost6\n",
        'nc_set_hostname: an indented 127.0.0.1 line is replaced');
    // Second review, R3-002: old names matched without case, a trailing comment, and 127.0.1.1 first.
    file_put_contents("$etc/hosts", "127.0.1.1\tOLD.example.org\tOld\tintranet # host\n127.0.0.1\tlocalhost\n");
    check(nc_set_hostname('pbx.example.com') === TRUE
        && file_get_contents("$etc/hosts") === "127.0.1.1\tpbx.example.com\tpbx\tintranet\n127.0.0.1\tlocalhost localhost.localdomain\n",
        'nc_set_hostname: old names without case, comment dropped, 127.0.1.1 before 127.0.0.1');
    // Review R3-003: a hosts file that cannot be replaced makes nc_set_hostname fail.
    file_put_contents("$etc/hosts", "::1 localhost6\n");
    $sHostsDir = dirname(nc_path('hosts'));
    $iModo = fileperms($sHostsDir) & 0777;
    chmod($sHostsDir, 0555);
    $bWritable = @touch("$sHostsDir/.probe");
    if ($bWritable) {
        unlink("$sHostsDir/.probe");
        echo "SKIP: nc_set_hostname returns FALSE when /etc/hosts cannot be replaced (directory still writable, running as root)\n";
    } else {
        check(nc_set_hostname('pbx.example.com') === FALSE && file_get_contents("$etc/hosts") === "::1 localhost6\n",
            'nc_set_hostname: returns FALSE and keeps /etc/hosts when it cannot be replaced');
    }
    chmod($sHostsDir, $iModo);
    file_put_contents("$etc/hosts", $hostsBefore);
    $m = file_get_contents("$etc/main.cf");
    check(strpos($m, "myhostname = pbx.example.com\n") !== FALSE && strpos($m, "mydomain = example.com\n") !== FALSE
        && strpos($m, 'inet_interfaces = all') !== FALSE, 'genconf: postfix myhostname/mydomain updated');
    $noResolv = TRUE;
    foreach (calls() as $c) if (in_array('restart', $c) && in_array('NetworkManager.service', $c)) $noResolv = FALSE;
    check($noResolv, 'genconf: no NetworkManager/network.service restart');
    check(count(glob("$etc/.*.tmp*")) == 0, 'genconf: no temp files left in /etc');

    // genconf sobre un perfil DHCP: el DNS sustituye al DNS automático, la puerta de enlace se deja a DHCP
    fixtures($baseFx);
    $ok = nc_action_genconf(array('gateway' => '192.168.1.1', 'gateway-dev' => 'eth1', 'dns1' => '9.9.9.9'));
    check($ok === TRUE && called(array('nmcli', 'connection', 'modify', 'uuid', $U1, 'ipv4.dns', '9.9.9.9', 'ipv4.ignore-auto-dns', 'yes')),
        'genconf on DHCP profile: ipv4.dns + ignore-auto-dns, no static gateway');

    check(nc_action_genconf(array('dns2' => '1.1.1.1')) === FALSE, 'genconf: DNS 2 without DNS 1 rejected');

    /* Debian no tiene herramientas de SELinux. netconfig reescribe /etc/hosts y main.cf y solo
     * llama a restorecon cuando es ejecutable: con y sin él el código de salida es el mismo, y
     * sin él no se imprime nada en stderr ni se ejecuta restorecon. */
    $drv = "$tmp/nc_driver.php";
    file_put_contents($drv, "<?php\n\$GLOBALS['TLANIA_PRIV_PATHS'] = json_decode(getenv('NC_PATHS'), TRUE);\n"
        ."ob_start();\nrequire \$argv[1];\nob_end_clean();\n"
        ."exit(nc_action_genconf(array('host' => 'pbx.example.com', 'gateway' => '192.168.1.1', 'gateway-dev' => 'eth0', 'dns1' => '8.8.8.8')) ? 0 : 1);\n");
    $runNc = function (array $paths) use ($drv, $NETCONFIG, $tmp) {
        $env = array('PATH' => '/usr/bin:/bin', 'NC_PATHS' => json_encode($paths),
            'STUB_LOG' => "$tmp/calls.log", 'STUB_FIXTURES' => "$tmp/fixtures.json");
        $p = proc_open(array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', $drv, $NETCONFIG),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        return array(proc_close($p), $err);
    };
    fixtures($baseFx);
    list($rcWith, $errWith) = $runNc($GLOBALS['TLANIA_PRIV_PATHS']);
    $ranWith = count(array_filter(calls(), function ($c) { return $c[0] == 'restorecon'; }));
    fixtures($baseFx);
    $noSelinux = $GLOBALS['TLANIA_PRIV_PATHS'];
    $noSelinux['restorecon'] = "$tmp/no-selinux/restorecon";
    list($rcWithout, $errWithout) = $runNc($noSelinux);
    $ranWithout = count(array_filter(calls(), function ($c) { return $c[0] == 'restorecon'; }));
    check($rcWith === 0 && $ranWith > 0, "netconfig genconf with restorecon: exit 0, restorecon run ($rcWith, $ranWith) $errWith");
    check($rcWithout === $rcWith && $errWithout === '' && $ranWithout === 0,
        "netconfig genconf without restorecon (no SELinux): same exit code, no stderr line, nothing run ($rcWithout) $errWithout");
}

// ============================================================ paloSantoNetwork
echo "--- paloSantoNetwork\n";
try {
    require_once "$ROOT/setup/paloSantoNetwork.class.php";
    paloNetwork::$paths = array('ip' => "$bin/ip", 'nmcli' => "$bin/nmcli", 'helper' => "$bin/tlania-helper",
        'sysfs' => "$tmp/sys", 'resolv' => "$tmp/resolv.conf", 'hostname' => "$etc/hostname-proc");
    file_put_contents("$etc/hostname-proc", "pbx.example.com\n");
    @mkdir("$tmp/sys/eth0/statistics", 0700, TRUE);
    file_put_contents("$tmp/sys/eth0/statistics/rx_bytes", "1234\n");
    fixtures($baseFx);
    $ifs = paloNetwork::obtener_interfases_red();
    check(isset($ifs['eth0']) && $ifs['eth0']['Inet Addr'] == '192.168.1.10' && $ifs['eth0']['Mask'] == '255.255.255.0'
        && $ifs['eth0']['HWaddr'] == '52:54:00:12:34:56' && $ifs['eth0']['Running'] == 'Yes' && $ifs['eth0']['RX bytes'] == '1234',
        'obtener_interfases_red: eth0 from ip -j addr');
    check(isset($ifs['eth0']) && $ifs['eth0']['Type'] == 'static' && isset($ifs['eth1']) && $ifs['eth1']['Type'] == 'dhcp'
        && $ifs['eth1']['Running'] === NULL, 'obtener_interfases_red: Type from nmcli ipv4.method, eth1 down');
    check(isset($ifs['eth0:1']) && $ifs['eth0:1']['Inet Addr'] == '10.0.0.5' && $ifs['eth0:1']['Mask'] == '255.255.0.0',
        'obtener_interfases_red: alias label eth0:1');
    check(isset($ifs['lo']) && $ifs['lo']['Name'] == 'Loopback', 'obtener_interfases_red: loopback');
    $fis = paloNetwork::obtener_interfases_red_fisicas();
    check(isset($fis['eth0']) && isset($fis['eth1']) && !isset($fis['lo']), 'obtener_interfases_red_fisicas: ether only');
    $cfg = paloNetwork::obtener_configuracion_red();
    check($cfg['gateway'] == '192.168.1.1' && $cfg['gateway_dev'] == 'eth0' && $cfg['dns'] == array('8.8.8.8', '1.1.1.1')
        && $cfg['host'] == 'pbx.example.com', 'obtener_configuracion_red: ip -j route + nmcli IP4.DNS');

    // Debian keeps the short name in the kernel hostname and the FQDN in /etc/hosts: the edit form
    // must get the FQDN, because its own validation (and netconfig) require one.
    paloNetwork::$paths['hosts'] = "$etc/hosts";
    file_put_contents("$etc/hostname-proc", "pbx\n");
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n# 127.0.1.1 old.example.org pbx\n127.0.1.1\tpbx.example.com\tpbx\n::1 localhost ip6-localhost\n");
    $cfg = paloNetwork::obtener_configuracion_red();
    check($cfg['host'] == 'pbx.example.com', 'obtener_configuracion_red: short hostname completed from /etc/hosts');
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n127.0.1.1\tother.example.com\tother\n");
    $cfg = paloNetwork::obtener_configuracion_red();
    check($cfg['host'] == 'pbx', 'obtener_configuracion_red: short hostname kept when /etc/hosts has no FQDN for it');
    // Review R3-002: host names are case-insensitive.
    file_put_contents("$etc/hosts", "127.0.0.1\tlocalhost\n127.0.1.1\tPBX.Example.com\tPBX\n");
    $cfg = paloNetwork::obtener_configuracion_red();
    check($cfg['host'] == 'PBX.Example.com', 'obtener_configuracion_red: /etc/hosts names matched without case');
    file_put_contents("$etc/hostname-proc", "pbx.example.com\n");

    fixtures($baseFx);
    $pn = new paloNetwork();
    $pn->escribirConfiguracionInterfaseRed('eth0', 'static', '192.168.1.20', '255.255.255.0');
    check(called(array('tlania-helper', 'netconfig', '--ifconf', '--device', 'eth0', '--bootproto', 'static',
        '--ipaddr', '192.168.1.20', '--netmask', '255.255.255.0')), 'escribirConfiguracionInterfaseRed: helper argv');
    fixtures($baseFx);
    $pn->escribir_configuracion_red_sistema(array('host' => 'pbx.example.com', 'gateway_ip' => '192.168.1.1',
        'gateway_dev' => 'eth0', 'dns_ip_1' => '8.8.8.8', 'dns_ip_2' => ''));
    check(called(array('tlania-helper', 'netconfig', '--genconf', '--gateway-dev', 'eth0', '--host', 'pbx.example.com',
        '--gateway', '192.168.1.1', '--dns1', '8.8.8.8')), 'escribir_configuracion_red_sistema: helper argv');
} catch (Throwable $e) {
    check(FALSE, 'paloSantoNetwork: '.$e->getMessage().' @'.$e->getLine());
}

// ================================================================== dhcpconfig
echo "--- dhcpconfig\n";
try {
    load_helper($DHCPCONFIG);
    check(function_exists('dc_build_kea_config'), 'dhcpconfig exposes dc_build_kea_config when included');
} catch (Throwable $e) {
    check(FALSE, 'dhcpconfig loads: '.$e->getMessage());
}

if (function_exists('dc_build_kea_config')) {
    $settings = array('ip_start' => '192.168.1.100', 'ip_end' => '192.168.1.200', 'lease_time' => 7200,
        'gateway' => '192.168.1.1', 'dns1' => '8.8.8.8', 'dns2' => '1.1.1.1', 'wins' => '192.168.1.5',
        'next_server' => '192.168.1.10', 'filename' => 'syslinux/pxelinux.0', 'phonesonly' => FALSE);
    $iface = array('ifname' => 'eth0', 'ipaddr' => '192.168.1.10', 'prefixlen' => 24, 'network' => '192.168.1.0', 'netmask' => '255.255.255.0');
    $res = array(
        array('hostname' => 'phone-101', 'ipaddress' => '192.168.1.50', 'macaddress' => '00:04:F2:AA:BB:CC'),
        array('hostname' => 'evil; } host x {', 'ipaddress' => '192.168.1.51', 'macaddress' => '00:04:f2:aa:bb:cd'),
        array('hostname' => 'badmac', 'ipaddress' => '192.168.1.52', 'macaddress' => '00:04:f2:aa:bb'),
        array('hostname' => 'outside', 'ipaddress' => '10.9.9.9', 'macaddress' => '00:04:f2:aa:bb:ce'),
        array('hostname' => 'badip', 'ipaddress' => '192.168.1.300', 'macaddress' => '00:04:f2:aa:bb:cf'),
    );
    $warn = array();
    $cfg = dc_build_kea_config($settings, $iface, $res, array(), 'example.com', -18000, $warn);
    $d = $cfg['Dhcp4'];
    $s = $d['subnet4'][0];
    check($d['interfaces-config']['interfaces'] == array('eth0'), 'kea: interfaces-config uses the matching interface');
    check($d['lease-database'] == array('type' => 'memfile', 'persist' => TRUE, 'name' => '/var/lib/kea/kea-leases4.csv', 'lfc-interval' => 3600),
        'kea: memfile lease database');
    check($d['valid-lifetime'] == 7200 && $d['max-valid-lifetime'] == 50000, 'kea: valid/max lifetime');
    check($s['id'] == 1 && $s['subnet'] == '192.168.1.0/24', 'kea: subnet id and CIDR');
    check($s['pools'] == array(array('pool' => '192.168.1.100 - 192.168.1.200')), 'kea: pool range');
    $opts = array();
    foreach ($s['option-data'] as $o) $opts[$o['name']] = $o['data'];
    check(($opts['routers'] ?? '') == '192.168.1.1' && ($opts['domain-name-servers'] ?? '') == '8.8.8.8, 1.1.1.1'
        && ($opts['netbios-name-servers'] ?? '') == '192.168.1.5' && ($opts['domain-name'] ?? '') == 'example.com'
        && ($opts['time-offset'] ?? '') == '-18000' && ($opts['ntp-servers'] ?? '') == '192.168.1.10'
        && ($opts['tftp-server-name'] ?? '') == '192.168.1.10' && ($opts['cisco-tftp-server'] ?? '') == '192.168.1.10',
        'kea: option-data routers/dns/wins/domain/time-offset/ntp/tftp/cisco-150');
    check($d['option-def'][0] == array('name' => 'cisco-tftp-server', 'code' => 150, 'type' => 'ipv4-address', 'array' => TRUE, 'space' => 'dhcp4'),
        'kea: option-def for Cisco code 150');
    check($s['next-server'] == '192.168.1.10' && $s['boot-file-name'] == 'syslinux/pxelinux.0', 'kea: next-server and boot-file-name');
    check($s['reservations'] == array(array('hw-address' => '00:04:f2:aa:bb:cc', 'ip-address' => '192.168.1.50', 'hostname' => 'phone-101')),
        'kea: only the valid reservation is emitted (hostile hostname, bad MAC/IP, outside subnet skipped)');
    check(count($warn) == 4, 'kea: four rejected reservations reported');
    check($s['user-context']['tlania']['ip_start'] == '192.168.1.100' && $s['user-context']['tlania']['lease_time'] == 7200,
        'kea: GUI settings stored in subnet user-context');
    check(!isset($d['client-classes']) && !isset($s['pools'][0]['client-classes']), 'kea: no client classes without phonesonly');
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    check(is_string($json) && strpos($json, 'evil') === FALSE, 'kea: JSON output contains no hostile hostname');

    $settings['phonesonly'] = TRUE;
    $cfg = dc_build_kea_config($settings, $iface, array(), array('00:04:F2', '00:15:65', 'zz:zz:zz', "00:0b:82' or 1"), 'example.com', 0, $warn);
    $d = $cfg['Dhcp4'];
    check(isset($d['client-classes'][0]) && $d['client-classes'][0]['name'] == 'tlania-known-phones'
        && $d['client-classes'][0]['test'] == 'substring(pkt4.mac,0,3) == 0x0004f2 or substring(pkt4.mac,0,3) == 0x001565'
        && $d['subnet4'][0]['pools'][0]['client-classes'] == array('tlania-known-phones'),
        'kea: phonesonly builds a validated MAC-prefix client class');
    // solo teléfonos sin ningún prefijo válido no debe recurrir a un pool abierto a
    // todos los clientes: no se construye ninguna configuración (fallar de forma cerrada)
    $cfg = dc_build_kea_config($settings, $iface, array(), array('zz:zz:zz', 'bad'), 'example.com', 0, $warn);
    check(is_null($cfg), 'kea: phonesonly without a valid MAC prefix builds no configuration');
    $cfg = dc_build_kea_config($settings, $iface, array(), array(), 'example.com', 0, $warn);
    check(is_null($cfg) && count(preg_grep('/phone MAC prefix/', $warn)) > 0, 'kea: phonesonly with no prefixes refused with a message', json_encode($warn));

    // option validation
    $bad = array(
        array(array('--ip-start', '192.168.1.999')),
        array(array('--lease-time', '10;id')),
        array(array('--lease-time', '0')),
        array(array('--filename', 'a"; evil')),
        array(array('--filename', '../../etc/shadow')),
        array(array('--gateway', '1.2.3')),
    );
    foreach ($bad as $b) {
        check(count(dc_validate_options($b)) > 0, 'dhcpconfig rejects '.$b[0][0].'='.json_encode($b[0][1]));
    }

    // Migración del dhcpd.conf heredado (ISC, generado por Issabel 4 o Issabel 5 en EL8): analizador
    $legacy = "subnet 192.168.1.0 netmask 255.255.255.0 {\n\toption routers\t\t\t192.168.1.1;\n".
        "\toption domain-name-servers\t8.8.8.8, 1.1.1.1;\n\toption netbios-name-servers\t192.168.1.5;\n".
        "\tnext-server\t192.168.1.10;\n\tfilename\t\"syslinux/pxelinux.0\";\n".
        "\tpool {\n\t\trange dynamic-bootp 192.168.1.100 192.168.1.200;\n\t\tallow members of \"issabel-known-phones\";\n\t}\n".
        "\tdefault-lease-time 3600;\n}\n";
    $ls = dc_parse_legacy_dhcpd($legacy);
    check($ls == array('ip_start' => '192.168.1.100', 'ip_end' => '192.168.1.200', 'lease_time' => 3600,
        'gateway' => '192.168.1.1', 'dns1' => '8.8.8.8', 'dns2' => '1.1.1.1', 'wins' => '192.168.1.5',
        'next_server' => '192.168.1.10', 'filename' => 'syslinux/pxelinux.0', 'phonesonly' => TRUE),
        'legacy dhcpd.conf parsed into settings (incl. both DNS and quoted filename)');

    // unidad de Kea de la capa de plataforma (unit.dhcp4); el override propio del auxiliar sigue prevaleciendo
    $KEA = tp_value('debian13', 'unit.dhcp4').'.service';
    check(dc_service() === 'kea-dhcp4-server.service' && $KEA === 'kea-dhcp4-server.service',
        'dhcpconfig: Debian unit kea-dhcp4-server.service from unit.dhcp4');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    check(dc_service() === 'kea-dhcp4.service', 'dhcpconfig: EL10 data still gives kea-dhcp4.service');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    $GLOBALS['TLANIA_PRIV_PATHS']['service'] = 'other.service';
    check(dc_service() === 'other.service', 'dhcpconfig: TLANIA_PRIV_PATHS override keeps the first priority');
    unset($GLOBALS['TLANIA_PRIV_PATHS']['service']);
    // /etc/kea/kea-dhcp4.conf es un conffile de kea-dhcp4-server; Tlania escribe su propio archivo
    // en /etc/kea (el único directorio que el perfil de AppArmor de kea le permite leer) y un
    // drop-in de systemd empaquetado apunta kea-dhcp4 a él
    foreach (array('kea-dhcp4' => '/usr/sbin/kea-dhcp4', 'setpriv' => '/usr/bin/setpriv', 'kea_conf' => '/etc/kea/kea-dhcp4.tlania',
                   'kea_legacy_conf' => '/etc/kea/kea-dhcp4.conf') as $k => $v) {
        $saved = $GLOBALS['TLANIA_PRIV_PATHS'][$k];
        unset($GLOBALS['TLANIA_PRIV_PATHS'][$k]);
        $got = @dc_path($k);
        check($got === $v, "dhcpconfig: $k is $v (got ".var_export($got, TRUE).')');
        $GLOBALS['TLANIA_PRIV_PATHS'][$k] = $saved;
    }
    $dropin = "$ROOT/setup/usr/lib/systemd/system/".tp_value('debian13', 'unit.dhcp4').'.service.d/tlania.conf';
    $dsrc = is_file($dropin) ? file_get_contents($dropin) : '';
    check(preg_match('/^ExecStart=$/m', $dsrc) === 1
        && preg_match('#^ExecStart=/usr/sbin/kea-dhcp4 -c /etc/kea/kea-dhcp4\.tlania$#m', $dsrc) === 1
        && preg_match('#^ConditionPathExists=/etc/kea/kea-dhcp4\.tlania$#m', $dsrc) === 1,
        'drop-in for unit.dhcp4 resets ExecStart to read /etc/kea/kea-dhcp4.tlania, skipped until it exists');
    // kea-dhcp4 crea su archivo PID como <KEA_PIDFILE_DIR>/<nombre del archivo de configuración sin su
    // última extensión>.kea-dhcp4.pid, y el perfil de AppArmor de Debian (usr.sbin.kea-dhcp4) solo le
    // permite /run/kea/kea-dhcp4.kea-dhcp4.pid: con /etc/kea/tlania-dhcp4.conf el servicio no arranca (T3-16)
    $pidName = function ($conf) {
        $base = basename($conf);
        $dot = strrpos($base, '.');
        return ($dot === FALSE ? $base : substr($base, 0, $dot)).'.kea-dhcp4.pid';
    };
    check($pidName(@dc_path('kea_conf')) === 'kea-dhcp4.kea-dhcp4.pid'
        && preg_match('#^ExecStart=/usr/sbin/kea-dhcp4 -c (\S+)$#m', $dsrc, $em) === 1
        && $pidName($em[1]) === 'kea-dhcp4.kea-dhcp4.pid',
        'T3-16: the Kea PID file of Tlania\'s configuration is kea-dhcp4.kea-dhcp4.pid, the only one the kea-dhcp4 AppArmor profile allows');
    $inst = file_get_contents("$ROOT/debian/tlania-system.install");
    check(preg_match('#^setup/usr/lib/systemd/system/kea-dhcp4-server\.service\.d/tlania\.conf usr/lib/systemd/system/kea-dhcp4-server\.service\.d$#m', $inst) === 1,
        'the drop-in is installed under /usr/lib/systemd/system (not a conffile of anyone)');

    // Configuración de extremo a extremo: la validación pasa -> archivo reemplazado, servicio inactivo no reiniciado
    $db = new PDO('sqlite:'.$GLOBALS['TLANIA_PRIV_PATHS']['network_db']);
    $db->exec('CREATE TABLE dhcp_conf (id INTEGER PRIMARY KEY, hostname TEXT, ipaddress TEXT, macaddress TEXT)');
    $db->exec("INSERT INTO dhcp_conf (hostname, ipaddress, macaddress) VALUES ('phone-101', '192.168.1.50', '00:04:f2:aa:bb:cc')");
    $db = NULL;
    $kc = $GLOBALS['TLANIA_PRIV_PATHS']['kea_conf'];
    $stock = $GLOBALS['TLANIA_PRIV_PATHS']['kea_legacy_conf'];
    $stockText = "// stock kea-dhcp4.conf of kea-dhcp4-server\n{\"Dhcp4\": {\"interfaces-config\": {\"interfaces\": []}}}\n";
    file_put_contents($stock, $stockText);
    @unlink($kc);
    $fx = $baseFx;
    $fx["systemctl is-active --quiet $KEA"] = array('rc' => 3);
    fixtures($fx);
    $s2 = $settings; $s2['phonesonly'] = FALSE;
    $ok = dc_configure($s2);
    $written = json_decode(file_get_contents($kc), TRUE);
    $tested = FALSE;
    foreach (calls() as $c) if ($c[0] == 'kea-dhcp4' && $c[1] == '-t' && $c[2] != $kc) $tested = TRUE;
    check($ok === TRUE && isset($written['Dhcp4']['subnet4'][0]['reservations'][0]['hostname'])
        && $written['Dhcp4']['subnet4'][0]['reservations'][0]['hostname'] == 'phone-101', 'configure: kea-dhcp4.conf written with DB reservations');
    check($tested, 'configure: kea-dhcp4 -t run on the temporary file before replacing');
    // T3-16: /etc/kea es 0750 de _kea y el perfil de AppArmor de kea-dhcp4 no concede dac_override ni
    // dac_read_search, así que root no puede abrir nada allí con `kea-dhcp4 -t`; la comprobación corre con
    // el usuario y grupo dueños del directorio (los del servicio), sin grupos suplementarios
    $kd = dirname($kc);
    $asOwner = FALSE;
    foreach (calls() as $c) {
        if (count($c) == 8 && array_slice($c, 0, 6) === array('setpriv', '--reuid='.fileowner($kd), '--regid='.filegroup($kd),
                '--clear-groups', '--', $GLOBALS['TLANIA_PRIV_PATHS']['kea-dhcp4'])
            && $c[6] == '-t' && strpos($c[7], $kd.'/.kea-dhcp4.tlania.') === 0) $asOwner = TRUE;
    }
    check($asOwner, 'configure: kea-dhcp4 -t runs through setpriv as the owner of the Kea configuration directory');
    check(file_get_contents($stock) === $stockText, 'configure: the conffile kea-dhcp4.conf of kea-dhcp4-server is left byte-identical');
    check((fileperms($kc) & 0777) == 0644, 'configure: file mode 0644 (kea-dhcp4 runs as _kea), set at creation');
    check(!called(array('systemctl', 'restart', $KEA)), 'configure: inactive service not restarted');
    check(count(glob(dirname($kc).'/.kea-dhcp4.tlania.*')) == 0, 'configure: no temp file left');

    // Ida y vuelta de los ajustes mediante dumpconfig
    $dump = dc_read_settings();
    check(is_array($dump) && $dump['ip_start'] == '192.168.1.100' && $dump['wins'] == '192.168.1.5', 'dumpconfig: settings read back from kea user-context');
    // los parámetros que una versión anterior guardó en kea-dhcp4.conf se leen (nunca se escriben) hasta la
    // primera escritura del archivo propio de Tlania
    $own = file_get_contents($kc);
    unlink($kc);
    file_put_contents($stock, $own);
    $dump = dc_read_settings();
    check(is_array($dump) && $dump['ip_start'] == '192.168.1.100', 'dumpconfig: settings of an older release read from kea-dhcp4.conf');
    file_put_contents($stock, $stockText);
    file_put_contents($kc, $own);
    // seguridad como root: un enlace con el nombre del archivo de Tlania se rechaza, su destino queda intacto
    $victim = "$tmp/victim.conf";
    file_put_contents($victim, "keep\n");
    rename($kc, "$kc.saved");
    symlink($victim, $kc);
    fixtures($fx);
    $ok = dc_configure($s2);
    check($ok === FALSE && is_link($kc) && file_get_contents($victim) === "keep\n" && count(glob(dirname($kc).'/.kea-dhcp4.tlania.*')) == 0,
        'configure: refuses a symbolic link at the configuration path');
    unlink($kc);
    rename("$kc.saved", $kc);

    // Kea rechaza la configuración -> se conserva el archivo anterior, se informa el error
    $before = file_get_contents($kc);
    fixtures($fx);
    $GLOBALS['TLANIA_PRIV_PATHS']['kea-dhcp4'] = "$bin/kea-dhcp4-fail";
    file_put_contents("$bin/kea-dhcp4-fail", "#!/bin/sh\necho 'syntax error' >&2\nexit 1\n");
    chmod("$bin/kea-dhcp4-fail", 0755);
    $ok = dc_configure($s2);
    check($ok === FALSE && file_get_contents($kc) === $before && count(glob(dirname($kc).'/.kea-dhcp4.tlania.*')) == 0,
        'configure: invalid config (kea-dhcp4 -t rc 1) leaves the old file untouched');
    $GLOBALS['TLANIA_PRIV_PATHS']['kea-dhcp4'] = "$bin/kea-dhcp4";

    // setpriv falla por sí mismo (no puede cambiar de usuario) -> se conserva el archivo anterior y el
    // error se atribuye a setpriv, no a un rechazo de Kea
    $before = file_get_contents($kc);
    fixtures($fx);
    $GLOBALS['TLANIA_PRIV_PATHS']['setpriv'] = "$bin/setpriv-fail";
    file_put_contents("$bin/setpriv-fail", "#!/bin/sh\necho 'setpriv: setresuid failed: Operation not permitted' >&2\nexit 1\n");
    chmod("$bin/setpriv-fail", 0755);
    $ok = dc_configure($s2);
    check($ok === FALSE && file_get_contents($kc) === $before && count(glob(dirname($kc).'/.kea-dhcp4.tlania.*')) == 0,
        'configure: a setpriv failure leaves the old file untouched and no temp file');
    $GLOBALS['TLANIA_PRIV_PATHS']['setpriv'] = "$bin/setpriv-missing";
    $ok = dc_configure($s2);
    check($ok === FALSE && file_get_contents($kc) === $before && count(glob(dirname($kc).'/.kea-dhcp4.tlania.*')) == 0,
        'configure: a missing setpriv leaves the old file untouched and no temp file');
    $GLOBALS['TLANIA_PRIV_PATHS']['setpriv'] = "$bin/setpriv";
}

// Mensajes de la validación de Kea: un fallo de setpriv (o de ejecución) no se presenta como rechazo de Kea
if (function_exists('dc_kea_check_error')) {
    $m = dc_kea_check_error(1, "setpriv: setresuid failed: Operation not permitted\n", '', '/etc/kea');
    check(strpos($m, 'setpriv') !== FALSE && strpos($m, 'rejected') === FALSE, 'kea check: setpriv error is reported as a setpriv failure');
    $m = dc_kea_check_error(127, "failed to run /usr/bin/setpriv\n", '', '/etc/kea');
    check(strpos($m, 'cannot run kea-dhcp4') !== FALSE && strpos($m, 'rejected') === FALSE, 'kea check: exit 127 is reported as a run failure');
    $m = dc_kea_check_error(126, '', '', '/etc/kea');
    check(strpos($m, 'cannot run kea-dhcp4') !== FALSE, 'kea check: exit 126 is reported as a run failure');
    $m = dc_kea_check_error(1, "DHCP4_CONFIG_LOAD_FAIL syntax error\n", '', '/etc/kea');
    check(strpos($m, 'kea-dhcp4 rejected the generated configuration') !== FALSE && strpos($m, 'syntax error') !== FALSE,
        'kea check: a Kea rejection keeps its message (previous behaviour)');
} else {
    check(FALSE, 'kea check: dc_kea_check_error exists');
}
// La identidad para `kea-dhcp4 -t` sale del dueño del directorio; si no se puede leer, no se ejecuta nada
if (function_exists('dc_kea_check_argv')) {
    $d = sys_get_temp_dir();
    $a = dc_kea_check_argv($d, "$d/x");
    check(is_array($a) && $a[0] === 'setpriv' && $a[1] === '--reuid='.fileowner($d) && $a[2] === '--regid='.filegroup($d),
        'kea check: argv uses the owner and group of the directory');
    check(@dc_kea_check_argv("$tmp/no-such-dir", "$tmp/no-such-dir/x") === NULL, 'kea check: unreadable owner gives no argv');
} else {
    check(FALSE, 'kea check: dc_kea_check_argv exists');
}
if (function_exists('dc_build_kea_config')) {

    // El servicio activo se reinicia
    $fx["systemctl is-active --quiet $KEA"] = array('rc' => 0);
    fixtures($fx);
    dc_configure($s2);
    check(called(array('systemctl', 'restart', $KEA)), 'configure: active service restarted');

    // start/stop
    $fx["systemctl is-active --quiet $KEA"] = array('rc' => 3);
    fixtures($fx);
    check(dc_action_start() && called(array('systemctl', 'start', $KEA)) && called(array('systemctl', 'enable', $KEA)),
        'start: systemctl start + enable');
    $fx["systemctl is-active --quiet $KEA"] = array('rc' => 0);
    fixtures($fx);
    check(dc_action_stop() && called(array('systemctl', 'stop', $KEA)) && called(array('systemctl', 'disable', $KEA)),
        'stop: systemctl stop + disable');
}

// ============================================================ dhcp_server module
echo "--- dhcp_server\n";
try {
    // ruta de inclusión web: stubs del framework, la clase de plataforma ya cargada desde la capa hermana
    $inc = "$tmp/inc-dhcp";
    @mkdir("$inc/libs", 0700, TRUE);
    file_put_contents("$inc/libs/paloSantoDB.class.php", "<?php\n");
    set_include_path($inc.PATH_SEPARATOR.get_include_path());
    require_once "$ROOT/modules/dhcp_server/libs/paloSantoDHCP.class.php";
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    check(method_exists('PaloSantoDHCP', 'serviceUnit') && PaloSantoDHCP::serviceUnit() === 'kea-dhcp4-server.service',
        'dhcp_server: the status unit is unit.dhcp4 of the layer (Debian: kea-dhcp4-server.service)');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('el10');
    check(method_exists('PaloSantoDHCP', 'serviceUnit') && PaloSantoDHCP::serviceUnit() === 'kea-dhcp4.service',
        'dhcp_server: EL10 data still gives kea-dhcp4.service');
    $GLOBALS['TLANIA_PLATFORM_FILE'] = tp_conf('debian13');
    $dhcpSrc = file_get_contents("$ROOT/modules/dhcp_server/libs/paloSantoDHCP.class.php");
    check(strpos($dhcpSrc, 'kea-dhcp4.service') === FALSE
        && preg_match("/'is-active', '--quiet', self::serviceUnit\(\)/", $dhcpSrc) === 1,
        'dhcp_server: getStatusServiceDHCP asks systemctl about serviceUnit(), no hard-coded unit');
} catch (Throwable $e) {
    check(FALSE, 'dhcp_server: '.$e->getMessage());
}

// ============================================================ lease CSV parser
echo "--- dhcp_clientlist\n";
try {
    require_once "$ROOT/modules/dhcp_clientlist/libs/paloSantoDhcpClient.class.php";
    $now = 1800000000;
    $csv = "address,hwaddr,client_id,valid_lifetime,expire,subnet_id,fqdn_fwd,fqdn_rev,hostname,state,user_context,pool_id\n".
        "192.168.1.100,00:04:f2:aa:bb:cc,01:00:04:f2:aa:bb:cc,7200,".($now + 3600).",1,0,0,phone-a,0,,0\n".
        "192.168.1.101,00:04:f2:aa:bb:dd,,7200,".($now - 10).",1,0,0,,0,,0\n".
        "192.168.1.102,00:04:f2:aa:bb:ee,,7200,".($now + 100).",1,0,0,,0,,0\n".
        "192.168.1.102,00:04:f2:aa:bb:ee,,0,".($now + 100).",1,0,0,,0,,0\n".
        "address,hwaddr,client_id,valid_lifetime,expire,subnet_id,fqdn_fwd,fqdn_rev,hostname,state,user_context,pool_id\n".
        "192.168.1.100,00:04:f2:aa:bb:cc,01:00:04:f2:aa:bb:cc,7200,".($now + 7000).",1,0,0,phone-a,0,,0\n".
        "192.168.1.103,<script>,,7200,".($now + 100).",1,0,0,,1,,0\n";
    $l = paloSantoDhcpClienList::parseKeaLeases($csv, $now);
    check(count($l) == 3 && isset($l[1]) && $l[1]['iphost'] == '192.168.1.100', 'leases: latest entry per address, deleted (valid_lifetime 0) dropped, keys start at 1');
    check($l[1]['macaddress'] == '00:04:f2:aa:bb:cc' && $l[1]['binding state'] == 'active'
        && $l[1]['date_ends'] == date('Y/m/d H:i:s', $now + 7000) && $l[1]['date_starts'] == date('Y/m/d H:i:s', $now + 7000 - 7200),
        'leases: mac, active, start/end dates from expire - valid_lifetime');
    check($l[2]['iphost'] == '192.168.1.101' && $l[2]['binding state'] == 'free', 'leases: expired lease is not active');
    check($l[3]['iphost'] == '192.168.1.103' && $l[3]['binding state'] == 'declined' && $l[3]['macaddress'] == '',
        'leases: declined state, invalid hwaddr blanked');
} catch (Throwable $e) {
    check(FALSE, 'dhcp_clientlist: '.$e->getMessage());
}

// ======================================================================= ping
echo "--- ping\n";
try {
    require_once "$ROOT/modules/ping/libs/pingCommand.php";
    check(ping_build_command('ping', 'www.example.org') === array('/usr/bin/ping', '-c', '4', '--', 'www.example.org'), 'ping argv for hostname');
    check(ping_build_command('tracepath', '8.8.8.8') === array('/usr/bin/tracepath', '--', '8.8.8.8'), 'tracepath argv for IPv4');
    check(ping_build_command('ping', "'www.example.org'") === array('/usr/bin/ping', '-c', '4', '--', 'www.example.org'), 'legacy quoted hostname accepted');
    foreach (array('-f 8.8.8.8', '-c999999', 'a;id', '$(id)', 'x y', '', str_repeat('a', 64).'.com', 'host..com') as $h) {
        check(ping_build_command('ping', $h) === NULL, 'ping rejects '.json_encode($h));
    }
    check(ping_build_command('rm', 'www.example.org') === NULL, 'ping rejects unknown command');
    check(preg_match('/\$default_host\s*=\s*"";/', file_get_contents("$ROOT/modules/ping/index.php")) === 1,
        'ping page starts with an empty host (no upstream host pinged by default)');
} catch (Throwable $e) {
    check(FALSE, 'ping: '.$e->getMessage());
}

if (!getenv("KEEP_TMP")) rrmdir($tmp);
echo "\n$passes passed, $failures failed\n";
exit($failures > 0 ? 1 : 0);
