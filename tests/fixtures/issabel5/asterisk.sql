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
-- Synthetic asterisk database of an Issabel 5 GUI backup (tests/backup_issabel5_restore_test.php).
-- Shape of backupengine's dump (mysqldump --no-data with CREATE TABLE IF NOT EXISTS, then the
-- data); the old names of D7/D18. Every value is invented for the test: no data of a real system.
DROP TABLE IF EXISTS `issabelpbx_settings`;
CREATE TABLE IF NOT EXISTS `issabelpbx_settings` (
  `keyword` varchar(50) NOT NULL,
  `value` varchar(255) DEFAULT NULL,
  `name` varchar(80) DEFAULT NULL,
  `level` tinyint(1) DEFAULT NULL,
  `description` text DEFAULT NULL,
  `type` varchar(25) DEFAULT NULL,
  `options` text DEFAULT NULL,
  `defaultval` varchar(255) DEFAULT NULL,
  `readonly` tinyint(1) DEFAULT NULL,
  `hidden` tinyint(1) DEFAULT NULL,
  `category` varchar(50) DEFAULT NULL,
  `module` varchar(25) DEFAULT NULL,
  `emptyok` tinyint(1) DEFAULT NULL,
  `sortorder` int(11) DEFAULT NULL,
  PRIMARY KEY (`keyword`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TABLE IF EXISTS `issabelpbx_log`;
CREATE TABLE IF NOT EXISTS `issabelpbx_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `time` datetime NOT NULL,
  `section` varchar(50) DEFAULT NULL,
  `level` varchar(20) NOT NULL DEFAULT 'error',
  `status` int(11) NOT NULL DEFAULT 0,
  `message` text NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TABLE IF EXISTS `notifications`;
CREATE TABLE IF NOT EXISTS `notifications` (
  `module` varchar(24) NOT NULL,
  `id` varchar(24) NOT NULL,
  `level` int(11) NOT NULL,
  `display_text` varchar(255) NOT NULL,
  `extended_text` text NOT NULL,
  `link` varchar(255) NOT NULL,
  `reset` tinyint(1) NOT NULL,
  `candelete` tinyint(1) NOT NULL,
  `timestamp` int(11) NOT NULL,
  PRIMARY KEY (`module`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TABLE IF EXISTS `users`;
CREATE TABLE IF NOT EXISTS `users` (
  `extension` varchar(20) NOT NULL,
  `name` varchar(50) DEFAULT NULL,
  PRIMARY KEY (`extension`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
DROP TABLE IF EXISTS `admin`;
CREATE TABLE IF NOT EXISTS `admin` (
  `variable` varchar(20) NOT NULL,
  `value` varchar(80) NOT NULL,
  PRIMARY KEY (`variable`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

LOCK TABLES `issabelpbx_settings` WRITE;
INSERT INTO `issabelpbx_settings` (`keyword`, `value`, `name`, `level`, `description`, `type`, `options`, `defaultval`, `readonly`, `hidden`, `category`, `module`, `emptyok`, `sortorder`) VALUES
 ('AMPDBENGINE','mysql','setting ampdbengine',3,'','select','mysql,sqlite3','mysql',1,1,'synthetic','',0,0),
 ('AMPMGRPASS','synthetic-ami-secret','setting ampmgrpass',2,'','text','','amp111',0,0,'synthetic','',0,0),
 ('BRAND_TITLE','IssabelPBX','setting brand_title',0,'','text','','IssabelPBX',1,0,'synthetic','',1,0),
 ('BRAND_ISSABELPBX_ALT_LEFT','Example PBX','setting brand_issabelpbx_alt_left',1,'','text','','IssabelPBX',1,0,'synthetic','',1,0),
 ('DIE_ISSABELPBX_VERBOSE','0','setting die_issabelpbx_verbose',2,'','bool','','0',0,0,'synthetic','',0,0),
 ('MODULE_REPO','http://cloud.issabel.org,http://cloud2.issabel.org','setting module_repo',10,'','text','','http://cloud.issabel.org,http://cloud2.issabel.org',1,1,'synthetic','',0,0),
 ('PHP_ERROR_HANDLER_OUTPUT','issabelpbxlog','setting php_error_handler_output',2,'','select','dbug,issabelpbxlog,off','issabelpbxlog',0,0,'synthetic','',0,0),
 ('VIEW_ISSABELPBX','views/issabelpbx.php','setting view_issabelpbx',1,'','text','','views/issabelpbx.php',1,1,'synthetic','',0,0);
UNLOCK TABLES;
LOCK TABLES `notifications` WRITE;
INSERT INTO `notifications` (`module`, `id`, `level`, `display_text`, `extended_text`, `link`, `reset`, `candelete`, `timestamp`) VALUES
 ('issabelpbx','NEWUPDATES',300,'synthetic notice newupdates','','',0,0,1767225600),
 ('retrieve_conf','SYMLINKNOTICE',500,'synthetic notice symlinknotice','','',0,1,1767225601);
UNLOCK TABLES;
LOCK TABLES `users` WRITE;
INSERT INTO `users` (`extension`, `name`) VALUES ('100','Reception'),('101','Warehouse');
UNLOCK TABLES;
LOCK TABLES `admin` WRITE;
INSERT INTO `admin` (`variable`, `value`) VALUES ('need_reload','true'),('version','2.12.0.22');
UNLOCK TABLES;
