-- 飞扬大修新系统表结构
-- 只创建 fdx_ 前缀表，不修改旧 fyd_ 表或其他业务表。

SET NAMES utf8mb4;
SET time_zone = '+08:00';

CREATE TABLE IF NOT EXISTS fdx_activities (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  name VARCHAR(120) NOT NULL,
  location VARCHAR(80) DEFAULT NULL,
  activity_date DATE NOT NULL,
  status ENUM('planning','active','closed') NOT NULL DEFAULT 'planning',
  is_current TINYINT(1) NOT NULL DEFAULT 0,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_status_date (status, activity_date),
  KEY idx_current (is_current)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_staff_users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  username VARCHAR(80) NOT NULL,
  display_name VARCHAR(80) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('admin','intake','dispatcher','service','viewer') NOT NULL,
  status ENUM('active','disabled') NOT NULL DEFAULT 'active',
  last_login_at DATETIME DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_username (username),
  KEY idx_role_status (role, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_shift_codes (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  label VARCHAR(80) NOT NULL,
  role ENUM('intake','dispatcher','service','viewer') NOT NULL DEFAULT 'viewer',
  code_hash CHAR(64) NOT NULL,
  code_plain VARCHAR(80) DEFAULT NULL,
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

CREATE TABLE IF NOT EXISTS fdx_technicians (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  source_table VARCHAR(40) DEFAULT NULL,
  source_user_id INT UNSIGNED DEFAULT NULL,
  display_name VARCHAR(80) NOT NULL,
  phone VARCHAR(30) DEFAULT NULL,
  campus VARCHAR(40) DEFAULT NULL,
  skill_tags JSON DEFAULT NULL,
  status ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_by INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_source_user (source_table, source_user_id),
  KEY idx_status_name (status, display_name),
  KEY idx_phone (phone),
  KEY fk_fdx_technicians_created_by (created_by),
  CONSTRAINT fk_fdx_technicians_created_by
    FOREIGN KEY (created_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_wechat_bindings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  technician_id INT UNSIGNED NOT NULL,
  appid VARCHAR(64) NOT NULL,
  openid VARCHAR(128) NOT NULL,
  unionid VARCHAR(128) DEFAULT NULL,
  bind_method ENUM('phone','bind_token','admin') NOT NULL DEFAULT 'phone',
  verified_phone VARCHAR(30) DEFAULT NULL,
  status ENUM('active','revoked') NOT NULL DEFAULT 'active',
  bound_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at DATETIME DEFAULT NULL,
  last_seen_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_app_openid (appid, openid),
  KEY idx_technician_status (technician_id, status),
  CONSTRAINT fk_fdx_wechat_bindings_technician
    FOREIGN KEY (technician_id) REFERENCES fdx_technicians(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_bind_tokens (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  technician_id INT UNSIGNED NOT NULL,
  token_hash CHAR(64) NOT NULL,
  status ENUM('unused','used','expired','revoked') NOT NULL DEFAULT 'unused',
  created_by INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  used_openid VARCHAR(128) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_token_hash (token_hash),
  KEY idx_technician_status (technician_id, status),
  KEY idx_expires (expires_at),
  CONSTRAINT fk_fdx_bind_tokens_technician
    FOREIGN KEY (technician_id) REFERENCES fdx_technicians(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_bind_tokens_created_by
    FOREIGN KEY (created_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_order_sequences (
  activity_id INT UNSIGNED NOT NULL,
  station_no ENUM('1','4') NOT NULL,
  next_number INT UNSIGNED NOT NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (activity_id, station_no),
  CONSTRAINT fk_fdx_order_sequences_activity
    FOREIGN KEY (activity_id) REFERENCES fdx_activities(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_orders (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  activity_id INT UNSIGNED NOT NULL,
  order_no VARCHAR(20) NOT NULL,
  station_no ENUM('1','4') NOT NULL,
  status ENUM('waiting_assignment','assigned','repairing','ready_for_pickup','notified','completed','cancelled') NOT NULL DEFAULT 'waiting_assignment',
  customer_name VARCHAR(80) NOT NULL,
  customer_phone VARCHAR(30) NOT NULL,
  customer_phone_mask VARCHAR(30) NOT NULL,
  backup_phone VARCHAR(30) DEFAULT NULL,
  customer_qq VARCHAR(30) DEFAULT NULL,
  gender VARCHAR(20) DEFAULT NULL,
  college VARCHAR(120) DEFAULT NULL,
  dormitory VARCHAR(120) DEFAULT NULL,
  student_id VARCHAR(60) DEFAULT NULL,
  device_type VARCHAR(60) NOT NULL,
  device_model VARCHAR(120) DEFAULT NULL,
  boot_password_cipher TEXT DEFAULT NULL,
  accessories TEXT DEFAULT NULL,
  existing_damage TEXT DEFAULT NULL,
  confirmed_out_of_warranty TINYINT(1) NOT NULL DEFAULT 0,
  service_types JSON DEFAULT NULL,
  allow_reinstall TINYINT(1) DEFAULT NULL,
  allow_format TINYINT(1) DEFAULT NULL,
  important_data TEXT DEFAULT NULL,
  problem_description TEXT NOT NULL,
  repair_notes TEXT DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  intake_notes TEXT DEFAULT NULL,
  intake_token VARCHAR(80) DEFAULT NULL,
  created_by INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  completed_at DATETIME DEFAULT NULL,
  cancelled_at DATETIME DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uk_activity_order_no (activity_id, order_no),
  UNIQUE KEY uk_intake_token (intake_token),
  KEY idx_activity_status (activity_id, status),
  KEY idx_customer_phone (customer_phone),
  KEY idx_station_created (activity_id, station_no, created_at),
  KEY idx_created_by (created_by),
  CONSTRAINT fk_fdx_orders_activity
    FOREIGN KEY (activity_id) REFERENCES fdx_activities(id),
  CONSTRAINT fk_fdx_orders_created_by
    FOREIGN KEY (created_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_order_assignments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  assigned_by INT UNSIGNED DEFAULT NULL,
  assignment_role ENUM('primary','assistant') NOT NULL DEFAULT 'primary',
  status ENUM('active','transferred','closed') NOT NULL DEFAULT 'active',
  assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  accepted_at DATETIME DEFAULT NULL,
  released_at DATETIME DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_order_status (order_id, status),
  KEY idx_technician_status (technician_id, status),
  CONSTRAINT fk_fdx_assignments_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_assignments_technician
    FOREIGN KEY (technician_id) REFERENCES fdx_technicians(id),
  CONSTRAINT fk_fdx_assignments_staff
    FOREIGN KEY (assigned_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_repair_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  technician_id INT UNSIGNED NOT NULL,
  diagnosis TEXT NOT NULL,
  solution TEXT NOT NULL,
  result ENUM('fixed','partially_fixed','unfixed','needs_followup') NOT NULL DEFAULT 'fixed',
  notes TEXT DEFAULT NULL,
  technician_signature MEDIUMTEXT DEFAULT NULL,
  submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_order_submitted (order_id, submitted_at),
  KEY idx_technician_submitted (technician_id, submitted_at),
  CONSTRAINT fk_fdx_repair_records_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_repair_records_technician
    FOREIGN KEY (technician_id) REFERENCES fdx_technicians(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_pickup_records (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  handled_by INT UNSIGNED DEFAULT NULL,
  pickup_time DATETIME NOT NULL,
  customer_signature MEDIUMTEXT DEFAULT NULL,
  notes TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_order_pickup (order_id),
  KEY idx_handled_by (handled_by),
  CONSTRAINT fk_fdx_pickups_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_pickups_handled_by
    FOREIGN KEY (handled_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_sms_logs (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  phone_mask VARCHAR(30) NOT NULL,
  content TEXT NOT NULL,
  status ENUM('draft','manual_sent','provider_sent','failed') NOT NULL DEFAULT 'draft',
  sent_by INT UNSIGNED DEFAULT NULL,
  sent_at DATETIME DEFAULT NULL,
  provider_response JSON DEFAULT NULL,
  error_message TEXT DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_order_created (order_id, created_at),
  KEY idx_status_sent (status, sent_at),
  CONSTRAINT fk_fdx_sms_logs_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_sms_logs_sent_by
    FOREIGN KEY (sent_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_signed_links (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  purpose ENUM('repair','pickup','view') NOT NULL,
  token_hash CHAR(64) NOT NULL,
  status ENUM('active','used','revoked','expired') NOT NULL DEFAULT 'active',
  expires_at DATETIME NOT NULL,
  used_at DATETIME DEFAULT NULL,
  created_by INT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uk_token_hash (token_hash),
  KEY idx_order_purpose (order_id, purpose, status),
  CONSTRAINT fk_fdx_signed_links_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE,
  CONSTRAINT fk_fdx_signed_links_created_by
    FOREIGN KEY (created_by) REFERENCES fdx_staff_users(id)
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS fdx_order_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  order_id BIGINT UNSIGNED NOT NULL,
  actor_type ENUM('staff','technician','system') NOT NULL,
  actor_id BIGINT UNSIGNED DEFAULT NULL,
  event_type VARCHAR(80) NOT NULL,
  from_status VARCHAR(40) DEFAULT NULL,
  to_status VARCHAR(40) DEFAULT NULL,
  payload JSON DEFAULT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_order_created (order_id, created_at),
  KEY idx_event_type (event_type),
  CONSTRAINT fk_fdx_order_events_order
    FOREIGN KEY (order_id) REFERENCES fdx_orders(id)
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
