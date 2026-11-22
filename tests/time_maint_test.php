<?php
/*
 * Pruebas de la unidad de hora/mantenimiento de tlania-system: los helpers
 * privilegiados dateconfig, rchkconfig, tlania_apt y betachannel, y los
 * módulos time_config, shutdown, currency y applet_admin.
 *
 * Platform layer (T14.1): the helpers load /usr/share/tlania/libs/TlaniaPlatform.class.php;
 * each sandbox replaces that literal with a bootstrap that loads the sibling checkout
 * ../tlania-config_helpers and selects debian13.conf or the EL10 fixture (tests/platform_fixture.php).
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

    // Stub binary: records "name\0arg1\0arg2...\n", prints <name>.out, exits <name>.rc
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
// Debian 13 data file; only the ini path is redirected into the sandbox
$dc = $sb->helper("$PRIV/dateconfig", $dcStubs + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13',
    array('file.php_timezone_ini' => "$sb->dir/php/tlania-timezone.ini"))));
// EL10 fixture with its own data (differential of the previous behaviour)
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

// EL10 fixture: same calls and file content as before the platform layer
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
// a data file that does not exist: every rejected input must still be refused before the layer is read
$rkBroken = $sb->helper("$PRIV/rchkconfig", $rkStub + array(PLATFORM_CLASS => tp_bootstrap($sb->dir, 'debian13',
    array(), 'platform-broken.php')), 'rchkconfig-broken');
file_put_contents("$sb->dir/platform-broken.php", str_replace(tp_conf('debian13'), "$sb->dir/missing.conf",
    file_get_contents("$sb->dir/platform-broken.php")));
// web names (unchanged input) -> Debian units from the layer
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
// EL10 fixture: the previous mapping, unchanged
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
/* tlania_apt (replaces ryum; T14.2)                                   */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('tlania_apt');
/* apt-get stub: records argv plus DEBIAN_FRONTEND; exit status of "update", of a simulation
 * (which prints sim.out) and of anything else read from update.rc, sim.rc, apt.rc (the helper
 * gives apt-get its own environment, so the stub cannot read the test's) */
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
// check-update: apt-get update, then a simulated upgrade whose Inst lines are restricted to tlania*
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
        // apt 3.0 reads a trailing '-' as "remove", a trailing '+' as "install" and names with
        // '.', '+', '?', '*' as patterns: 'apt-get install -- less-' removes less (measured)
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
/* betachannel (deb822 Enabled: of the apt.testing_suite stanza)       */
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
// a stanza without Enabled: is enabled (deb822 default); --disable adds the field to that stanza only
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
// malformed file: refused, never rewritten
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
// a symlink in place of the file is not followed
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
