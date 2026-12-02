<?php
/*
 * Tlania PBX
 * Open Source IP Telephony and Unified Communications
 * https://github.com/tlaniapbx
 * Based on Issabel 5
 *
 * Modifications Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * Modified for Tlania: first modification 2026-11-15, last modification 2026-11-19.
 *
 * SPDX-FileCopyrightText: Copyright (c) 2026 Issabel Foundation
 * SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-only
 */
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
 * Ayudantes compartidos de los applets del dashboard: ejecución de comandos solo con argv
 * (nunca mediante shell), consultas de unidades systemd, análisis del log de auditoría, formato
 * de fechas sin strftime() y análisis de la salida de la CLI de Asterisk.
 */
class DashboardHelper
{
    /* Directorios donde se buscan archivos de unidad systemd instalados. Se puede sobrescribir en
     * los tests. */
    public static $unitDirs = array('/etc/systemd/system', '/usr/lib/systemd/system');

    /**
     * Ejecuta un comando dado como arreglo argv, sin shell.
     *
     * @return int|false Estado de salida, o FALSE si el comando no pudo iniciarse.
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
     * Informa si hay instalado un archivo de unidad systemd para alguno de los nombres.
     *
     * @return string|NULL Nombre de la primera unidad instalada, o NULL.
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
     * Consulta systemctl (is-active o is-enabled) para una lista de unidades en una sola
     * llamada. Devuelve unidad => estado; las unidades ausentes de la salida se asignan a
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
     * Encuentra el login web exitoso anterior en los logs de auditoría, equivalente a
     * la penúltima línea "Web Interface login successful" (la última
     * suele ser la sesión actual).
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
        asort($existing);   // el más antiguo primero, como `ls -rt`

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
     * Fecha y hora según la configuración regional, en sustitución de strftime('%c').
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
     * Interfaces contadas en el medidor de tráfico de red: toda interfaz de aspecto físico
     * (eth*, en*, wl*, bond*, mv-*...), nunca loopback ni infraestructura de
     * contenedores.
     */
    public static function isTrafficInterface($name)
    {
        if ($name == 'lo') return FALSE;
        return !preg_match('/^(veth|docker|br-|virbr|podman|cni|flannel|tun|tap)/', $name);
    }

    /**
     * Analiza `pjsip show registrations`. Devuelve cliente => estado.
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
     * Analiza `pjsip show endpoints`. Devuelve endpoint => estado.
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
