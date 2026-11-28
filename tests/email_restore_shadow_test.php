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
 * GUI restore of em_mailbox on a Cyrus 3 target that stores mailboxes by id (Debian Cyrus 3.10,
 * EL10 3.8): postrestore_em_db creates an empty INBOX per restored account under a new id
 * (uuid/H/H/NEWID), then the spool of the backup brings the same mailbox under the source's id.
 * In tlania-import (T18.5 FX-35) the spool was copied over the live one, both cyrus.header files
 * reached reconstruct -P and the empty one could win ("imap ok:3 -> ok:0").
 *
 * FX-49: the GUI restore replaces the partition instead (restoreComponent_dir mode 'replace':
 * the live tree is emptied, after a safety copy, before the backup's tree is installed), so the
 * empty INBOX is gone and be_email_spool_headers (the argv of reconstruct -P in
 * postrestore_em_mailbox) holds only the restored header. This test pins that behaviour on the
 * Debian layout (dir.cyrus_partition /var/spool/cyrus/mail owned by cyrus:mail 0750, so the
 * writer is the partition owner and never the "shared" overwrite path).
 *
 * Run: php tests/email_restore_shadow_test.php   (exit 1 when a check fails)
 * Optional: BACKUPENGINE=/path/to/backupengine
 * runuser/setsid are stubs that run the command as the current user; systemctl is a stub.
 * Scratch state lives in a private directory under the system temp dir, removed at the end.
 */
error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
define('TLANIA_HELPER_NO_MAIN', TRUE);

$REPO = dirname(__DIR__);
$ENGINE = getenv('BACKUPENGINE') ?: "$REPO/setup/usr/share/tlania/privileged/backupengine";
require __DIR__.'/platform_fixture.php';
$failures = 0;

function check($ok, $label)
{
    global $failures;
    print ($ok ? 'PASS' : 'FAIL').": $label\n";
    if (!$ok) $failures++;
}

function rm_tree($d)
{
    if (is_link($d) || is_file($d)) { unlink($d); return; }
    if (!is_dir($d)) return;
    @chmod($d, 0700);
    foreach (scandir($d) as $e) if ($e !== '.' && $e !== '..') rm_tree("$d/$e");
    rmdir($d);
}

$MAGIC = "\xa1\x02\x8b\x0dCyrus mailbox header\n\"The best thing about this system was that it had lots of goals.\"\n\t--Jim Morris on Andrew\n";
function header3($name, $id)
{
    global $MAGIC;
    return $MAGIC."%(T e N $name I $id Q $name A %(cyrus lrswipkxtecda))\n";
}
function mkbox($dir, $header, array $msgs = array())
{
    @mkdir($dir, 0700, TRUE);
    file_put_contents("$dir/cyrus.header", $header);
    file_put_contents("$dir/cyrus.index", 'idx');
    foreach ($msgs as $m) file_put_contents("$dir/$m", "Subject: m\n\nbody\n");
}

$SCRATCH = NULL;
for ($i = 0; $i < 10 && is_null($SCRATCH); $i++) {
    $d = sys_get_temp_dir().'/tlania-email-shadow-test.'.bin2hex(random_bytes(6));
    if (@mkdir($d, 0700)) $SCRATCH = $d;
}
if (is_null($SCRATCH)) { fwrite(STDERR, "cannot create scratch directory\n"); exit(1); }
register_shutdown_function(function () use ($SCRATCH) { rm_tree($SCRATCH); });

// ---- stubs -------------------------------------------------------------------------------
$stubDir = "$SCRATCH/stubs";
mkdir($stubDir);
file_put_contents("$stubDir/runuser", "#!/bin/bash\nwhile [ \$# -gt 0 ] && [ \"\$1\" != -- ]; do shift; done\nshift\nexec \"\$@\"\n");
file_put_contents("$stubDir/setsid", "#!/bin/bash\n[ \"\$1\" = -w ] && shift\nexec \"\$@\"\n");
file_put_contents("$stubDir/systemctl", "#!/bin/bash\nexit 0\n");
foreach (array('runuser', 'setsid', 'systemctl') as $c) chmod("$stubDir/$c", 0755);
putenv('PATH='.$stubDir.':'.getenv('PATH'));

// ---- the engine ------------------------------------------------------------------------------
$ME = posix_getpwuid(posix_geteuid())['name'];
tp_load('debian13');
ob_start();
require $ENGINE;
ob_end_clean();
$GLOBALS['BE_RESTORE_USERS'] = array($ME);
$GLOBALS['BE_WORK_BASE'] = "$SCRATCH/workbase";
mkdir("$SCRATCH/workbase", 0700);
be_plan_platform();
$spool = $GLOBALS['BACKUP_PLAN']['email']['em_mailbox']['components'][0];
check($spool['parentdir'].'/'.$spool['dirname'] === '/var/spool/cyrus/mail' && $spool['archivedir'] === 'imap',
    'Debian: the mail spool component restores imap/ into dir.cyrus_partition /var/spool/cyrus/mail');

// ---- the backup: var.spool.imap.tgz with the source's INBOX (3 messages) and a Sent folder ----
$NAME = 'example.test!user.alice';
$U = "$SCRATCH/unpacked";
$src = "$SCRATCH/src";
mkbox("$src/imap/uuid/s/r/src0001", header3($NAME, 'src0001'), array('1.', '2.', '3.'));
mkbox("$src/imap/uuid/s/e/sent0001", header3("$NAME.Sent", 'sent0001'), array('1.'));
mkdir($U, 0700);
exec('tar -C '.escapeshellarg($src).' -czf '.escapeshellarg("$U/var.spool.imap.tgz").' imap', $o, $rc);
check($rc === 0, 'the fixture tarball is built');

// ---- the live partition after postrestore_em_db: an empty INBOX of the same name, new id ----
$FAKE = "$SCRATCH/root";
$live = "$FAKE/var/spool/cyrus/mail";
mkdir($live, 0750, TRUE);
mkbox("$live/uuid/n/e/new0001", header3($NAME, 'new0001'));
$hdrBefore = be_email_spool_headers('email/em_mailbox', $live, array('example.test'));
check(count($hdrBefore) === 1, 'before the spool restore the live partition holds the empty INBOX created by postrestore_em_db');

$writer = be_restore_writer('email/em_mailbox', $spool, $live);
check(is_array($writer) && $writer['shared'] === FALSE,
    'a partition owned by its user (cyrus:mail 0750 on Debian) is restored by that user, not through the shared overwrite path');

$spoolC = $spool;
$spoolC['parentdir'] = "$FAKE/var/spool/cyrus";
ob_start();
$r = restoreComponent_dir('email/em_mailbox', $spoolC, $U);
$out = ob_get_clean();
clearstatcache();
check($r === TRUE, 'restoreComponent_dir of the spool succeeds');
check(strpos($out, 'previous contents saved in') !== FALSE, 'the replace mode kept a safety copy of the previous partition');
check(!file_exists("$live/uuid/n/e/new0001"), 'the empty INBOX created by postrestore_em_db is removed by the replace (it cannot shadow the restored one)');
check(is_file("$live/uuid/s/r/src0001/3.") && is_file("$live/uuid/s/e/sent0001/1."), 'the restored mailboxes and their messages are in place');

$hdr = be_email_spool_headers('email/em_mailbox', $live, array('example.test'));
$names = array();
foreach ($hdr as $h) {
    preg_match('/\bN ([^\s()]+)/', file_get_contents($h), $m);
    $names[] = $m[1];
}
sort($names);
check($names === array($NAME, "$NAME.Sent"),
    'reconstruct -P receives exactly one header per mailbox name, the restored one ('.implode(', ', $names).')');
check(count($hdr) === 2 && strpos($hdr[0].$hdr[1], 'new0001') === FALSE, 'no header of the empty INBOX reaches reconstruct -P');

print $failures ? "FAILED: $failures check(s)\n" : "OK\n";
exit($failures ? 1 : 0);
