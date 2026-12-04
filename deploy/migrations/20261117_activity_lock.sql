-- 2026-11-17 活动锁定：防止 test（望江）被误改/误切
ALTER TABLE `fdx_activities`
  ADD COLUMN `is_locked` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '锁定后不可切换/改名/取消当前，开单入口关闭' AFTER `is_current`,
  ADD KEY `idx_locked` (`is_locked`);
