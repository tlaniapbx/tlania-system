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
 * Construye un respaldo sintético de la interfaz de Issabel 5 con la forma de los issabelbackup-*.tar de la
 * máquina virtual de referencia (tests/backup_issabel5_restore_test.php). Nada de lo que contiene viene de un sistema real.
 *
 *   php make_backup.php DIRSALIDA   ->  DIRSALIDA/issabelbackup-20260101000000-t5.tar
 *
 * Miembros (todos dentro de backup/, como los escribe backupengine):
 *   a_options.xml, versions.xml          componentes y los identificadores antiguos del programa (issabelpbx, issabel-pbx)
 *   mysqldb_asterisk.tgz                 mysqldb_asterisk/{asterisk,asteriskcdrdb}.sql (nombres antiguos de tablas)
 *   menu.db, acl.db                      SQLite con las filas antiguas de menú y ACL (Issabel Meet, _issabelutils)
 *   sasldb2                              nombre del miembro sasldb en los respaldos de EL8 (/etc/sasldb2) y EL10
 *                                        (/etc/sasl2/sasldb2); bytes de relleno
 *   var.spool.imap.tgz, var.lib.imap.tgz árboles imap/ y domain/ de las rutas de Cyrus en EL
 *   tftpboot.tgz                         árbol tftpboot/ de la raíz TFTP de EL
 *   etc.asterisk.tgz                     asterisk/ con extensions_override_issabelpbx.conf
 * Requiere php (pdo_sqlite) y tar.
 */
if ($argc != 2 || !is_dir($argv[1])) {
    fwrite(STDERR, "usage: php make_backup.php OUTDIR\n");
    exit(2);
}
$out = rtrim($argv[1], '/');
$fix = __DIR__;
$w = $out.'/build.'.getmypid();
$b = "$w/backup";
mkdir($b, 0700, TRUE);

function put($path, $s)
{
    if (!is_dir(dirname($path))) mkdir(dirname($path), 0755, TRUE);
    file_put_contents($path, $s);
}

function run(array $argv)
{
    $p = proc_open($argv, array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => STDERR), $pipes);
    if (!is_resource($p) || proc_close($p) != 0) {
        fwrite(STDERR, 'make_backup: failed: '.implode(' ', $argv)."\n");
        exit(1);
    }
}

function make_db($path, array $statements)
{
    $c = new PDO('sqlite:'.$path);
    $c->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    foreach ($statements as $s) $c->exec($s);
}

put("$b/a_options.xml", '<?xml version="1.0"?>'."\n".'<raiz><options id="asterisk"><option>as_db</option>'
    .'<option>as_config_files</option></options><options id="email"><option>em_db</option><option>em_mailbox</option>'
    .'</options><options id="endpoint"><option>ep_config_files</option></options><options id="otros">'
    .'<option>menus_permissions</option></options></raiz>'."\n");
put("$b/versions.xml", '<?xml version="1.0"?>'."\n".'<versions><program id="issabelpbx" ver="2.12.0" rel="22"/>'
    .'<program id="issabel-pbx" ver="5.0.0" rel="15"/></versions>'."\n");

put("$w/db/mysqldb_asterisk/asterisk.sql", file_get_contents("$fix/asterisk.sql"));
put("$w/db/mysqldb_asterisk/asteriskcdrdb.sql", file_get_contents("$fix/asteriskcdrdb.sql"));
run(array('tar', '-C', "$w/db", '-czf', "$b/mysqldb_asterisk.tgz", 'mysqldb_asterisk'));

make_db("$b/menu.db", array(
    'CREATE TABLE menu (id varchar(40), IdParent varchar(40), Link varchar(250), Name varchar(250), Type varchar(20), order_no Integer)',
    "INSERT INTO menu VALUES ('extras', '', '', 'Extras', 'module', 9)",
    "INSERT INTO menu VALUES ('meet', 'extras', '', 'Issabel Meet', 'module', 1)",
    "INSERT INTO menu VALUES ('_issabelutils', '', '', 'Utilities', 'module', 0)",
));
make_db("$b/acl.db", array(
    'CREATE TABLE acl_resource (id INTEGER PRIMARY KEY, name varchar(50), description varchar(180))',
    'CREATE TABLE acl_user (id INTEGER PRIMARY KEY, name varchar(50), description varchar(180), md5_password varchar(50), extension varchar(20))',
    "INSERT INTO acl_resource VALUES (1, 'extras', 'Extras'), (85, 'meet', 'Issabel Meet'), (86, '_issabelutils', 'Utilities')",
    "INSERT INTO acl_user VALUES (1, 'admin', 'administrator', '00000000000000000000000000000000', '')",
));
put("$b/sasldb2", "synthetic placeholder of the sasldb member\n");

put("$w/imap/imap/user/alice/1.", "From: a@example.test\r\nSubject: synthetic\r\n\r\nbody\r\n");
put("$w/imap/imap/user/alice/cyrus.header", "synthetic\n");
run(array('tar', '-C', "$w/imap", '-czf', "$b/var.spool.imap.tgz", 'imap'));
put("$w/lib/domain/e/example.test/a/alice.sub", "synthetic\n");
run(array('tar', '-C', "$w/lib", '-czf', "$b/var.lib.imap.tgz", 'domain'));
put("$w/tftp/tftpboot/SEP000000000001.cnf.xml", "<device>synthetic</device>\n");
run(array('tar', '-C', "$w/tftp", '-czf', "$b/tftpboot.tgz", 'tftpboot'));
put("$w/etc/asterisk/extensions_override_issabelpbx.conf", "; overrides of the administrator\n[from-internal-custom]\nexten => 7000,1,Playback(demo-congrats)\n");
put("$w/etc/asterisk/extensions_custom.conf", "[from-internal-custom]\nexten => 7001,1,Answer()\n");
run(array('tar', '-C', "$w/etc", '-czf', "$b/etc.asterisk.tgz", 'asterisk'));

$tar = "$out/issabelbackup-20260101000000-t5.tar";
run(array('tar', '-C', $w, '-cf', $tar, 'backup'));
run(array('rm', '-rf', '--', $w));
print "$tar\n";
