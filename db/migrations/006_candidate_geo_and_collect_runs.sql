-- Migráció 006 — jelöltek koordinátái/kategóriái + gyűjtés-napló
-- holborozzak.hu
--
-- NEM kell kézzel futtatni: a lib/candidates.php ensureCandidateSchema() az első
-- importkor/admin-megnyitáskor elvégzi. Ez a fájl dokumentáció és tartalék.

SET NAMES utf8mb4;

ALTER TABLE event_candidates
  ADD COLUMN latitude   DECIMAL(10,7) DEFAULT NULL,
  ADD COLUMN longitude  DECIMAL(10,7) DEFAULT NULL,
  ADD COLUMN categories VARCHAR(255)  DEFAULT NULL;   -- kategória-slugok vesszővel

CREATE TABLE IF NOT EXISTS collect_runs (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  file       VARCHAR(60)  NOT NULL,                   -- melyik gyűjtő-fájl
  file_hash  CHAR(40)     NOT NULL,                   -- a tartalom SHA-1-e: egy tartalom = egy futás
  run_at     DATETIME     NOT NULL,
  found      INT UNSIGNED NOT NULL DEFAULT 0,
  added      INT UNSIGNED NOT NULL DEFAULT 0,
  published  INT UNSIGNED NOT NULL DEFAULT 0,
  errors     VARCHAR(500) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cr_file_hash (file, file_hash),
  KEY idx_cr_file_time (file, run_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
