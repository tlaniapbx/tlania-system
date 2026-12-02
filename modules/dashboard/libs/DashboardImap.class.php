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
 * Cliente IMAP mínimo de los applets del dashboard (System, Emails). php-imap no está empaquetado en
 * Debian 13 (y salió del núcleo de PHP en la 8.4), por lo que los applets hablan IMAP sobre un socket
 * simple, al estilo del cliente cyradm de email_admin: LOGIN, STATUS, GETQUOTAROOT, EXAMINE, SEARCH,
 * FETCH de tres campos de cabecera y LOGOUT, nada más. Cualquier falla (conexión rechazada,
 * contraseña incorrecta, una respuesta que no es IMAP) produce un resultado FALSE/NULL con el motivo en $error;
 * no se lanza ninguna excepción ni se genera ninguna advertencia de PHP.
 */
class DashboardImap
{
    public $error = '';

    private $endpoint;
    private $timeout;
    private $fp = NULL;
    private $tagSeq = 0;

    /**
     * @param string $endpoint  dirección de stream_socket_client() (por omisión el servidor Cyrus local,
     *                          IMAP simple en localhost, como siempre lo usaron los applets)
     * @param int    $timeout   segundos para la conexión y para cada lectura
     */
    public function __construct($endpoint = 'tcp://localhost:143', $timeout = 5)
    {
        $this->endpoint = $endpoint;
        $this->timeout = $timeout;
    }

    /** Conecta y ejecuta LOGIN. Devuelve FALSE (motivo en $error) ante cualquier falla. */
    public function login($sUser, $sPassword)
    {
        $this->error = '';
        foreach (array($sUser, $sPassword) as $s) {
            if (!is_string($s) || $s === '' || preg_match('/[\x00-\x1f\x7f]/', $s)) {
                $this->error = 'invalid credentials';
                return FALSE;
            }
        }
        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($this->endpoint, $errno, $errstr, $this->timeout);
        if ($fp === FALSE) {
            $this->error = "connection failed: $errstr";
            return FALSE;
        }
        stream_set_timeout($fp, $this->timeout);
        $this->fp = $fp;
        $g = $this->readLine();
        if ($g === FALSE || !preg_match('/^\* OK\b/i', $g)) {
            $this->error = 'not an IMAP server greeting';
            $this->close();
            return FALSE;
        }
        if ($this->command('LOGIN', array($sUser, $sPassword)) === FALSE) {
            $this->close();
            return FALSE;
        }
        return TRUE;
    }

    /** Ejecuta LOGOUT y cierra la conexión. */
    public function logout()
    {
        if (is_null($this->fp)) return;
        $this->command('LOGOUT', array());
        $this->close();
    }

    /**
     * STATUS de un buzón: array('MESSAGES' => n, 'UNSEEN' => n, ...) para los elementos solicitados
     * (átomos simples como MESSAGES, UNSEEN, RECENT), FALSE si falla.
     */
    public function status($sMailbox, array $items)
    {
        foreach ($items as $sItem) if (!preg_match('/^[A-Z]+$/D', $sItem)) return $this->fail('invalid STATUS item');
        $resp = $this->command('STATUS', array($sMailbox, array('raw' => '('.implode(' ', $items).')')));
        if ($resp === FALSE) return FALSE;
        foreach ($resp as $r) {
            if (preg_match('/^\* STATUS .*\(([^()]*)\)\s*$/i', $r['line'], $m)) {
                $result = array();
                $tokens = preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY);
                for ($i = 0; $i + 1 < count($tokens); $i += 2) {
                    if (ctype_digit($tokens[$i + 1])) $result[strtoupper($tokens[$i])] = (int)$tokens[$i + 1];
                }
                return $result;
            }
        }
        return $this->fail('no STATUS data in the reply');
    }

    /** Cuota de almacenamiento de la raíz del buzón en KB: array('limit' => n, 'usage' => n), o NULL. */
    public function quotaRoot($sMailbox)
    {
        $resp = $this->command('GETQUOTAROOT', array($sMailbox));
        if ($resp === FALSE) return NULL;
        foreach ($resp as $r) {
            if (preg_match('/^\* QUOTA .*\(.*\bSTORAGE (\d+) (\d+)/i', $r['line'], $m))
                return array('usage' => (int)$m[1], 'limit' => (int)$m[2]);
        }
        return NULL;
    }

    /**
     * Mensajes del buzón que no están vistos ni respondidos, los más recientes primero, como máximo $iMax:
     * lista de array('seen', 'recent', 'answered', 'date', 'from', 'subject') con los valores
     * de cabecera sin procesar (tal como los daba el resumen de php-imap). FALSE si falla. El buzón se
     * abre en solo lectura (EXAMINE) y los cuerpos se leen con BODY.PEEK: no cambia ningún indicador.
     */
    public function unseenHeaders($sMailbox, $iMax)
    {
        if ($this->command('EXAMINE', array($sMailbox)) === FALSE) return FALSE;
        $resp = $this->command('SEARCH', array(array('raw' => 'UNSEEN UNANSWERED')));
        if ($resp === FALSE) return FALSE;
        $seqs = array();
        foreach ($resp as $r) {
            if (preg_match('/^\* SEARCH((?: \d+)*)\s*$/i', $r['line'], $m))
                $seqs = array_merge($seqs, preg_split('/ /', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY));
        }
        $seqs = array_map('intval', $seqs);
        sort($seqs);
        $seqs = array_slice($seqs, -1 * (int)$iMax);
        if (count($seqs) == 0) return array();
        $resp = $this->command('FETCH', array(array('raw' => implode(',', $seqs)),
            array('raw' => '(FLAGS BODY.PEEK[HEADER.FIELDS (DATE FROM SUBJECT)])')));
        if ($resp === FALSE) return FALSE;
        $byseq = array();
        foreach ($resp as $r) {
            if (!preg_match('/^\* (\d+) FETCH /i', $r['line'], $m)) continue;
            $flags = preg_match('/FLAGS \(([^)]*)\)/i', $r['line'], $f) ? strtolower($f[1]) : '';
            $hdr = $this->parseHeaders(implode('', $r['literals']));
            $byseq[(int)$m[1]] = array(
                'seen'      =>  (strpos($flags, '\\seen') !== FALSE),
                'recent'    =>  (strpos($flags, '\\recent') !== FALSE),
                'answered'  =>  (strpos($flags, '\\answered') !== FALSE),
                'date'      =>  isset($hdr['date']) ? $hdr['date'] : '',
                'from'      =>  isset($hdr['from']) ? $hdr['from'] : '',
                'subject'   =>  isset($hdr['subject']) ? $hdr['subject'] : '',
            );
        }
        $mails = array();
        foreach (array_reverse($seqs) as $n) if (isset($byseq[$n])) $mails[] = $byseq[$n];
        return $mails;
    }

    // bloque de cabeceras -> nombre en minúsculas => valor sin procesar y desplegado
    private function parseHeaders($sBlock)
    {
        $hdr = array();
        $sBlock = preg_replace('/\r?\n[ \t]+/', ' ', $sBlock);
        foreach (preg_split('/\r?\n/', $sBlock) as $sLine) {
            if (preg_match('/^([!-9;-~]+):\s*(.*)$/', $sLine, $m)) {
                $k = strtolower($m[1]);
                if (!isset($hdr[$k])) $hdr[$k] = trim($m[2]);
            }
        }
        return $hdr;
    }

    private function fail($sError)
    {
        $this->error = $sError;
        return FALSE;
    }

    private function close()
    {
        if (!is_null($this->fp)) fclose($this->fp);
        $this->fp = NULL;
    }

    // Una línea con su CRLF, o FALSE en EOF o tiempo de espera agotado
    private function readLine()
    {
        $l = fgets($this->fp, 65536);
        if ($l === FALSE || $l === '') return FALSE;
        return $l;
    }

    private function readBytes($n)
    {
        $s = '';
        while (strlen($s) < $n) {
            $chunk = fread($this->fp, $n - strlen($s));
            if ($chunk === FALSE || $chunk === '') return FALSE;
            $s .= $chunk;
        }
        return $s;
    }

    private function write($s)
    {
        $iDone = 0;
        while ($iDone < strlen($s)) {
            $w = @fwrite($this->fp, substr($s, $iDone));
            if ($w === FALSE || $w === 0) return FALSE;
            $iDone += $w;
        }
        return TRUE;
    }

    /*
     * Envía "TAG VERBO ARGS" y lee hasta la respuesta con etiqueta. Los argumentos de cadena simple se
     * citan entre comillas (el texto de 8 bits se envía como literal); array('raw' => token) es un token construido por esta clase.
     * Devuelve las respuestas sin etiqueta (array('line' => texto con los marcadores de literal, 'literals'
     * => lista del contenido de los literales)) cuando la respuesta es OK, FALSE en caso contrario.
     */
    private function command($sVerb, array $args)
    {
        if (is_null($this->fp)) return $this->fail('not connected');
        $tag = sprintf('D%03d', ++$this->tagSeq);
        $chunks = array();
        $line = "$tag $sVerb";
        foreach ($args as $a) {
            if (is_array($a)) {
                $line .= ' '.$a['raw'];
            } elseif (preg_match('/[\x80-\xff]/', $a)) {
                $chunks[] = array($line.' {'.strlen($a).'}', $a);
                $line = '';
            } else {
                $line .= ' "'.addcslashes($a, '"\\').'"';
            }
        }
        foreach ($chunks as $c) {
            if (!$this->write($c[0]."\r\n")) return $this->fail('connection lost');
            $cont = $this->readLine();
            if ($cont === FALSE || $cont[0] != '+') return $this->fail("server refused $sVerb");
            if (!$this->write($c[1])) return $this->fail('connection lost');
        }
        if (!$this->write($line."\r\n")) return $this->fail('connection lost');

        $untagged = array();
        for ($i = 0; $i < 100000; $i++) {
            $l = $this->readLine();
            if ($l === FALSE) return $this->fail("no reply to $sVerb");
            $resp = array('line' => '', 'literals' => array());
            // una línea que termina en {n} continúa con n bytes y más texto
            while (preg_match('/\{(\d+)\}\r?\n$/D', $l, $m) && $m[1] <= 1048576) {
                $data = $this->readBytes((int)$m[1]);
                if ($data === FALSE) return $this->fail("truncated reply to $sVerb");
                $resp['literals'][] = $data;
                $resp['line'] .= rtrim($l, "\r\n");
                $l = $this->readLine();
                if ($l === FALSE) return $this->fail("truncated reply to $sVerb");
            }
            $resp['line'] .= rtrim($l, "\r\n");
            if (strncmp($resp['line'], "$tag ", strlen($tag) + 1) == 0) {
                if (preg_match('/^\S+ OK\b/i', $resp['line'])) return $untagged;
                return $this->fail("$sVerb failed");
            }
            if ($resp['line'] === '' || ($resp['line'][0] != '*' && $resp['line'][0] != '+'))
                return $this->fail("unexpected reply to $sVerb");
            $untagged[] = $resp;
        }
        return $this->fail("reply to $sVerb too long");
    }
}
