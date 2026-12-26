# 旧 repairticket 到飞大修迁移计划

这份计划只描述迁移边界，不会直接执行迁移。

## 只读来源表

- `fyd_activities`
- `fyd_orders`
- `fyd_technicians`
- `fyd_order_logs`
- `fyd_sms_logs`

## 写入目标表

- `fdx_activities`
- `fdx_technicians`
- `fdx_orders`
- `fdx_order_assignments`
- `fdx_repair_records`
- `fdx_pickup_records`
- `fdx_sms_logs`
- `fdx_order_events`

## 字段映射

### 活动

`fyd_activities` -> `fdx_activities`

- `activity_name` -> `name`
- `activity_date` -> `activity_date`
- `description` -> `notes`
- `is_current` -> `is_current`
- `is_current=1` 的活动设为 `active`，其他设为 `closed`

### 技术员

`fyd_technicians` -> `fdx_technicians`

- `name` -> `display_name`
- `phone` -> `phone`
- `specialty` 拆成 `skill_tags`
- `status != offline` 可映射为 `active`

旧表里的 `fy_userid` 只作为备注或迁移映射，不反向写入 `fy_users`。

### 订单

`fyd_orders` -> `fdx_orders`

- `order_number` -> `order_no`
- `position=1` -> `station_no=1`
- `position=2` -> `station_no=4`
- `pending` -> `waiting_assignment`
- `processing` -> `repairing`
- `ready` -> `ready_for_pickup`
- `completed` -> `completed`
- `sms_sent` 状态值作为异常数据记录到 `fdx_order_events`

手机号迁移时同时写：

- `customer_phone` 原值
- `customer_phone_mask` 脱敏值

### 派单

如果 `fyd_orders.technician_id` 不为空：

- 写一条 `fdx_order_assignments`
- `status` 根据订单是否完成决定 `active` 或 `closed`

### 维修记录

如果旧订单存在 `diagnosis` 或 `solution`：

- 写入 `fdx_repair_records`
- 技术员优先取 `technician_id`，没有则建立“未匹配技术员”异常事件

### 取机记录

如果旧订单 `status=completed` 且存在 `pickup_time` 或 `customer_signature`：

- 写入 `fdx_pickup_records`

### 短信

`fyd_sms_logs` -> `fdx_sms_logs`

- `content` -> `content`
- `status=sent` -> `manual_sent`
- `phone` 只迁移为脱敏 `phone_mask`，除非新系统确认需要保留原手机号

## 校验指标

迁移后必须比对：

- 活动数量。
- 订单数量。
- 每个活动的订单数量。
- 每个状态的订单数量。
- 有技术员订单数量。
- 维修记录数量。
- 取机记录数量。
- 短信日志数量。

任何不一致必须停止上线，先输出差异报告。

