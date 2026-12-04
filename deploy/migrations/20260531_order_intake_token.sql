-- 订单录入幂等提交标识，只修改飞扬大修新系统表。

SET @fdx_has_intake_token_column := (
  SELECT COUNT(1)
  FROM information_schema.columns
  WHERE table_schema = DATABASE()
    AND table_name = 'fdx_orders'
    AND column_name = 'intake_token'
);

SET @fdx_add_intake_token_column_sql := IF(
  @fdx_has_intake_token_column = 0,
  'ALTER TABLE fdx_orders ADD COLUMN intake_token VARCHAR(80) DEFAULT NULL AFTER intake_notes',
  'SELECT 1'
);

PREPARE fdx_add_intake_token_column_stmt FROM @fdx_add_intake_token_column_sql;
EXECUTE fdx_add_intake_token_column_stmt;
DEALLOCATE PREPARE fdx_add_intake_token_column_stmt;

SET @fdx_has_intake_token_index := (
  SELECT COUNT(1)
  FROM information_schema.statistics
  WHERE table_schema = DATABASE()
    AND table_name = 'fdx_orders'
    AND index_name = 'uk_intake_token'
);

SET @fdx_intake_token_sql := IF(
  @fdx_has_intake_token_index = 0,
  'CREATE UNIQUE INDEX uk_intake_token ON fdx_orders (intake_token)',
  'SELECT 1'
);

PREPARE fdx_intake_token_stmt FROM @fdx_intake_token_sql;
EXECUTE fdx_intake_token_stmt;
DEALLOCATE PREPARE fdx_intake_token_stmt;
