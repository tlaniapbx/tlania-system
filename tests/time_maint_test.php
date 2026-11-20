<?php
/*
 * Pruebas de la unidad de hora/mantenimiento de issabel-system: los helpers
 * privilegiados dateconfig, rchkconfig, ryum, repoconfig y betachannel, y los
 * módulos time_config, shutdown, currency y applet_admin.
 *
 * Los helpers se ejecutan como root mediante issabel-helper y llaman a rutas absolutas de binarios
 * (/usr/bin/timedatectl, /usr/bin/systemctl, /usr/bin/dnf ...). Cada
 * prueba copia el helper a un directorio temporal, apunta esas rutas a un
 * stub que registra su argv y ejecuta la copia con el PHP CLI.
 *
 * Uso: php tests/time_maint_test.php   (código de salida 1 ante cualquier FAIL)
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$REPO = dirname(__DIR__);
$PRIV = "$REPO/setup/usr/share/issabel/privileged";
$fails = 0;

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
    function helper($src, array $replace)
    {
        $code = file_get_contents($src);
        foreach ($replace as $from => $to) {
            if (strpos($code, "'$from'") === FALSE) {
                ok(FALSE, basename($src).": expected literal '$from' to stub");
            }
            $code = str_replace("'$from'", var_export($to, TRUE), $code);
        }
        $dst = "$this->dir/".basename($src);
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
mkdir("$sb->dir/php.d");
$postfix = "$sb->dir/postfix-etc";
$dc = $sb->helper("$PRIV/dateconfig", array(
    '/usr/bin/timedatectl'      => $sb->stub('timedatectl'),
    '/usr/bin/systemd-run'      => $sb->stub('systemd-run'),
    '/usr/share/zoneinfo'       => $zi,
    '/etc/php.d/timezone.ini'   => "$sb->dir/php.d/timezone.ini",
    '/var/spool/postfix/etc'    => $postfix,
));

list($rc, $out, $err) = runPhp($dc, array('--timezone', 'America/Guayaquil'));
$calls = $sb->calls();
ok($rc === 0, "dateconfig --timezone: exit 0 ($err)");
ok(noPhpMessages($err), 'dateconfig --timezone: no PHP messages');
ok(isset($calls[0]) && $calls[0] === array('timedatectl', 'set-timezone', 'America/Guayaquil'),
    'dateconfig --timezone: timedatectl set-timezone America/Guayaquil');
$ntpTouched = FALSE;
foreach ($calls as $c) if ($c[0] == 'timedatectl' && in_array('set-ntp', $c)) $ntpTouched = TRUE;
ok(!$ntpTouched, 'dateconfig --timezone: NTP setting left alone');
ok(@file_get_contents("$sb->dir/php.d/timezone.ini") === "date.timezone='America/Guayaquil'\n",
    'dateconfig --timezone: PHP date.timezone updated');
ok(!file_exists("$postfix/localtime"), 'dateconfig --timezone: no postfix chroot copy without /var/spool/postfix/etc');
$reload = FALSE;
foreach ($calls as $c) if ($c[0] == 'systemd-run' && in_array('php-fpm.service', $c)) $reload = TRUE;
ok($reload, 'dateconfig --timezone: schedules a php-fpm reload');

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
$rk = $sb->helper("$PRIV/rchkconfig", array('/usr/bin/systemctl' => $sb->stub('systemctl')));
foreach (array(
        array(array('--level', '3', 'asterisk', 'on'), array('systemctl', 'enable', 'asterisk.service')),
        array(array('--level', '3', 'mysqld', 'off'), array('systemctl', 'disable', 'mariadb.service')),
        array(array('enable', 'httpd'), array('systemctl', 'enable', 'httpd.service')),
        array(array('is-enabled', 'issabeldialer'), array('systemctl', 'is-enabled', 'issabeldialer.service')),
    ) as $t) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($rk, $t[0]);
    ok($rc === 0 && $sb->calls() === array($t[1]) && noPhpMessages($err),
        'rchkconfig '.implode(' ', $t[0]).' -> '.implode(' ', $t[1]));
}
foreach (array(
        array('enable', 'sshd'), array('--level', '9', 'asterisk', 'on'), array('--level', '3', 'asterisk', 'maybe'),
        array('mask', 'asterisk'), array('enable', '--now'), array(),
    ) as $args) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($rk, $args);
    ok($rc !== 0 && $sb->calls() === array(), 'rchkconfig rejects '.json_encode($args));
}

/* ------------------------------------------------------------------ */
/* ryum                                                                */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('ryum');
$ry = $sb->helper("$PRIV/ryum", array('/usr/bin/dnf' => $sb->stub('dnf')));
foreach (array(
        array(array('check-update'), array('dnf', '-q', 'check-update')),
        array(array('install', 'issabel-pbx'), array('dnf', '-y', 'install', 'issabel-pbx')),
        array(array('update', 'issabel-*'), array('dnf', '-y', 'update', 'issabel-*')),
        array(array('list', 'issabelPBX'), array('dnf', '-q', 'list', 'issabelPBX')),
    ) as $t) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($ry, $t[0]);
    ok($rc === 0 && $sb->calls() === array($t[1]) && noPhpMessages($err),
        'ryum '.implode(' ', $t[0]).' -> '.implode(' ', $t[1]));
}
$sb->reset();
$sb->stubExit('dnf', 100);
list($rc, $out, $err) = runPhp($ry, array('check-update'));
ok($rc === 100, 'ryum check-update passes the dnf exit status through (100 = updates available)');
@unlink("$sb->dir/bin/dnf.rc");
foreach (array(
        array('install', 'vim'), array('install', '--setopt=gpgcheck=0'), array('install'),
        array('remove', 'issabel-pbx'), array('install', 'issabel-pbx', 'vim'), array('install', 'issabel pbx'),
        array('reinstall', 'issabel-pbx'), array(),
    ) as $args) {
    $sb->reset();
    list($rc, $out, $err) = runPhp($ry, $args);
    ok($rc !== 0 && $sb->calls() === array(), 'ryum rejects '.json_encode($args));
}

/* ------------------------------------------------------------------ */
/* repoconfig                                                          */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('repoconfig');
$rd = "$sb->dir/yum.repos.d";
mkdir($rd);
$issabelRepo = "[issabel-cinco]\nname=Issabel\nbaseurl=http://example/\nenabled=0\n\n[issabel-cinco-beta]\nname=Beta\nbaseurl=http://example/beta\n";
$baseRepo = "[baseos]\nname=BaseOS\nenabled=1\n\n[crb]\nname=CRB\nenabled=0\n";
file_put_contents("$rd/Issabel5.repo", $issabelRepo);
file_put_contents("$rd/almalinux.repo", $baseRepo);
$rp = $sb->helper("$PRIV/repoconfig", array('/etc/yum.repos.d/' => "$rd/"));
list($rc, $out, $err) = runPhp($rp, array('issabel-cinco'));
$after = file_get_contents("$rd/Issabel5.repo");
ok($rc === 0 && noPhpMessages($err), "repoconfig issabel-cinco: exit 0 ($err)");
ok(preg_match('/\[issabel-cinco\]\n(?:[^\[]*\n)?enabled=1\n/', $after) === 1, 'repoconfig: issabel-cinco enabled');
ok(preg_match('/\[issabel-cinco-beta\][^\[]*enabled=0\n/', $after) === 1, 'repoconfig: unlisted issabel-cinco-beta disabled');
ok(file_get_contents("$rd/almalinux.repo") === $baseRepo, 'repoconfig: non-Issabel repositories are left untouched');
foreach (array(array('baseos'), array('issabel;x'), array('--setopt'), array("issabel-cinco\nenabled=1")) as $args) {
    file_put_contents("$rd/Issabel5.repo", $issabelRepo);
    list($rc, $out, $err) = runPhp($rp, $args);
    ok($rc !== 0 && file_get_contents("$rd/Issabel5.repo") === $issabelRepo
        && file_get_contents("$rd/almalinux.repo") === $baseRepo, 'repoconfig rejects '.json_encode($args));
}

/* ------------------------------------------------------------------ */
/* betachannel                                                         */
/* ------------------------------------------------------------------ */
$sb = new Sandbox('betachannel');
$bc = $sb->helper("$PRIV/betachannel", array('/usr/bin/dnf' => $sb->stub('dnf')));
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc === 0 && $sb->calls() === array(array('dnf', '-q', 'config-manager', '--dump', 'issabel-cinco-beta'), array('dnf', '-q', 'config-manager', '--set-enabled', 'issabel-cinco-beta')),
    "betachannel --enable: exit 0 and dnf config-manager --set-enabled ($err)");
$sb->reset();
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && $sb->calls() === array(array('dnf', '-q', 'config-manager', '--dump', 'issabel-cinco-beta'), array('dnf', '-q', 'config-manager', '--set-disabled', 'issabel-cinco-beta')),
    'betachannel --disable: dnf config-manager --set-disabled');
$sb->reset();
$sb->stubOutput('dnf', "============ repo: issabel-cinco-beta ============\nenabled = 1\nname = Beta\n");
list($rc, $out, $err) = runPhp($bc, array('--status'));
ok($rc === 0 && trim($out) === 'enabled' && $sb->calls() === array(array('dnf', '-q', 'config-manager', '--dump', 'issabel-cinco-beta')),
    'betachannel --status: enabled from config-manager --dump');
$sb->stubOutput('dnf', "enabled = 0\n");
list($rc, $out, $err) = runPhp($bc, array('--status'));
ok($rc === 0 && trim($out) === 'disabled', 'betachannel --status: disabled');
$sb->stubOutput('dnf', '');
$sb->stubExit('dnf', 1);
list($rc, $out, $err) = runPhp($bc, array('--status'));
ok($rc === 0 && trim($out) === 'disabled', 'betachannel --status: unknown repo reads as disabled');
list($rc, $out, $err) = runPhp($bc, array('--enable'));
ok($rc !== 0 && strpos($err, 'not configured') !== FALSE, 'betachannel --enable: a repository that does not exist is reported');
/* EL10: los repositorios EL8 de Issabel (issabel-cinco-beta) ya no están
 * instalados; deshabilitar un repositorio que no existe ya es el
 * estado solicitado, no un error (el "guardar" de la GUI fallaba en un servidor real). */
$sb->reset();
list($rc, $out, $err) = runPhp($bc, array('--disable'));
ok($rc === 0 && $sb->calls() === array(array('dnf', '-q', 'config-manager', '--dump', 'issabel-cinco-beta')),
    'betachannel --disable: missing repository is already disabled (no set call)');
$sb->reset();
list($rc, $out, $err) = runPhp($bc, array());
ok($rc !== 0 && $sb->calls() === array(), 'betachannel without action is rejected');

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
