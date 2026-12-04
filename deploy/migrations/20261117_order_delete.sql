-- 2026-11-17 管理员后台：工单软删除 / 回收站 / 删除审计
-- 说明：fdx_orders 增加删除标记；fdx_order_deletions 记录每一次删除/恢复/彻底删除，
--       因为彻底删除会级联清空工单明细，痕迹必须独立留存。
-- 已在生产执行：2026-11-17 16:35 CST（439 单，0 单在回收站）

ALTER TABLE `fdx_orders`
  ADD COLUMN `deleted_at` DATETIME DEFAULT NULL COMMENT '软删除时间，NULL 为正常' AFTER `cancelled_at`,
  ADD COLUMN `deleted_by` INT UNSIGNED DEFAULT NULL COMMENT '软删除操作人（fdx_staff_users.id）' AFTER `deleted_at`,
  ADD COLUMN `delete_reason` VARCHAR(255) DEFAULT NULL COMMENT '删除原因' AFTER `deleted_by`,
  ADD KEY `idx_deleted_at` (`deleted_at`);

CREATE TABLE IF NOT EXISTS `fdx_order_deletions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `order_id` BIGINT UNSIGNED NOT NULL,
  `order_no` VARCHAR(20) NOT NULL DEFAULT '',
  `activity_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `activity_name` VARCHAR(120) NOT NULL DEFAULT '',
  `customer_name` VARCHAR(80) NOT NULL DEFAULT '',
  `customer_phone_mask` VARCHAR(30) NOT NULL DEFAULT '',
  `device_summary` VARCHAR(200) NOT NULL DEFAULT '',
  `status` VARCHAR(40) NOT NULL DEFAULT '',
  `evidence_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `action` ENUM('soft_delete','restore','purge') NOT NULL,
  `reason` VARCHAR(255) DEFAULT NULL,
  `actor_id` BIGINT UNSIGNED DEFAULT NULL,
  `actor_name` VARCHAR(80) NOT NULL DEFAULT '',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_order` (`order_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='飞扬大修工单删除审计（2026-11-17）';
