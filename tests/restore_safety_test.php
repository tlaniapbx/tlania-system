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
 * Pruebas de seguridad de la restauración del helper privilegiado backupengine (corrección diferida
 * "backupengine --restore como root").
 *
 * Los backups manipulados (recorrido de rutas, miembros absolutos, miembros de enlace simbólico/enlace duro/dispositivo,
 * modos setuid, enlaces simbólicos plantados en el árbol activo) deben rechazarse
 * o neutralizarse sin escribir fuera de los destinos de la restauración, y un backup
 * normal debe seguir restaurándose. runuser/setsid se simulan para ejecutar el comando como
 * el usuario actual y registrar su argv.
 *
 * Ejecutar: php tests/restore_safety_test.php
 * Opcional: BACKUPENGINE=/ruta/a/backupengine para probar otra copia.
 * Imprime PASS/FAIL por cada comprobación y termina con 1 cuando alguna falla. El estado temporal
 * vive en un directorio privado bajo el directorio temporal del sistema; se
 * elimina si tiene éxito y se conserva (se imprime la ruta) si falla.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
$failures = 0;

/* Stub de la conexión root de MariaDB: registra las sentencias (preparación de la cuenta de restauración) */
class MiniRootPDO
{
    public $log = array();
    public function quote($s) { return "'".addslashes($s)."'"; }
    public function setAttribute($a, $v) { return TRUE; }
    public function exec($sql) { $this->log[] = $sql; return 0; }
    // consultas preparadas (rutinas de la base restaurada): sin filas
    public function prepare($sql) { return new MiniRootStmt(); }
}
class MiniRootStmt
{
    public function execute($params = NULL) { return TRUE; }
    public function fetchAll($mode = NULL) { return array(); }
}
function check($bCondition, $sLabel)
{
    global $failures;
    if ($bCondition) {
        print "PASS: $sLabel\n";
    } else {
        print "FAIL: $sLabel\n";
        $failures++;
    }
}

function make_scratch()
{
    $base = sys_get_temp_dir();
    for ($i = 0; $i < 10; $i++) {
        $d = $base.'/tlania-restore-safety-test.'.bin2hex(random_bytes(6));
        if (@mkdir($d, 0700)) return $d;
    }
    fwrite(STDERR, "cannot create scratch directory\n");
    exit(1);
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

// error_exit() del helper lanza una excepción aquí para poder observar una restauración rechazada
class ExitException extends Exception {}
function error_exit($sMsg, $errorcode = 1)
{
    throw new ExitException($sMsg);
}

/* ---- escritor de tar mínimo capaz de producir archivos hostiles ---------------- */
function tar_header($sName, $sType, $iSize, $iMode, $sLink = '')
{
    $h = str_pad($sName, 100, "\0")
        .sprintf("%07o\0", $iMode).sprintf("%07o\0", 0).sprintf("%07o\0", 0)
        .sprintf("%011o\0", $iSize).sprintf("%011o\0", 1700000000)
        .'        '.$sType.str_pad($sLink, 100, "\0")
        ."ustar\0".'00'.str_repeat("\0", 64)
        .sprintf("%07o\0", 0).sprintf("%07o\0", 0).str_repeat("\0", 155);
    $h = str_pad($h, 512, "\0");
    $iSum = 0;
    for ($i = 0; $i < 512; $i++) $iSum += ord($h[$i]);
    return substr_replace($h, sprintf("%06o\0 ", $iSum), 148, 8);
}

function tar_pad($s)
{
    return $s.str_repeat("\0", (512 - strlen($s) % 512) % 512);
}

/* $entries: lista de array(name, type, data, mode, link); type f d l h c */
function tar_build(array $entries)
{
    $map = array('f' => '0', 'd' => '5', 'l' => '2', 'h' => '1', 'c' => '3');
    $s = '';
    foreach ($entries as $e) {
        list($sName, $sType) = $e;
        $sData = isset($e[2]) ? $e[2] : '';
        $iMode = isset($e[3]) ? $e[3] : (($sType == 'd') ? 0755 : 0644);
        $sLink = isset($e[4]) ? $e[4] : '';
        if (strlen($sName) > 99) {
            $s .= tar_header('././@LongLink', 'L', strlen($sName) + 1, 0644).tar_pad($sName."\0");
            $sName = substr($sName, 0, 99);
        }
        $iSize = ($sType == 'f') ? strlen($sData) : 0;
        $s .= tar_header($sName, $map[$sType], $iSize, $iMode, $sLink);
        if ($iSize > 0) $s .= tar_pad($sData);
    }
    $s .= str_repeat("\0", 1024);
    return str_pad($s, (int)ceil(strlen($s) / 10240) * 10240, "\0");
}

function tgz(array $entries)
{
    return gzencode(tar_build($entries));
}

/* Tarball de backup externo con a_options.xml que lista $options y $files
 * (name => bytes) bajo backup/. $extra son entradas externas sin procesar. */
function make_backup($sPath, array $options, array $files, array $extra = array())
{
    $xml = '<?xml version="1.0"?><raiz><options id="grp">';
    foreach ($options as $o) $xml .= "<option>$o</option>";
    $xml .= '</options></raiz>';
    $entries = array(array('backup/', 'd'), array('backup/a_options.xml', 'f', $xml));
    foreach ($files as $sName => $sData) $entries[] = array("backup/$sName", 'f', $sData);
    file_put_contents($sPath, tar_build(array_merge($entries, $extra)));
}

function run_restore($sFile, $sComponents)
{
    global $outDir;
    ob_start();
    try {
        $r = action_runRestore(array(array(array('--backupfile', $sFile), array('--tmpdir', $outDir),
            array('--components', $sComponents)), array()));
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

$SCRATCH = make_scratch();
print "scratch: $SCRATCH\n";
$ME = posix_getpwuid(posix_geteuid())['name'];

// stubs de runuser/setsid: registran argv, ejecutan el comando como el usuario actual
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
$runuserLog = "$SCRATCH/runuser.log";
file_put_contents("$stubDir/runuser", <<<'STUB'
#!/bin/bash
printf '%s\n' "RUNUSER $*" >> "$RUNUSER_LOG"
while [ $# -gt 0 ] && [ "$1" != "--" ]; do shift; done
shift
exec "$@"
STUB);
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
$mysqlLog = "$SCRATCH/mysql.log";
file_put_contents("$stubDir/mysql", "#!/bin/bash\nprintf 'ARGV %s\\n' \"\$*\" >> \"\$MYSQL_LOG\"\n"
    ."printf 'PWD %s\\n' \"\$MYSQL_PWD\" >> \"\$MYSQL_LOG\"\ncat >> \"\$MYSQL_LOG.stdin\"\n");
foreach (array('runuser', 'setsid', 'mysql') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));
putenv("RUNUSER_LOG=$runuserLog");
putenv("MYSQL_LOG=$mysqlLog");

ob_start();
require_once $ENGINE;
ob_end_clean();

$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_SQL_USER'] = $ME;
$GLOBALS['BE_SECRET_BASE'] = "$SCRATCH/secret";
mkdir("$SCRATCH/secret", 0700);
$GLOBALS['sMysqlRootPass'] = 'R00t pa$$';
$GLOBALS['mysqlSchemata'] = array('asterisk');

$live = "$SCRATCH/live";
$outDir = "$SCRATCH/backups";
mkdir($outDir);
$outside = "$SCRATCH/outside";

$GLOBALS['BACKUP_PLAN'] = array('grp' => array(
    'dir_comp' => array('desc' => 'dir', 'components' => array(array('type' => 'dir',
        'parentdir' => "$live/etc", 'dirname' => 'conf', 'backupfile' => 'conf.tgz'))),
    'keep_comp' => array('desc' => 'dirkeep', 'components' => array(array('type' => 'dirkeep',
        'parentdir' => "$live/lib", 'dirname' => 'agi-bin', 'backupfile' => 'agi.tgz'))),
    'glob_comp' => array('desc' => 'pathlist', 'components' => array(array('type' => 'dir',
        'parentdir' => "$live/web/", 'pathlist' => array('fw_fop/*.cfg'), 'backupfile' => 'fop.tgz'))),
    'file_comp' => array('desc' => 'file', 'components' => array(array('type' => 'file',
        'path' => array("$live/lib/astdb.sqlite3", "$live/lib/astdb"),
        'restoreperm' => 0664, 'restoreown' => array($ME, $ME)))),
    'db_comp' => array('desc' => 'db', 'components' => array(array('type' => 'mysqldb',
        'database' => 'asterisk', 'backupfile' => 'asterisk_mysql.tgz'))),
    'root_comp' => array('desc' => 'root-only', 'components' => array(array('type' => 'dir',
        'parentdir' => '/usr', 'dirname' => 'tlania-restore-test-missing', 'backupfile' => 'root.tgz'))),
    // árbol privado (el spool de Cyrus): archivos 0600 / directorios 0700
    'priv_comp' => array('desc' => 'private', 'components' => array(array('type' => 'dir',
        'parentdir' => "$live/spool", 'dirname' => 'imap', 'backupfile' => 'imap.tgz', 'private' => TRUE))),
    'mail_comp' => array('desc' => 'email', 'restorerefused' => 'email restore is disabled for safety',
        'components' => array(array('type' => 'dir', 'parentdir' => "$live/etc", 'dirname' => 'conf',
        'backupfile' => 'conf.tgz'))),
));

function reset_live()
{
    global $live, $outside, $SCRATCH;
    rm_tree($live); rm_tree($outside);
    foreach (glob("$SCRATCH/workbase/safety/*") ?: array() as $f) unlink($f);
    mkdir("$live/etc/conf", 0755, TRUE);
    file_put_contents("$live/etc/conf/old.conf", "old\n");
    mkdir("$live/lib/agi-bin", 0755, TRUE);
    file_put_contents("$live/lib/agi-bin/local.agi", "local\n");
    mkdir("$live/web/fw_fop", 0755, TRUE);
    file_put_contents("$live/web/fw_fop/op.cfg", "live\n");
    mkdir($outside);
    file_put_contents("$outside/victim", "victim\n");
}

/* ------------------------------------------------------------------------ */
/* 1. Un backup normal se restaura como antes                                    */
/* ------------------------------------------------------------------------ */
reset_live();
make_backup("$outDir/good.tar", array('dir_comp', 'keep_comp', 'glob_comp', 'file_comp'), array(
    'conf.tgz' => tgz(array(array('conf/', 'd', '', 0700), array('conf/a.conf', 'f', "restored\n", 0600),
        array('conf/sub/', 'd', '', 0775), array('conf/sub/run.sh', 'f', "#!/bin/sh\n", 0750),
        array("conf/we ird\nname.conf", 'f', "odd\n", 0644),
        array('conf/'.str_repeat('L', 120).'.conf', 'f', "long\n", 0664))),
    'agi.tgz' => tgz(array(array('agi-bin/', 'd'), array('agi-bin/local.agi', 'f', "from backup\n", 0755),
        array('agi-bin/new.agi', 'f', "new\n", 0755))),
    'fop.tgz' => tgz(array(array('fw_fop/op.cfg', 'f', "restored cfg\n"))),
    'astdb.sqlite3' => "SQLITE-DATA",
));
$r = run_restore('good.tar', 'dir_comp,keep_comp,glob_comp,file_comp');
check($r === TRUE, 'a normal backup restores successfully');
check(@file_get_contents("$live/etc/conf/a.conf") === "restored\n", 'dir component file content restored');
check(!file_exists("$live/etc/conf/old.conf"), 'dir component replaces the previous directory contents');
check(@file_get_contents("$live/etc/conf/we ird\nname.conf") === "odd\n", 'member names with blanks and newlines restore');
check(@file_get_contents("$live/etc/conf/".str_repeat('L', 120).'.conf') === "long\n", 'GNU long member names restore');
// T6-07: el archivo conserva el modo del respaldo (antes se ampliaba a 0644/0755)
check(is_file("$live/etc/conf/sub/run.sh") && mode_of("$live/etc/conf/sub/run.sh") == 0750,
    'executable file keeps its archive mode 0750');
check(is_file("$live/etc/conf/a.conf") && mode_of("$live/etc/conf/a.conf") == 0600, 'owner-only file keeps its archive mode 0600');
check(is_file("$live/etc/conf/we ird\nname.conf") && mode_of("$live/etc/conf/we ird\nname.conf") == 0644, 'plain file keeps 0644');
check(is_file("$live/etc/conf/".str_repeat('L', 120).'.conf') && mode_of("$live/etc/conf/".str_repeat('L', 120).'.conf') == 0664,
    'group-writable file keeps 0664');
check(is_dir("$live/etc/conf/sub") && mode_of("$live/etc/conf/sub") == 0775, 'group-writable directory gets 0775');
check(count(glob("$SCRATCH/workbase/safety/*.tgz")) == 1, 'replace restore keeps a safety copy');
check(@file_get_contents("$live/lib/agi-bin/local.agi") === "local\n"
    && @file_get_contents("$live/lib/agi-bin/new.agi") === "new\n",
    'dirkeep keeps existing files and adds the missing ones');
check(@file_get_contents("$live/web/fw_fop/op.cfg") === "restored cfg\n", 'pathlist component overwrites matching files');
check(@file_get_contents("$live/lib/astdb.sqlite3") === 'SQLITE-DATA' && mode_of("$live/lib/astdb.sqlite3") == 0664,
    'file component restored with the plan mode');
$log = is_file($runuserLog) ? file_get_contents($runuserLog) : '';
check(strpos($log, "RUNUSER -u $ME -- ".PHP_BINARY) !== FALSE, 'live trees are written by a worker running as the tree owner');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'restore working tree is removed afterwards');

/* ------------------------------------------------------------------------ */
/* 2. Miembros internos hostiles                                                 */
/* ------------------------------------------------------------------------ */
$hostile = array(
    'path traversal member' => array(array('conf/', 'd'), array('conf/ok', 'f', "x"),
        array('conf/../../../outside/escape', 'f', "pwned")),
    'absolute member' => array(array('conf/ok', 'f', "x"), array("$outside/abs", 'f', "pwned")),
    'member outside the component prefix' => array(array('conf/ok', 'f', "x"), array('other/x', 'f', "pwned")),
    'device member' => array(array('conf/ok', 'f', "x"), array('conf/null', 'c', '', 0666)),
    'duplicate member' => array(array('conf/ok', 'f', "x"), array('conf/ok', 'f', "y")),
);
foreach ($hostile as $sLabel => $entries) {
    reset_live();
    make_backup("$outDir/bad.tar", array('dir_comp'), array('conf.tgz' => tgz($entries)));
    $r = run_restore('bad.tar', 'dir_comp');
    check($r === FALSE, "$sLabel: archive refused");
    check(@file_get_contents("$live/etc/conf/old.conf") === "old\n" && !file_exists("$live/etc/conf/ok"),
        "$sLabel: live tree left untouched");
    check(!file_exists("$outside/escape") && !file_exists("$outside/abs") && !file_exists("$SCRATCH/escape"),
        "$sLabel: nothing written outside the target");
}

// los miembros de enlace simbólico, enlace duro y setuid se neutralizan
reset_live();
make_backup("$outDir/links.tar", array('dir_comp'), array('conf.tgz' => tgz(array(
    array('conf/', 'd'), array('conf/link', 'l', '', 0777, $outside),
    array('conf/link/pwn', 'f', "pwned"),
    array('conf/hl', 'h', '', 0644, '/etc/passwd'),
    array('conf/suid', 'f', "#!/bin/sh\n", 06755),
    array('conf/sticky/', 'd', '', 01777)))));
$r = run_restore('links.tar', 'dir_comp');
check(!file_exists("$outside/pwn") && @file_get_contents("$outside/victim") === "victim\n",
    'symlink member pointing outside: nothing written through it');
check(!is_link("$live/etc/conf/link"), 'symlink member is not restored as a symlink');
check(!file_exists("$live/etc/conf/hl"), 'hardlink member is skipped');
check(is_file("$live/etc/conf/suid") && mode_of("$live/etc/conf/suid") == 0755, 'setuid/setgid bits are dropped');
check(is_dir("$live/etc/conf/sticky") && mode_of("$live/etc/conf/sticky") == 0775, 'sticky and world-write bits are dropped from directories');

/* ------------------------------------------------------------------------ */
/* 3. Enlaces simbólicos plantados en el árbol activo                                     */
/* ------------------------------------------------------------------------ */
reset_live();
unlink("$live/web/fw_fop/op.cfg");
symlink("$outside/victim", "$live/web/fw_fop/op.cfg");
symlink("$outside/victim", "$live/lib/astdb.sqlite3");
symlink("$outside/victim", "$live/lib/agi-bin/new.agi");
make_backup("$outDir/planted.tar", array('glob_comp', 'file_comp', 'keep_comp'), array(
    'fop.tgz' => tgz(array(array('fw_fop/op.cfg', 'f', "restored cfg\n"))),
    'agi.tgz' => tgz(array(array('agi-bin/new.agi', 'f', "new\n"))),
    'astdb.sqlite3' => "SQLITE-DATA",
));
$r = run_restore('planted.tar', 'glob_comp,file_comp,keep_comp');
check(@file_get_contents("$outside/victim") === "victim\n", 'planted destination symlinks are never followed');
check(!is_link("$live/web/fw_fop/op.cfg") && @file_get_contents("$live/web/fw_fop/op.cfg") === "restored cfg\n",
    'planted symlink is replaced by the restored file');
check(!is_link("$live/lib/astdb.sqlite3") && @file_get_contents("$live/lib/astdb.sqlite3") === 'SQLITE-DATA',
    'astdb is restored without following a planted symlink');

// un directorio enlazado simbólicamente plantado dentro del destino se rechaza, no se sigue
reset_live();
rm_tree("$live/web/fw_fop");
symlink($outside, "$live/web/fw_fop");
make_backup("$outDir/planteddir.tar", array('glob_comp'), array(
    'fop.tgz' => tgz(array(array('fw_fop/op.cfg', 'f', "restored cfg\n")))));
$r = run_restore('planteddir.tar', 'glob_comp');
check($r === FALSE && !file_exists("$outside/op.cfg"), 'planted symlinked subdirectory is not written through');

/* ------------------------------------------------------------------------ */
/* 4. Archivo externo, bases de datos, propiedad, componentes rechazados               */
/* ------------------------------------------------------------------------ */
reset_live();
make_backup("$outDir/outer.tar", array('dir_comp'), array('conf.tgz' => tgz(array(array('conf/a', 'f', 'x')))),
    array(array('../escape-outer', 'f', 'pwned')));
$r = run_restore('outer.tar', 'dir_comp');
check($r === 'exit' && !file_exists("$SCRATCH/escape-outer") && !file_exists("$SCRATCH/workbase/escape-outer"),
    'outer archive with a traversal member is refused');
check(count(glob("$SCRATCH/workbase/restore.*")) == 0, 'refused restore leaves no working tree');
make_backup("$outDir/outer2.tar", array('dir_comp'), array(), array(array('backup/evil', 'l', '', 0777, '/etc')));
$r = run_restore('outer2.tar', 'dir_comp');
check(!is_link("$SCRATCH/workbase/evil"), 'outer symlink member is not extracted');

// volcado de mysql: solo el archivo de esquema, el cliente se ejecuta sin privilegios
reset_live();
@unlink($runuserLog);
make_backup("$outDir/db.tar", array('db_comp'), array('asterisk_mysql.tgz' => tgz(array(
    array('asterisk.sql', 'f', "\\! touch $outside/sql-pwned\nCREATE TABLE t (a int);\n")))));
$GLOBALS['rootconn'] = new MiniRootPDO();
$r = run_restore('db.tar', 'db_comp');
$rootSql = implode("\n", $GLOBALS['rootconn']->log);
$GLOBALS['rootconn'] = NULL;
$log = is_file($runuserLog) ? file_get_contents($runuserLog) : '';
$mlog = is_file($mysqlLog) ? file_get_contents($mysqlLog) : '';
$acct = preg_match("/RUNUSER -u $ME -- mysql --user=(tlania_rst_[0-9a-f]{12}) --sandbox --local-infile=0 -h localhost asterisk/", $log, $m) ? $m[1] : NULL;
check($r === TRUE && !is_null($acct),
    'mysql client for restored dumps runs as the unprivileged user with the throwaway restore account, in --sandbox mode (no \\!, system, source, tee, pager)'
    .' and with --local-infile=0 (B1: --sandbox does not block LOAD DATA LOCAL INFILE)');
$pw = preg_match("/CREATE USER '$acct'@'localhost' IDENTIFIED BY '([0-9a-f]{48})'/", $rootSql, $m) ? $m[1] : NULL;
check(!is_null($pw) && strpos($log, $pw) === FALSE && strpos($mlog, "PWD $pw") !== FALSE
    && strpos($mlog, 'R00t') === FALSE && strpos($mlog, '--user=root') === FALSE,
    'the restore account password reaches the client through MYSQL_PWD, not argv; MariaDB root is never used');
check(is_file("$mysqlLog.stdin") && strpos(file_get_contents("$mysqlLog.stdin"), 'CREATE TABLE t') !== FALSE,
    'mysql reads the restored dump on stdin');
@unlink("$mysqlLog.stdin");
make_backup("$outDir/db2.tar", array('db_comp'), array('asterisk_mysql.tgz' => tgz(array(
    array('asterisk.sql', 'f', "SELECT 1;\n"), array('extra.sql', 'f', "SELECT 2;\n")))));
$r = run_restore('db2.tar', 'db_comp');
check($r === FALSE && !is_file("$mysqlLog.stdin"), 'database tarball with unexpected members is refused');

// reglas de propiedad
reset_live();
make_backup("$outDir/good2.tar", array('dir_comp', 'root_comp', 'mail_comp'), array(
    'conf.tgz' => tgz(array(array('conf/a.conf', 'f', "restored\n"))),
    'root.tgz' => tgz(array(array('tlania-restore-test-missing/x', 'f', "x\n")))));
$GLOBALS['BE_RESTORE_USERS'] = array('asterisk-not-me');
$r = run_restore('good2.tar', 'dir_comp');
check($r === FALSE && @file_get_contents("$live/etc/conf/old.conf") === "old\n",
    'tree owned by an unexpected user is refused');
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$r = run_restore('good2.tar', 'root_comp');
check($r === FALSE, 'root-owned target without a file allowlist is refused');
$r = run_restore('good2.tar', 'mail_comp');
check($r === TRUE && @file_get_contents("$live/etc/conf/old.conf") === "old\n", 'refused component is skipped (warning) and restores nothing');
if (function_exists('be_restore_writer')) {
    ob_start();
    $w = be_restore_writer('t', array('rootfiles' => array('x')), '/usr/share');
    ob_end_clean();
    check(is_array($w) && $w['user'] === NULL && $w['allow'] === array('x'),
        'root-only target with an allowlist is written by root');
    // la ruta de instalación como root respeta la lista de permitidos
    $stage = "$SCRATCH/rootstage"; mkdir($stage);
    file_put_contents("$stage/system.conf", "span\n");
    file_put_contents("$stage/evil.sh", "x\n");
    mkdir("$live/rootonly");
    $ok = be_install_items('t', array('user' => NULL, 'allow' => array('system.conf'), 'shared' => FALSE),
        "$live/rootonly", 'replace', array(
            array('rel' => 'system.conf', 'type' => 'f', 'mode' => 0644, 'src' => "$stage/system.conf"),
            array('rel' => 'evil.sh', 'type' => 'f', 'mode' => 0755, 'src' => "$stage/evil.sh")));
    check($ok && @file_get_contents("$live/rootonly/system.conf") === "span\n" && !file_exists("$live/rootonly/evil.sh"),
        'root install writes only allowlisted file names');
} else {
    check(FALSE, 'backupengine exposes be_restore_writer()');
}
/* ------------------------------------------------------------------------ */
/* Árboles privados (Es1): el spool de Cyrus conserva archivos 0600 / directorios 0700        */
/* ------------------------------------------------------------------------ */
reset_live();
rm_tree("$live/spool");
mkdir("$live/spool", 0755);
make_backup("$outDir/priv.tar", array('priv_comp', 'dir_comp'), array(
    'imap.tgz' => tgz(array(array('imap/', 'd', '', 0755),
        array('imap/uuid/', 'd', '', 0775),
        array('imap/uuid/4/7/abc/cyrus.header', 'f', "hdr\n", 0644),   // los padres no están en el archivo
        array('imap/uuid/4/7/abc/1.', 'f', "msg\n", 0664),
        array('imap/stage./', 'd', '', 0755),
        array('imap/tool', 'f', "x\n", 0755))),
    'conf.tgz' => tgz(array(array('conf/', 'd'), array('conf/a.conf', 'f', "restored\n", 0644))),
));
$r = run_restore('priv.tar', 'priv_comp,dir_comp');
check($r === TRUE, 'private component restores successfully');
check(@file_get_contents("$live/spool/imap/uuid/4/7/abc/1.") === "msg\n", 'private component content restored');
check(mode_of("$live/spool/imap") == 0700, 'private component base directory gets 0700');
$bPriv = TRUE;
foreach (array('uuid', 'uuid/4', 'uuid/4/7', 'uuid/4/7/abc', 'stage.') as $d)
    $bPriv = $bPriv && is_dir("$live/spool/imap/$d") && mode_of("$live/spool/imap/$d") == 0700;
check($bPriv, 'private component directories (listed and implicit parents) get 0700');
$bPriv = TRUE;
foreach (array('uuid/4/7/abc/cyrus.header', 'uuid/4/7/abc/1.', 'tool') as $f)
    $bPriv = $bPriv && is_file("$live/spool/imap/$f") && mode_of("$live/spool/imap/$f") == 0600;
check($bPriv, 'private component files get 0600 (no group/other or exec bits)');
check(mode_of("$live/etc/conf/a.conf") == 0644 && mode_of("$live/etc/conf") == 0755,
    'other components keep the 0644/0755 policy');

$beSrc = file_get_contents($ENGINE);
check(preg_match("/'em_db'.*?'restorecheck'\s*=>\s*'be_email_restore_unavailable'/s", $beSrc)
    && preg_match("/'em_mailbox'.*?'restorecheck'\s*=>\s*'be_email_restore_unavailable'/s", $beSrc),
    'email restore components are skipped unless the email_admin libraries are installed');
check(preg_match("/'as_dahdi'.*?'rootfiles'/s", $beSrc) === 1, '/etc/dahdi restore uses a root file allowlist');

if ($failures == 0) {
    rm_tree($SCRATCH);
    print "ALL PASS\n";
    exit(0);
}
print "$failures FAILED (scratch kept: $SCRATCH)\n";
exit(1);
