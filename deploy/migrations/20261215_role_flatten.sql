-- 大修岗位权限扁平化（2026-12-15）
-- 背景：干事原本按 intake/dispatcher/service/viewer/duty 细分岗位写死在账号上，
-- 但每场大修活动的人员轮岗不同，账号级固定角色无法表达「这次我在 6 号位」。
-- 决定：取消岗位细分，干事统一为 staff；admin 保留（管理后台仍需）。
--
-- 执行顺序不能颠倒：ENUM 先扩容才能写入新值，写完再收窄。

-- ① 扩容（允许写入 staff）
ALTER TABLE fdx_staff_users
  MODIFY role ENUM('admin','intake','dispatcher','service','viewer','duty','staff') NOT NULL;

ALTER TABLE fdx_shift_codes
  MODIFY role ENUM('intake','dispatcher','service','viewer','duty','staff') NOT NULL DEFAULT 'staff';

-- ② 存量数据归一
UPDATE fdx_staff_users
   SET role = 'staff'
 WHERE role IN ('intake','dispatcher','service','viewer','duty');

UPDATE fdx_shift_codes
   SET role = 'staff'
 WHERE role IN ('intake','dispatcher','service','viewer','duty');

-- ③ 收窄
ALTER TABLE fdx_staff_users
  MODIFY role ENUM('admin','staff') NOT NULL;

ALTER TABLE fdx_shift_codes
  MODIFY role ENUM('staff') NOT NULL DEFAULT 'staff';

-- ④ 自检：以下两条应分别返回 0 行和 0 行
-- SELECT id, username, role FROM fdx_staff_users WHERE role NOT IN ('admin','staff');
-- SELECT id, label, role FROM fdx_shift_codes WHERE role <> 'staff';
