-- ============================================================================
--  Local Git Hub - MySQL Schema  (storage-based upload model)
--
--  The "source of truth" for a project is a folder inside the app's own
--  storage directory.  Files arrive through the UI (drag & drop), are staged,
--  diffed against the accepted snapshot, and applied on user confirmation.
-- ============================================================================
SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------------
--  projects
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `projects` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `uuid`            CHAR(36)     NOT NULL,                  -- public project id
  `name`            VARCHAR(190) NOT NULL,
  `description`     TEXT         NULL,
  `deploy_folder`   VARCHAR(512) NOT NULL,                  -- target document-root
  `deploy_ignore`   TEXT         NULL,                      -- newline-sep patterns
  `storage_path`    VARCHAR(512) NOT NULL,                  -- absolute app storage dir
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_uuid` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
--  files  : accepted snapshot of files currently in the project storage dir.
--           This IS the "last accepted state".
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `files` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `path`        VARCHAR(700)    NOT NULL,
  `hash`        CHAR(64)        NULL,
  `size`        BIGINT          NOT NULL DEFAULT 0,
  `updated_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_proj_path` (`project_id`,`path`),
  KEY `idx_proj` (`project_id`),
  CONSTRAINT `fk_files_project` FOREIGN KEY (`project_id`)
      REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
--  staging : files dropped by the user, awaiting confirmation.
--            `status` =
--               new       - not in accepted snapshot
--               changed   - hash differs from accepted snapshot
--               unchanged - identical to accepted (informational; skipped)
--               delete    - in accepted snapshot but missing from this drop
--            One drop creates ONE staging set identified by drop_id.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `staging` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `drop_id`     CHAR(36)        NOT NULL,                   -- groups one upload
  `path`        VARCHAR(700)    NOT NULL,
  `status`      ENUM('new','changed','unchanged','delete') NOT NULL,
  `hash_after`  CHAR(64)        NULL,
  `hash_before` CHAR(64)        NULL,
  `size`        BIGINT          NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_drop_path` (`drop_id`,`path`),
  KEY `idx_proj_status` (`project_id`,`status`),
  CONSTRAINT `fk_staging_project` FOREIGN KEY (`project_id`)
      REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
--  versions : point-in-time backups taken before each deploy / rollback
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `versions` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `label`       VARCHAR(120)    NOT NULL,
  `archive`     VARCHAR(512)    NOT NULL,
  `file_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
  `size_bytes`  BIGINT          NOT NULL DEFAULT 0,
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_proj_created` (`project_id`,`created_at`),
  CONSTRAINT `fk_versions_project` FOREIGN KEY (`project_id`)
      REFERENCES `projects` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
--  activities : the timeline (create, upload, apply, deploy, rollback ...)
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `activities` (
  `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `project_id`  INT UNSIGNED    NOT NULL,
  `action`      VARCHAR(32)     NOT NULL,
  `detail`      TEXT            NULL,
  `actor`       VARCHAR(120)    NOT NULL DEFAULT 'system',
  `created_at`  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_proj_time` (`project_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
