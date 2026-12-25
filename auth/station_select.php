<?php
// auth/station_select.php — Step 06 Web 端自助上岗选站位（与 App StationSelectPage 同口径）
declare(strict_types=1);
require_once __DIR__ . '/../app/bootstrap.php';
require_once __DIR__ . '/../app/iam_staff.php';

fdx_start_session();
$staff = fdx_current_staff();
if (!is_array($staff) || (int) ($staff['identity_id'] ?? 0) <= 0) {
    header('Location: ../index.html#/cloud-login', true, 302);
    exit;
}
$activity = fdx_step06_enabled() ? fdx_iam_current_activity() : null;
if ($activity === null || (int) ($activity['allow_self_checkin'] ?? 0) !== 1) {
    $landing = (($staff['role'] ?? '') === 'admin') ? '/admin/orders' : '/workbench';
    header('Location: ../index.html#' . $landing, true, 302);
    exit;
}
$stations = [
    'intake'   => ['接机登记', '录入新订单'],
    'dispatch' => ['派单台', '领取电脑及派单管理'],
    'service'  => ['服务台', '机主取机通知及管理'],
    'tech'     => ['技术区', '维修处理与完工留证'],
];
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>现场上岗 · 飞扬大修</title>
<link rel="stylesheet" href="../assets/app.css">
<style>
  .sel-wrap { max-width: 560px; margin: 0 auto; padding: 56px 20px 40px; }
  .sel-mark { font: 600 12px var(--mono); letter-spacing: .22em; color: var(--muted); }
  .sel-title { font: 700 28px var(--disp); color: var(--ink); margin: 10px 0 4px; }
  .sel-sub { font: 13px var(--sans); color: var(--muted); margin: 0 0 24px; }
  .sel-panel { background: var(--surface); border: 1px solid var(--line); padding: 22px; clip-path: polygon(0 0, calc(100% - 14px) 0, 100% 14px, 100% 100%, 14px 100%, 0 calc(100% - 14px)); }
  .sel-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; margin-bottom: 22px; }
  .sel-chip { text-align: left; cursor: pointer; background: var(--soft); border: 1px solid var(--line); color: var(--ink); padding: 14px 16px; font: 600 15px var(--disp); clip-path: polygon(0 0, calc(100% - 9px) 0, 100% 9px, 100% 100%, 9px 100%, 0 calc(100% - 9px)); }
  .sel-chip small { display: block; margin-top: 6px; font: 400 11px var(--sans); color: var(--muted); }
  .sel-chip[aria-pressed="true"] { background: var(--brand); color: var(--on-brand); border-color: var(--brand); }
  .sel-chip[aria-pressed="true"] small { color: var(--on-brand); opacity: .85; }
  .sel-go { width: 100%; cursor: pointer; background: var(--brand); color: var(--on-brand); border: 0; padding: 14px; font: 700 15px var(--disp); letter-spacing: .04em; clip-path: polygon(0 0, calc(100% - 9px) 0, 100% 9px, 100% 100%, 9px 100%, 0 calc(100% - 9px)); }
  .sel-go:disabled { opacity: .45; cursor: not-allowed; }
  .sel-err { margin-top: 12px; color: var(--danger); font: 12px var(--sans); min-height: 16px; }
</style>
</head>
<body>
<div class="sel-wrap">
  <div class="sel-mark">// ON DUTY · STATION</div>
  <h1 class="sel-title">现场上岗</h1>
  <p class="sel-sub">凭云上飞扬账号一键上岗，无需值班码</p>
  <div class="sel-panel">
    <div class="sel-grid" id="grid">
      <?php foreach ($stations as $key => $info): ?>
      <button type="button" class="sel-chip" data-station="<?= htmlspecialchars($key, ENT_QUOTES) ?>" aria-pressed="false">
        <?= htmlspecialchars($info[0], ENT_QUOTES) ?><small><?= htmlspecialchars($info[1], ENT_QUOTES) ?></small>
      </button>
      <?php endforeach; ?>
    </div>
    <button type="button" class="sel-go" id="go" disabled>确认上岗</button>
    <div class="sel-err" id="err"></div>
  </div>
</div>
<script>
(function () {
  var picked = '';
  var go = document.getElementById('go');
  var err = document.getElementById('err');
  document.querySelectorAll('.sel-chip').forEach(function (btn) {
    btn.addEventListener('click', function () {
      picked = btn.getAttribute('data-station');
      document.querySelectorAll('.sel-chip').forEach(function (b) {
        b.setAttribute('aria-pressed', b === btn ? 'true' : 'false');
      });
      go.disabled = false;
      err.textContent = '';
    });
  });
  go.addEventListener('click', function () {
    if (!picked || go.disabled) return;
    go.disabled = true;
    go.textContent = '上岗中...';
    fetch('../api/index.php?route=auth.station_checkin', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: 'station=' + encodeURIComponent(picked)
    }).then(function (r) { return r.json(); }).then(function (d) {
      if (d && d.success) {
        location.replace('../index.html#' + (d.data && d.data.landing ? d.data.landing : '/workbench'));
      } else {
        err.textContent = (d && d.message) ? d.message : '上岗失败，请重试';
        go.disabled = false;
        go.textContent = '确认上岗';
      }
    }).catch(function () {
      err.textContent = '网络异常，请重试';
      go.disabled = false;
      go.textContent = '确认上岗';
    });
  });
})();
</script>
</body>
</html>
