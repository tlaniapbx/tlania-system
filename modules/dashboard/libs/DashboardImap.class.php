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
 * Minimal IMAP client of the dashboard applets (System, Emails). php-imap is not packaged by
 * Debian 13 (and left PHP core in 8.4), so the applets speak IMAP over a plain socket instead,
 * in the style of the email_admin cyradm client: LOGIN, STATUS, GETQUOTAROOT, EXAMINE, SEARCH,
 * FETCH of three header fields and LOGOUT, nothing else. Every failure (connection refused,
 * bad password, a reply that is not IMAP) is a FALSE/NULL result with the reason in $error;
 * nothing is thrown and no PHP warning is raised.
 */
class DashboardImap
{
    public $error = '';

    private $endpoint;
    private $timeout;
    private $fp = NULL;
    private $tagSeq = 0;

    /**
     * @param string $endpoint  stream_socket_client() address (the local Cyrus server by default,
     *                          plain IMAP on localhost as the applets always used)
     * @param int    $timeout   seconds for the connection and for each read
     */
    public function __construct($endpoint = 'tcp://localhost:143', $timeout = 5)
    {
        $this->endpoint = $endpoint;
        $this->timeout = $timeout;
    }

    /** Connect and LOGIN. FALSE (reason in $error) on any failure. */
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

    /** LOGOUT and close the connection. */
    public function logout()
    {
        if (is_null($this->fp)) return;
        $this->command('LOGOUT', array());
        $this->close();
    }

    /**
     * STATUS of a mailbox: array('MESSAGES' => n, 'UNSEEN' => n, ...) for the items asked
     * (simple atoms such as MESSAGES, UNSEEN, RECENT), FALSE on failure.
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

    /** Storage quota of the mailbox root in KB: array('limit' => n, 'usage' => n), or NULL. */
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
     * Messages of the mailbox that are neither seen nor answered, newest first, at most $iMax:
     * list of array('seen', 'recent', 'answered', 'date', 'from', 'subject') with the raw
     * header values (as the php-imap overview gave them). FALSE on failure. The mailbox is
     * opened read-only (EXAMINE) and the bodies are read with BODY.PEEK: no flag changes.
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

    // header block -> lower-case name => unfolded raw value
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

    // One line with its CRLF, or FALSE on EOF/timeout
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
     * Send "TAG VERB ARGS" and read up to the tagged reply. Plain string arguments become quoted
     * strings (8-bit text a literal); array('raw' => token) is a token built by this class.
     * Returns the untagged responses (array('line' => text with the literal markers, 'literals'
     * => list of literal contents)) when the reply is OK, FALSE otherwise.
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
            // a line ending in {n} continues with n bytes and more text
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
