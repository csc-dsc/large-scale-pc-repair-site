-- 飞扬大修现场值班码
-- 只新增 fdx_shift_codes，不修改旧系统表。

CREATE TABLE IF NOT EXISTS fdx_shift_codes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  label VARCHAR(80) NOT NULL,
  role ENUM('intake','dispatcher','service','viewer') NOT NULL DEFAULT 'viewer',
  code_hash CHAR(64) NOT NULL,
  activity_id INT UNSIGNED DEFAULT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  expires_at DATETIME DEFAULT NULL,
  use_count INT UNSIGNED NOT NULL DEFAULT 0,
  last_used_at DATETIME DEFAULT NULL,
  created_by INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_code_hash (code_hash),
  KEY idx_activity_status (activity_id, status),
  KEY idx_expires (expires_at),
  CONSTRAINT fk_fdx_shift_codes_activity
    FOREIGN KEY (activity_id) REFERENCES fdx_activities(id)
    ON DELETE SET NULL,
  CONSTRAINT fk_fdx_shift_codes_created_by
    FOREIGN KEY (created_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
