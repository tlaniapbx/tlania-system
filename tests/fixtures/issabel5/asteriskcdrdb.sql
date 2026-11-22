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
