-- 飞扬大修订单录入表单字段补齐
-- 只修改 fdx_orders，用于已经创建过 0.1.0 表结构的环境。

ALTER TABLE fdx_orders
  ADD COLUMN IF NOT EXISTS backup_phone VARCHAR(30) DEFAULT NULL AFTER customer_phone_mask,
  ADD COLUMN IF NOT EXISTS confirmed_out_of_warranty TINYINT(1) NOT NULL DEFAULT 0 AFTER existing_damage,
  ADD COLUMN IF NOT EXISTS repair_notes TEXT DEFAULT NULL AFTER problem_description,
  ADD COLUMN IF NOT EXISTS notes TEXT DEFAULT NULL AFTER repair_notes;
