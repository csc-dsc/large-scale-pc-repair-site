-- 只修改新系统 fdx_shift_codes，用于后台展示后续保存的值班码。
ALTER TABLE fdx_shift_codes
  ADD COLUMN code_plain VARCHAR(80) DEFAULT NULL AFTER code_hash;
