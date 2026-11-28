-- Tlania PBX
-- Open Source IP Telephony and Unified Communications
-- https://github.com/tlaniapbx
-- Based on Issabel 5
--
-- Copyright (C) 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
--
-- This program is free software; you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation; either version 2 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- SPDX-FileCopyrightText: 2026 Evert Daniel Romero Garrido <tlaniapbx@gmail.com>
-- SPDX-License-Identifier: GPL-2.0-or-later
-- Synthetic CDR database of an Issabel 5 GUI backup (tests/backup_issabel5_restore_test.php)
DROP TABLE IF EXISTS `cdr`;
CREATE TABLE IF NOT EXISTS `cdr` (
  `uniqueid` varchar(32) NOT NULL,
  `calldate` datetime NOT NULL,
  `dcontext` varchar(80) NOT NULL DEFAULT '',
  PRIMARY KEY (`uniqueid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
LOCK TABLES `cdr` WRITE;
INSERT INTO `cdr` (`uniqueid`, `calldate`, `dcontext`) VALUES ('1767225600.1','2026-01-01 00:00:00','issabel-test-echo'),('1767225600.2','2026-01-01 00:01:00','from-internal');
UNLOCK TABLES;
