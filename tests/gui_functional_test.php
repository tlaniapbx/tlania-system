<?php
/*
 * Regression tests for the backup_restore defects found by the functional
 * GUI run on AlmaLinux 10 / PHP 8.5 (docker/tests/gui_functional_a.sh):
 *  - the FTP backup form raised "Only variables should be passed by
 *    reference" (array_pop(explode()) in paloSantoFTPBackup::obtainFiles);
 *  - the automatic backup frequency was never stored: with no row in
 *    automatic_backup the module ran an UPDATE (array() != "" is TRUE), so the
 *    cron file was written but the page kept showing "Disabled";
 *  - a submit_decrypt / submit_restore field that is not an array (the form
 *    sends submit_decrypt[<file>]) ended in a fatal TypeError (HTTP 500).
 *
 * Run: php tests/gui_functional_test.php
 * Prints PASS/FAIL per check and exits 1 when any check fails. Scratch files
 * live in a private directory under the system temporary directory and are
 * removed at the end.
 */

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

$BR = dirname(__DIR__).'/modules/backup_restore';
$failures = 0;

$phpErrors = array();
set_error_handler(function ($no, $str, $file, $line) use (&$phpErrors) {
    $phpErrors[] = "$str at $file:$line";
    return TRUE;
});

function check($bCondition, $sLabel)
{
    global $failures;
    print ($bCondition ? 'PASS' : 'FAIL').": $sLabel\n";
    if (!$bCondition) $failures++;
}

/* Minimal paloDB stand-in: remembers the statements and answers SELECTs */
class FakeDB
{
    public $errMsg = '';
    public $rows = array();     // id => status
    public $queries = array();
    function getFirstRowQuery($sql, $assoc = FALSE, $params = array())
    {
        if (preg_match('/WHERE id=(\d+)/', $sql, $m) && isset($this->rows[$m[1]]))
            return array('status' => $this->rows[$m[1]]);
        return array();         // paloDB: empty array when there is no row
    }
    function genQuery($sql, $params = array())
    {
        $this->queries[] = $sql;
        if (stripos($sql, 'INSERT') === 0) $this->rows[$params[0]] = $params[1];
        elseif (stripos($sql, 'UPDATE') === 0 && isset($this->rows[$params[1]])) $this->rows[$params[1]] = $params[0];
        return TRUE;
    }
}

require_once "$BR/libs/paloSantoFTPBackup.class.php";

/* 1. obtainFiles(): local .tar names without PHP notices */
$SCRATCH = sys_get_temp_dir().'/issabel-gui-functional-test.'.bin2hex(random_bytes(6));
mkdir($SCRATCH, 0700);
foreach (array('issabelbackup-20260101010101-ab.tar', 'other.txt') as $f) touch("$SCRATCH/$f");
$db = new FakeDB();
$ftp = new paloSantoFTPBackup($db);
$phpErrors = array();
$files = $ftp->obtainFiles($SCRATCH);
check($files === array('issabelbackup-20260101010101-ab.tar'), 'obtainFiles: lists the .tar file names only');
check(count($phpErrors) == 0, 'obtainFiles: no PHP notices'.(count($phpErrors) ? ' ('.$phpErrors[0].')' : ''));
foreach (scandir($SCRATCH) as $f) if ($f != '.' && $f != '..') unlink("$SCRATCH/$f");
rmdir($SCRATCH);

/* 2. automatic backup status: first save inserts, later saves update.
 * automatic_backup() itself also renders the page, so the decision it takes
 * is replayed here with the same lines of index.php. */
$src = file_get_contents("$BR/index.php");
$ok = preg_match('/function automatic_backup\(.*?\n    \$result = \$pFTPBackup->getStatusAutomaticBackupById\(\$id\);\n(.*?)\n        \$pFTPBackup->insertStatus\(\$id,\$time\);/s', $src, $m);
check($ok === 1, 'automatic_backup: status update/insert block found');
if ($ok === 1) {
    $decision = $m[1]."\n        \$pFTPBackup->insertStatus(\$id,\$time);";
    $run = function ($pFTPBackup, $id, $time) use ($decision) {
        $result = $pFTPBackup->getStatusAutomaticBackupById($id);
        eval($decision);
    };
    $db = new FakeDB();
    $pFTP = new paloSantoFTPBackup($db);
    $run($pFTP, 1, 'WEEKLY');
    check(isset($db->rows[1]) && $db->rows[1] === 'WEEKLY', 'automatic_backup: first save stores WEEKLY (INSERT)');
    $run($pFTP, 1, 'DISABLED');
    check(isset($db->rows[1]) && $db->rows[1] === 'DISABLED' && count($db->rows) == 1,
        'automatic_backup: second save updates the same row to DISABLED');
}

/* 3. non-array submit_decrypt / submit_restore never reach array_keys() */
foreach (array('submit_decrypt', 'submit_restore') as $field) {
    $guarded = preg_match('/isset\(\$_POST\["'.$field.'"\]\) && is_array\(\$_POST\["'.$field.'"\]\)\) \{\s*\$arr = array_keys\(\$_POST\["'.$field.'"\]\);/', $src);
    $unguarded = preg_match('/isset\(\$_POST\["'.$field.'"\]\)\) \{\s*\$arr = array_keys/', $src);
    check($guarded === 1 && $unguarded === 0, "$field: array_keys() only on an array");
}

print $failures ? "FAILED: $failures\n" : "ALL PASS\n";
exit($failures ? 1 : 0);
