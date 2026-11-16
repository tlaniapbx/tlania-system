<?php
/* vim: set expandtab tabstop=4 softtabstop=4 shiftwidth=4:
  Codificación: UTF-8
  +----------------------------------------------------------------------+
  | Issabel version 5.0                                                  |
  | http://www.issabel.org                                               |
  +----------------------------------------------------------------------+
  | Copyright (c) 2026 Issabel Foundation                                |
  +----------------------------------------------------------------------+
  | The contents of this file are subject to the General Public License  |
  | (GPL) Version 2 (the "License"); you may not use this file except in |
  | compliance with the License. You may obtain a copy of the License at |
  | http://www.opensource.org/licenses/gpl-license.php                   |
  |                                                                      |
  | Software distributed under the License is distributed on an "AS IS"  |
  | basis, WITHOUT WARRANTY OF ANY KIND, either express or implied. See  |
  | the License for the specific language governing rights and           |
  | limitations under the License.                                       |
  +----------------------------------------------------------------------+
*/

/*
 * Shared helpers for the dashboard applets: argv-only command execution
 * (never through a shell), systemd unit queries, audit log parsing, date
 * formatting without strftime() and parsing of Asterisk CLI output.
 */
class DashboardHelper
{
    /* Directories searched for installed systemd unit files. Overridable for
     * tests. */
    public static $unitDirs = array('/etc/systemd/system', '/usr/lib/systemd/system');

    /* Framework graph library; it loads JpGraph, which EL10 does not ship
     * (php-jpgraph only exists in the el8 repository). */
    const GRAPH_LIB = 'libs/paloSantoGraphImage.lib.php';
    const GRAPH_UNAVAILABLE = 'Graph support (JpGraph) not installed';

    /**
     * Whether the framework graph library and JpGraph are both on the include
     * path, so that loadGraphSupport() can require them without a fatal error.
     */
    public static function graphSupportAvailable()
    {
        return stream_resolve_include_path('jpgraph/jpgraph.php') !== FALSE
            && stream_resolve_include_path(self::GRAPH_LIB) !== FALSE;
    }

    /**
     * Load the graph library when JpGraph is installed.
     *
     * @return bool TRUE when displayGraphResult() can be used.
     */
    public static function loadGraphSupport()
    {
        if (!self::graphSupportAvailable()) return FALSE;
        require_once self::GRAPH_LIB;
        return function_exists('displayGraphResult');
    }

    /**
     * Response of a graph endpoint when JpGraph is not installed.
     */
    public static function graphUnavailableResponse()
    {
        if (!headers_sent()) header('Content-Type: application/json');
        return json_encode(array(
            'status'    =>  'error',
            'message'   =>  self::GRAPH_UNAVAILABLE,
        ));
    }

    /**
     * Run a command given as an argv array, without a shell.
     *
     * @return int|false Exit status, or FALSE if the command could not start.
     */
    public static function runCommand(array $argv, &$stdout = NULL, &$stderr = NULL)
    {
        $stdout = $stderr = '';
        if (count($argv) <= 0) return FALSE;
        $argv = array_values(array_map('strval', $argv));
        $pipes = array();
        $proc = @proc_open($argv, array(
            0 => array('file', '/dev/null', 'r'),
            1 => array('pipe', 'w'),
            2 => array('pipe', 'w'),
        ), $pipes);
        if (!is_resource($proc)) return FALSE;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return proc_close($proc);
    }

    /**
     * Report whether a systemd unit file for any of the names is installed.
     *
     * @return string|NULL First installed unit name, or NULL.
     */
    public static function findUnit(array $names)
    {
        foreach ($names as $name) {
            if (!self::isValidUnitName($name)) continue;
            foreach (self::$unitDirs as $dir) {
                if (file_exists("$dir/$name.service")) return $name;
            }
        }
        return NULL;
    }

    public static function isValidUnitName($name)
    {
        return is_string($name) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.@-]*$/', $name);
    }

    /**
     * Query systemctl (is-active or is-enabled) for a list of units in one
     * call. Returns unit => state; units missing from the output map to
     * 'unknown'.
     */
    public static function systemctlQuery($verb, array $units)
    {
        $result = array();
        $units = array_values(array_filter($units, array('DashboardHelper', 'isValidUnitName')));
        if (!in_array($verb, array('is-active', 'is-enabled')) || count($units) <= 0)
            return $result;

        $argv = array('systemctl', $verb, '--');
        foreach ($units as $u) $argv[] = "$u.service";
        $output = NULL;
        self::runCommand($argv, $output);
        $lines = preg_split('/\r?\n/', trim((string)$output));
        foreach ($units as $i => $u) {
            $state = isset($lines[$i]) ? trim($lines[$i]) : '';
            $result[$u] = ($state === '') ? 'unknown' : $state;
        }
        return $result;
    }

    /**
     * Find the previous successful web login in the audit logs, equivalent to
     * the second-to-last "Web Interface login successful" line (the last one
     * is usually the current session).
     *
     * @return array|NULL array('date' => 'Nov 15 10:00:00', 'ip' => '...')
     */
    public static function previousWebLogin(array $files)
    {
        $existing = array();
        foreach ($files as $f) {
            if (substr($f, -3) == '.gz' || !is_file($f) || !is_readable($f)) continue;
            $existing[$f] = filemtime($f);
        }
        asort($existing);   // oldest first, as `ls -rt`

        $last = array();
        foreach (array_keys($existing) as $f) {
            $fh = @fopen($f, 'r');
            if (!$fh) continue;
            while (($line = fgets($fh)) !== FALSE) {
                if (strpos($line, 'Web Interface login successful') === FALSE) continue;
                $regs = NULL;
                if (preg_match('/^\[(\w{3}\s+\d+\s+[\d:]+)\].* from (\S+?)\.?(?:\s|$)/', $line, $regs)) {
                    $last[] = array('date' => $regs[1], 'ip' => $regs[2]);
                    if (count($last) > 2) array_shift($last);
                }
            }
            fclose($fh);
        }
        if (count($last) <= 0) return NULL;
        return $last[0];
    }

    /**
     * Locale-aware date and time, replacing strftime('%c').
     */
    public static function formatDateTime($timestamp, $lang)
    {
        $timestamp = (int)$timestamp;
        if (class_exists('IntlDateFormatter')) {
            $locale = self::localeFromLanguage($lang);
            $fmt = new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM,
                IntlDateFormatter::MEDIUM);
            $s = $fmt->format($timestamp);
            if ($s !== FALSE) return $s;
        }
        return date('Y-m-d H:i:s', $timestamp);
    }

    public static function localeFromLanguage($lang)
    {
        $lang = (string)$lang;
        if ($lang == 'br' || $lang == 'pt-br') return 'pt_BR';
        if ($lang == 'fa') return 'fa_IR';
        if ($lang == 'en') return 'en_US';
        if (!preg_match('/^[a-z]{2}$/', $lang)) return 'en_US';
        return $lang.'_'.strtoupper($lang);
    }

    /**
     * Interfaces counted in the network traffic gauge: every physical-looking
     * interface (eth*, en*, wl*, bond*, mv-*...), never loopback or container
     * plumbing.
     */
    public static function isTrafficInterface($name)
    {
        if ($name == 'lo') return FALSE;
        return !preg_match('/^(veth|docker|br-|virbr|podman|cni|flannel|tun|tap)/', $name);
    }

    /**
     * Parse `pjsip show registrations`. Returns client => status.
     */
    public static function parsePjsipRegistrations($data)
    {
        $status = array();
        $known = array('Registered', 'Unregistered', 'Rejected', 'Failed', 'Stopped');
        $started = FALSE;
        foreach (explode("\n", (string)$data) as $line) {
            $line = trim($line);
            if (preg_match('/^=====/', $line)) { $started = TRUE; continue; }
            if (!$started || $line == '' || strpos($line, 'Objects found') === 0) continue;
            $parts = preg_split('/\s+/', $line);
            $name = explode('/', $parts[0], 2);
            foreach ($parts as $p) {
                if (in_array($p, $known)) {
                    $status[$name[0]] = $p;
                    break;
                }
            }
        }
        return $status;
    }

    /**
     * Parse `pjsip show endpoints`. Returns endpoint => state.
     */
    public static function parsePjsipEndpoints($data)
    {
        $endpoints = array();
        $started = FALSE;
        foreach (explode("\n", (string)$data) as $line) {
            $line = trim($line);
            if (preg_match('/^=====/', $line)) { $started = TRUE; continue; }
            $regs = NULL;
            if ($started && preg_match('/^Endpoint:\s+(\S+)\s+(.+?)\s+\d+\s+of\s+\S+$/', $line, $regs)) {
                $name = explode('/', $regs[1], 2);
                if ($name[0] == 'dummy_endpoint') continue;
                $endpoints[$name[0]] = trim($regs[2]);
            }
        }
        return $endpoints;
    }
}
?>
