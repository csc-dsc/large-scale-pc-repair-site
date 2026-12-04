-- 2026-11-16 飞扬大修拍照留证链：新增 fdx_evidence（只追加，不删除物理文件）
-- 对现有 14 张 fdx_ 表零改动；新表独立，可安全 DROP 回滚。
CREATE TABLE IF NOT EXISTS `fdx_evidence` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `node` ENUM('intake','dispatch','pre_repair','post_repair','receive','return') NOT NULL,
  `media_type` ENUM('image','video') NOT NULL DEFAULT 'image',
  `storage_uri` VARCHAR(512) NOT NULL,
  `file_name` VARCHAR(255) NOT NULL DEFAULT '',
  `mime_type` VARCHAR(100) NOT NULL DEFAULT '',
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `sha256` CHAR(64) NOT NULL DEFAULT '',
  `uploaded_by_type` ENUM('staff','technician') NOT NULL DEFAULT 'staff',
  `uploaded_by_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `note` VARCHAR(255) DEFAULT NULL,
  `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fdx_evidence_order_node` (`order_id`, `node`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='飞扬大修拍照留证链（2026-11-16）';
