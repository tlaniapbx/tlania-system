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
 * Pruebas de los applets del dashboard y de los helpers privilegiados
 * hdmodelreport/dirspacereport (port a EL10 + PHP 8.5).
 *
 * Uso: php tests/dashboard_test.php
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. Los comandos
 * externos (lsblk, hdparm, systemctl, du, df) se reemplazan por stubs colocados
 * primero en el PATH que registran su argv. Todo el estado temporal vive en un
 * directorio tipo mktemp fuera del repositorio y se elimina al final.
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
// Almacenar la salida en búfer para que los applets aún puedan enviar header() como bajo php-fpm.
ob_start();

$REPO = dirname(__DIR__);
$DASH = "$REPO/modules/dashboard";
$PRIV = "$REPO/setup/usr/share/tlania/privileged";
// Capa de plataforma del checkout hermano ../tlania-config_helpers
require_once __DIR__.'/platform_fixture.php';
tp_layer_root();

$failures = 0;
function check($name, $cond, $detail = '')
{
    global $failures;
    if ($cond) {
        print "PASS $name\n";
    } else {
        print "FAIL $name".($detail !== '' ? " -- $detail" : '')."\n";
        $failures++;
    }
}

// Toda advertencia/obsolescencia de PHP lanzada por el código bajo prueba es un fallo.
$phpErrors = array();
set_error_handler(function ($no, $str, $file, $line) use (&$phpErrors) {
    if (!(error_reporting() & $no)) return TRUE;    // silenciado con @
    $phpErrors[] = "$str at $file:$line";
    return TRUE;
});

$TMP = rtrim(sys_get_temp_dir(), '/').'/dashboard_test.'.getmypid().'.'.bin2hex(random_bytes(4));
mkdir($TMP, 0700);
register_shutdown_function(function () use ($TMP) { if (is_dir($TMP)) rrmdir($TMP); });
$BIN = "$TMP/bin";
mkdir($BIN);
$ARGVLOG = "$TMP/argv.log";

/* Stub: registra "name arg1 arg2 ..." (args unidos por \x1f) e imprime el
 * contenido de $TMP/out.<name>.<args-unidos-por-_> o $TMP/out.<name>. */
function make_stub($name, $script = NULL)
{
    global $BIN, $ARGVLOG, $TMP;
    if (is_null($script)) {
        $script = <<<SH
#!/bin/sh
{ printf '%s' "$name"; for a in "\$@"; do printf '\\037%s' "\$a"; done; printf '\\n'; } >> '$ARGVLOG'
if [ -f '$TMP/out.$name' ]; then cat '$TMP/out.$name'; fi
exit 0
SH;
    }
    file_put_contents("$BIN/$name", $script);
    chmod("$BIN/$name", 0755);
}

function argv_calls($name)
{
    global $ARGVLOG;
    $calls = array();
    if (!file_exists($ARGVLOG)) return $calls;
    foreach (file($ARGVLOG, FILE_IGNORE_NEW_LINES) as $l) {
        $a = explode("\x1f", $l);
        if ($a[0] == $name) $calls[] = $a;
    }
    return $calls;
}

function run_helper($path, $withPath = TRUE)
{
    global $BIN;
    $env = array('PATH' => ($withPath ? "$BIN:" : '').'/usr/bin:/bin', 'LANG' => 'C');
    $pipes = array();
    $p = proc_open(array(PHP_BINARY, '-d', 'error_reporting=E_ALL', '-d', 'display_errors=stderr', $path),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, NULL, $env);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $rc = proc_close($p);
    return array($rc, $out, $err);
}

function rrmdir($d)
{
    foreach (scandir($d) as $f) {
        if ($f == '.' || $f == '..') continue;
        is_dir("$d/$f") && !is_link("$d/$f") ? rrmdir("$d/$f") : unlink("$d/$f");
    }
    rmdir($d);
}

/* ---------------------------------------------------------------------
 * Comprobaciones estáticas: sin acentos graves, sin strftime, llamadas a ext-imap protegidas.
 * ------------------------------------------------------------------- */
$phpFiles = array("$PRIV/hdmodelreport", "$PRIV/dirspacereport");
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($DASH, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) if (substr($f, -4) == '.php') $phpFiles[] = (string)$f;
$backticks = $strftime = array();
foreach ($phpFiles as $f) {
    foreach (token_get_all(file_get_contents($f)) as $tok) {
        if ($tok === '`') $backticks[$f] = TRUE;
        if (is_array($tok) && $tok[0] == T_STRING && strtolower($tok[1]) == 'strftime') $strftime[$f] = TRUE;
    }
}
check('static: no backtick shell execution in dashboard and helpers', count($backticks) == 0,
    implode(', ', array_keys($backticks)));
check('static: strftime() removed', count($strftime) == 0, implode(', ', array_keys($strftime)));
// php-imap no está en Debian 13: ninguna llamada imap_* ni phpcs:ignore para ella en el dashboard
$imapCalls = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($DASH, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (substr($f, -4) != '.php') continue;
    $src = file_get_contents((string)$f);
    if (preg_match('/\bimap_[a-z_]+\s*\(|phpcs:ignore PHPCompatibility\.FunctionUse\.RemovedFunctions/', $src))
        $imapCalls[] = substr((string)$f, strlen($DASH) + 1);
}
check('static: no ext-imap calls (nor their phpcs:ignore) in the dashboard', count($imapCalls) == 0, implode(', ', $imapCalls));
foreach (array("$PRIV/hdmodelreport", "$PRIV/dirspacereport") as $f) {
    $src = file_get_contents($f);
    check('static: '.basename($f).' uses no exec/popen/system/passthru/shell_exec',
        !preg_match('/\b(exec|popen|system|passthru|shell_exec)\s*\(/', $src));
}

/* ---------------------------------------------------------------------
 * hdmodelreport: JSON de lsblk con discos nvme, virtio y sata.
 * ------------------------------------------------------------------- */
$lsblk = array('blockdevices' => array(
    array('name' => '/dev/nvme0n1', 'model' => 'Samsung SSD 980 1TB   ', 'size' => '931.5G', 'type' => 'disk', 'tran' => 'nvme',
        'children' => array(
            array('name' => '/dev/nvme0n1p1', 'model' => NULL, 'size' => '1G', 'type' => 'part', 'tran' => NULL),
            array('name' => '/dev/nvme0n1p2', 'model' => NULL, 'size' => '930G', 'type' => 'part', 'tran' => NULL,
                'children' => array(
                    array('name' => '/dev/mapper/almalinux-root', 'model' => NULL, 'size' => '70G', 'type' => 'lvm', 'tran' => NULL),
                )),
        )),
    array('name' => '/dev/vda', 'model' => NULL, 'size' => '20G', 'type' => 'disk', 'tran' => 'virtio',
        'children' => array(
            array('name' => '/dev/vda1', 'model' => NULL, 'size' => '20G', 'type' => 'part', 'tran' => NULL),
        )),
    array('name' => '/dev/sda', 'model' => NULL, 'size' => '1T', 'type' => 'disk', 'tran' => 'sata'),
    array('name' => '/dev/sdb', 'model' => 'ST2000DM001', 'size' => '1.8T', 'type' => 'disk', 'tran' => 'sata',
        'children' => array(
            array('name' => '/dev/sdb1', 'model' => NULL, 'size' => '1.8T', 'type' => 'part', 'tran' => NULL,
                'children' => array(array('name' => '/dev/md0', 'model' => NULL, 'size' => '1.8T', 'type' => 'raid1', 'tran' => NULL))),
        )),
    array('name' => '/dev/sdc', 'model' => 'ST3000DM008', 'size' => '2.7T', 'type' => 'disk', 'tran' => 'sata',
        'children' => array(
            array('name' => '/dev/sdc1', 'model' => NULL, 'size' => '1.8T', 'type' => 'part', 'tran' => NULL,
                'children' => array(array('name' => '/dev/md0', 'model' => NULL, 'size' => '1.8T', 'type' => 'raid1', 'tran' => NULL))),
        )),
    array('name' => '/dev/sr0', 'model' => 'QEMU DVD-ROM', 'size' => '1024M', 'type' => 'rom', 'tran' => 'sata'),
    array('name' => "/dev/sdz; rm -rf /", 'model' => 'evil', 'size' => '1G', 'type' => 'disk', 'tran' => 'sata'),
));
file_put_contents("$TMP/out.lsblk", json_encode($lsblk, JSON_PRETTY_PRINT));
file_put_contents("$TMP/out.hdparm", "\n/dev/sda:\n\n Model=WDC WD10EZEX-08WN4A0, FwRev=01.01A01, SerialNo=WD-1234\n");
make_stub('lsblk');
make_stub('hdparm');
@unlink($ARGVLOG);
list($rc, $out, $err) = run_helper("$PRIV/hdmodelreport");
$lines = array_values(array_filter(explode("\n", $out), 'strlen'));
check('hdmodelreport: exit 0', $rc == 0, "rc=$rc");
check('hdmodelreport: no PHP warnings', trim($err) == '', $err);
check('hdmodelreport: nvme disk model', in_array('/dev/nvme0n1 Samsung SSD 980 1TB', $lines), $out);
check('hdmodelreport: nvme partition inherits disk model', in_array('/dev/nvme0n1p2 Samsung SSD 980 1TB', $lines), $out);
check('hdmodelreport: LVM volume maps to its disk model', in_array('/dev/mapper/almalinux-root Samsung SSD 980 1TB', $lines), $out);
check('hdmodelreport: sata disk without lsblk model falls back to hdparm', in_array('/dev/sda WDC WD10EZEX-08WN4A0', $lines), $out);
check('hdmodelreport: sata disk with lsblk model', in_array('/dev/sdb ST2000DM001', $lines), $out);
check('hdmodelreport: RAID device lists every member disk model once', in_array('/dev/md0 ST2000DM001 ST3000DM008', $lines), $out);
check('hdmodelreport: virtio disk without model is not reported', !preg_grep('|^/dev/vda|', $lines), $out);
check('hdmodelreport: non-disk (rom) not reported', !preg_grep('|^/dev/sr0|', $lines), $out);
check('hdmodelreport: invalid device names are rejected', !preg_grep('/sdz/', $lines), $out);
$calls = argv_calls('lsblk');
check('hdmodelreport: lsblk called once with JSON argv',
    count($calls) == 1 && in_array('-J', $calls[0]) && in_array('NAME,MODEL,SIZE,TYPE,TRAN', $calls[0]),
    json_encode($calls));
$calls = argv_calls('hdparm');
check('hdmodelreport: hdparm only for the ATA disk lacking a model',
    $calls == array(array('hdparm', '-i', '/dev/sda')), json_encode($calls));

// hdparm no instalado: sigue funcionando, sda simplemente no tiene modelo.
unlink("$BIN/hdparm");
@unlink($ARGVLOG);
list($rc, $out, $err) = run_helper("$PRIV/hdmodelreport");
$lines = array_values(array_filter(explode("\n", $out), 'strlen'));
check('hdmodelreport without hdparm: exit 0 and clean', $rc == 0 && trim($err) == '', "rc=$rc $err");
check('hdmodelreport without hdparm: other disks still reported', in_array('/dev/sdb ST2000DM001', $lines)
    && !preg_grep('|^/dev/sda |', $lines), $out);

// lsblk ausente por completo: reporte vacío, sin fallo.
unlink("$BIN/lsblk");
list($rc, $out, $err) = run_helper("$PRIV/hdmodelreport", FALSE);
check('hdmodelreport without lsblk: no PHP warnings', strpos($err, 'Warning') === FALSE && strpos($err, 'Deprecated') === FALSE, $err);

/* ---------------------------------------------------------------------
 * dirspacereport: du/df solo con argv, directorios fijos.
 * ------------------------------------------------------------------- */
file_put_contents("$TMP/out.du", "1.2G\t/somewhere\n");
file_put_contents("$TMP/out.df", " Avail\n  30G\n");
make_stub('du');
make_stub('df');
@unlink($ARGVLOG);
// copias del auxiliar cuyo literal de la clase de plataforma carga la capa hermana (patrón Sandbox)
function platform_helper_copy($src, $conf)
{
    global $TMP;
    $dir = "$TMP/helper-$conf";
    if (!is_dir($dir)) mkdir($dir, 0700);
    $code = file_get_contents($src);
    $lit = "'/usr/share/tlania/libs/TlaniaPlatform.class.php'";
    if (strpos($code, $lit) === FALSE) return NULL;
    file_put_contents("$dir/".basename($src), str_replace($lit, var_export(tp_bootstrap($dir, $conf), TRUE), $code));
    return "$dir/".basename($src);
}
$dsr = platform_helper_copy("$PRIV/dirspacereport", 'debian13');
check('dirspacereport: loads the platform layer from /usr/share/tlania/libs', !is_null($dsr));
if (is_null($dsr)) $dsr = "$PRIV/dirspacereport";
$SPOOL = tp_value('debian13', 'dir.cyrus_spool');
list($rc, $out, $err) = run_helper($dsr);
$lines = array_values(array_filter(explode("\n", $out), 'strlen'));
check('dirspacereport: exit 0, no warnings', $rc == 0 && trim($err) == '', "rc=$rc $err");
check('dirspacereport: logs line from du/df', in_array('logs 1.2G 30G', $lines), $out);
check('dirspacereport: one line per fixed key', count($lines) == 6 &&
    count(preg_grep('/^(logs|backups|emails|config|voicemails|recordings) \S+ \S+$/', $lines)) == 6, $out);
$du = argv_calls('du'); $df = argv_calls('df');
check('dirspacereport: du argv', in_array(array('du', '-sh', '--', '/var/log'), $du), json_encode($du));
check('dirspacereport: df argv', in_array(array('df', '-h', '--output=avail', '--', '/var/log'), $df), json_encode($df));
$dirs = array('/var/log', '/var/www/backup', $SPOOL, '/etc', '/var/spool/asterisk/voicemail', '/var/spool/asterisk/monitor');
$bad = array();
foreach (array_merge($du, $df) as $c) if (!in_array(end($c), $dirs)) $bad[] = $c;
check('dirspacereport: only fixed directories queried', count($bad) == 0, json_encode($bad));
check('dirspacereport: emails is the Cyrus spool of the layer (dir.cyrus_spool)', $SPOOL === '/var/spool/cyrus');
if (!is_dir($SPOOL))
    check('dirspacereport: missing directory reported as N/A without running du', in_array('emails N/A N/A', $lines)
        && !in_array(array('du', '-sh', '--', $SPOOL), $du), $out);
// datos de EL10: la lista de directorios anterior
$dsrEl = platform_helper_copy("$PRIV/dirspacereport", 'el10');
if (!is_null($dsrEl)) {
    file_put_contents("$TMP/helper-el10/platform-bootstrap.php", "\$GLOBALS['TLANIA_PLATFORM']['dir.cyrus_spool'] = '/var/log';\n", FILE_APPEND);
    @unlink($ARGVLOG);
    list($rc, $out, $err) = run_helper($dsrEl);
    check('dirspacereport: emails follows dir.cyrus_spool of the data file', $rc == 0 && trim($err) == ''
        && in_array(array('du', '-sh', '--', '/var/log'), argv_calls('du')) && strpos($out, "emails 1.2G 30G\n") !== FALSE, $out.$err);
}

/* ---------------------------------------------------------------------
 * Arnés de pruebas de applets: stubs mínimos del framework.
 * ------------------------------------------------------------------- */
$INC = "$TMP/inc";
mkdir("$INC/libs", 0700, TRUE);
// Antigua biblioteca JpGraph: un applet que todavía la carga registra una llamada.
file_put_contents("$INC/libs/paloSantoGraphImage.lib.php",
    "<?php\nfunction displayGraphResult(\$r) { \$GLOBALS['graphDrawn'][] = \$r; }\n");
file_put_contents("$INC/libs/paloSantoForm.class.php", "<?php\n");
// stub web de la capa de plataforma (framework/html/libs/TlaniaPlatform.class.php) -> clase hermana
copy(tp_bootstrap($TMP, 'debian13', array(), 'web-platform.php'), "$INC/libs/TlaniaPlatform.class.php");
set_include_path($INC.PATH_SEPARATOR.get_include_path());

$GLOBALS['paloDBOpened'] = array();
function _tr($s) { return $s; }
function get_language() { return 'en'; }
class Services_JSON { function encode($x) { return json_encode($x); } }
class paloDB {
    public $errMsg = '';
    function __construct($dsn) { $GLOBALS['paloDBOpened'][] = $dsn; }
    function getFirstRowQuery($q, $a = FALSE, $p = array()) { return isset($GLOBALS['fakeFirstRow']) ? $GLOBALS['fakeFirstRow'] : array(); }
    function fetchTable($q, $a = FALSE, $p = array()) { return isset($GLOBALS['fakeTable']) ? $GLOBALS['fakeTable'] : array(); }
    function genQuery($q, $p = array()) { return TRUE; }
}
class paloACL {
    public $errMsg = '';
    function __construct($db) {}
    function getIdUser($u) { return 1; }
    function getUserExtension($u) { return '1001'; }
    function isUserAdministratorGroup($u) { return TRUE; }
}
class FakeSmarty {
    public $vars = array();
    function assign($k, $v = NULL) { if (is_array($k)) $this->vars = array_merge($this->vars, $k); else $this->vars[$k] = $v; }
    function fetch($t) { return "fetched:".basename($t); }
}
$arrConf = array(
    'tlania_dsn' => array('acl' => 'sqlite3:///nonexistent/acl.db', 'settings' => 'sqlite3:///nonexistent/settings.db'),
    'tlania_dbdir' => "$TMP/db",
    'basePath' => $INC,
);
mkdir("$TMP/db");
$_SESSION = array('tlania_user' => 'admin');
$_SERVER['SCRIPT_FILENAME'] = "$TMP/index.php";

require_once "$DASH/libs/DashboardHelper.class.php";

/* ---------------------------------------------------------------------
 * ProcessesStatus: estado de servicios mediante argv de systemctl, servicios opcionales
 * ocultos cuando no están instalados.
 * ------------------------------------------------------------------- */
$UNITS = "$TMP/units";
mkdir($UNITS);
foreach (array('asterisk', 'postfix', 'mariadb', 'apache2') as $u) touch("$UNITS/$u.service");
DashboardHelper::$unitDirs = array($UNITS);
make_stub('systemctl', <<<SH
#!/bin/sh
{ printf '%s' systemctl; for a in "\$@"; do printf '\\037%s' "\$a"; done; printf '\\n'; } >> '$ARGVLOG'
verb="\$1"; shift
for u in "\$@"; do
    [ "\$u" = "--" ] && continue
    case "\$verb:\$u" in
        is-active:asterisk.service|is-active:mariadb.service|is-active:apache2.service|is-active:httpd.service) echo active ;;
        is-active:*) echo inactive ;;
        is-enabled:asterisk.service|is-enabled:apache2.service|is-enabled:httpd.service) echo enabled ;;
        is-enabled:*) echo disabled ;;
    esac
done
exit 3
SH);
putenv("PATH=$BIN:/usr/bin:/bin");
@unlink($ARGVLOG);
require_once "$DASH/applets/ProcessesStatus/index.php";
$ps = new Applet_ProcessesStatus();
$m = new ReflectionMethod($ps, 'getStatusServices');
$services = $m->invoke($ps);
check('ProcessesStatus: core services listed', isset($services['Asterisk'], $services['Postfix'], $services['MySQL'], $services['Apache']),
    json_encode(array_keys($services)));
check('ProcessesStatus: OpenFire/Prosody/Hylafax/Dialer hidden when not installed',
    !isset($services['OpenFire']) && !isset($services['Prosody']) && !isset($services['Hylafax']) && !isset($services['Dialer']),
    json_encode(array_keys($services)));
check('ProcessesStatus: running unit is OK', $services['Asterisk']['status_service'] == 'OK' && $services['MySQL']['status_service'] == 'OK',
    json_encode($services));
check('ProcessesStatus: stopped unit is Shutdown', $services['Postfix']['status_service'] == 'Shutdown', json_encode($services['Postfix']));
check('ProcessesStatus: enabled flags from is-enabled', $services['Asterisk']['activate'] == 1 && $services['Postfix']['activate'] == 0,
    json_encode($services));
$calls = argv_calls('systemctl');
$active = array_values(array_filter($calls, function ($c) { return $c[1] == 'is-active'; }));
check('ProcessesStatus: systemctl is-active argv with fixed unit names',
    count($active) == 1 && $active[0] == array('systemctl', 'is-active', '--', 'asterisk.service', 'postfix.service', 'mariadb.service', 'apache2.service'),
    json_encode($calls));
check('ProcessesStatus: Debian apache2 unit is the Apache service', $services['Apache']['status_service'] == 'OK' && $services['Apache']['activate'] == 1,
    json_encode($services['Apache']));
// un sistema de la era EL (solo httpd.service) todavía se encuentra
unlink("$UNITS/apache2.service");
touch("$UNITS/httpd.service");
@unlink($ARGVLOG);
$services = $m->invoke(new Applet_ProcessesStatus());
$active = array_values(array_filter(argv_calls('systemctl'), function ($c) { return $c[1] == 'is-active'; }));
check('ProcessesStatus: httpd unit still found when apache2 is absent', $services['Apache']['status_service'] == 'OK'
    && in_array('httpd.service', $active[0]), json_encode($active));
unlink("$UNITS/httpd.service");
touch("$UNITS/apache2.service");
check('ProcessesStatus: no pidof/service calls', count(argv_calls('pidof')) == 0);
$_SESSION['tlania_user'] = 'admin';

// Un servicio del núcleo no instalado informa Not_exists.
unlink("$UNITS/postfix.service");
$services = $m->invoke(new Applet_ProcessesStatus());
check('ProcessesStatus: core service without unit file is Not_exists', $services['Postfix']['status_service'] == 'Not_exists',
    json_encode($services['Postfix']));

// Control: un servicio inválido se rechaza antes de ejecutar cualquier comando.
@unlink($ARGVLOG);
$_REQUEST = array('process' => 'asterisk; id');
$r = json_decode($ps->handleJSON_processcontrol_start(NULL, 'dashboard', array()), TRUE);
check('ProcessesStatus: control rejects unknown service', $r['status'] == 'error' && !file_exists($ARGVLOG), json_encode($r));

// Control: la única línea sudo para servicios es sudo -n -u root /usr/sbin/tlania-service <unidad> <verbo>
make_stub('sudo');
foreach (array(
        array('Asterisk', 'restart', array('asterisk', 'restart')),
        array('Apache', 'restart', array('apache2', 'restart')),
        array('MySQL', 'stop', array('mariadb', 'stop')),
    ) as $t) {
    @unlink($ARGVLOG);
    $_REQUEST = array('process' => $t[0]);
    $r = json_decode($ps->{'handleJSON_processcontrol_'.$t[1]}(NULL, 'dashboard', array()), TRUE);
    $calls = argv_calls('sudo');
    check("ProcessesStatus: {$t[1]} {$t[0]} via sudo tlania-service argv",
        $r['status'] == 'success' && $calls == array(array_merge(array('sudo', '-n', '-u', 'root', '/usr/sbin/tlania-service'), $t[2])),
        json_encode(array($r, $calls)));
}
// desactivar un servicio en ejecución: rchkconfig (mediante /usr/bin/tlania-helper, apache2 es uno de
// sus nombres aceptados) y luego tlania-service <unidad> stop
@unlink($ARGVLOG);
$_REQUEST = array('process' => 'Apache');
$r = json_decode($ps->handleJSON_processcontrol_deactivate(NULL, 'dashboard', array()), TRUE);
// con tlania-framework instalado, /usr/bin/tlania-helper existe y se reejecuta a sí mismo mediante
// sudo (el stub) para rchkconfig: aquí solo se comparan las líneas de control de servicios
$svc = array_values(array_filter(argv_calls('sudo'), function ($c) { return in_array('/usr/sbin/tlania-service', $c, TRUE); }));
check('ProcessesStatus: deactivate Apache -> sudo tlania-service apache2 stop',
    $r['status'] == 'success' && $svc == array(array('sudo', '-n', '-u', 'root', '/usr/sbin/tlania-service', 'apache2', 'stop')),
    json_encode(array($r, argv_calls('sudo'))));
$src = file_get_contents("$DASH/applets/ProcessesStatus/index.php");
check('ProcessesStatus: no /sbin/service or generic-cloexec left', strpos($src, '/sbin/service') === FALSE && strpos($src, 'generic-cloexec') === FALSE);

/* ---------------------------------------------------------------------
 * Applets System / Emails: IMAP sobre un socket (DashboardImap), con o sin ext-imap.
 * Un servidor IMAP falso con guion (una conexión por ejecución) responde LOGIN, GETQUOTAROOT,
 * EXAMINE, SEARCH, FETCH y LOGOUT; registra cada línea de comando que recibe.
 * ------------------------------------------------------------------- */
print "INFO ext-imap ".(function_exists('imap_open') ? 'loaded' : 'not loaded')."\n";
$FAKEIMAP = "$TMP/fake_imap.php";
file_put_contents($FAKEIMAP, <<<'PHPSRV'
<?php
// fake_imap.php MODO REGISTRO: escucha en 127.0.0.1, imprime el puerto y atiende una sola conexión
list(, $mode, $log) = $argv;
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$name = stream_socket_get_name($srv, FALSE);
echo substr($name, strrpos($name, ':') + 1), "\n";
fflush(STDOUT);
$c = @stream_socket_accept($srv, 10);
if ($c === FALSE) exit(1);
stream_set_timeout($c, 10);
if ($mode == 'garbage') { fwrite($c, "HTTP/1.1 400 Bad Request\r\n\r\n"); sleep(1); exit(0); }
fwrite($c, "* OK [CAPABILITY IMAP4rev1] fake ready\r\n");
$hdr = array(1 => "Date: Mon, 2 Nov 2026 10:00:00 +0000\r\nFrom: Ana <ana@example.com>\r\nSubject: first\r\n\r\n",
    3 => "Date: Tue, 3 Nov 2026 11:00:00 +0000\r\nFrom: Bob <bob@example.com>\r\nSubject: =?UTF-8?Q?caf=C3=A9?=\r\n continued\r\n\r\n");
while (($l = fgets($c)) !== FALSE) {
    file_put_contents($log, $l, FILE_APPEND);
    if (!preg_match('/^(\S+) (\S+)/', $l, $m)) break;
    list(, $tag, $verb) = $m;
    switch (strtoupper($verb)) {
    case 'LOGIN':
        fwrite($c, strpos($l, '"secret"') !== FALSE ? "$tag OK logged in\r\n" : "$tag NO [AUTHENTICATIONFAILED] Invalid credentials\r\n");
        break;
    case 'GETQUOTAROOT':
        fwrite($c, "* QUOTAROOT INBOX user/ana@example.com\r\n* QUOTA user/ana@example.com (STORAGE 120 1024)\r\n$tag OK done\r\n");
        break;
    case 'EXAMINE':
        fwrite($c, "* 3 EXISTS\r\n* OK [READ-ONLY] x\r\n$tag OK [READ-ONLY] done\r\n");
        break;
    case 'SEARCH':
        fwrite($c, "* SEARCH 1 3\r\n$tag OK done\r\n");
        break;
    case 'FETCH':
        foreach ($hdr as $n => $h)
            fwrite($c, "* $n FETCH (FLAGS (".($n == 3 ? '\\Recent' : '').") BODY[HEADER.FIELDS (DATE FROM SUBJECT)] {".strlen($h)."}\r\n$h)\r\n");
        fwrite($c, "$tag OK done\r\n");
        break;
    case 'LOGOUT':
        fwrite($c, "* BYE\r\n$tag OK bye\r\n");
        exit(0);
    default:
        fwrite($c, "$tag BAD unknown\r\n");
    }
}
PHPSRV);
// inicia un servidor falso; devuelve array(proceso, endpoint, registro)
function fake_imap($mode)
{
    global $FAKEIMAP, $TMP;
    $log = "$TMP/imap-$mode-".bin2hex(random_bytes(3)).'.log';
    $p = proc_open(array(PHP_BINARY, $FAKEIMAP, $mode, $log), array(1 => array('pipe', 'w')), $pipes);
    $port = trim(fgets($pipes[1]));
    return array($p, $pipes, "tcp://127.0.0.1:$port", $log);
}
function fake_imap_end($srv)
{
    fclose($srv[1][1]);
    proc_close($srv[0]);
    return file_exists($srv[3]) ? file_get_contents($srv[3]) : '';
}
// un puerto en el que nada escucha: se enlaza, se lee el puerto, se cierra
$tmpSrv = stream_socket_server('tcp://127.0.0.1:0');
$closed = stream_socket_get_name($tmpSrv, FALSE);
fclose($tmpSrv);

require_once "$DASH/libs/DashboardImap.class.php";
require_once "$DASH/applets/Emails/index.php";
class Test_System extends Applet_System { protected function imapClient() { return new DashboardImap($GLOBALS['imapEndpoint'], 3); } }
class Test_Emails extends Applet_Emails { protected function imapClient() { return new DashboardImap($GLOBALS['imapEndpoint'], 3); } }

// cliente: éxito, contraseña incorrecta, conexión rechazada, respuesta basura
$srv = fake_imap('ok');
$cl = new DashboardImap($srv[2], 3);
$ok = $cl->login('ana@example.com', 'secret');
$quota = $ok ? $cl->quotaRoot('INBOX') : NULL;
$mails = $ok ? $cl->unseenHeaders('INBOX', 8) : NULL;
$cl->logout();
$log = fake_imap_end($srv);
check('DashboardImap: login on success', $ok === TRUE, $cl->error);
check('DashboardImap: GETQUOTAROOT parsed', $quota === array('usage' => 120, 'limit' => 1024), json_encode($quota));
check('DashboardImap: unseen messages newest first with raw unfolded headers', is_array($mails) && count($mails) == 2
    && $mails[0]['from'] == 'Bob <bob@example.com>' && $mails[0]['subject'] == '=?UTF-8?Q?caf=C3=A9?= continued'
    && $mails[0]['recent'] === TRUE && $mails[1]['subject'] == 'first' && $mails[1]['date'] == 'Mon, 2 Nov 2026 10:00:00 +0000'
    && $mails[1]['seen'] === FALSE && $mails[1]['answered'] === FALSE, json_encode($mails));
check('DashboardImap: commands sent (quoted LOGIN, read-only EXAMINE, BODY.PEEK, LOGOUT)',
    preg_match('/^D001 LOGIN "ana@example\.com" "secret"\r\nD002 GETQUOTAROOT "INBOX"\r\nD003 EXAMINE "INBOX"\r\nD004 SEARCH UNSEEN UNANSWERED\r\n'
        .'D005 FETCH 1,3 \(FLAGS BODY\.PEEK\[HEADER\.FIELDS \(DATE FROM SUBJECT\)\]\)\r\nD006 LOGOUT\r\n$/', $log) === 1, $log);
$srv = fake_imap('ok');
$cl = new DashboardImap($srv[2], 3);
$ok = $cl->login('ana@example.com', 'wrong');
fake_imap_end($srv);
check('DashboardImap: bad password -> FALSE', $ok === FALSE && $cl->error == 'LOGIN failed', $cl->error);
$cl = new DashboardImap("tcp://$closed", 3);
check('DashboardImap: connection refused -> FALSE', $cl->login('ana@example.com', 'secret') === FALSE
    && strpos($cl->error, 'connection failed') === 0, $cl->error);
$srv = fake_imap('garbage');
$cl = new DashboardImap($srv[2], 3);
$ok = $cl->login('ana@example.com', 'secret');
fake_imap_end($srv);
check('DashboardImap: garbage reply -> FALSE', $ok === FALSE && $cl->error == 'not an IMAP server greeting', $cl->error);
$cl = new DashboardImap("tcp://$closed", 3);
check('DashboardImap: credentials with CR/LF refused before connecting', $cl->login("ana\r\nD9 LOGOUT", 'secret') === FALSE
    && $cl->error == 'invalid credentials');

// applets
foreach (array('Test_System', 'Test_Emails') as $cls) {
    $GLOBALS['paloDBOpened'] = array();
    $o = new $cls();
    $r = json_decode($o->handleJSON_getContent(new FakeSmarty(), 'dashboard', array()), TRUE);
    check("$cls: email service absent reported, no database opened", is_array($r) && $r['status'] == 'error'
        && $r['message'] == 'Email service not installed' && count($GLOBALS['paloDBOpened']) == 0, json_encode($r));
}
touch("$TMP/db/email.db");
$GLOBALS['fakeTable'] = array(array('login', 'ana'), array('domain', 'example.com'), array('password', 'secret'));
$GLOBALS['fakeFirstRow'] = array('password' => 'secret');
$srv = fake_imap('ok');
$GLOBALS['imapEndpoint'] = $srv[2];
$_SESSION['tlania_user'] = 'admin';
$r = json_decode((new Test_System())->handleJSON_getContent(new FakeSmarty(), 'dashboard', array()), TRUE);
fake_imap_end($srv);
check('System applet: quota from the IMAP server', is_array($r) && $r['status'] == 'success'
    && $r['html'] == "Quota asigned 1024 KB<br/>\nQuota Used 120 KB<br/>\nQuota free space 904 KB", json_encode($r));
$srv = fake_imap('ok');
$GLOBALS['imapEndpoint'] = $srv[2];
$_SESSION['tlania_user'] = 'admin';
$sm = new FakeSmarty();
$r = json_decode((new Test_Emails())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
fake_imap_end($srv);
check('Emails applet: unseen messages assigned to the template', is_array($r) && $r['status'] == 'success'
    && $r['html'] == 'fetched:emails.tpl' && count($sm->vars['mails']) == 2 && $sm->vars['mails'][0]['from'] == 'Bob <bob@example.com>',
    json_encode(array($r, $sm->vars)));
foreach (array('wrong password' => 'ok', 'garbage reply' => 'garbage') as $what => $mode) {
    $srv = fake_imap($mode);
    $GLOBALS['imapEndpoint'] = $srv[2];
    $GLOBALS['fakeTable'][2] = array('password', 'wrong');
    $GLOBALS['fakeFirstRow'] = array('password' => 'wrong');
    $_SESSION['tlania_user'] = 'admin';
    $r = json_decode((new Test_System())->handleJSON_getContent(new FakeSmarty(), 'dashboard', array()), TRUE);
    fake_imap_end($srv);
    check("System applet: $what -> Imap: Connection error", is_array($r) && $r['status'] == 'error'
        && $r['message'] == 'Imap: Connection error', json_encode($r));
}
$GLOBALS['imapEndpoint'] = "tcp://$closed";
$_SESSION['tlania_user'] = 'admin';
$r = json_decode((new Test_Emails())->handleJSON_getContent(new FakeSmarty(), 'dashboard', array()), TRUE);
check('Emails applet: connection refused -> Imap: Connection error', is_array($r) && $r['status'] == 'error'
    && $r['message'] == 'Imap: Connection error', json_encode($r));
unset($GLOBALS['fakeTable'], $GLOBALS['fakeFirstRow']);
unlink("$TMP/db/email.db");
$_SESSION['tlania_user'] = 'admin';

/* ---------------------------------------------------------------------
 * Faxes / Calendar degradan cuando sus bases de datos no están instaladas.
 * ------------------------------------------------------------------- */
require_once "$DASH/applets/Faxes/index.php";
$GLOBALS['paloDBOpened'] = array();
$r = json_decode((new Applet_Faxes())->handleJSON_getContent(new FakeSmarty(), 'dashboard', array()), TRUE);
check('Faxes: fax.db absent degrades with message, no db opened', $r['status'] == 'error' && $r['message'] == 'Fax service not installed'
    && !preg_grep('/fax\.db/', $GLOBALS['paloDBOpened']), json_encode(array($r, $GLOBALS['paloDBOpened'])));
require_once "$DASH/applets/Calendar/index.php";
$GLOBALS['paloDBOpened'] = array();
$sm = new FakeSmarty();
$r = json_decode((new Applet_Calendar())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
check('Calendar: calendar.db absent shows no events, no db opened', $r['status'] == 'success' && $sm->vars['EVENTOS_DIAS'] === array()
    && !preg_grep('/calendar\.db/', $GLOBALS['paloDBOpened']), json_encode(array($r, $GLOBALS['paloDBOpened'])));

/* ---------------------------------------------------------------------
 * Sin JpGraph (EL10: php-jpgraph solo en el repositorio el8, QPL, sin
 * mantenimiento para PHP 8). Las gráficas del dashboard se dibujan en el navegador
 * (medidores JustGage, gráfica de rendimiento flot) a partir de datos JSON; los
 * endpoints de medidores del lado servidor, ya muertos, se eliminaron. CommunicationActivity sin
 * tlania-reports.
 * ------------------------------------------------------------------- */
$jpgraphRefs = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($DASH, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if (!preg_match('/\.(php|tpl|js)$/', $f->getFilename())) continue;
    if (preg_match('/jpgraph|paloSantoGraphImage|displayGraph/i', file_get_contents($f->getPathname())))
        $jpgraphRefs[] = substr($f->getPathname(), strlen($DASH) + 1);
}
check('dashboard: no JpGraph/paloSantoGraphImage/displayGraph references in live code', count($jpgraphRefs) == 0,
    implode(', ', $jpgraphRefs));
check('DashboardHelper: JpGraph support helpers removed', !method_exists('DashboardHelper', 'graphSupportAvailable')
    && !method_exists('DashboardHelper', 'loadGraphSupport') && !method_exists('DashboardHelper', 'graphUnavailableResponse'));
require_once "$DASH/applets/HardDrives/index.php";
require_once "$DASH/applets/SystemResources/index.php";
foreach (array('Applet_HardDrives', 'Applet_SystemResources') as $cls)
    check("$cls: no server-side graphic endpoint", !method_exists($cls, 'handleJSON_graphic'));
$GLOBALS['graphDrawn'] = array();
// settings.db simulada: los applets leen claves; las que no están valen fakeSettingsDefault
// ('1' para HardDrives; '' como get_key_settings real en la sección News)
$GLOBALS['fakeSettings'] = array();
$GLOBALS['fakeSettingsDefault'] = '1';
$GLOBALS['fakeSettingsWrites'] = array();
if (!function_exists('get_key_settings')) {
    function get_key_settings($db, $k) { return array_key_exists($k, $GLOBALS['fakeSettings']) ? $GLOBALS['fakeSettings'][$k] : $GLOBALS['fakeSettingsDefault']; }
}
if (!function_exists('set_key_settings')) {
    function set_key_settings($db, $k, $v) { $GLOBALS['fakeSettingsWrites'][] = array($k, $v); $GLOBALS['fakeSettings'][$k] = $v; return TRUE; }
}
$sm = new FakeSmarty();
$r = json_decode((new Applet_HardDrives())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
check('HardDrives: content renders with the gauge data', $r['status'] == 'success' && $r['html'] == 'fetched:harddrives.tpl'
    && isset($sm->vars['part']) && is_array($sm->vars['part']), json_encode($r));
foreach ($sm->vars['part'] as $p)
    check("HardDrives: gauge value of {$p['punto_montaje']} is a percentage", is_float($p['porcentaje_usado'])
        && $p['porcentaje_usado'] >= 0 && $p['porcentaje_usado'] <= 100, json_encode($p));
// informe de directorios: el tooltip de correos es el spool de Cyrus de la capa de plataforma
$sm = new FakeSmarty();
$r = json_decode((new Applet_HardDrives())->handleJSON_dirspacereport($sm, 'dashboard', array()), TRUE);
check('HardDrives: emails directory is dir.cyrus_spool', isset($sm->vars['listaReporteDir']['emails']['dir'])
    && $sm->vars['listaReporteDir']['emails']['dir'] === tp_value('debian13', 'dir.cyrus_spool'), json_encode($sm->vars));
$tpl = file_get_contents("$DASH/applets/HardDrives/tpl/harddrives.tpl");
check('HardDrives: template draws the gauge in the browser, no graph image', strpos($tpl, 'new JustGage(') !== FALSE
    && strpos($tpl, 'graphic') === FALSE);
// Endpoint de datos del medidor consultado por SystemResources/js/javascript.js
$_SESSION['dashboard']['cpusample'] = array_fill(0, 7, '0');
$r = json_decode((new Applet_SystemResources())->handleJSON_updateStatus(new FakeSmarty(), 'dashboard', array()), TRUE);
$keys = is_array($r) && isset($r['status']) && is_array($r['status']) ? array_keys($r['status']) : array();
sort($keys);
check('SystemResources: updateStatus returns the gauge fractions', $keys == array('cpugauge', 'memgauge', 'swapgauge'), json_encode($r));
foreach ($keys as $k)
    check("SystemResources: $k fraction in [0,1]", is_numeric($r['status'][$k]) && $r['status'][$k] >= 0 && $r['status'][$k] <= 1,
        json_encode($r['status']));
$js = file_get_contents("$DASH/applets/SystemResources/js/javascript.js");
check('SystemResources: gauges drawn and refreshed in the browser', strpos($js, 'new JustGage(') !== FALSE
    && strpos($js, "action:\t\t'updateStatus'") !== FALSE, '');
check('no graph drawn server side', count($GLOBALS['graphDrawn']) == 0);
$ca = file_get_contents("$DASH/applets/CommunicationActivity/index.php");
check('CommunicationActivity: paloSantoTrunk (tlania-reports) is optional',
    preg_match('/if \(is_file\("\{\$arrConf\[\'basePath\'\]\}\/libs\/paloSantoTrunk\.class\.php"\)\)/', $ca)
    && strpos($ca, "function_exists('getTrunks')") !== FALSE);

/* ---------------------------------------------------------------------
 * TelephonyHardware sin DAHDI.
 * ------------------------------------------------------------------- */
if (!file_exists('/usr/sbin/dahdi_hardware')) {
    require_once "$DASH/applets/TelephonyHardware/index.php";
    $sm = new FakeSmarty();
    $r = json_decode((new Applet_TelephonyHardware())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
    check('TelephonyHardware: no dahdi -> empty card list and no-hardware label', $r['status'] == 'success'
        && $sm->vars['telephonycards'] === array() && $sm->vars['LABEL_CARD_NOT_FOUND'] == 'No telephony hardware detected',
        json_encode(array($r, $sm->vars)));
}

/* ---------------------------------------------------------------------
 * TelephonyHardware: solo detección local, sin el registro de tarjetas
 * por el webservice SOAP del proyecto original.
 * ------------------------------------------------------------------- */
require_once "$DASH/applets/TelephonyHardware/index.php";
check('TelephonyHardware: no remote registration WSDL', !defined('WEBSERVICE_CARD_REGISTRATION')
    && strpos(file_get_contents("$DASH/applets/TelephonyHardware/index.php"), 'SoapClient') === FALSE);
check('TelephonyHardware: register form and save endpoints removed',
    !method_exists('Applet_TelephonyHardware', 'handleJSON_registerform') && !method_exists('Applet_TelephonyHardware', 'handleJSON_registersave'));
$tpl = file_get_contents("$DASH/applets/TelephonyHardware/tpl/telephonyhardware.tpl");
check('TelephonyHardware: template lists cards without a registration link', strpos($tpl, 'telephonyhardware_editregister') === FALSE
    && strpos($tpl, '{$cardinfo.card|escape:html}') !== FALSE && strpos($tpl, '{$LABEL_CARD_NOT_FOUND}') !== FALSE);
check('TelephonyHardware: registration JavaScript removed', !file_exists("$DASH/applets/TelephonyHardware/js/javascript.js")
    && strpos($tpl, 'javascript.js') === FALSE);

/* ---------------------------------------------------------------------
 * News: feed configurable (clave tlania_news_channel), por defecto las
 * versiones del proyecto, descarga en el servidor con 3 s de límite y caché, "off" lo
 * desactiva; sin red el applet responde enseguida con un error y no se cuelga.
 * ------------------------------------------------------------------- */
class SimplePie {
    static $log = array();
    static $fail = FALSE;
    function __call($m, $a) { self::$log[] = array($m, $a); return TRUE; }
    function init() { self::$log[] = array('init', array()); return !self::$fail; }
    function error() { return self::$fail ? 'cURL error 28: Connection timed out after 3001 milliseconds' : NULL; }
    function get_items() { return self::$fail ? array() : array(new FakeFeedItem()); }
    function get_link() { return self::$fail ? NULL : 'https://github.com/tlaniapbx/tlania-distro/releases'; }
}
class FakeFeedItem {
    function get_title() { return 'Tlania 1.0'; }
    function get_link() { return 'https://github.com/tlaniapbx/tlania-distro/releases/tag/v1.0.0'; }
    function get_date($f) { return mktime(0, 0, 0, 1, 2, 2027); }
}
function simplepie_calls($name) {
    return array_values(array_filter(SimplePie::$log, function ($c) use ($name) { return $c[0] === $name; }));
}
function news_run($channel, $fail = FALSE) {
    SimplePie::$log = array(); SimplePie::$fail = $fail;
    $GLOBALS['fakeSettingsWrites'] = array();
    $GLOBALS['fakeSettingsDefault'] = '';
    if (is_null($channel)) unset($GLOBALS['fakeSettings']['tlania_news_channel']);
    else $GLOBALS['fakeSettings']['tlania_news_channel'] = $channel;
    $sm = new FakeSmarty();
    $t0 = microtime(TRUE);
    $r = json_decode((new Applet_News())->handleJSON_getContent($sm, 'dashboard', array()), TRUE);
    return array($r, $sm, microtime(TRUE) - $t0);
}
require_once "$DASH/applets/News/index.php";
$NEWS_DEFAULT = 'https://github.com/tlaniapbx/tlania-distro/releases.atom';
$news = file_get_contents("$DASH/applets/News/index.php");
check('News: no upstream feed or website left in the applet (license header aside)',
    strpos($news, 'cloud.issabel'.'.org') === FALSE && strpos($news, "'http://www.issabel".".org") === FALSE);

list($r, $sm) = news_run('');
$url = simplepie_calls('set_feed_url');
check('News: empty setting -> default feed (project releases)', count($url) == 1 && $url[0][1][0] === $NEWS_DEFAULT, json_encode($url));
check('News: default is not written back (follows the packaged default)', $GLOBALS['fakeSettingsWrites'] === array(),
    json_encode($GLOBALS['fakeSettingsWrites']));
$to = simplepie_calls('set_timeout');
check('News: fetch timeout is 3 s', count($to) == 1 && $to[0][1][0] === 3, json_encode($to));
check('News: cache enabled with a duration', count(simplepie_calls('enable_cache')) == 1
    && simplepie_calls('enable_cache')[0][1][0] === TRUE && count(simplepie_calls('set_cache_duration')) == 1);
check('News: items rendered with the feed link as website', $r['status'] == 'success' && $r['html'] == 'fetched:rssfeed.tpl'
    && $sm->vars['NEWS_LIST'][0]['title'] == 'Tlania 1.0' && $sm->vars['NEWS_LIST'][0]['date_format'] == '2027.01.02'
    && $sm->vars['WEBSITE'] == 'https://github.com/tlaniapbx/tlania-distro/releases', json_encode(array($r, $sm->vars)));

list($r) = news_run(NULL);
$url = simplepie_calls('set_feed_url');
check('News: missing setting -> default feed', count($url) == 1 && $url[0][1][0] === $NEWS_DEFAULT, json_encode($url));

list($r) = news_run('https://cloud.issabel'.'.org/news.php');
$url = simplepie_calls('set_feed_url');
check('News: upgraded system with the old upstream feed -> default feed', count($url) == 1 && $url[0][1][0] === $NEWS_DEFAULT,
    json_encode($url));
check('News: old upstream feed setting is cleared once', $GLOBALS['fakeSettingsWrites'] === array(array('tlania_news_channel', '')),
    json_encode($GLOBALS['fakeSettingsWrites']));

list($r) = news_run('https://example.org/feed.xml');
$url = simplepie_calls('set_feed_url');
check('News: administrator feed used as is (no ?lang parameter added)', count($url) == 1 && $url[0][1][0] === 'https://example.org/feed.xml',
    json_encode($url));

list($r, $sm) = news_run('off');
check('News: "off" disables the feed (no download, empty list with a message)', count(SimplePie::$log) == 0
    && $r['status'] == 'success' && $sm->vars['NEWS_LIST'] === array() && $sm->vars['NO_NEWS'] == 'News feed disabled',
    json_encode(array($r, $sm->vars, SimplePie::$log)));

list($r, $sm) = news_run('file:///etc/passwd');
check('News: only http(s) feeds are fetched', count(simplepie_calls('set_feed_url')) == 0 && $r['status'] == 'error',
    json_encode(array($r, SimplePie::$log)));

list($r, $sm, $dt) = news_run('', TRUE);
check('News: network blocked -> error answer without hanging', $r['status'] == 'error'
    && $r['message'] == 'Could not get web server information. You may not have internet access or the web server is down'
    && $dt < 1.0, json_encode(array($r, $dt)));

/* ---------------------------------------------------------------------
 * Unidades de DashboardHelper.
 * ------------------------------------------------------------------- */
$LOGS = "$TMP/log";
mkdir($LOGS);
file_put_contents("$LOGS/audit.log.1",
    "[Nov 01 08:00:00] LOGIN admin: Web Interface login successful. Accepted password for admin from 10.0.0.1.\n");
touch("$LOGS/audit.log.1", time() - 86400);
file_put_contents("$LOGS/audit.log",
    "[Nov 14 09:00:00] NAVIGATION admin: User admin visited \"Dashboard\" from 10.0.0.2.\n".
    "[Nov 14 09:30:00] LOGIN admin: Web Interface login successful. Accepted password for admin from 10.0.0.2 using two factor authentication.\n".
    "[Nov 15 10:00:00] LOGIN admin: Web Interface login successful. Accepted password for admin from 10.0.0.3.\n");
$ll = DashboardHelper::previousWebLogin(glob("$LOGS/audit.log*"));
check('previousWebLogin: second-to-last login across rotated logs', $ll == array('date' => 'Nov 14 09:30:00', 'ip' => '10.0.0.2'), json_encode($ll));
unlink("$LOGS/audit.log");
$ll = DashboardHelper::previousWebLogin(glob("$LOGS/audit.log*"));
check('previousWebLogin: single login is returned', $ll == array('date' => 'Nov 01 08:00:00', 'ip' => '10.0.0.1'), json_encode($ll));
check('previousWebLogin: no logs -> NULL', DashboardHelper::previousWebLogin(array()) === NULL);

$ts = mktime(10, 20, 30, 11, 15, 2026);
$s = DashboardHelper::formatDateTime($ts, 'es');
check('formatDateTime: locale-aware string containing the year', is_string($s) && strpos($s, '2026') !== FALSE, (string)$s);
check('localeFromLanguage: br and fa mappings', DashboardHelper::localeFromLanguage('br') == 'pt_BR'
    && DashboardHelper::localeFromLanguage('fa') == 'fa_IR' && DashboardHelper::localeFromLanguage('es') == 'es_ES');

check('isTrafficInterface: predictable names counted, lo/veth excluded',
    DashboardHelper::isTrafficInterface('ens3') && DashboardHelper::isTrafficInterface('enp0s31f6')
    && DashboardHelper::isTrafficInterface('eth0') && !DashboardHelper::isTrafficInterface('lo')
    && !DashboardHelper::isTrafficInterface('veth1234') && !DashboardHelper::isTrafficInterface('docker0'));

$reg = <<<TXT

 <Registration/ServerURI..............................>  <Auth....................>  <Status.......>
==========================================================================================

 trunk1/sip:sip.provider.com:5060                        trunk1                      Registered        (exp. 3540s)
 trunk2/sip:other.example.net                                                        Rejected

Objects found: 2

TXT;
$r = DashboardHelper::parsePjsipRegistrations($reg);
check('parsePjsipRegistrations', $r == array('trunk1' => 'Registered', 'trunk2' => 'Rejected'), json_encode($r));
$eps = <<<TXT

 Endpoint:  <Endpoint/CID.....................................>  <State.....>  <Channels.>
    I/OAuth:  <AuthId/UserName...........................................................>
        Aor:  <Aor............................................>  <MaxContact>
==========================================================================================

 Endpoint:  1001/1001                                            Not in use    0 of inf
     InAuth:  1001-auth/1001
 Endpoint:  1002                                                 Unavailable   0 of inf
 Endpoint:  dummy_endpoint                                       Unavailable   0 of inf
 Endpoint:  trunk1                                               Not in use    0 of inf

Objects found: 4
TXT;
$r = DashboardHelper::parsePjsipEndpoints($eps);
check('parsePjsipEndpoints', $r == array('1001' => 'Not in use', '1002' => 'Unavailable', 'trunk1' => 'Not in use'), json_encode($r));

restore_error_handler();
check('no PHP warnings/deprecations from code under test', count($phpErrors) == 0, implode(' | ', $phpErrors));

print ($failures > 0) ? "FAILED: $failures check(s)\n" : "ALL PASSED\n";
exit($failures > 0 ? 1 : 0);
