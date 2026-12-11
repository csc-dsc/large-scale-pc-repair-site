(function () {
  const boot = window.FDX_BOOT || {};
  const { createApp, nextTick } = Vue;
  const APP_BASE = String(boot.base || '/public/newrepair').replace(/\/+$/, '');

  const routeMap = {
    '': 'home',
    home: 'home',
    query: 'query',
    login: 'login',
    'admin-login': 'adminLogin',
    admin: 'admin',
    workbench: 'workbench',
    intake: 'intake',
    dispatch: 'dispatch',
    service: 'service',
    tech: 'tech',
    'wechat-open': 'wechatOpen'
  };
  const adminTabs = ['orders', 'stats', 'settings', 'shift', 'technicians'];

  function normalizeAdminTab(tab) {
    return adminTabs.includes(tab) ? tab : 'orders';
  }

    // ===== 拍照留证通用逻辑（2026-11-16）=====
const EVIDENCE_NODE_LABELS = {
  intake: '接机留证',
  dispatch: '派单留证',
  pre_repair: '开工前留证',
  post_repair: '维修完成留证',
  receive: '收机留证',
  return: '取机留证'
};

function evidenceNodeLabel(node) {
  return EVIDENCE_NODE_LABELS[node] || node;
}

function evidenceCountOf(order, node) {
  const counts = order && order.evidence_counts;
  if (!counts || typeof counts !== 'object') return 0;
  const row = counts[node];
  return row ? Number(row.total || 0) : 0;
}

function evidenceGalleryUrl(id) {
  return `api/index.php?route=evidence.view&id=${Number(id)}`;
}

async function compressImageFile(file, maxEdge = 2000, quality = 0.82) {
  if (!/^image\//.test(file.type) || file.type === 'image/gif') return file;
  if (file.size <= 4 * 1024 * 1024) return file;
  try {
    const img = await new Promise((resolve, reject) => {
      const url = URL.createObjectURL(file);
      const image = new Image();
      image.onload = () => { URL.revokeObjectURL(url); resolve(image); };
      image.onerror = (event) => { URL.revokeObjectURL(url); reject(event); };
      image.src = url;
    });
    const scale = Math.min(1, maxEdge / Math.max(img.naturalWidth || 1, img.naturalHeight || 1));
    if (scale >= 1) return file;
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round((img.naturalWidth || 1) * scale));
    canvas.height = Math.max(1, Math.round((img.naturalHeight || 1) * scale));
    const ctx = canvas.getContext('2d');
    if (!ctx) return file;
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    const blob = await new Promise((resolve) => canvas.toBlob((b) => resolve(b), 'image/jpeg', quality));
    if (!blob || blob.size >= file.size) return file;
    const name = (file.name || 'photo').replace(/\.[^.]+$/, '') + '.jpg';
    return new File([blob], name, { type: 'image/jpeg' });
  } catch (err) {
    return file;
  }
}

async function uploadEvidenceFiles(orderId, node, files, note = '', limits = null) {
  const results = [];
  const all = Array.from(files || []);
  const maxImages = limits && limits.maxImages ? limits.maxImages : Infinity;
  const maxVideos = limits && limits.maxVideos ? limits.maxVideos : Infinity;
  const maxVideoBytes = limits && limits.maxVideoBytes ? limits.maxVideoBytes : (300 * 1024 * 1024);
  let imgCount = 0, vidCount = 0;
  for (const file of all) {
    const type = /^video\//.test(file.type) ? 'video' : 'image';
    if (type === 'image' && imgCount >= maxImages) {
      results.push({ ok: false, name: file.name, message: '图片数量超限：本次最多上传 ' + maxImages + ' 张' });
      continue;
    }
    if (type === 'video' && vidCount >= maxVideos) {
      results.push({ ok: false, name: file.name, message: '视频数量超限：本次最多上传 ' + maxVideos + ' 份' });
      continue;
    }
    if (type === 'video' && file.size > maxVideoBytes) {
      results.push({ ok: false, name: file.name, message: '视频超过 ' + Math.round(maxVideoBytes / 1024 / 1024) + 'MB，请压缩后再传' });
      continue;
    }
    let payload = file;
    if (type === 'image') {
      payload = await compressImageFile(file);
      if (payload.size > 10 * 1024 * 1024) {
        results.push({ ok: false, name: file.name, message: '图片超过 10MB（压缩后仍过大），请换用较小图片' });
        continue;
      }
    }
    if (type === 'image') imgCount++; else vidCount++;
    const fd = new FormData();
    fd.append('order_id', String(orderId));
    fd.append('node', node);
    fd.append('media_type', type);
    if (note) fd.append('note', note);
    fd.append('file', payload, payload.name || (type === 'video' ? 'video.mp4' : 'photo.jpg'));
    try {
      const res = await fetch('api/index.php?route=orders.upload_evidence', { method: 'POST', body: fd });
      const text = await res.text();
      let json = null;
      try { json = text ? JSON.parse(text) : null; } catch (err) { json = null; }
      if (json && json.success) {
        results.push({ ok: true, name: file.name, id: json.data && json.data.id });
      } else {
        results.push({ ok: false, name: file.name, message: (json && json.message) || `上传失败：HTTP ${res.status}` });
      }
    } catch (err) {
      results.push({ ok: false, name: file.name, message: err && err.message ? `网络请求失败：${err.message}` : '网络请求失败' });
    }
  }
  return results;
}

function summarizeUploadResults(results, successLabel) {
  const failed = results.filter((item) => !item.ok);
  if (failed.length) {
    return `部分失败：${failed.map((item) => `${item.name || '文件'} ${item.message}`).join('；')}`;
  }
  return `已上传 ${results.length} 个${successLabel}`;
}

// ===== 接机草稿（2026-12-05）：IndexedDB 存文本 + 5 张留证 Blob =====
const INTAKE_DRAFT_DB = 'fdx-intake-draft';
const INTAKE_DRAFT_STORE = 'drafts';
const INTAKE_ENV_KEY = 'fdx_intake_env_id';

function intakeEnvId() {
  let id = '';
  try { id = localStorage.getItem(INTAKE_ENV_KEY) || ''; } catch (err) { id = ''; }
  if (!id) {
    id = 'env-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 8);
    try { localStorage.setItem(INTAKE_ENV_KEY, id); } catch (err) { /* 隐私模式降级为会话内内存 id */ }
  }
  return id;
}

function intakeDraftKey() {
  return 'intake:' + intakeEnvId();
}

function openIntakeDraftDb() {
  return new Promise((resolve, reject) => {
    if (!('indexedDB' in window)) {
      reject(new Error('当前浏览器不支持草稿存储'));
      return;
    }
    const req = indexedDB.open(INTAKE_DRAFT_DB, 1);
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains(INTAKE_DRAFT_STORE)) {
        db.createObjectStore(INTAKE_DRAFT_STORE);
      }
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error || new Error('打开草稿存储失败'));
  });
}

async function writeIntakeDraft(draft) {
  const db = await openIntakeDraftDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(INTAKE_DRAFT_STORE, 'readwrite');
    tx.objectStore(INTAKE_DRAFT_STORE).put(draft, intakeDraftKey());
    tx.oncomplete = () => { db.close(); resolve(); };
    tx.onerror = () => { db.close(); reject(tx.error || new Error('写入草稿失败')); };
    tx.onabort = () => { db.close(); reject(tx.error || new Error('写入草稿被中断')); };
  });
}

async function readIntakeDraft() {
  const db = await openIntakeDraftDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(INTAKE_DRAFT_STORE, 'readonly');
    const req = tx.objectStore(INTAKE_DRAFT_STORE).get(intakeDraftKey());
    req.onsuccess = () => { db.close(); resolve(req.result || null); };
    req.onerror = () => { db.close(); reject(req.error || new Error('读取草稿失败')); };
  });
}

async function removeIntakeDraft() {
  const db = await openIntakeDraftDb();
  return new Promise((resolve, reject) => {
    const tx = db.transaction(INTAKE_DRAFT_STORE, 'readwrite');
    tx.objectStore(INTAKE_DRAFT_STORE).delete(intakeDraftKey());
    tx.oncomplete = () => { db.close(); resolve(); };
    tx.onerror = () => { db.close(); reject(tx.error || new Error('删除草稿失败')); };
  });
}

function collectIntakeForm(form) {
  const out = {};
  if (!form) return out;
  form.querySelectorAll('input,select,textarea').forEach((el) => {
    const name = el.getAttribute('name');
    if (!name || el.disabled || el.readOnly) return;
    if (el.type === 'radio' || el.type === 'checkbox') {
      if (!el.checked) return;
      if (!Object.prototype.hasOwnProperty.call(out, name)) out[name] = [];
      out[name].push(el.value);
    } else {
      out[name] = el.value;
    }
  });
  return out;
}

function applyIntakeForm(form, values) {
  if (!form || !values) return;
  form.querySelectorAll('input,select,textarea').forEach((el) => {
    const name = el.getAttribute('name');
    if (!name || !Object.prototype.hasOwnProperty.call(values, name)) return;
    const value = values[name];
    if (el.type === 'radio' || el.type === 'checkbox') {
      el.checked = Array.isArray(value) ? value.indexOf(el.value) !== -1 : value === el.value;
    } else if (!el.readOnly) {
      el.value = value == null ? '' : String(value);
    }
  });
}

// 新工单提醒：对比上次 id 集合，出现新 id 时把 flag 置真 duration 毫秒
function flashOnNew(vm, ids, flagName, duration) {
  const seenKey = '__seen_' + flagName;
  const prev = vm[seenKey] || null;
  const now = (ids || []).map((x) => String(x)).sort().join(',');
  vm[seenKey] = now;
  if (prev === null || now === prev) return;
  const prevSet = new Set(prev ? prev.split(',') : []);
  const hasNew = (ids || []).some((x) => !prevSet.has(String(x)));
  if (!hasNew) return;
  vm[flagName] = true;
  const timerKey = '__flashTimer_' + flagName;
  if (vm[timerKey]) clearTimeout(vm[timerKey]);
  vm[timerKey] = setTimeout(() => { vm[flagName] = false; }, duration || 5000);
}

  function routeFromHash() {
const rawHash = window.location.hash ? window.location.hash.slice(1) : '/';
    const rawRoute = rawHash.startsWith('/') ? rawHash : `/${rawHash}`;
    const [pathPart, queryString = ''] = rawRoute.split('?');
    const slug = pathPart.replace(/^\/+|\/+$/g, '');
    const segments = slug.split('/').filter(Boolean);
    const query = new URLSearchParams(queryString);
    const params = {};
    for (const [key, value] of query.entries()) params[key] = value;
    const page = routeMap[slug] || (segments[0] === 'admin' ? 'admin' : 'home');
    return {
      page,
      slug,
      path: `/${slug}`,
      adminTab: page === 'admin' ? normalizeAdminTab(segments[1] || 'orders') : '',
      queryString,
      params
    };
  }

  function hashFor(path) {
    if (!path || path === '/') return '#/';
    if (String(path).startsWith('#')) return String(path);
    return `#${String(path).startsWith('/') ? path : `/${path}`}`;
  }

  function go(path, replace = false) {
    const target = hashFor(path);
    if (window.location.hash === target) {
      window.dispatchEvent(new Event('hashchange'));
      return;
    }
    if (replace) {
      window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}${target}`);
      window.dispatchEvent(new Event('hashchange'));
      return;
    }
    window.location.hash = target;
  }

  function techRoutePath(params = {}) {
    const query = new URLSearchParams();
    if (params.claim) query.set('claim', params.claim);
    if (params.wx) query.set('wx', '1');
    const suffix = query.toString();
    return `/tech${suffix ? `?${suffix}` : ''}`;
  }

  function techLandingPath(params = {}) {
    return techRoutePath(params);
  }

  function techNext(params = {}) {
    return `${APP_BASE}/index.html#${techLandingPath(params)}`;
  }

  // 技术员改用统一口令登录：所有入口直接落到 #/tech，不再经过公众号网页授权
  function wechatStartHref(params = {}) {
    return techNext(params);
  }

  async function refreshAuthState(options = {}) {
    if (typeof window.FDX_REFRESH_AUTH === 'function') {
      const state = await window.FDX_REFRESH_AUTH(options);
      if (state) return state;
    }
    if (typeof window.FDX_GET_AUTH === 'function') return window.FDX_GET_AUTH();
    return null;
  }

  function roleLabelFor(staff) {
    if (!staff) return '';
    if (staff.role_label) return staff.role_label;
    const labels = {
      admin: '管理员',
      intake: '录入',
      dispatcher: '领取机器',
      service: '取机',
      viewer: '查看',
      duty: '现场值班'
    };
    return labels[staff.role] || staff.role || '';
  }

  function stationsFor(staff) {
    const role = staff?.role || '';
    const canUseOnsite = ['admin', 'duty'].includes(role);
    return [
      { key: 'intake', station: '1/4', title: '接机位', desc: '录入新订单', metric: 'waiting_assignment', href: '#/intake', enabled: canUseOnsite || role === 'intake' },
      { key: 'dispatch', station: '6', title: '技术员取机位', desc: '技术员领取电脑及派单管理', metric: 'waiting_assignment', href: '#/dispatch', enabled: canUseOnsite || role === 'dispatcher' },
      { key: 'service', station: '5', title: '机主取机位', desc: '机主取机通知及管理', metric: 'ready_for_pickup', href: '#/service', enabled: canUseOnsite || role === 'service' }
    ];
  }

  function serviceTypes(value) {
    return parseServiceTypes(value);
  }

  function ownerLine(order) {
    return `${order.customer_name || ''} ${order.customer_phone_mask || ''}`.trim() || '未填机主';
  }

  function deviceLine(order) {
    return `${order.device_type || ''} ${order.device_model || ''}`.trim() || '未填设备';
  }

  function boolText(value) {
    if (value === null || value === undefined || value === '') return '未指定';
    return Number(value) === 1 ? '是' : '否';
  }

  function assignmentStatusLabel(status) {
    const labels = {
      active: '当前分配',
      transferred: '已转单',
      closed: '已关闭',
      cancelled: '已取消'
    };
    return labels[status] || '未知';
  }

  function repairResultLabel(result) {
    const labels = {
      fixed: '已修复',
      partially_fixed: '部分修复',
      unfixed: '未修复',
      needs_followup: '需后续处理'
    };
    return labels[result] || '未记录';
  }

  function smsStatusLabel(status) {
    const labels = {
      manual_sent: '已手动发送',
      sent: '已发送',
      pending: '待发送',
      failed: '发送失败',
      generated: '已生成'
    };
    return labels[status] || '未记录';
  }

  function makeSubmissionToken(prefix = 'fdx') {
    if (window.crypto?.randomUUID) return `${prefix}:${window.crypto.randomUUID()}`;
    return `${prefix}:${Date.now().toString(36)}:${Math.random().toString(36).slice(2, 12)}`;
  }

  function techRepairDraftKey(orderId) {
    return `fdx:tech-repair-draft:${orderId}`;
  }

  function readJsonStorage(key) {
    try {
      if (!window.localStorage) return null;
      const raw = window.localStorage.getItem(key);
      if (!raw) return null;
      const parsed = JSON.parse(raw);
      return parsed && typeof parsed === 'object' ? parsed : null;
    } catch {
      return null;
    }
  }

  function writeJsonStorage(key, value) {
    try {
      if (!window.localStorage) return;
      window.localStorage.setItem(key, JSON.stringify(value));
    } catch {}
  }

  function removeStorage(key) {
    try {
      if (!window.localStorage) return;
      window.localStorage.removeItem(key);
    } catch {}
  }

  function serializeFormDraft(form) {
    const fields = {};
    form.querySelectorAll('input[name], textarea[name], select[name]').forEach((input) => {
      if (!input.name || input.disabled) return;
      if (input.type === 'hidden' && !['technician_signature', 'customer_signature'].includes(input.name)) return;
      if (input.type === 'radio') {
        if (input.checked) fields[input.name] = input.value;
        return;
      }
      if (input.type === 'checkbox') {
        if (!Array.isArray(fields[input.name])) fields[input.name] = [];
        if (input.checked) fields[input.name].push(input.value || true);
        return;
      }
      fields[input.name] = input.value ?? '';
    });
    return fields;
  }

  function applyFormDraft(form, fields) {
    if (!fields || typeof fields !== 'object') return false;
    let restored = false;
    form.querySelectorAll('input[name], textarea[name], select[name]').forEach((input) => {
      if (!input.name || !Object.prototype.hasOwnProperty.call(fields, input.name)) return;
      const value = fields[input.name];
      if (input.type === 'radio') {
        const checked = String(value ?? '') === input.value;
        input.checked = checked;
        restored = restored || checked;
        return;
      }
      if (input.type === 'checkbox') {
        const values = Array.isArray(value) ? value.map((item) => String(item)) : [String(value)];
        input.checked = values.includes(String(input.value || true));
        restored = restored || input.checked;
        return;
      }
      input.value = Array.isArray(value) ? String(value[0] ?? '') : String(value ?? '');
      restored = restored || input.value !== '';
    });
    return restored;
  }

  function signatureReady(form, field, label) {
    const input = form.querySelector(`[name="${field}"]`);
    if (input?.value) return true;
    showGlobalMessage({ success: false, message: `请先完成${label}` });
    return false;
  }

  const Topbar = {
    props: ['label', 'home'],
    data() {
      return { theme: document.documentElement.getAttribute('data-theme') || 'dark' };
    },
    methods: {
      // 动效参考 account（IdP）：View Transitions 圆形揭幕，从按钮位置扩散；
      // prefers-reduced-motion 或不支持时直接切换
      toggleTheme(e) {
        const next = this.theme === 'dark' ? 'light' : 'dark';
        const apply = () => {
          document.documentElement.setAttribute('data-theme', next);
          this.theme = next;
          try { localStorage.setItem('fy-theme', next); } catch (err) {}
        };
        const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduced || !document.startViewTransition) { apply(); return; }
        const html = document.documentElement;
        const btn = e && e.currentTarget ? e.currentTarget : null;
        const box = btn ? btn.getBoundingClientRect() : { left: 0, top: 0, width: 0, height: 0 };
        const x = (e && e.clientX) || box.left + box.width / 2;
        const y = (e && e.clientY) || box.top + box.height / 2;
        const r = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
        html.classList.add('ef-theming');
        const t = document.startViewTransition(apply);
        t.ready.then(function () {
          html.animate(
            { clipPath: ['circle(0px at ' + x + 'px ' + y + 'px)', 'circle(' + r + 'px at ' + x + 'px ' + y + 'px)'] },
            { duration: Math.max(240, Math.min(600, r / 3)), easing: 'cubic-bezier(.2, .85, .25, 1)', pseudoElement: '::view-transition-new(root)' }
          );
        }).catch(function () {});
        t.finished.finally(function () { html.classList.remove('ef-theming'); });
      }
    },
    template: `
      <header class="topbar">
        <a :href="home || '#/'">飞扬大修</a>
        <span>{{ label }}</span>
        <button type="button" class="theme-btn" :title="theme === 'dark' ? '切换浅色' : '切换深色'" @click="toggleTheme($event)">{{ theme === 'dark' ? 'DARK' : 'LIGHT' }}</button>
      </header>
    `
  };

  const HomePage = {
    components: { Topbar },
    computed: {
      techEntryHref() {
        return wechatStartHref();
      }
    },
    template: `
      <Topbar label="大修作战面板" home="#/"></Topbar>
      <main class="shell home">
        <section class="hero">
          <p class="eyebrow">// FEIYANG · 大修作战面板</p>
          <h1>飞扬大修</h1>
          <div class="hero-en">MAINTENANCE OPS</div>
          <p class="lead">设备维修活动的一体化现场系统——技术员接单维修、值班位现场流转、管理员全程调度。</p>
          <div class="entry-grid">
            <a class="entry-card entry-primary" :href="techEntryHref">
              <span class="entry-no">NO.01</span>
              <span class="entry-label">技术员入口</span>
              <span class="entry-desc">飞扬账号统一登录 · 维修单接单与维修</span>
              <span class="entry-arrow">→</span>
            </a>
            <a class="entry-card" href="#/query">
              <span class="entry-no">NO.02</span>
              <span class="entry-label">机主查询</span>
              <span class="entry-desc">凭手机号查询维修进度</span>
              <span class="entry-arrow">→</span>
            </a>
            <a class="entry-card" href="#/login">
              <span class="entry-no">NO.03</span>
              <span class="entry-label">现场值班登录</span>
              <span class="entry-desc">值班码上岗 · 码即岗位授权</span>
              <span class="entry-arrow">→</span>
            </a>
            <a class="entry-card" href="#/admin-login">
              <span class="entry-no">NO.04</span>
              <span class="entry-label">管理后台</span>
              <span class="entry-desc">活动 / 派单 / 名册管理</span>
              <span class="entry-arrow">→</span>
            </a>
          </div>
          <p class="app-note">技术员和小干事可以按需下载云上飞扬 APP：<a href="https://foc.feiyang.ac.cn/" target="_blank" rel="noopener">https://foc.feiyang.ac.cn/</a></p>
        </section>
        <footer class="home-footer">// SCU FEIYANG CLUB · MAINTENANCE SYSTEM</footer>
      </main>
    `
  };

  const CustomerQueryPage = {
    data() {
      return { orders: [], phoneMask: '', searched: false };
    },
    methods: {
      statusLabel,
      deviceLine,
      async submit(event) {
        const button = event.submitter || event.currentTarget.querySelector('[type="submit"]');
        const data = await runWithButton(button, () => api('orders.customer_lookup', formToPayload(event.currentTarget)), '查询中...');
        this.searched = true;
        if (!data.success) {
          this.orders = [];
          this.phoneMask = '';
          showGlobalMessage(data);
          return;
        }
        this.orders = data.data?.orders || [];
        this.phoneMask = data.data?.phone_mask || '';
        showGlobalMessage(data);
      }
    },
    template: `
      <main class="shell compact">
        <Topbar label="机主查询" home="#/"></Topbar>
        <section class="card">
          <h1>订单查询</h1>
          <form class="form" @submit.prevent="submit">
            <label>手机号<input name="phone" type="tel" inputmode="numeric" autocomplete="tel" required></label>
            <button class="button primary" type="submit">查询订单</button>
          </form>
          <section v-if="orders.length" class="tech-section">
            <div class="section-head"><h2>{{ phoneMask }} 的订单</h2><span class="muted">{{ orders.length }} 单</span></div>
            <div class="order-list">
              <article class="order-item" v-for="order in orders" :key="order.order_no + order.created_at">
                <div class="order-heading"><strong>{{ order.order_no }}</strong><span class="status-pill">{{ statusLabel(order.status) }}</span></div>
                <p>{{ order.activity_name || '大修活动' }} · {{ order.activity_date || '' }} {{ order.activity_location || '' }}</p>
                <p>{{ deviceLine(order) }}</p>
                <p>{{ order.problem_description || '' }}</p>
                <p>技术员：{{ order.technician_name || '未分配' }}</p>
                <p v-if="Number(order.matched_by_backup) === 1">备用联系人号匹配：{{ order.backup_phone_mask }}</p>
                <p>更新时间：{{ order.updated_at || order.created_at }}</p>
              </article>
            </div>
          </section>
          <div v-else-if="searched" class="empty">未查询到订单</div>
        </section>
      </main>
    `
  };

  const StaffLoginPage = {
    data() {
      return {};
    },
    methods: {
      async submit(event) {
        const button = event.submitter || event.currentTarget.querySelector('[type="submit"]');
        const data = await runWithButton(button, () => api('staff.shift_login', formToPayload(event.currentTarget)), '登录中...');
        showGlobalMessage(data);
        if (data.success) {
          await refreshAuthState();
          setTimeout(() => go('/workbench'), 300);
        }
      }
    },
    template: `
      <main class="shell compact">
        <section class="card">
          <h1>现场值班</h1>
          <form class="form" @submit.prevent="submit">
            <label>值班码
              <input name="code" autocomplete="one-time-code" required>
            </label>
            <button class="button primary" type="submit">进入工作台</button>
          </form>
          <p><a href="#/admin-login">管理员登录</a></p>
        </section>
      </main>
    `
  };

  const AdminLoginPage = {
    data() {
      return {};
    },
    methods: {
      async submit(event) {
        const button = event.submitter || event.currentTarget.querySelector('[type="submit"]');
        const data = await runWithButton(button, () => api('staff.login', formToPayload(event.currentTarget)), '登录中...');
        showGlobalMessage(data);
        if (data.success) {
          await refreshAuthState();
          setTimeout(() => go('/admin'), 300);
        }
      }
    },
    template: `
      <main class="shell compact">
        <header class="topbar"><a href="#/">飞扬大修</a><span>管理员登录</span></header>
        <section class="card">
          <h1>管理员登录</h1>
          <form class="form" @submit.prevent="submit">
            <label>账号<input name="username" autocomplete="username" required></label>
            <label>密码<input name="password" type="password" autocomplete="current-password" required></label>
            <button class="button primary" type="submit">登录</button>
          </form>
        </section>
      </main>
    `
  };

  const WorkbenchPage = {
    props: ['staff', 'roleLabel', 'canUseOnsite', 'stations'],
    data() {
      return {
        activity: null,
        stats: {
          waiting_assignment: 0,
          assigned: 0,
          repairing: 0,
          ready_for_pickup: 0,
          notified: 0,
          completed: 0,
          cancelled: 0
        }
      };
    },
    computed: {
      queueItems() {
        return [
          ['待分配', this.stats.waiting_assignment],
          ['待维修', this.stats.assigned],
          ['维修中', this.stats.repairing],
          ['已完成', this.stats.completed]
        ];
      },
      activityLine() {
        if (!this.activity) return '未设置当前活动';
        return [this.activity.name, this.activity.activity_date, this.activity.location].filter(Boolean).join(' · ');
      },
      taskRows() {
        return [
          ['待分配', this.stats.waiting_assignment, '#/dispatch'],
          ['待维修', this.stats.assigned, '#/dispatch'],
          ['维修中', this.stats.repairing, '#/service'],
          ['已完成', this.stats.completed, this.staff.role === 'admin' ? '#/admin/orders' : '#/workbench']
        ];
      }
    },
    methods: {
      async load() {
        const result = await api('dashboard.stats', null, 'GET');
        if (!result.success) {
          showGlobalMessage(result);
          return;
        }
        this.activity = result.data.activity;
        this.stats = result.data.stats || this.stats;
      },
      async logout(event) {
        const data = await runWithButton(event.currentTarget, () => api('staff.logout', {}), '退出中...');
        if (data.success) {
          await refreshAuthState();
          go('/login');
        }
        else showGlobalMessage(data);
      }
    },
    mounted() {
      this.load();
      this.timer = window.setInterval(() => !document.hidden && this.load(), 10000);
    },
    unmounted() {
      window.clearInterval(this.timer);
    },
    template: `
      <main class="ops-shell">
        <header class="ops-topbar">
          <a class="brand-mark" href="#/">飞扬大修</a>
          <div class="topbar-actions">
            <span>{{ staff.display_name }} · {{ roleLabel }}</span>
            <button class="button" type="button" @click="logout">退出</button>
          </div>
        </header>
        <section class="ops-hero">
          <div>
            <p class="eyebrow">工作台</p>
            <h1>现场流转</h1>
            <div class="ops-meta">{{ activityLine }}</div>
          </div>
          <div class="queue-snapshot">
            <div class="snapshot-item" v-for="item in queueItems" :key="item[0]">
              <span>{{ item[0] }}</span>
              <strong>{{ Number(item[1] || 0) }}</strong>
            </div>
          </div>
        </section>
        <section class="ops-layout">
          <section class="ops-panel">
            <div class="section-head">
              <h2>岗位流转</h2>
              <button class="button" type="button" @click="load">刷新</button>
            </div>
            <div class="flow-rail">
              <component
                :is="station.enabled ? 'a' : 'div'"
                v-for="station in stations"
                :key="station.key"
                class="flow-step"
                :class="{ disabled: !station.enabled }"
                :href="station.enabled ? station.href : null">
                <span class="step-no">{{ station.station }}</span>
                <span class="step-copy">
                  <strong>{{ station.title }}</strong>
                  <small>{{ station.desc }}</small>
                </span>
                <strong class="step-count">{{ Number(stats[station.metric] || 0) }}</strong>
                <span v-if="station.enabled" class="station-enter">进入岗位</span>
              </component>
            </div>
          </section>
          <aside class="ops-side">
            <section class="ops-panel compact-panel">
              <h2>当前队列</h2>
              <div class="task-list">
                <a class="task-row" v-for="row in taskRows" :href="row[2]" :key="row[0]">
                  <span>{{ row[0] }}</span>
                  <strong>{{ Number(row[1] || 0) }} 单</strong>
                </a>
              </div>
            </section>
            <section v-if="staff.role === 'admin'" class="ops-panel compact-panel">
              <h2>管理</h2>
              <a class="button primary full-button" href="#/admin/orders">进入管理后台</a>
            </section>
          </aside>
        </section>
      </main>
    `
  };

  const IntakePage = {
    data() {
      return { odd: '----', even: '----', position: '', isSubmitting: false, formVersion: 0, submissionToken: makeSubmissionToken('intake'), intakeClosed: null, evidenceOrder: null, evidenceFiles: null, evidenceBusy: false, evidenceResult: '',
        intakeShots: { A: null, B: null, C: null, D: null, POWER: null },
        intakeShotLabels: ['A面', 'B面', 'C面', 'D面', '开机正常画面'],
        intakeShotKeys: ['A', 'B', 'C', 'D', 'POWER'],
        draftAvailable: false, draftSavedAt: 0, draftSaving: false, draftRestoredKeys: [], draftTouched: false, envLabel: '', albumKey: '' };
    },
    computed: {
      draftSavedText() {
        if (!this.draftSavedAt) return '点击保存当前填写内容为草稿';
        const d = new Date(this.draftSavedAt);
        return '上次草稿：' + d.toLocaleString('zh-CN');
      }
    },
    methods: {
      async refreshNumbers() {
        // 锁定活动会关闭开单入口，接口返回 423；这里顺带把提示文案取回来
        const probe = await api('orders.next_number&position=1', null, 'GET');
        if (probe.status === 423) {
          this.intakeClosed = probe.message || '接机开单入口已关闭';
          this.odd = '----';
          this.even = '----';
          return;
        }
        this.intakeClosed = null;
        const [odd, even] = await Promise.all([
          loadNextNumber('1').catch(() => ''),
          loadNextNumber('4').catch(() => '')
        ]);
        this.odd = odd || '----';
        this.even = even || '----';
        if (this.$refs.orderNumber) {
          this.$refs.orderNumber.value = this.position === '1' ? odd : (this.position === '4' ? even : '');
        }
      },
      async selectPosition() {
        if (this.$refs.orderNumber) {
          this.$refs.orderNumber.value = this.position ? await loadNextNumber(this.position).catch(() => '') : '';
        }
      },
      async submit(event, addNext = false) {
        if (this.isSubmitting) return;
        if (this.intakeClosed) {
          showGlobalMessage({ success: false, message: this.intakeClosed });
          return;
        }
        if (!event.currentTarget.reportValidity()) return;
        if (!this.intakeShotsReady()) {
          showGlobalMessage({ success: false, message: '请先上传接机 5 张留证：' + this.intakeShotsMissing().join('、') });
          return;
        }
        const payload = formToPayload(event.currentTarget);
        payload.intake_token = this.submissionToken;
        this.isSubmitting = true;
        try {
          const result = await api('orders.create', payload);
          showGlobalMessage(result);
          if (!result.success) return;
          if (result.data && result.data.id) {
            this.evidenceOrder = { id: result.data.id, order_no: result.data.order_no || result.data.order_number || '' };
            this.evidenceFiles = null;
            this.evidenceResult = '';
            await nextTick();
            if (this.$refs.evidenceInput) this.$refs.evidenceInput.value = '';
            await this.uploadIntakeShots();
            this.clearIntakeShots();
            await this.clearDraft(false);
          }
          const keep = payload.position || '';
          this.position = addNext ? keep : '';
          this.submissionToken = makeSubmissionToken('intake');
          this.formVersion += 1;
          await nextTick();
          await Promise.all([
            this.refreshNumbers(),
            this.$refs.currentOrders?.load?.()
          ]);
          window.scrollTo({ top: 0, behavior: 'smooth' });
          if (addNext) {
            this.$refs.form?.querySelector('[name="customer_name"]')?.focus();
          } else {
            if (this.$refs.orderNumber) this.$refs.orderNumber.value = '';
          }
        } finally {
          this.isSubmitting = false;
        }
      },
      onIntakeShot(key, event) {
        const input = event && event.target;
        const f = input && input.files && input.files[0];
        if (!f) {
          if (input && input.hasAttribute && input.hasAttribute('capture')) {
            showGlobalMessage({ success: false, message: '拍摄后文件未自动填入，请点该格“相册选”选择刚拍的照片；已填内容仍保留在草稿里' });
          }
          return;
        }
        this.intakeShots[key] = f;
        this.draftRestoredKeys = this.draftRestoredKeys.filter((k) => k !== key);
        // 拍到文件立即进缓存，再回填表单状态；退出也不丢
        this.scheduleDraftSave();
      },
      openShotAlbum(idx) {
        this.albumKey = this.intakeShotKeys[idx];
        const el = this.$refs.shotAlbumInput;
        if (el) { el.value = ''; el.click(); }
      },
      onShotPicked(event) {
        const key = this.albumKey;
        this.albumKey = '';
        if (key) this.onIntakeShot(key, event);
      },
      intakeShotsReady() {
        return this.intakeShotKeys.every((k) => !!this.intakeShots[k]);
      },
      intakeShotsMissing() {
        return this.intakeShotKeys.filter((k) => !this.intakeShots[k]).map((k) => this.intakeShotLabels[this.intakeShotKeys.indexOf(k)]);
      },
      clearIntakeShots() {
        this.intakeShots = { A: null, B: null, C: null, D: null, POWER: null };
        this.intakeShotKeys.forEach((k) => { const el = this.$refs['shot_' + k]; if (el) el.value = ''; });
      },
      async uploadIntakeShots() {
        if (!this.evidenceOrder) return;
        this.evidenceBusy = true;
        try {
          const results = [];
          for (const k of this.intakeShotKeys) {
            const f = this.intakeShots[k];
            if (!f) continue;
            const r = await uploadEvidenceFiles(this.evidenceOrder.id, 'intake', [f], '接机强制留证-' + this.intakeShotLabels[this.intakeShotKeys.indexOf(k)]);
            results.push(...r);
          }
          this.evidenceResult = summarizeUploadResults(results, '接机留证(5张)');
          if (results.every((item) => item.ok)) this.evidenceOrder = null;
        } finally {
          this.evidenceBusy = false;
        }
      },
      async submitEvidence() {
        if (!this.evidenceOrder || this.evidenceBusy) return;
        const files = this.evidenceFiles;
        if (!files || !files.length) return;
        this.evidenceBusy = true;
        try {
          const results = await uploadEvidenceFiles(this.evidenceOrder.id, 'intake', files, '接机初始状态', { maxImages: 5 });
          this.evidenceResult = summarizeUploadResults(results, '接机留证');
          if (results.every((item) => item.ok)) this.evidenceOrder = null;
          this.evidenceFiles = null;
          await nextTick();
          if (this.$refs.evidenceInput) this.$refs.evidenceInput.value = '';
        } finally {
          this.evidenceBusy = false;
        }
      },
      scheduleDraftSave() {
        this.draftTouched = true;
        clearTimeout(this._draftTimer);
        this._draftTimer = setTimeout(() => { this.saveDraft(false); }, 400);
      },
      async saveDraft(showTip = true) {
        if (this.draftSaving) return;
        this.draftSaving = true;
        try {
          const shots = {};
          this.intakeShotKeys.forEach((k) => {
            const f = this.intakeShots[k];
            shots[k] = f ? { blob: f, name: f.name || (k + '.jpg'), type: f.type || 'image/jpeg' } : null;
          });
          const savedAt = Date.now();
          await writeIntakeDraft({
            savedAt,
            envId: intakeEnvId(),
            envLabel: this.envLabel,
            position: this.position || '',
            form: collectIntakeForm(this.$refs.form),
            shots
          });
          this.draftAvailable = true;
          this.draftSavedAt = savedAt;
          if (showTip) showGlobalMessage({ success: true, message: '草稿已保存到本机，下次进入可恢复' });
        } catch (err) {
          if (showTip) showGlobalMessage({ success: false, message: '草稿保存失败：' + ((err && err.message) || '未知错误') });
        } finally {
          this.draftSaving = false;
        }
      },
      async restoreDraft(showTip = true) {
        let draft = null;
        try { draft = await readIntakeDraft(); } catch (err) { draft = null; }
        if (!draft) {
          if (showTip) showGlobalMessage({ success: false, message: '没有可恢复的草稿' });
          return;
        }
        this.position = draft.position || '';
        await nextTick();
        applyIntakeForm(this.$refs.form, draft.form || {});
        const shots = {};
        const restored = [];
        this.intakeShotKeys.forEach((k) => {
          const item = draft.shots && draft.shots[k];
          if (item && item.blob) {
            shots[k] = new File([item.blob], item.name || (k + '.jpg'), { type: item.type || 'image/jpeg' });
            restored.push(k);
          } else {
            shots[k] = null;
          }
        });
        this.intakeShots = shots;
        this.draftRestoredKeys = restored;
        this.draftAvailable = true;
        this.draftSavedAt = Number(draft.savedAt || 0);
        if (showTip) showGlobalMessage({ success: true, message: '已恢复上次未提交的草稿' });
      },
      async clearDraftConfirm() {
        if (!this.draftAvailable) {
          showGlobalMessage({ success: true, message: '当前没有草稿' });
          return;
        }
        if (!window.confirm('确认清空草稿和缓存图片？清空后需要重新填写。')) return;
        await this.clearDraft(true);
      },
      async clearDraft(showTip = true) {
        clearTimeout(this._draftTimer);
        this.draftTouched = false;
        try { await removeIntakeDraft(); } catch (err) { /* 清不掉也不影响主流程 */ }
        this.draftAvailable = false;
        this.draftSavedAt = 0;
        this.draftRestoredKeys = [];
        if (showTip) showGlobalMessage({ success: true, message: '草稿与缓存图片已清空' });
      },
      async resetForm() {
        await this.clearDraft(false);
        this.position = '';
        this.submissionToken = makeSubmissionToken('intake');
        this.formVersion += 1;
        await nextTick();
        if (this.$refs.orderNumber) this.$refs.orderNumber.value = '';
        await this.refreshNumbers();
      }
    },
    mounted() {
      this.envLabel = intakeEnvId().replace('env-', '');
      this.refreshNumbers();
      this.restoreDraft(false);
    },
    unmounted() {
      // 卸载时不再写草稿：400ms 防抖已落盘，卸载期 $refs 可能失效反而覆盖成空表单。
      clearTimeout(this._draftTimer);
    },
    template: `
      <main class="shell">
        <Topbar label="订单录入" home="#/workbench"></Topbar>
        <section class="card">
          <h1>订单录入</h1>
          <div v-if="intakeClosed" class="notice danger intake-closed-banner">
            <strong>开单入口已关闭</strong>
            <p>{{ intakeClosed }}</p>
            <p class="muted">如需恢复开单，请在管理后台解锁当前活动。</p>
          </div>
          <div class="number-grid" aria-live="polite">
            <div class="number-panel number-panel-blue"><h2>1号位 (单号)</h2><p>负责录入：0001, 0003, 0005...</p><strong>{{ odd }}</strong></div>
            <div class="number-panel number-panel-green"><h2>4号位 (双号)</h2><p>负责录入：0002, 0004, 0006...</p><strong>{{ even }}</strong></div>
          </div>
          <form :key="formVersion" ref="form" class="form intake-form" :class="{ 'intake-form-locked': !!intakeClosed }" @input="scheduleDraftSave" @change="scheduleDraftSave" @submit.prevent="submit($event, false)">
            <div class="form-strip">
              <label>录入位置
                <select name="position" v-model="position" @change="selectPosition" required>
                  <option value="">请选择录入位置</option>
                  <option value="1">1号位 (单号)</option>
                  <option value="4">4号位 (双号)</option>
                </select>
              </label>
              <label>维修编号<input ref="orderNumber" type="text" name="order_number" readonly></label>
            </div>
            <div class="form-grid two">
              <section class="form-section">
                <h2>机主个人基本信息</h2>
                <label>姓名<input type="text" name="customer_name" autocomplete="name" required></label>
                <div class="field-group"><span>性别</span><div class="choice-row"><label><input type="radio" name="gender" value="男"> 男</label><label><input type="radio" name="gender" value="女"> 女</label></div></div>
                <label>手机号<input type="tel" name="customer_phone" autocomplete="tel" inputmode="numeric" required></label>
                <label>备用联系人手机号<input type="tel" name="backup_phone" autocomplete="tel" inputmode="numeric"></label>
                <label>就读学院<input type="text" name="college"></label>
                <label>居住宿舍<input type="text" name="dormitory"></label>
                <label>学号<input type="text" name="student_id"></label>
                <label>QQ号码<input type="text" name="customer_qq" inputmode="numeric"></label>
              </section>
              <section class="form-section">
                <h2>待修电脑基本信息</h2>
                <label>设备类型<select name="device_type" required><option value="">请选择设备类型</option><option>台式机</option><option>笔记本</option><option>一体机</option><option>其他</option></select></label>
                <label>品牌与型号<input type="text" name="device_model"></label>
                <label>开机密码<input type="text" name="login_password" autocomplete="off"></label>
                <label>外带附件<textarea name="accessories" rows="2" maxlength="200" placeholder="如：电源线、鼠标、键盘等"></textarea></label>
                <label>电脑已经存在的外观及硬件损坏与缺陷<textarea name="existing_damage" rows="2" maxlength="200"></textarea></label>
                <div class="field-group required-confirm"><span>设备保修状态</span>
                  <div class="choice-row">
                    <label class="check-line"><input type="radio" name="confirmed_out_of_warranty" value="1" required> 已过保</label>
                    <label class="check-line"><input type="radio" name="confirmed_out_of_warranty" value="0"> 仍在保修期内</label>
                  </div>
                </div>
              </section>
            </div>
            <section class="form-section">
              <h2>所需服务</h2>
              <div class="checkbox-grid">
                <label><input type="checkbox" name="service_type[]" value="硬件初级检修"> 硬件初级检修</label>
                <label><input type="checkbox" name="service_type[]" value="拆机清洁"> 拆机清洁</label>
                <label><input type="checkbox" name="service_type[]" value="数据恢复"> 数据恢复</label>
                <label><input type="checkbox" name="service_type[]" value="软件、驱动安装"> 软件、驱动安装</label>
                <label><input type="checkbox" name="service_type[]" value="病毒清除、系统修复"> 病毒清除、系统修复</label>
                <label><input type="checkbox" name="service_type[]" value="系统优化"> 系统优化</label>
              </div>
              <div class="form-grid two">
                <div class="field-group"><span>若维修进行中有必要是否可以采用系统重装</span><div class="choice-row"><label><input type="radio" name="allow_system_reinstall" value="是"> 是</label><label><input type="radio" name="allow_system_reinstall" value="否"> 否</label></div></div>
                <div class="field-group"><span>在进行系统重装操作时是否可以清空硬盘</span><div class="choice-row"><label><input type="radio" name="allow_disk_format" value="是"> 是</label><label><input type="radio" name="allow_disk_format" value="否"> 否</label></div></div>
              </div>
              <label>故障描述 <span class="required">*</span><textarea name="problem_description" rows="3" required maxlength="500" placeholder="请详细描述设备故障现象..."></textarea></label>
              <label>需要进行备份的重要数据<textarea name="important_data" rows="2" maxlength="200"></textarea></label>
              <label>对于故障或维修要求的补充描述<textarea name="repair_notes" rows="2" maxlength="200"></textarea></label>
            </section>
            <section class="form-section intake-evidence-required">
              <h2>接机强制留证（恰好 5 张，不多不少）</h2>
              <p class="muted">1/4 号位接机必须且仅上传：A/B/C/D 四个面 + 开机正常画面共 5 张，用于记录接机初始状态。未上传齐无法提交订单。</p>
              <div class="intake-shot-grid">
                <label v-for="(label, idx) in intakeShotLabels" :key="label" class="intake-shot">
                  <span>{{ label }}</span>
                  <button type="button" class="shot-album-btn" :disabled="evidenceBusy" @click="openShotAlbum(idx)">相册</button>
                  <em :class="intakeShots[intakeShotKeys[idx]] ? 'shot-ok' : 'shot-missing'">{{ intakeShots[intakeShotKeys[idx]] ? (draftRestoredKeys.includes(intakeShotKeys[idx]) ? '已恢复' : '已上传') : '待上传' }}</em>
                </label>
              </div>
              <input type="file" accept="image/*" ref="shotAlbumInput" class="shot-album-input" @change="onShotPicked($event)">
            </section>
            <label>备注<textarea name="notes" rows="2" maxlength="200" placeholder="其他需要说明的情况..."></textarea></label>
            <p class="evidence-clause">维修流程提示：本机维修过程将拍照留存，取机时可向工作人员索取查看。</p>
            <div class="form-actions">
              <button class="button" type="button" :disabled="isSubmitting" @click="resetForm">重置</button>
              <button ref="submitBtn" class="button primary" type="submit" :disabled="isSubmitting">{{ isSubmitting ? '提交中...' : '提交订单' }}</button>
              <button class="button success" type="button" :disabled="isSubmitting" @click="submit({ currentTarget: $refs.form, submitter: $event.currentTarget }, true)">{{ isSubmitting ? '提交中...' : '提交并添加下一个' }}</button>
              <span v-if="!intakeShotsReady()" class="shot-hint">接机留证还差 {{ intakeShotsMissing().join('、') }}</span>
            </div>
          </form>
        </section>
        <section v-if="evidenceOrder && evidenceResult" class="card evidence-card">
          <h2>接机留证 · {{ evidenceOrder.order_no }}</h2>
          <p class="evidence-result">{{ evidenceResult }}</p>
        </section>
        <CurrentOrdersPanel ref="currentOrders"></CurrentOrdersPanel>
        <span class="env-badge">环境 {{ envLabel }}</span>
        <div class="draft-fab">
          <button type="button" class="draft-fab-clear" :disabled="draftSaving" @click="clearDraftConfirm">清空</button>
          <button type="button" class="draft-fab-main" :disabled="draftSaving" :title="draftSavedText" @click="saveDraft(true)">
            <span class="draft-fab-text">{{ draftSaving ? '保存中' : '暂存' }}</span>
          </button>
        </div>
      </main>
    `
  };

  const QueueMixin = {
    methods: {
      serviceTypes,
      statusLabel,
      ownerLine,
      deviceLine,
      matches(order) {
        const q = (this.search || '').trim().toLowerCase();
        if (!q) return true;
        return [order.order_no, order.customer_name, order.customer_phone, order.customer_phone_mask, order.device_type, order.device_model, order.problem_description, order.technician_name].filter(Boolean).join(' ').toLowerCase().includes(q);
      }
    }
  };

  const CurrentOrdersPanel = {
    props: {
      title: { type: String, default: '当前大修全部订单' }
    },
    data() {
      return { orders: [], q: '', status: '', detail: null, loading: false };
    },
    computed: {
      filteredOrders() {
        const status = this.status || '';
        const q = (this.q || '').trim().toLowerCase();
        return this.orders.filter((order) => {
          if (status && order.status !== status) return false;
          if (!q) return true;
          return [
            order.order_no,
            order.customer_name,
            order.customer_phone,
            order.customer_phone_mask,
            order.backup_phone,
            order.customer_qq,
            order.college,
            order.dormitory,
            order.student_id,
            order.device_type,
            order.device_model,
            order.problem_description,
            order.repair_notes,
            order.technician_name
          ].filter(Boolean).join(' ').toLowerCase().includes(q);
        });
      },
      statusOptions() {
        return [
          ['waiting_assignment', '待技术员接机'],
          ['assigned', '已分配'],
          ['repairing', '维修中'],
          ['ready_for_pickup', '待通知'],
          ['notified', '待取机'],
          ['completed', '已完成'],
          ['cancelled', '已取消']
        ];
      }
    },
    methods: {
      statusLabel,
      serviceTypes,
      ownerLine,
      deviceLine,
      boolText,
      assignmentStatusLabel,
      repairResultLabel,
      smsStatusLabel,
      ownerFullLine(order) {
        return `${order.customer_name || ''} ${order.customer_phone || order.customer_phone_mask || ''}`.trim() || '未填机主';
      },
      activityLine(order) {
        return [order.activity_name, order.activity_date, order.activity_location].filter(Boolean).join(' · ') || '未填';
      },
      detailRows(order) {
        return [
          ['编号', order.order_no],
          ['状态', this.statusLabel(order.status)],
          ['活动', this.activityLine(order)],
          ['录入位置', order.station_no ? `${order.station_no}号位` : '未填'],
          ['机主', this.ownerFullLine(order)],
          ['备用电话', order.backup_phone || '未填'],
          ['QQ', order.customer_qq || '未填'],
          ['性别', order.gender || '未填'],
          ['学院', order.college || '未填'],
          ['宿舍', order.dormitory || '未填'],
          ['学号', order.student_id || '未填'],
          ['设备', this.deviceLine(order)],
          ['开机密码', order.boot_password || '未填'],
          ['外带附件', order.accessories || '未填'],
          ['外观及硬件损坏', order.existing_damage || '未填'],
          ['服务', this.serviceTypes(order.service_types).join('、') || '未指定'],
          ['保修状态', Number(order.confirmed_out_of_warranty) === 1 ? '已过保' : '保修期内'],
          ['允许重装系统', this.boolText(order.allow_reinstall)],
          ['允许清空硬盘', this.boolText(order.allow_format)],
          ['重要数据', order.important_data || '未填'],
          ['故障描述', order.problem_description || '未填'],
          ['维修要求', order.repair_notes || '未填'],
          ['备注', order.notes || '未填'],
          ['创建时间', order.created_at || ''],
          ['更新时间', order.updated_at || ''],
          ['完成时间', order.completed_at || '未完成'],
          ['取消时间', order.cancelled_at || '未取消']
        ];
      },
      async load() {
        if (this.loading) return;
        this.loading = true;
        try {
          const data = await api('orders.list&limit=500', null, 'GET');
          if (data.success) this.orders = data.data.orders || [];
          else showGlobalMessage(data);
        } finally {
          this.loading = false;
        }
      },
      evidenceNodeLabel(node) {
        return evidenceNodeLabel(node);
      },
      evidenceGalleryUrl(id) {
        return evidenceGalleryUrl(id);
      },
      async openDetail(order) {
        const data = await api(`orders.detail&id=${Number(order.id)}`, null, 'GET');
        if (data.success) this.detail = data.data;
        else showGlobalMessage(data);
      }
    },
    mounted() {
      this.load();
      this.timer = window.setInterval(() => !document.hidden && this.load(), 6000);
    },
    unmounted() {
      window.clearInterval(this.timer);
    },
    template: `
      <section class="ops-panel current-orders-panel">
        <div class="section-head">
          <div><p class="eyebrow">当前大修</p><h2>{{ title }}</h2></div>
          <span class="muted">{{ filteredOrders.length }}/{{ orders.length }} 单</span>
        </div>
        <form class="toolbar current-orders-toolbar" @submit.prevent="load">
          <input v-model="q" type="search" placeholder="搜索编号、姓名、手机号、设备、故障、技术员">
          <select v-model="status">
            <option value="">全部状态</option>
            <option v-for="item in statusOptions" :key="item[0]" :value="item[0]">{{ item[1] }}</option>
          </select>
          <button class="button" type="submit" :disabled="loading">{{ loading ? '刷新中...' : '刷新' }}</button>
        </form>
        <div class="admin-table current-orders-table">
          <div class="table-head"><span>编号</span><span>状态</span><span>机主</span><span>设备</span><span>技术员</span><span>操作</span></div>
          <article v-for="order in filteredOrders" :key="order.id" class="table-row">
            <strong>{{ order.order_no }}</strong>
            <span class="status-pill">{{ statusLabel(order.status) }}</span>
            <span>{{ ownerLine(order) }}</span>
            <span>{{ deviceLine(order) }}</span>
            <span>{{ order.technician_name || '未分配' }}</span>
            <span class="table-actions"><button class="button" type="button" @click="openDetail(order)">详情</button></span>
          </article>
          <div v-if="!filteredOrders.length" class="empty">暂无订单</div>
        </div>
        <div v-if="detail" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="detail = null"></div>
          <section class="modal-panel modal-panel-wide">
            <div class="section-head"><h1>订单 {{ detail.order.order_no }}</h1><button class="button" type="button" @click="detail = null">关闭</button></div>
            <div class="detail-body">
              <section class="detail-block"><h2>订单信息</h2><div class="detail-grid"><div class="field-row" v-for="row in detailRows(detail.order)" :key="row[0]"><span>{{ row[0] }}</span><strong>{{ row[1] }}</strong></div></div></section>
              <section class="detail-block"><h2>技术员分配</h2><div class="record-list"><article v-for="row in detail.assignments" :key="row.id" class="record-item"><strong>{{ row.technician_name }}</strong><span>{{ assignmentStatusLabel(row.status) }} · {{ row.assigned_at }}</span><p>{{ row.notes || '' }}</p></article><div v-if="!detail.assignments.length" class="empty">暂无记录</div></div></section>
              <section class="detail-block"><h2>维修记录</h2><div class="record-list"><article v-for="row in detail.repair_records" :key="row.id" class="record-item"><strong>{{ row.technician_name }}</strong><span>{{ repairResultLabel(row.result) }} · {{ row.submitted_at }}</span><p>诊断：{{ row.diagnosis }}</p><p>方案：{{ row.solution }}</p><p>{{ row.notes || '' }}</p><img v-if="row.technician_signature" class="signature-preview" :src="row.technician_signature" alt="技术员签字"></article><div v-if="!detail.repair_records.length" class="empty">暂无记录</div></div></section>
              <section class="detail-block"><h2>取机记录</h2><div class="record-list"><article v-for="row in detail.pickup_records" :key="row.id" class="record-item"><strong>{{ row.pickup_time }}</strong><span>{{ row.handler_name || '系统/旧系统' }}</span><p>{{ row.notes || '' }}</p><img v-if="row.customer_signature" class="signature-preview" :src="row.customer_signature" alt="机主签字"></article><div v-if="!detail.pickup_records.length" class="empty">暂无记录</div></div></section>
              <section class="detail-block"><h2>留证记录</h2>
                <div class="evidence-gallery">
                  <a v-for="row in detail.evidence" :key="row.id" class="evidence-item" :href="evidenceGalleryUrl(row.id)" target="_blank" rel="noopener">
                    <img v-if="row.media_type === 'image'" :src="evidenceGalleryUrl(row.id)" :alt="evidenceNodeLabel(row.node)" loading="lazy">
                    <span v-else class="evidence-video-tag">{{ evidenceNodeLabel(row.node) }} · 视频</span>
                    <span class="evidence-item-label">{{ evidenceNodeLabel(row.node) }} · {{ row.created_at }}</span>
                  </a>
                  <div v-if="!detail.evidence || !detail.evidence.length" class="empty">暂无留证</div>
                </div>
              </section>
              <section class="detail-block"><h2>短信记录</h2><div class="record-list"><article v-for="row in detail.sms_logs" :key="row.id" class="record-item"><strong>{{ smsStatusLabel(row.status) }}</strong><span>{{ row.sent_at || row.created_at }}</span><p>{{ row.phone_mask }} · {{ row.content }}</p></article><div v-if="!detail.sms_logs.length" class="empty">暂无记录</div></div></section>
            </div>
          </section>
        </div>
      </section>
    `
  };

  const DispatchPage = {
    mixins: [QueueMixin],
    data() {
      return { orders: [], technicians: [], search: '', activeStatus: 'waiting_assignment', claim: null, assignOrder: null, techSearch: '', assigningTechId: null, evidenceOrder: null, evidenceInputFiles: null, evidenceBusy: false, evidenceResult: '', newOrderFlash: false };
    },
    computed: {
      statusTabs() {
        return [
          { key: 'waiting_assignment', label: '待分配' },
          { key: 'assigned', label: '待维修' },
          { key: 'repairing', label: '维修中' }
        ];
      },
      statusCounts() {
        return this.orders.reduce((counts, order) => {
          counts[order.status] = (counts[order.status] || 0) + 1;
          return counts;
        }, {});
      },
      activeTab() {
        return this.statusTabs.find((tab) => tab.key === this.activeStatus) || this.statusTabs[0];
      },
      activeStatusTotal() {
        return Number(this.statusCounts[this.activeStatus] || 0);
      },
      activeStatusOrders() {
        return this.orders.filter((order) => order.status === this.activeStatus);
      },
      filtered() {
        return this.activeStatusOrders.filter(this.matches);
      },
      activeTechnicianCount() {
        return this.technicians.filter((tech) => tech.status === 'active').length;
      },
      filteredTechnicians() {
        const q = (this.techSearch || '').trim().toLowerCase();
        const list = this.technicians.filter((tech) => tech.status === 'active');
        if (!q) return list;
        return list.filter((tech) => [tech.display_name, tech.phone, tech.campus].filter(Boolean).join(' ').toLowerCase().includes(q));
      }
    },
    methods: {
      async load() {
        const statuses = this.statusTabs.map((tab) => tab.key);
        const [techResult, ...orderResults] = await Promise.all([
          api('technicians.list', null, 'GET'),
          ...statuses.map((status) => api(`orders.list&status=${encodeURIComponent(status)}&limit=500`, null, 'GET'))
        ]);
        const failed = orderResults.find((item) => !item.success);
        if (failed) {
          showGlobalMessage(failed);
          return;
        }
        this.technicians = techResult.success ? (techResult.data.technicians || []) : [];
        this.orders = orderResults.flatMap((item) => item.data.orders || []);
        flashOnNew(this, this.orders.map((o) => o.id), 'newOrderFlash', 5000);
      },
      countBadge(order, node) {
        const count = evidenceCountOf(order, node);
        return count > 0 ? ` ·已存${count}` : '';
      },
      openEvidence(order) {
        this.evidenceOrder = order;
        this.evidenceInputFiles = null;
        this.evidenceResult = '';
        nextTick(() => { if (this.$refs.evidenceModalInput) this.$refs.evidenceModalInput.value = ''; });
      },
      async submitEvidence() {
        if (!this.evidenceOrder || this.evidenceBusy) return;
        const files = this.evidenceInputFiles;
        if (!files || !files.length) return;
        this.evidenceBusy = true;
        try {
          const results = await uploadEvidenceFiles(this.evidenceOrder.id, 'dispatch', files, '派单前核验', { maxImages: 4 });
          this.evidenceResult = summarizeUploadResults(results, '派单留证');
          this.evidenceInputFiles = null;
          await nextTick();
          if (this.$refs.evidenceModalInput) this.$refs.evidenceModalInput.value = '';
          if (results.every((item) => item.ok)) {
            this.evidenceOrder = null;
            this.load();
          }
        } finally {
          this.evidenceBusy = false;
        }
      },
      async openAssign(order) {
        this.assignOrder = order;
        this.techSearch = '';
        await nextTick();
        this.$refs.techSearchInput?.focus();
      },
      closeAssign() {
        this.assignOrder = null;
        this.techSearch = '';
        this.assigningTechId = null;
      },
      isCurrentTech(tech) {
        return this.assignOrder?.technician_id && String(this.assignOrder.technician_id) === String(tech.id);
      },
      async assignToTech(tech) {
        if (!this.assignOrder || this.assigningTechId) return;
        this.assigningTechId = tech.id;
        try {
          const data = await api('orders.assign', { order_id: this.assignOrder.id, technician_id: tech.id });
          showGlobalMessage(data);
          if (data.success) {
            this.closeAssign();
            this.load();
          }
        } finally {
          this.assigningTechId = null;
        }
      },
      async qr(order, event) {
        const data = await runWithButton(event.currentTarget, () => api('orders.claim_link', { order_id: order.id }), '生成中...');
        if (!data.success) {
          showGlobalMessage(data);
          return;
        }
        this.claim = data.data;
        await nextTick();
        const target = this.$refs.claimQr;
        target.innerHTML = '';
        new QRCode(target, { text: data.data.url, width: 220, height: 220, colorDark: '#172033', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
        this.load();
      },
      async copyClaimUrl() {
        const url = this.claim && this.claim.url ? this.claim.url : '';
        if (!url) return;
        try {
          await navigator.clipboard.writeText(url);
          showGlobalMessage({ success: true, message: '领取码链接已复制' });
        } catch (err) {
          showGlobalMessage({ success: false, message: '复制失败，请手动选中上方输入框复制' });
        }
      }
    },
    mounted() {
      this.load();
      this.timer = window.setInterval(() => !document.hidden && this.load(), 6000);
    },
    unmounted() {
      window.clearInterval(this.timer);
    },
    template: `
      <main class="ops-shell">
        <header class="ops-topbar"><a class="brand-mark" href="#/workbench">飞扬大修</a><span>6 号位领取机器</span></header>
        <p class="notice danger dispatch-damage-notice" :class="{ 'new-order-flash': newOrderFlash }">⚠ 外观检查提醒：领取机器时如发现外观明显损坏（划痕、磕碰、屏幕破损、掉漆等），请务必先拍照留证再派单，避免后续责任纠纷。本环节拍照为提醒项、非强制。</p>
        <section class="ops-panel">
          <div class="queue-head"><div><p class="eyebrow">6 号位</p><h1>{{ activeTab.label }}</h1></div><div class="queue-counter"><strong>{{ filtered.length }}</strong><span>{{ filtered.length }}/{{ activeStatusTotal }} 单</span></div></div>
          <nav class="status-tabs" aria-label="订单状态">
            <button v-for="tab in statusTabs" :key="tab.key" class="status-tab" :class="{active: activeStatus === tab.key}" type="button" @click="activeStatus = tab.key">
              <span>{{ tab.label }}</span><strong>{{ Number(statusCounts[tab.key] || 0) }}</strong>
            </button>
          </nav>
          <div class="queue-toolbar"><input v-model="search" type="search" placeholder="搜索编号、姓名、设备、故障"><button class="button" type="button" @click="load">刷新</button></div>
          <div class="order-board">
            <article class="queue-card" v-for="order in filtered" :key="order.id">
              <div class="queue-card-main">
                <div class="order-heading"><strong>{{ order.order_no }}</strong><span class="status-pill">{{ statusLabel(order.status) }}</span></div>
                <div class="queue-meta"><span>{{ ownerLine(order) }}</span><span>{{ deviceLine(order) }}</span><span>{{ order.created_at }}</span></div>
                <div class="tag-row"><span class="tag" v-for="tag in serviceTypes(order.service_types)" :key="tag">{{ tag }}</span><span v-if="!serviceTypes(order.service_types).length" class="tag muted-tag">未选服务</span></div>
                <p class="queue-problem">{{ order.problem_description || '未填故障描述' }}</p>
              </div>
              <div class="queue-actions">
                <div v-if="order.technician_name" class="assigned-tech">当前：{{ order.technician_name }}</div>
                <button class="button primary" type="button" @click="openAssign(order)">{{ order.status === 'waiting_assignment' ? '分配技术员' : '转单' }}</button>
                <button v-if="order.status === 'waiting_assignment'" class="button" type="button" @click="openEvidence(order)">派单留证{{ countBadge(order, 'dispatch') }}</button>
                <button v-if="order.status === 'waiting_assignment'" class="button" type="button" @click="qr(order, $event)">二维码</button>
              </div>
            </article>
            <div v-if="!filtered.length" class="empty">暂无{{ activeTab.label }}订单</div>
          </div>
        </section>
        <CurrentOrdersPanel></CurrentOrdersPanel>
        <div v-if="evidenceOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="evidenceOrder = null"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>派单留证 · {{ evidenceOrder.order_no }}</h1><button class="button" type="button" @click="evidenceOrder = null">关闭</button></div>
            <p class="notice danger">⚠ 若发现外观明显损坏，请务必拍下损坏部位留存！这是后续责任判定的关键证据。</p>
            <p class="muted">每次上传图片少于 5 张（最多 4 张）；建议拍摄 A/B/C/D 四个面（可分多次上传）；发现外观问题请重点拍摄损坏处，需要时一并拍开机画面。仅图片。</p>
            <input ref="evidenceModalInput" type="file" accept="image/*" multiple @change="evidenceInputFiles = $event.target.files">
            <div class="form-actions"><button class="button primary" type="button" :disabled="evidenceBusy || !evidenceInputFiles || !evidenceInputFiles.length" @click="submitEvidence">{{ evidenceBusy ? '上传中...' : '上传派单留证' }}</button></div>
            <p v-if="evidenceResult" class="evidence-result">{{ evidenceResult }}</p>
          </section>
        </div>
        <div v-if="claim" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="claim = null"></div>
          <section class="modal-panel"><div class="section-head"><h1>扫码领取</h1><button class="button" type="button" @click="claim = null">关闭</button></div><div ref="claimQr" class="qr-box"></div><input :value="claim.url" readonly><div class="form-actions"><button class="button" type="button" @click="copyClaimUrl">复制领取码链接</button></div><p class="muted">技术员可用微信扫一扫，或在技术员页点「扫二维码领取工单」；摄像头不可用时粘贴此链接。</p></section>
        </div>
        <div v-if="assignOrder" class="modal" aria-hidden="false" @keydown.esc="closeAssign">
          <div class="modal-backdrop" @click="closeAssign"></div>
          <section class="modal-panel modal-panel-tech">
            <div class="section-head">
              <div><p class="eyebrow">{{ assignOrder.order_no }}</p><h1>{{ assignOrder.status === 'waiting_assignment' ? '分配技术员' : '转单给技术员' }}</h1></div>
              <button class="button" type="button" @click="closeAssign">关闭</button>
            </div>
            <div class="tech-picker-summary">
              <strong>{{ deviceLine(assignOrder) }}</strong>
              <span>{{ ownerLine(assignOrder) }}</span>
              <span v-if="assignOrder.technician_name">当前：{{ assignOrder.technician_name }}</span>
            </div>
            <input ref="techSearchInput" v-model="techSearch" class="tech-picker-search" type="search" placeholder="搜索姓名、手机号、校区">
            <div class="tech-picker-count">匹配 {{ filteredTechnicians.length }} / {{ activeTechnicianCount }} 位技术员</div>
            <div class="tech-picker-list">
              <button v-for="tech in filteredTechnicians" :key="tech.id" class="tech-picker-item" :class="{active: isCurrentTech(tech)}" type="button" :disabled="!!assigningTechId" @click="assignToTech(tech)">
                <span class="tech-picker-main"><strong>{{ tech.display_name }}</strong><span>{{ tech.phone || '未填手机号' }}</span></span>
                <span class="tech-picker-meta"><span>{{ tech.campus || '未填校区' }}</span><span>{{ Number(tech.active_orders || 0) }} 单进行中</span><span v-if="isCurrentTech(tech)">当前技术员</span></span>
                <span class="tech-picker-action">{{ assigningTechId === tech.id ? (assignOrder.status === 'waiting_assignment' ? '分配中' : '转单中') : '选择' }}</span>
              </button>
              <div v-if="!filteredTechnicians.length" class="empty">没有匹配的技术员</div>
            </div>
          </section>
        </div>
      </main>
    `
  };

  const ServicePage = {
    mixins: [QueueMixin],
    data() {
      return { orders: [], search: '', activeStatus: 'repairing', completeOrder: null, pickupOrder: null, sms: null, pickupConfirmOrder: null, evidenceOrder: null, evidenceInputFiles: null, evidenceBusy: false, evidenceResult: '', pickupEvidenceFiles: null, pickupEvidenceBusy: false, pickupEvidenceResult: '', newOrderFlash: false };
    },
    computed: {
      statusTabs() {
        return [
          { key: 'repairing', label: '维修中' },
          { key: 'ready_for_pickup', label: '待通知' },
          { key: 'notified', label: '待取机' }
        ];
      },
      statusCounts() {
        return this.orders.reduce((counts, order) => {
          counts[order.status] = (counts[order.status] || 0) + 1;
          return counts;
        }, {});
      },
      activeTab() {
        return this.statusTabs.find((tab) => tab.key === this.activeStatus) || this.statusTabs[0];
      },
      activeStatusTotal() {
        return Number(this.statusCounts[this.activeStatus] || 0);
      },
      activeStatusOrders() {
        return this.orders.filter((order) => order.status === this.activeStatus);
      },
      filtered() {
        return this.activeStatusOrders.filter(this.matches);
      }
    },
    methods: {
      async load() {
        const statuses = this.statusTabs.map((tab) => tab.key);
        const results = await Promise.all(statuses.map((status) => api(`orders.list&status=${encodeURIComponent(status)}&limit=500`, null, 'GET')));
        const failed = results.find((item) => !item.success);
        if (failed) {
          showGlobalMessage(failed);
          return;
        }
        this.orders = results.flatMap((item) => item.data.orders || []);
        flashOnNew(this, this.orders.map((o) => o.id), 'newOrderFlash', 5000);
      },
      openComplete(order) {
        this.completeOrder = order;
        nextTick(() => bindSignaturePads(this.$refs.completeModal));
      },
      countBadge(order, node) {
        const count = evidenceCountOf(order, node);
        return count > 0 ? ` ·已存${count}` : '';
      },
      openEvidence(order) {
        this.evidenceOrder = order;
        this.evidenceInputFiles = null;
        this.evidenceResult = '';
        nextTick(() => { if (this.$refs.evidenceModalInput) this.$refs.evidenceModalInput.value = ''; });
      },
      async submitEvidence() {
        if (!this.evidenceOrder || this.evidenceBusy) return;
        const files = this.evidenceInputFiles;
        if (!files || !files.length) return;
        this.evidenceBusy = true;
        try {
          const results = await uploadEvidenceFiles(this.evidenceOrder.id, 'receive', files, '5号位收机状态', { maxImages: 4 });
          this.evidenceResult = summarizeUploadResults(results, '收机留证');
          this.evidenceInputFiles = null;
          await nextTick();
          if (this.$refs.evidenceModalInput) this.$refs.evidenceModalInput.value = '';
          if (results.every((item) => item.ok)) {
            this.evidenceOrder = null;
            this.load();
          }
        } finally {
          this.evidenceBusy = false;
        }
      },
      async uploadPickupEvidence() {
        if (!this.pickupOrder || this.pickupEvidenceBusy) return;
        const files = this.pickupEvidenceFiles;
        if (!files || !files.length) return;
        this.pickupEvidenceBusy = true;
        try {
          const results = await uploadEvidenceFiles(this.pickupOrder.id, 'return', files, '机主取机状态', { maxImages: 4 });
          this.pickupEvidenceResult = summarizeUploadResults(results, '取机留证');
          this.pickupEvidenceFiles = null;
          await nextTick();
          if (this.$refs.pickupEvidenceInput) this.$refs.pickupEvidenceInput.value = '';
        } finally {
          this.pickupEvidenceBusy = false;
        }
      },
      openPickup(order) {
        this.pickupConfirmOrder = order;
        this.pickupEvidenceFiles = null;
        this.pickupEvidenceResult = '';
      },
      confirmPickupNotice() {
        if (!this.pickupConfirmOrder) return;
        this.pickupOrder = this.pickupConfirmOrder;
        this.pickupConfirmOrder = null;
        nextTick(() => bindSignaturePads(this.$refs.pickupModal));
      },
      async submitComplete(event) {
        if (!signatureReady(event.currentTarget, 'technician_signature', '技术员签字')) return;
        const data = await runWithButton(event.submitter, () => api('orders.staff_complete_repair', formToPayload(event.currentTarget)), '登记中...');
        showGlobalMessage(data);
        if (data.success) {
          this.completeOrder = null;
          this.load();
        }
      },
      async submitPickup(event) {
        if (!signatureReady(event.currentTarget, 'customer_signature', '机主签字')) return;
        const data = await runWithButton(event.submitter, () => api('orders.pickup', formToPayload(event.currentTarget)), '确认中...');
        showGlobalMessage(data);
        if (data.success) {
          this.pickupOrder = null;
          this.load();
        }
      },
      async showSms(order, event) {
        const data = await runWithButton(event.currentTarget, () => api('orders.sms_notice', { order_id: order.id }), '生成中...');
        if (!data.success) {
          showGlobalMessage(data);
          return;
        }
        this.sms = data.data;
        await nextTick();
        const target = this.$refs.smsQr;
        target.innerHTML = '';
        new QRCode(target, { text: data.data.url, width: 220, height: 220, colorDark: '#172033', colorLight: '#ffffff', correctLevel: QRCode.CorrectLevel.M });
      },
      async confirmSms(event) {
        if (!this.sms?.order_id) return;
        const data = await runWithButton(event.currentTarget, () => api('orders.sms_confirm', { order_id: this.sms.order_id }), '确认中...');
        showGlobalMessage(data);
        if (data.success) {
          this.sms = null;
          this.activeStatus = 'notified';
          this.load();
        }
      }
    },
    mounted() {
      this.load();
      this.timer = window.setInterval(() => !document.hidden && this.load(), 6000);
    },
    unmounted() {
      window.clearInterval(this.timer);
    },
    template: `
      <main class="ops-shell">
        <header class="ops-topbar"><a class="brand-mark" href="#/workbench">飞扬大修</a><span>5 号位送还与取机</span></header>
        <p class="notice danger service-workflow-notice" :class="{ 'new-order-flash': newOrderFlash }">⚠ 5号位须知：①接到修好的机器先给机主发短信通知（避免遗忘），并检查整体有无划痕损伤，发现后拍照留存；②交机给机主时务必提醒机主确认责任归属。</p>
        <section class="ops-panel">
          <div class="queue-head"><div><p class="eyebrow">5 号位</p><h1>{{ activeTab.label }}</h1></div><div class="queue-counter"><strong>{{ filtered.length }}</strong><span>{{ filtered.length }}/{{ activeStatusTotal }} 单</span></div></div>
          <nav class="status-tabs" aria-label="订单状态">
            <button v-for="tab in statusTabs" :key="tab.key" class="status-tab" :class="{active: activeStatus === tab.key}" type="button" @click="activeStatus = tab.key">
              <span>{{ tab.label }}</span><strong>{{ Number(statusCounts[tab.key] || 0) }}</strong>
            </button>
          </nav>
          <div class="queue-toolbar"><input v-model="search" type="search" placeholder="搜索编号、姓名、设备、技术员"><button class="button" type="button" @click="load">刷新</button></div>
          <div class="order-board">
            <article class="queue-card" v-for="order in filtered" :key="order.id">
              <div class="queue-card-main">
                <div class="order-heading"><strong>{{ order.order_no }}</strong><span class="status-pill">{{ statusLabel(order.status) }}</span><span v-if="order.status === 'ready_for_pickup' && !order.sms_sent" class="status-pill sms-unsent-pill">未通知</span><span v-else-if="order.status === 'notified'" class="status-pill sms-sent-pill">已通知</span></div>
                <div class="queue-meta"><span>{{ ownerLine(order) }}</span><span>{{ deviceLine(order) }}</span><span>{{ order.created_at }}</span></div>
                <div class="tag-row"><span class="tag" v-for="tag in serviceTypes(order.service_types)" :key="tag">{{ tag }}</span><span v-if="!serviceTypes(order.service_types).length" class="tag muted-tag">未选服务</span></div>
                <p class="queue-problem">{{ order.problem_description || '未填故障描述' }}</p>
              </div>
              <div class="queue-actions">
                <div class="assigned-tech">技术员：{{ order.technician_name || '未分配' }}</div>
                <template v-if="order.status === 'ready_for_pickup'">
                  <button class="button" type="button" @click="openEvidence(order)">收机留证{{ countBadge(order, 'receive') }}</button>
                  <button class="button" type="button" @click="showSms(order, $event)">短信通知</button>
                  <button class="button primary" type="button" @click="openPickup(order)">确认取机</button>
                </template>
                <template v-else-if="order.status === 'notified'">
                  <button class="button" type="button" @click="openEvidence(order)">收机留证{{ countBadge(order, 'receive') }}</button>
                  <button class="button primary" type="button" @click="openPickup(order)">确认取机</button>
                </template>
                <button v-else class="button primary" type="button" @click="openComplete(order)">登记修完</button>
              </div>
            </article>
            <div v-if="!filtered.length" class="empty">暂无{{ activeTab.label }}订单</div>
          </div>
        </section>
        <CurrentOrdersPanel></CurrentOrdersPanel>
        <div v-if="completeOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="completeOrder = null"></div>
          <section ref="completeModal" class="modal-panel modal-panel-wide">
            <div class="section-head"><h1>登记修完</h1><button class="button" type="button" @click="completeOrder = null">关闭</button></div>
            <form class="form" @submit.prevent="submitComplete">
              <input type="hidden" name="order_id" :value="completeOrder.id">
              <div class="form-grid two"><label>故障诊断<textarea name="diagnosis" rows="3" required></textarea></label><label>解决方案<textarea name="solution" rows="3" required></textarea></label></div>
              <label>维修结果<select name="result"><option value="fixed">已修复</option><option value="partially_fixed">部分修复</option><option value="unfixed">未修复</option><option value="needs_followup">需后续处理</option></select></label>
              <label>备注<textarea name="notes" rows="2"></textarea></label>
              <div class="signature-pad" data-signature-pad><div class="signature-head"><strong>技术员签字</strong><button class="button" type="button" data-signature-clear>清除</button></div><canvas></canvas><input type="hidden" name="technician_signature"></div>
              <div class="form-actions"><button class="button primary" type="submit">确认修完</button></div>
            </form>
          </section>
        </div>
        <div v-if="pickupConfirmOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="pickupConfirmOrder = null"></div>
          <section class="modal-panel pickup-confirm-panel">
            <div class="section-head"><h1>取机前确认</h1><button class="button" type="button" @click="pickupConfirmOrder = null">关闭</button></div>
            <p v-if="!pickupConfirmOrder.sms_sent" class="notice warn sms-missing-notice">
              ⚠ 这单<strong>还没有发过取机通知</strong>（当前状态：{{ statusLabel(pickupConfirmOrder.status) }}）。
              如果机主已在现场、已口头通知，可以直接继续；否则请先返回并点「短信通知」。
              <strong>提醒不拦截，继续取机会留下"未通知"的记录。</strong>
            </p>
            <p v-else class="notice ok sms-sent-notice">
              ✓ 已发过取机通知：{{ pickupConfirmOrder.sms_last_sent_at }}（共 {{ pickupConfirmOrder.sms_sent_count }} 次）。
            </p>
            <p class="notice danger">⚠ 交机时请当面提醒机主确认责任归属：离柜后出现的损坏由机主自行负责。请机主签字确认。</p>
            <div class="pickup-confirm-warning">
              <p>请确保电脑无维修造成的损坏，并确认<strong>飞扬俱乐部及相关技术员不承担任何后续问题相关责任</strong>。</p>
              <p class="muted">确认后才能进入机主签字环节。</p>
            </div>
            <div class="form-actions">
              <button class="button" type="button" @click="pickupConfirmOrder = null">取消</button>
              <button class="button danger" type="button" @click="confirmPickupNotice">我已确认，进入签字</button>
            </div>
          </section>
        </div>
        <div v-if="pickupOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="pickupOrder = null"></div>
          <section ref="pickupModal" class="modal-panel modal-panel-wide">
            <div class="section-head"><h1>确认取机</h1><button class="button" type="button" @click="pickupOrder = null">关闭</button></div>
            <form class="form" @submit.prevent="submitPickup">
              <input type="hidden" name="order_id" :value="pickupOrder.id">
              <label>备注<textarea name="notes" rows="2"></textarea></label>
              <div class="evidence-block">
                <strong>交机确认：请提醒机主确认责任归属</strong>
              <p class="notice danger">⚠ 机主取机签字前，请当面说明：机器离柜后产生的损坏由机主自行负责，确认无误再签字。</p>
              <strong>取机留证拍照（非强制补充证据）</strong>
                <input ref="pickupEvidenceInput" type="file" accept="image/*" multiple @change="pickupEvidenceFiles = $event.target.files">
                <button class="button" type="button" :disabled="pickupEvidenceBusy || !pickupEvidenceFiles || !pickupEvidenceFiles.length" @click="uploadPickupEvidence">{{ pickupEvidenceBusy ? '上传中...' : '上传取机留证' }}</button>
                <p v-if="pickupEvidenceResult" class="evidence-result">{{ pickupEvidenceResult }}</p>
              </div>
              <div class="signature-pad" data-signature-pad><div class="signature-head"><strong>机主取机签字</strong><button class="button" type="button" data-signature-clear>清除</button></div><canvas></canvas><input type="hidden" name="customer_signature"></div>
              <div class="form-actions"><button class="button primary" type="submit">完成取机</button></div>
            </form>
          </section>
        </div>
        <div v-if="evidenceOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="evidenceOrder = null"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>收机留证 · {{ evidenceOrder.order_no }}</h1><button class="button" type="button" @click="evidenceOrder = null">关闭</button></div>
            <p class="notice danger">⚠ 请先给机主发送短信通知，再检查整机有无划痕损伤；发现明显损伤务必拍照留存，避免纠纷。</p>
            <p class="muted">收机留证：拍摄当前机器状态，仅图片（单次最多 4 张）。</p>
            <input ref="evidenceModalInput" type="file" accept="image/*" multiple @change="evidenceInputFiles = $event.target.files">
            <div class="form-actions"><button class="button primary" type="button" :disabled="evidenceBusy || !evidenceInputFiles || !evidenceInputFiles.length" @click="submitEvidence">{{ evidenceBusy ? '上传中...' : '上传收机留证' }}</button></div>
            <p v-if="evidenceResult" class="evidence-result">{{ evidenceResult }}</p>
          </section>
        </div>
        <div v-if="sms" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="sms = null"></div>
          <section class="modal-panel"><div class="section-head"><h1>短信通知</h1><button class="button" type="button" @click="sms = null">关闭</button></div><div ref="smsQr" class="qr-box"></div><p class="sms-content">{{ sms.content }}</p><input :value="sms.url" readonly><div class="form-actions"><button class="button primary" type="button" @click="confirmSms($event)">确认已发送</button></div></section>
        </div>
      </main>
    `
  };

  const TechPage = {
    props: ['technician', 'wechat', 'error', 'claim', 'techNext'],
    data() {
      return {
        orders: [],
        pool: [],
        detailOrder: null,
        reloginPending: false,
        draftCleanup: null,
        restoredDraftOrderId: null,
        keepAliveBusy: false,
        lastKeepAliveAt: 0,
        scannerOpen: false,
        scanError: '',
        manualClaim: '',
        scanBusy: false,
        scanStream: null,
        scanFrame: null,
        techPreFiles: null,
        techPreResult: '',
        techDoneFiles: null,
        techDoneImgs: null,
        techDoneVid: null,
        evidenceBusy: false,
        evidenceResult: '',
        pendingStartOrder: null,
        newOrderFlash: false
      };
    },
    computed: {
      activeOrders() {
        return this.orders.filter((order) => ['assigned', 'repairing'].includes(order.status));
      },
      historyOrders() {
        return this.orders.filter((order) => !['assigned', 'repairing'].includes(order.status));
      }
    },
    methods: {
      serviceTypes,
      statusLabel,
      ownerLine,
      deviceLine,
      techOwnerLine(order) {
        return `${order.customer_name || ''} ${order.customer_phone || order.customer_phone_mask || ''}`.trim() || '未填机主';
      },
      boolText(value) {
        if (value === null || value === undefined || value === '') return '未指定';
        return Number(value) === 1 ? '是' : '否';
      },
      openOrder(order) {
        this.detailOrder = order;
        nextTick(() => {
          bindSignaturePads(this.$refs.techRepairModal);
          this.setupRepairDraft();
        });
      },
      closeOrder() {
        this.teardownDraftAutosave();
        this.detailOrder = null;
      },
      syncDetailOrder() {
        if (!this.detailOrder) return;
        const fresh = this.orders.find((order) => String(order.id) === String(this.detailOrder.id));
        this.detailOrder = fresh || null;
      },
      currentRepairForm() {
        return this.$refs.techRepairModal?.querySelector?.('.repair-form') || null;
      },
      saveRepairDraft(form = this.currentRepairForm(), orderId = this.detailOrder?.id) {
        if (!form || !orderId) return false;
        writeJsonStorage(techRepairDraftKey(orderId), {
          order_id: Number(orderId),
          saved_at: Date.now(),
          fields: serializeFormDraft(form)
        });
        return true;
      },
      clearRepairDraft(orderId = this.detailOrder?.id) {
        if (!orderId) return;
        removeStorage(techRepairDraftKey(orderId));
        if (Number(this.restoredDraftOrderId) === Number(orderId)) {
          this.restoredDraftOrderId = null;
        }
      },
      restoreRepairDraft(form = this.currentRepairForm(), orderId = this.detailOrder?.id) {
        if (!form || !orderId) return false;
        const draft = readJsonStorage(techRepairDraftKey(orderId));
        if (!draft?.fields) return false;
        const restored = applyFormDraft(form, draft.fields);
        if (restored) bindSignaturePads(this.$refs.techRepairModal);
        if (restored && Number(this.restoredDraftOrderId) !== Number(orderId)) {
          this.restoredDraftOrderId = Number(orderId);
          showGlobalMessage({ success: true, message: '已恢复未提交的维修草稿' });
        }
        return restored;
      },
      teardownDraftAutosave() {
        if (typeof this.draftCleanup === 'function') this.draftCleanup();
        this.draftCleanup = null;
      },
      setupRepairDraft() {
        const form = this.currentRepairForm();
        const orderId = this.detailOrder?.id;
        this.teardownDraftAutosave();
        if (!form || !orderId) return;
        this.restoreRepairDraft(form, orderId);
        const persist = () => this.saveRepairDraft(form, orderId);
        form.addEventListener('input', persist);
        form.addEventListener('change', persist);
        this.draftCleanup = () => {
          form.removeEventListener('input', persist);
          form.removeEventListener('change', persist);
        };
      },
      async keepAlive(force = false) {
        if (!this.technician || this.reloginPending || this.keepAliveBusy) return this.technician;
        const now = Date.now();
        if (!force && this.lastKeepAliveAt && now - this.lastKeepAliveAt < 45000) {
          return this.technician;
        }

        this.keepAliveBusy = true;
        try {
          const auth = await refreshAuthState({ guard: false, silent: true });
          if (auth?.technician) {
            this.lastKeepAliveAt = Date.now();
          }
          return auth;
        } finally {
          this.keepAliveBusy = false;
        }
      },
      handleVisibilityChange() {
        if (!document.hidden) this.keepAlive(true);
      },
      handleWindowFocus() {
        this.keepAlive(true);
      },
      async runTechnicianRequest(task, options = {}) {
        if (this.reloginPending) {
          return { success: false, status: 401, message: '登录状态恢复中，请稍候', authHandled: true };
        }

        let data = await task();
        if (data.status !== 401) return data;

        if (options.form) this.saveRepairDraft(options.form, options.orderId);

        const auth = await refreshAuthState({ guard: false, silent: true });
        if (auth?.technician) {
          data = await task();
          if (data.status !== 401) return data;
        }

        this.reloginPending = true;
        this.closeOrder();
        window.clearInterval(this.timer);

        const message = options.message || (options.form
          ? '登录状态已失效，已为你保留维修草稿，请重新进入后继续提交'
          : '登录状态已失效，请重新进入后继续操作');

        showGlobalMessage({ success: false, message });

        return { success: false, status: 401, message, authHandled: true };
      },
      async activate() {
        if (!this.technician || this.timer || this.reloginPending) return;
        await this.claimIfNeeded();
        if (!this.technician || this.reloginPending) return;
        await this.keepAlive(true);
        if (!this.technician || this.reloginPending) return;
        await this.load();
        if (!this.technician || this.reloginPending) return;
        if (!this.timer) {
          this.timer = window.setInterval(() => !document.hidden && !this.detailOrder && this.load(), 6000);
        }
      },
      async loginWithPassword(event) {
        const data = await runWithButton(event.submitter, () => api('technician.login', formToPayload(event.currentTarget)), '登录中...');
        showGlobalMessage(data);
        if (data.success) {
          await refreshAuthState();
          setTimeout(() => go(techLandingPath(this.claim ? { claim: this.claim } : {}), true), 300);
        }
      },
      async bindPhone(event) {
        const data = await runWithButton(event.submitter, () => api('technician.bind_phone', formToPayload(event.currentTarget)), '验证中...');
        showGlobalMessage(data);
        if (data.success) {
          await refreshAuthState();
          setTimeout(() => go(techLandingPath(this.claim ? { claim: this.claim } : {}), true), 500);
        }
      },
      async bindToken(event) {
        const data = await runWithButton(event.submitter, () => api('technician.bind', formToPayload(event.currentTarget)), '绑定中...');
        showGlobalMessage(data);
        if (data.success) {
          await refreshAuthState();
          setTimeout(() => go(techLandingPath(this.claim ? { claim: this.claim } : {}), true), 500);
        }
      },
      openScanner() {
        this.scannerOpen = true;
        this.scanError = '';
        this.manualClaim = '';
        nextTick(async () => {
          const video = this.$refs.scanVideo;
          if (!video) return;
          if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            this.scanError = '当前浏览器不支持摄像头。请用微信扫一扫，或在下方粘贴领取码。';
            return;
          }
          try {
            this.scanStream = await navigator.mediaDevices.getUserMedia({
              video: { facingMode: { ideal: 'environment' } }, audio: false
            });
            video.srcObject = this.scanStream;
            await video.play();
            this.startScanLoop();
          } catch (err) {
            this.scanError = '无法打开摄像头（' + (err && err.message ? err.message : '权限被拒绝') + '）。可用微信扫一扫，或在下方粘贴领取码。';
          }
        });
      },
      startScanLoop() {
        this.stopScanLoop();
        let lastDecode = 0;
        const tick = (ts) => {
          if (!this.scannerOpen) return;
          this.scanFrame = requestAnimationFrame(tick);
          if (lastDecode && ts - lastDecode < 120) return;
          lastDecode = ts;
          const video = this.$refs.scanVideo;
          const canvas = this.$refs.scanCanvas;
          if (video && canvas && video.readyState >= 2 && typeof window.jsQR === 'function' && video.videoWidth) {
            const w = 480;
            const h = Math.max(1, Math.round(video.videoHeight / video.videoWidth * w));
            canvas.width = w; canvas.height = h;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(video, 0, 0, w, h);
            const img = ctx.getImageData(0, 0, w, h);
            const code = window.jsQR(img.data, w, h, { inversionAttempts: 'dontInvert' });
            if (code && code.data) {
              this.stopScanLoop();
              this.applyScanned(code.data);
              return;
            }
          }
        };
        this.scanFrame = requestAnimationFrame(tick);
      },
      stopScanLoop() {
        if (this.scanFrame) { cancelAnimationFrame(this.scanFrame); this.scanFrame = null; }
      },
      closeScanner() {
        this.stopScanLoop();
        if (this.scanStream) {
          this.scanStream.getTracks().forEach((track) => track.stop());
          this.scanStream = null;
        }
        this.scannerOpen = false;
        this.scanError = '';
      },
      claimTokenFrom(text) {
        const raw = String(text || '').trim();
        if (!raw) return '';
        if (/^[A-Za-z0-9]{16,64}$/.test(raw)) return raw;
        try {
          const u = new URL(raw, window.location.href);
          const hash = u.hash || '';
          const qi = hash.indexOf('?');
          const fromHash = new URLSearchParams(qi >= 0 ? hash.slice(qi + 1) : '').get('claim');
          return fromHash || new URLSearchParams(u.search).get('claim') || '';
        } catch (err) {
          return '';
        }
      },
      async applyScanned(text) {
        const token = this.claimTokenFrom(text);
        if (!token) {
          this.scanError = '这不是领取二维码，请对准 6 号位出示的二维码，或在下方粘贴领取码。';
          this.startScanLoop();
          return;
        }
        await this.claimWithToken(token);
      },
      async submitManualClaim() {
        const token = this.claimTokenFrom(this.manualClaim);
        if (!token) {
          showGlobalMessage({ success: false, message: '请粘贴完整二维码链接或领取码' });
          return;
        }
        await this.claimWithToken(token);
      },
      async claimWithToken(token) {
        if (this.scanBusy) return;
        this.scanBusy = true;
        try {
          const data = await this.runTechnicianRequest(() => api('orders.claim', { token }), {
            message: '登录状态已失效，请重新登录后领取工单'
          });
          showGlobalMessage(data);
          if (data.success) {
            this.closeScanner();
            await this.load(true);
          } else if (this.scannerOpen) {
            this.startScanLoop();
          }
        } finally {
          this.scanBusy = false;
        }
      },
      async claimIfNeeded() {
        if (!this.claim) return;
        const data = await this.runTechnicianRequest(() => api('orders.claim', { token: this.claim }), {
          message: '登录状态已失效，请重新进入后领取工单'
        });
        if (data.authHandled) return;
        if (!data.authHandled) showGlobalMessage(data);
        if (data.success) await refreshAuthState();
        go(techLandingPath(), true);
      },
      async load(force = false) {
        if (!force && (this.detailOrder || document.activeElement?.closest?.('.repair-form'))) return;
        const data = await this.runTechnicianRequest(() => api('technician.orders', null, 'GET'), {
          message: '登录状态已失效，请重新进入技术员入口'
        });
        if (!data.success) {
          if (!data.authHandled) showGlobalMessage(data);
          return;
        }
        this.orders = data.data.orders || [];
        this.pool = data.data.pool || [];
        flashOnNew(this, this.pool.map((o) => o.id), 'newOrderFlash', 5000);
        this.syncDetailOrder();
        await nextTick();
        bindSignaturePads(this.$refs.techRepairModal);
      },
      evidenceCount(order, node) {
        return evidenceCountOf(order, node);
      },
      async uploadTechEvidence(node, files, inputRefs, successLabel) {
        if (!this.detailOrder || this.evidenceBusy) return;
        if (!files || !files.length) return;
        this.evidenceBusy = true;
        try {
          const limits = node === 'post_repair'
            ? { maxImages: 5, maxVideos: 1, maxVideoBytes: 300 * 1024 * 1024 }
            : { maxImages: 4, maxVideos: 0 };
          const results = await uploadEvidenceFiles(this.detailOrder.id, node, files, '', limits);
          if (node === 'pre_repair') this.techPreResult = summarizeUploadResults(results, successLabel);
          else this.evidenceResult = summarizeUploadResults(results, successLabel);
          this.techPreFiles = null;
          this.techDoneFiles = null;
          this.techDoneImgs = null;
          this.techDoneVid = null;
          await nextTick();
          for (const ref of inputRefs) {
            if (this.$refs[ref]) this.$refs[ref].value = '';
          }
        } finally {
          this.evidenceBusy = false;
        }
      },
      uploadTechPreEvidence() {
        this.uploadTechEvidence('pre_repair', this.techPreFiles, ['techPreInput'], '开工前留证');
      },
      uploadTechDoneEvidence() {
        const imgs = Array.from(this.techDoneImgs || []);
        const vids = this.techDoneVid ? [this.techDoneVid] : [];
        const combined = imgs.concat(vids);
        if (!combined.length) return;
        if (imgs.length > 5) { showGlobalMessage({ success: false, message: '完成留证图片最多 5 张，请重新选择' }); return; }
        this.uploadTechEvidence('post_repair', combined, ['techDoneImgInput', 'techDoneVidInput'], '完成留证');
      },
      requestStart(order) {
        this.pendingStartOrder = order;
      },
      async confirmStart(event) {
        const order = this.pendingStartOrder;
        this.pendingStartOrder = null;
        if (!order) return;
        await this.start(order, event);
      },
      cancelStart() {
        this.pendingStartOrder = null;
      },
      async start(order, event) {
        const data = await runWithButton(event.currentTarget, () => this.runTechnicianRequest(
          () => api('orders.start_repair', { order_id: order.id }),
          { message: '登录状态已失效，请重新进入后再开始维修' }
        ), '开始中...');
        if (!data.authHandled) showGlobalMessage(data);
        if (data.success) {
          await this.load(true);
          const fresh = this.orders.find((item) => String(item.id) === String(order.id));
          this.detailOrder = fresh || { ...order, status: 'repairing' };
          await nextTick();
          bindSignaturePads(this.$refs.techRepairModal);
          this.setupRepairDraft();
        }
      },
      async submitRepair(event) {
        const form = event.currentTarget;
        if (!signatureReady(form, 'technician_signature', '技术员签字')) return;
        this.saveRepairDraft(form);
        await this.keepAlive(true);
        const data = await runWithButton(event.submitter, () => this.runTechnicianRequest(
          () => api('orders.submit_repair', formToPayload(form)),
          {
            form,
            orderId: this.detailOrder?.id,
            message: '登录状态已失效，已为你保留维修草稿，请重新进入后继续提交'
          }
        ), '提交中...');
        if (!data.authHandled) showGlobalMessage(data);
        if (data.success) {
          this.clearRepairDraft(this.detailOrder?.id);
          this.closeOrder();
          await this.load();
        }
      }
    },
    async mounted() {
      document.addEventListener('visibilitychange', this.handleVisibilityChange);
      window.addEventListener('focus', this.handleWindowFocus);
      await this.activate();
    },
    watch: {
      technician(value) {
        this.reloginPending = false;
        if (!value) {
          this.closeOrder();
          return;
        }
        this.activate();
      }
    },
    unmounted() {
      document.removeEventListener('visibilitychange', this.handleVisibilityChange);
      window.removeEventListener('focus', this.handleWindowFocus);
      window.clearInterval(this.timer);
      this.teardownDraftAutosave();
      this.closeScanner();
    },
    template: `
      <main class="shell compact">
        <Topbar label="技术员工作台" home="#/"></Topbar>
        <p v-if="technician" class="notice danger tech-new-order-notice" :class="{ 'new-order-flash': newOrderFlash }">⚠ 发现明显外观问题请先拍照留证再开始维修！</p>
        <div v-if="error" class="notice danger">登录失败：{{ error }}。请重新登录。</div>
        <section v-if="!technician" class="card">
          <h1>技术员登录</h1>
          <a class="button primary fy-login-btn" href="api/index.php?route=auth.fy_start"><span class="fy-login-icon">◉</span> 飞扬账号登录</a>
          <p class="fy-login-hint">通行密钥 / 扫码 / 邮箱 / 手机号 · 未注册自动创建账号</p>
          <details class="fy-alt">
            <summary>其他方式 · 手机号 + 统一口令</summary>
            <form class="form" @submit.prevent="loginWithPassword"><label>手机号或邮箱<input name="account" autocomplete="username" required></label><label>统一口令<input name="password" type="password" autocomplete="current-password" required></label><button class="button primary" type="submit">登录</button></form>
          </details>
        </section>
        <section v-else class="card">
          <h1>{{ technician.display_name }} 的维修单</h1>
          <div class="form-actions"><button class="button" type="button" @click="openScanner">扫二维码领取工单</button></div>
          <section class="tech-section">
            <div class="section-head"><h2>当前维修单</h2><span class="muted">{{ activeOrders.length }} 单</span></div>
            <div class="order-list">
              <button class="order-item tech-order-card" v-for="order in activeOrders" :key="order.id" type="button" @click="openOrder(order)">
                <span class="order-heading"><strong>{{ order.order_no }}</strong><span class="status-pill">{{ statusLabel(order.status) }}</span></span>
                <span>{{ order.activity_name || '' }}</span>
                <span>{{ deviceLine(order) }}</span>
                <span>{{ techOwnerLine(order) }}</span>
                <span>服务：{{ serviceTypes(order.service_types).join('、') || '未指定' }}</span>
                <span>{{ order.problem_description || '' }}</span>
                <span class="muted">开工前留证 {{ evidenceCount(order, 'pre_repair') }} · 完成留证 {{ evidenceCount(order, 'post_repair') }}</span>
                <span class="tech-card-action">{{ order.status === 'assigned' ? '查看并开始' : '继续维修' }}</span>
              </button>
              <div v-if="!activeOrders.length" class="empty">暂无当前维修单</div>
            </div>
          </section>
          <section class="tech-section">
            <div class="section-head"><h2>待接单（本活动全部）</h2><span class="muted">{{ pool.length }} 单</span></div>
            <div class="order-list">
              <article class="order-item" v-for="order in pool" :key="order.id">
                <span class="order-heading"><strong>{{ order.order_no }}</strong><span class="status-pill">{{ statusLabel(order.status) }}</span></span>
                <span>{{ order.station_no }}号位 · {{ deviceLine(order) }}</span>
                <span>{{ order.customer_name }} {{ order.customer_phone_mask || '' }}</span>
                <span>服务：{{ serviceTypes(order.service_types).join('、') || '未指定' }}</span>
                <span>{{ order.problem_description || '' }}</span>
                <span class="muted">由 6 号位派单后进入你的维修单</span>
              </article>
              <div v-if="!pool.length" class="empty">本活动暂无待接单</div>
            </div>
          </section>
          <details class="tech-history">
            <summary>历史记录 <span>{{ historyOrders.length }} 单</span></summary>
            <div class="order-list">
              <article class="order-item" v-for="order in historyOrders" :key="order.id">
                <strong>{{ order.order_no }}</strong>
                <span>{{ statusLabel(order.status) }} · {{ order.activity_name || '' }}</span>
                <p>{{ deviceLine(order) }}</p><p>{{ techOwnerLine(order) }}</p><p>{{ order.problem_description || '' }}</p>
              </article>
              <div v-if="!historyOrders.length" class="empty">暂无历史记录</div>
            </div>
          </details>
        </section>
          <div v-if="scannerOpen" class="modal" aria-hidden="false">
            <div class="modal-backdrop" @click="closeScanner"></div>
            <section class="modal-panel">
              <div class="section-head"><h1>扫二维码领取</h1><button class="button" type="button" @click="closeScanner">关闭</button></div>
              <p class="muted">对准 6 号位屏幕上的二维码</p>
              <video ref="scanVideo" playsinline muted style="width:100%;max-height:55vh;background:#000;border-radius:8px"></video>
              <canvas ref="scanCanvas" style="display:none"></canvas>
              <p v-if="scanError" class="notice danger">{{ scanError }}</p>
              <form class="form" @submit.prevent="submitManualClaim">
                <label>或粘贴领取码 / 二维码链接<input v-model="manualClaim" placeholder="粘贴完整链接或领取码" autocomplete="off"></label>
                <button class="button primary" type="submit" :disabled="scanBusy">领取</button>
              </form>
            </section>
          </div>
        <div v-if="pendingStartOrder" class="modal modal-top" aria-hidden="false">
          <div class="modal-backdrop" @click="cancelStart"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>开始维修前确认</h1><button class="button" type="button" @click="cancelStart">取消</button></div>
            <p class="notice danger" style="font-size:16px;line-height:1.7">⚠ 请确认：机器是否存在明显外观问题（划痕、磕碰、屏幕破损、掉漆等）？<br>如发现明显外观问题，请<strong>先拍照留证</strong>，再开始维修，避免后续责任纠纷。</p>
            <p class="muted">工单：{{ pendingStartOrder.order_no }} · 请在确认前完成必要拍照。</p>
            <div class="form-actions">
              <button class="button" type="button" @click="cancelStart">返回，先去拍照</button>
              <button class="button primary" type="button" @click="confirmStart($event)">已确认外观，开始维修</button>
            </div>
          </section>
        </div>
        <div v-if="detailOrder" class="modal" aria-hidden="false" @keydown.esc="closeOrder">
          <div class="modal-backdrop" @click="closeOrder"></div>
          <section ref="techRepairModal" class="modal-panel modal-panel-wide">
            <div class="section-head">
              <div><p class="eyebrow">{{ statusLabel(detailOrder.status) }}</p><h1>{{ detailOrder.order_no }}</h1></div>
              <button class="button" type="button" @click="closeOrder">关闭</button>
            </div>
            <div class="detail-body">
              <section class="detail-block">
                <h2>订单信息</h2>
                <div class="detail-grid">
                  <div class="field-row" v-for="row in [['机主', techOwnerLine(detailOrder)], ['备用电话', detailOrder.backup_phone || '未填'], ['QQ', detailOrder.customer_qq || '未填'], ['性别', detailOrder.gender || '未填'], ['学院', detailOrder.college || '未填'], ['宿舍', detailOrder.dormitory || '未填'], ['学号', detailOrder.student_id || '未填'], ['设备', deviceLine(detailOrder)], ['开机密码', detailOrder.boot_password || '未填'], ['外带附件', detailOrder.accessories || '未填'], ['外观及硬件损坏', detailOrder.existing_damage || '未填'], ['录入位置', detailOrder.station_no ? detailOrder.station_no + '号位' : '未填'], ['活动', [detailOrder.activity_name, detailOrder.activity_date, detailOrder.activity_location].filter(Boolean).join(' · ') || '未填'], ['服务', serviceTypes(detailOrder.service_types).join('、') || '未指定'], ['保修状态', Number(detailOrder.confirmed_out_of_warranty) === 1 ? '已过保' : '保修期内'], ['允许重装系统', boolText(detailOrder.allow_reinstall)], ['允许清空硬盘', boolText(detailOrder.allow_format)], ['重要数据', detailOrder.important_data || '未填'], ['故障描述', detailOrder.problem_description || '未填'], ['维修要求', detailOrder.repair_notes || '未填'], ['备注', detailOrder.notes || '未填'], ['创建时间', detailOrder.created_at || ''], ['更新时间', detailOrder.updated_at || '']]" :key="row[0]"><span>{{ row[0] }}</span><strong>{{ row[1] }}</strong></div>
                </div>
              </section>
              <section class="detail-block" v-if="detailOrder.status === 'assigned'">
                <h2>开工前留证</h2>
                <p class="notice danger">⚠ 发现明显外观问题（划痕、磕碰、屏幕破损等），请务必先拍照留证再开始维修！</p>
                <p class="muted">建议拍摄接手时整机状态，作为补充证据（非强制）。</p>
                <input ref="techPreInput" type="file" accept="image/*" multiple @change="techPreFiles = $event.target.files">
                <div class="form-actions"><button class="button" type="button" :disabled="evidenceBusy || !techPreFiles || !techPreFiles.length" @click="uploadTechPreEvidence">{{ evidenceBusy ? '上传中...' : '上传开工前留证' }}</button></div>
                <p v-if="techPreResult" class="evidence-result">{{ techPreResult }}</p>
              </section>
              <section class="detail-block" v-if="detailOrder.status === 'assigned'">
                <h2>维修操作</h2>
                <div class="form-actions"><button class="button primary" type="button" @click="requestStart(detailOrder)">开始维修</button></div>
              </section>
              <section class="detail-block" v-else-if="detailOrder.status === 'repairing'">
                <h2>维修记录</h2>
                <form class="form repair-form" @submit.prevent="submitRepair">
                  <input type="hidden" name="order_id" :value="detailOrder.id">
                  <label>故障诊断<textarea name="diagnosis" required rows="3"></textarea></label>
                  <label>解决方案<textarea name="solution" required rows="3"></textarea></label>
                  <label>维修结果<select name="result"><option value="fixed">已修复</option><option value="partially_fixed">部分修复</option><option value="unfixed">未修复</option><option value="needs_followup">需后续处理</option></select></label>
                  <label>备注<textarea name="notes" rows="2"></textarea></label>
                  <div class="evidence-block">
                    <strong>维修完成留证（图片最多 5 张 + 视频 1 份，非强制）</strong>
                    <p class="muted">建议维修完成后拍摄整机状态（图片≤5张）；也可录制 1 份短视频（≤300MB）说明修复情况。仅此节点支持视频。</p>
                    <div class="evidence-inputs">
                      <input ref="techDoneImgInput" type="file" accept="image/*" multiple @change="techDoneImgs = $event.target.files">
                      <input ref="techDoneVidInput" type="file" accept="video/*" @change="techDoneVid = $event.target.files[0]">
                    </div>
                    <p v-if="techDoneImgs && techDoneImgs.length" class="muted">已选图片 {{ techDoneImgs.length }} 张<template v-if="techDoneVid"> + 视频 1 份</template></p>
                    <p v-else-if="techDoneVid" class="muted">已选视频 1 份</p>
                    <button class="button" type="button" :disabled="evidenceBusy || ((!techDoneImgs || !techDoneImgs.length) && !techDoneVid)" @click="uploadTechDoneEvidence">{{ evidenceBusy ? '上传中...' : '上传完成留证' }}</button>
                    <p v-if="evidenceResult" class="evidence-result">{{ evidenceResult }}</p>
                  </div>
                  <div class="signature-pad" data-signature-pad><div class="signature-head"><strong>技术员签字</strong><button class="button" type="button" data-signature-clear>清除</button></div><canvas></canvas><input type="hidden" name="technician_signature"></div>
                  <div class="form-actions"><button class="button primary" type="submit">提交维修记录</button></div>
                </form>
              </section>
            </div>
          </section>
        </div>
      </main>
    `
  };

  const WechatOpenPage = {
    props: ['entry', 'next'],
    data() {
      return { copyState: 'copying' };
    },
    computed: {
      forceEntry() {
        try {
          const url = new URL(this.entry, window.location.href);
          url.searchParams.set('force_oauth', '1');
          return url.toString();
        } catch {
          return this.entry || '#/';
        }
      }
    },
    methods: {
      tryOpenWechat() {
        window.location.href = 'weixin://';
      },
      async copyEntry() {
        const value = this.entry || `${APP_BASE}/index.html#/tech`;
        try {
          if (!navigator.clipboard?.writeText) throw new Error('clipboard unavailable');
          await navigator.clipboard.writeText(value);
        } catch {
          const input = document.createElement('textarea');
          input.value = value;
          document.body.appendChild(input);
          input.select();
          const ok = document.execCommand('copy');
          input.remove();
          if (!ok) {
            this.copyState = 'failed';
            return;
          }
        }
        this.copyState = 'copied';
      },
      renderQr() {
        const target = this.$refs.qr;
        if (!target || !window.QRCode || !this.entry) return;
        target.innerHTML = '';
        new QRCode(target, {
          text: this.entry,
          width: 220,
          height: 220,
          colorDark: '#172033',
          colorLight: '#ffffff',
          correctLevel: QRCode.CorrectLevel.M
        });
      }
    },
    mounted() {
      if (/MicroMessenger/i.test(navigator.userAgent)) {
        window.location.replace(this.entry);
        return;
      }
      nextTick(() => this.renderQr());
      this.copyEntry();
    },
    template: `
      <main class="shell compact">
        <section class="card">
          <h1>监测到您不在微信内</h1>
          <p v-if="copyState === 'copied'" class="muted">链接已复制，请在微信内打开</p>
          <p v-else-if="copyState === 'failed'" class="muted">请复制入口后在微信内打开</p>
          <p v-else class="muted">正在复制入口链接</p>
          <div ref="qr" class="qr-box"></div>
          <div class="actions">
            <button class="button primary" type="button" @click="tryOpenWechat">打开微信</button>
            <button class="button" type="button" @click="copyEntry">{{ copyState === 'copied' ? '已复制' : '复制入口' }}</button>
            <a class="button" :href="forceEntry">继续</a>
          </div>
        </section>
      </main>
    `
  };

  const AdminPage = {
    props: ['staff', 'adminTab', 'routeParams'],
    data() {
      const params = this.routeParams || {};
      return {
        tab: normalizeAdminTab(this.adminTab),
        activities: [],
        selectedActivityId: Number(params.activity_id || 0) || null,
        orders: [],
        technicians: [],
        shiftCodes: [],
        q: params.q || '',
        orderNo: params.order_no || '',
        status: params.status || '',
        trash: params.trash === '1',
        statsRows: [],
        statsBusy: false,
        statsLoaded: false,
        statsStart: params.start || '',
        statsEnd: params.end || '',
        statsSummary: { technicians: 0, orders: 0 },
        detail: null,
        editOrder: null,
        cancelTarget: null,
        deleteTarget: null,
        deleteReason: '',
        purgeTarget: null,
        purgeConfirmNo: '',
        purgeBusy: false,
        deletionRecords: [],
        showDeletions: false,
        message: null,
        totalMatched: 0,
        truncated: false,
        openActionOrderId: null,
        actionPopoverStyle: {}
      };
    },
    computed: {
      selectedActivity() {
        return this.activities.find((item) => Number(item.id) === Number(this.selectedActivityId)) || null;
      },
      currentActionOrder() {
        if (!this.openActionOrderId) return null;
        return this.orders.find((order) => Number(order.id) === Number(this.openActionOrderId)) || null;
      }
    },
    methods: {
      statusLabel,
      serviceTypes,
      ownerLine,
      deviceLine,
      evidenceTotal(order) {
        const counts = order && order.evidence_counts;
        if (!counts || typeof counts !== 'object') return 0;
        return Object.values(counts).reduce((sum, row) => sum + Number((row && row.total) || 0), 0);
      },
      assignmentStatusLabel,
      repairResultLabel,
      smsStatusLabel,
      adminHref(tab) {
        return hashFor(`/admin/${normalizeAdminTab(tab)}`);
      },
      adminOrdersPath(activityId = this.selectedActivityId) {
        const params = new URLSearchParams();
        if (activityId) params.set('activity_id', String(activityId));
        if (this.status) params.set('status', this.status);
        if (this.q) params.set('q', this.q);
        if (this.orderNo) params.set('order_no', this.orderNo);
        if (this.trash) params.set('trash', '1');
        const suffix = params.toString();
        return `/admin/orders${suffix ? `?${suffix}` : ''}`;
      },
      adminOrdersHref(activity) {
        return hashFor(this.adminOrdersPath(activity?.id || this.selectedActivityId));
      },
      batchExportHref() {
        const params = new URLSearchParams({ route: 'orders.export', current: '0', limit: '500' });
        if (this.selectedActivityId) params.set('activity_id', String(this.selectedActivityId));
        if (this.status) params.set('status', this.status);
        if (this.q) params.set('q', this.q);
        if (this.orderNo) params.set('order_no', this.orderNo);
        return `api/index.php?${params.toString()}`;
      },
      batchCsvHref() {
        const params = new URLSearchParams({ route: 'orders.export_csv', current: '0', limit: '2000' });
        if (this.selectedActivityId) params.set('activity_id', String(this.selectedActivityId));
        if (this.status) params.set('status', this.status);
        if (this.q) params.set('q', this.q);
        if (this.orderNo) params.set('order_no', this.orderNo);
        return `api/index.php?${params.toString()}`;
      },
      activeFilterSummary() {
        const bits = [];
        if (this.orderNo) bits.push(`编号 ${this.orderNo}`);
        if (this.q) bits.push(`关键词 ${this.q}`);
        if (this.status) bits.push(`状态 ${statusLabel(this.status)}`);
        return bits.join(' · ');
      },
      resetSearch() {
        this.q = '';
        this.orderNo = '';
        this.status = '';
        this.trash = false;
        this.submitOrderSearch();
      },
      switchTrash(on) {
        this.trash = !!on;
        this.openActionOrderId = null;
        this.submitOrderSearch();
      },
      async loadDeletions() {
        const data = await api('orders.deletions&limit=200', null, 'GET');
        if (data.success) this.deletionRecords = data.data.records || [];
        else showGlobalMessage(data);
      },
      async loadStats() {
        if (this.statsBusy) return;
        this.statsBusy = true;
        try {
          const params = new URLSearchParams();
          if (this.selectedActivityId) params.set('activity_id', String(this.selectedActivityId));
          if (this.statsStart) params.set('start', this.statsStart);
          if (this.statsEnd) params.set('end', this.statsEnd);
          const data = await api(`orders.tech_stats&${params.toString()}`, null, 'GET');
          if (data.success) {
            this.statsRows = data.data.rows || [];
            this.statsSummary = data.data.summary || { technicians: 0, orders: 0 };
            this.statsLoaded = true;
          } else showGlobalMessage(data);
        } finally {
          this.statsBusy = false;
        }
      },
      clearStatsDates() {
        this.statsStart = '';
        this.statsEnd = '';
        this.loadStats();
      },
      exportStatsCsv() {
        if (!this.statsRows.length) {
          showGlobalMessage({ success: false, message: '没有可导出的统计数据' });
          return;
        }
        const esc = (value) => {
          const text = value === null || value === undefined ? '' : String(value);
          return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
        };
        const header = ['排名', 'ID', '技术员昵称', '校区', '手机号', '接单量', '志愿时长（h）'];
        const lines = [header, ...this.statsRows.map((row) => [
          row.rank, row.id, row.nickname, row.campus, row.phone, row.order_count, row.hours
        ])].map((cells) => cells.map(esc).join(','));
        const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        const activityName = this.selectedActivity ? this.selectedActivity.name : '全部活动';
        link.href = url;
        link.download = `飞扬大修接单统计-${activityName}-${new Date().toISOString().slice(0, 10)}.csv`;
        link.click();
        URL.revokeObjectURL(url);
      },
      orderExportHref(order) {
        return `api/index.php?route=orders.export&order_id=${Number(order.id)}`;
      },
      submitOrderSearch() {
        const path = this.adminOrdersPath(this.selectedActivityId);
        if (window.location.hash === hashFor(path)) {
          this.loadOrders();
          return;
        }
        go(path);
      },
      async load() {
        const [activities, technicians, shiftCodes] = await Promise.all([
          api('activities.list', null, 'GET'),
          api('technicians.list', null, 'GET'),
          api('shift_codes.list', null, 'GET')
        ]);
        if (activities.success) {
          this.activities = activities.data.activities || [];
          if (!this.selectedActivityId && this.activities.length) {
            const current = this.activities.find((item) => Number(item.is_current) === 1);
            this.selectedActivityId = Number((current || this.activities[0]).id);
          }
          await this.loadOrders();
        }
        this.technicians = technicians.success ? (technicians.data.technicians || []) : [];
        this.shiftCodes = shiftCodes.success ? (shiftCodes.data.shift_codes || []) : [];
        if (this.tab === 'stats') await this.loadStats();
      },
      async loadOrders() {
        if (!this.selectedActivityId) return;
        this.openActionOrderId = null;
        const params = new URLSearchParams({
          current: '0',
          limit: '500',
          activity_id: String(this.selectedActivityId),
          q: this.q || '',
          status: this.status || ''
        });
        if (this.orderNo) params.set('order_no', this.orderNo);
        if (this.trash) params.set('trash', '1');
        const data = await api(`orders.list&${params.toString()}`, null, 'GET');
        if (data.success) {
          this.orders = data.data.orders || [];
          this.totalMatched = Number(data.data.total || this.orders.length);
          this.truncated = Boolean(data.data.truncated);
        } else showGlobalMessage(data);
      },
      toggleOrderActions(order, event) {
        if (Number(this.openActionOrderId) === Number(order.id)) {
          this.closeOrderActions();
          return;
        }
        const rect = event.currentTarget.getBoundingClientRect();
        const menuWidth = 146;
        const menuHeight = this.trash ? 146 : 226;
        const gap = 8;
        const left = Math.min(Math.max(10, rect.right - menuWidth), window.innerWidth - menuWidth - 10);
        const opensUp = rect.bottom + menuHeight > window.innerHeight && rect.top > menuHeight;
        const top = opensUp ? rect.top - menuHeight - gap : rect.bottom + gap;
        this.actionPopoverStyle = { left: `${left}px`, top: `${Math.max(10, top)}px` };
        this.openActionOrderId = Number(order.id);
      },
      closeOrderActions() {
        this.openActionOrderId = null;
        this.actionPopoverStyle = {};
      },
      handleOutsideActionClick(event) {
        if (!event.target.closest?.('.action-popover-wrap, .floating-action-menu')) this.closeOrderActions();
      },
      async setCurrent(activity, event) {
        const data = await runWithButton(event.currentTarget, () => api('activities.set_current', { activity_id: activity.id }), '设置中...');
        showGlobalMessage(data);
        if (data.success) this.load();
      },
      async clearCurrent(event) {
        const data = await runWithButton(event.currentTarget, () => api('activities.clear_current', {}), '取消中...');
        showGlobalMessage(data);
        if (data.success) this.load();
      },
      async toggleLock(activity, event) {
        const nextLocked = Number(activity.is_locked) === 1 ? 0 : 1;
        const actionLabel = nextLocked === 1 ? '锁定' : '解锁';
        const confirmText = nextLocked === 1
          ? `锁定「${activity.name}」后将：\n· 关闭接机开单入口\n· 不能取消当前、不能被其它活动切走\n\n确定锁定？`
          : `解锁「${activity.name}」后将恢复开单与切换能力。\n\n确定解锁？`;
        if (!window.confirm(confirmText)) return;
        const data = await runWithButton(event.currentTarget, () => api('activities.set_lock', { activity_id: activity.id, locked: nextLocked }), actionLabel + '中...');
        showGlobalMessage(data);
        if (data.success) this.load();
      },
      async openDetail(order) {
        this.closeOrderActions();
        const data = await api(`orders.detail&id=${Number(order.id)}`, null, 'GET');
        if (data.success) this.detail = data.data;
        else showGlobalMessage(data);
      },
      async openEdit(order) {
        this.closeOrderActions();
        const data = await api(`orders.detail&id=${Number(order.id)}`, null, 'GET');
        if (data.success) this.editOrder = data.data.order;
        else showGlobalMessage(data);
      },
      async submitEdit(event) {
        const data = await runWithButton(event.submitter, () => api('orders.update', formToPayload(event.currentTarget)), '保存中...');
        showGlobalMessage(data);
        if (data.success) {
          this.editOrder = null;
          this.loadOrders();
        }
      },
      openCancel(order) {
        this.closeOrderActions();
        this.cancelTarget = order;
      },
      openDelete(order) {
        this.closeOrderActions();
        this.deleteTarget = order;
        this.deleteReason = '';
      },
      async submitDelete(event) {
        const target = this.deleteTarget;
        if (!target) return;
        const data = await runWithButton(event.submitter, () => api('orders.delete', {
          order_id: target.id,
          reason: this.deleteReason || ''
        }), '删除中...');
        showGlobalMessage(data);
        if (data.success) {
          this.deleteTarget = null;
          this.deleteReason = '';
          this.loadOrders();
        }
      },
      async restoreOrder(order, event) {
        this.closeOrderActions();
        const data = await runWithButton(event.currentTarget, () => api('orders.restore', { order_id: order.id }), '恢复中...');
        showGlobalMessage(data);
        if (data.success) this.loadOrders();
      },
      openPurge(order) {
        this.closeOrderActions();
        this.purgeTarget = order;
        this.purgeConfirmNo = '';
      },
      async submitPurge(event) {
        const target = this.purgeTarget;
        if (!target) return;
        this.purgeBusy = true;
        try {
          const data = await runWithButton(event.submitter, () => api('orders.purge', {
            order_id: target.id,
            order_no: this.purgeConfirmNo
          }), '彻底删除中...');
          showGlobalMessage(data);
          if (data.success) {
            this.purgeTarget = null;
            this.purgeConfirmNo = '';
            this.loadOrders();
          }
        } finally {
          this.purgeBusy = false;
        }
      },
      async toggleDeletions() {
        this.showDeletions = !this.showDeletions;
        if (this.showDeletions) await this.loadDeletions();
      },
      async submitCancel(event) {
        const data = await runWithButton(event.submitter, () => api('orders.cancel', formToPayload(event.currentTarget)), '取消中...');
        showGlobalMessage(data);
        if (data.success) {
          this.cancelTarget = null;
          this.loadOrders();
        }
      },
      async createActivity(event) {
        const data = await runWithButton(event.submitter, () => api('activities.create', formToPayload(event.currentTarget)), '创建中...');
        showGlobalMessage(data);
        if (data.success) {
          event.currentTarget.reset();
          go('/admin/orders');
        }
      },
      async createShiftCode(event) {
        const data = await runWithButton(event.submitter, () => api('shift_codes.create', formToPayload(event.currentTarget)), '保存中...');
        showGlobalMessage(data);
        if (data.success) { event.currentTarget.reset(); this.load(); }
      },
      async disableShiftCode(code, event) {
        const data = await runWithButton(event.currentTarget, () => api('shift_codes.disable', { id: code.id }), '禁用中...');
        showGlobalMessage(data);
        if (data.success) this.load();
      },
      async createTechnician(event) {
        const data = await runWithButton(event.submitter, () => api('technicians.create', formToPayload(event.currentTarget)), '新增中...');
        showGlobalMessage(data);
        if (data.success) {
          event.currentTarget.reset();
          const list = await api('technicians.list', null, 'GET');
          if (list.success) this.technicians = list.data.technicians || [];
        }
      },
      async importTechnicians(event) {
        const data = await runWithButton(event.currentTarget, () => api('technicians.import_fy_users', {}), '导入中...');
        if (data.success && data.data) data.message = `导入 ${data.data.imported_count} 人，跳过 ${data.data.skipped_count} 人`;
        showGlobalMessage(data);
        if (data.success) this.load();
      },
      async bindToken(tech, event) {
        const data = await runWithButton(event.currentTarget, () => api('technicians.bind_token', { technician_id: tech.id }), '生成中...');
        if (data.success) data.message = `绑定码：${data.data.token}，${data.data.expires_in_minutes} 分钟内有效`;
        showGlobalMessage(data);
      }
    },
    mounted() {
      document.addEventListener('click', this.handleOutsideActionClick);
      window.addEventListener('resize', this.closeOrderActions);
      window.addEventListener('scroll', this.closeOrderActions, true);
      this.load();
    },
    unmounted() {
      document.removeEventListener('click', this.handleOutsideActionClick);
      window.removeEventListener('resize', this.closeOrderActions);
      window.removeEventListener('scroll', this.closeOrderActions, true);
    },
    template: `
      <main class="admin-shell">
        <header class="topbar"><a href="#/workbench">飞扬大修</a><span>管理后台</span></header>
        <div class="admin-layout">
          <aside class="admin-nav">
            <a class="admin-tab" :class="{active: tab === 'orders'}" :href="adminHref('orders')">活动与订单</a>
            <a class="admin-tab" :class="{active: tab === 'stats'}" :href="adminHref('stats')">接单统计</a>
            <a class="admin-tab" :class="{active: tab === 'settings'}" :href="adminHref('settings')">活动设置</a>
            <a class="admin-tab" :class="{active: tab === 'shift'}" :href="adminHref('shift')">值班码</a>
            <a class="admin-tab" :class="{active: tab === 'technicians'}" :href="adminHref('technicians')">技术员</a>
          </aside>
          <section class="admin-main">
            <section v-if="tab === 'orders'" class="admin-panel active">
              <div class="section-head"><h1>活动与订单</h1><div class="topbar-actions"><a v-if="selectedActivityId && !trash" class="button" :href="batchCsvHref()">导出 CSV</a><a v-if="selectedActivityId && !trash" class="button" :href="batchExportHref()">批量导出工单</a><button class="button" type="button" @click="load">刷新</button></div></div>
              <div class="admin-split">
                <section class="admin-column">
                  <div class="subhead"><h2>活动</h2></div>
                  <article v-for="activity in activities" :key="activity.id" class="admin-row" :class="{ selected: Number(activity.id) === Number(selectedActivityId) }">
                    <a class="admin-row-main" :href="adminOrdersHref(activity)">
                      <strong>{{ activity.name }}<span v-if="Number(activity.is_locked) === 1" class="lock-badge">🔒 已锁定</span></strong>
                      <span>{{ activity.activity_date }} · {{ Number(activity.order_count || 0) }} 单</span>
                    </a>
                    <div class="admin-row-actions">
                      <button class="button" :class="{ primary: Number(activity.is_current) !== 1, 'danger-button': Number(activity.is_current) === 1 }" type="button" :disabled="Number(activity.is_locked) === 1 && Number(activity.is_current) === 1" @click="Number(activity.is_current) === 1 ? clearCurrent($event) : setCurrent(activity, $event)">{{ Number(activity.is_current) === 1 ? '取消当前' : '设为当前' }}</button>
                      <button class="button" :class="{ 'danger-button': Number(activity.is_locked) !== 1 }" type="button" @click="toggleLock(activity, $event)">{{ Number(activity.is_locked) === 1 ? '解锁' : '锁定' }}</button>
                    </div>
                  </article>
                </section>
                <section class="admin-column wide">
                  <div class="section-head">
                    <h2>{{ selectedActivity ? selectedActivity.name : '订单' }}</h2>
                    <span class="muted">{{ selectedActivity ? selectedActivity.activity_date : '' }}</span>
                  </div>
                  <form class="admin-search-bar" @submit.prevent="submitOrderSearch">
                    <label class="admin-search-field order-no-field">
                      <span>工单编号</span>
                      <input v-model="orderNo" type="search" inputmode="numeric" placeholder="如 0077 / 77" autocomplete="off">
                    </label>
                    <label class="admin-search-field keyword-field">
                      <span>关键词</span>
                      <input v-model="q" type="search" placeholder="姓名、手机号、QQ、学号、宿舍、设备、故障、技术员">
                    </label>
                    <label class="admin-search-field status-field">
                      <span>状态</span>
                      <select v-model="status"><option value="">全部状态</option><option value="waiting_assignment">待技术员接机</option><option value="assigned">已分配</option><option value="repairing">维修中</option><option value="ready_for_pickup">待通知</option><option value="notified">待取机</option><option value="completed">已完成</option><option value="cancelled">已取消</option></select>
                    </label>
                    <div class="admin-search-actions">
                      <button class="button primary" type="submit">查询</button>
                      <button class="button" type="button" @click="resetSearch">重置</button>
                    </div>
                  </form>
                  <div class="admin-search-meta">
                    <div class="admin-view-switch">
                      <button class="button" :class="{ primary: !trash }" type="button" @click="switchTrash(false)">正常工单</button>
                      <button class="button" :class="{ primary: trash }" type="button" @click="switchTrash(true)">回收站</button>
                      <button class="button" type="button" @click="toggleDeletions">{{ showDeletions ? '收起删除记录' : '删除记录' }}</button>
                    </div>
                    <span class="muted">
                      共 {{ totalMatched }} 单<template v-if="truncated">（仅显示前 {{ orders.length }} 单，请缩小范围）</template><template v-if="activeFilterSummary()"> · {{ activeFilterSummary() }}</template><template v-if="trash"> · 回收站</template>
                    </span>
                  </div>
                  <div v-if="showDeletions" class="admin-deletions">
                    <div class="table-head"><span>时间</span><span>动作</span><span>工单</span><span>机主</span><span>操作人</span><span>说明</span></div>
                    <article v-for="row in deletionRecords" :key="row.id" class="table-row deletion-row">
                      <span>{{ row.created_at }}</span>
                      <span class="status-pill" :class="'deletion-' + row.action">{{ row.action === 'soft_delete' ? '移入回收站' : (row.action === 'restore' ? '恢复' : '彻底删除') }}</span>
                      <strong>{{ row.order_no }}</strong>
                      <span>{{ row.customer_name }} {{ row.customer_phone_mask }}</span>
                      <span>{{ row.actor_name || '—' }}</span>
                      <span class="deletion-note">{{ row.reason || row.device_summary || '—' }}<template v-if="Number(row.evidence_count)"> · 留证 {{ row.evidence_count }} 份</template></span>
                    </article>
                    <div v-if="!deletionRecords.length" class="empty">暂无删除记录</div>
                  </div>
                  <div class="admin-table admin-orders-table">
                    <div class="table-head"><span>编号</span><span>状态</span><span>机主</span><span>设备</span><span>技术员</span><span>留证</span><span>操作</span></div>
                    <article v-for="order in orders" :key="order.id" class="table-row">
                      <strong>{{ order.order_no }}</strong>
                      <span class="status-pill" :class="{ 'status-deleted': trash }">{{ trash ? '回收站' : statusLabel(order.status) }}</span>
                      <span>{{ ownerLine(order) }}</span>
                      <span>{{ deviceLine(order) }}</span>
                      <span>{{ order.technician_name || '未分配' }}</span>
                      <span class="evidence-total" :title="'留证总数'">{{ evidenceTotal(order) }}</span>
                      <span class="table-actions"><span class="action-popover-wrap" @click.stop><button class="button action-trigger" type="button" aria-haspopup="menu" :aria-expanded="Number(openActionOrderId) === Number(order.id)" @click="toggleOrderActions(order, $event)">操作</button></span></span>
                    </article>
                    <div v-if="!orders.length" class="empty">{{ trash ? '回收站是空的' : (activeFilterSummary() ? '没有匹配的工单，试试放宽条件' : '暂无订单') }}</div>
                  </div>
                </section>
              </div>
            </section>
            <section v-if="tab === 'stats'" class="admin-panel active">
              <div class="section-head">
                <h1>接单统计</h1>
                <div class="topbar-actions">
                  <button class="button primary" type="button" :disabled="statsBusy" @click="loadStats">{{ statsBusy ? '统计中…' : '生成统计' }}</button>
                  <button class="button" type="button" :disabled="!statsRows.length" @click="exportStatsCsv">导出 CSV</button>
                </div>
              </div>
              <div class="stats-toolbar">
                <label class="admin-search-field">
                  <span>活动</span>
                  <select v-model="selectedActivityId" @change="loadStats">
                    <option v-for="activity in activities" :key="activity.id" :value="Number(activity.id)">{{ activity.name }}</option>
                  </select>
                </label>
                <label class="admin-search-field">
                  <span>起始日期（可选）</span>
                  <input v-model="statsStart" type="date">
                </label>
                <label class="admin-search-field">
                  <span>结束日期（可选）</span>
                  <input v-model="statsEnd" type="date">
                </label>
                <div class="admin-search-actions">
                  <button class="button" type="button" @click="clearStatsDates">清空日期</button>
                </div>
              </div>
              <p class="stats-hint">
                统计口径：<strong>已完成</strong>工单，按<strong>最后一次接手的技术员</strong>归属（转单后算新接手人）。
                志愿时长 = 接单量 × 2 小时。
                <template v-if="statsLoaded">当前：{{ statsSummary.technicians }} 位技术员 / {{ statsSummary.orders }} 单。</template>
              </p>
              <div class="admin-table">
                <div class="table-head stats-head"><span>排名</span><span>ID</span><span>技术员</span><span>校区</span><span>手机号</span><span>接单量</span><span>志愿时长（h）</span></div>
                <article v-for="row in statsRows" :key="row.id" class="table-row stats-row">
                  <strong class="stats-rank">{{ row.rank }}</strong>
                  <span class="muted">{{ row.id }}</span>
                  <span>{{ row.nickname }}</span>
                  <span>{{ row.campus || '—' }}</span>
                  <span>{{ row.phone || '—' }}</span>
                  <span class="num">{{ row.order_count }}</span>
                  <span class="num">{{ row.hours }}</span>
                </article>
                <div v-if="!statsRows.length" class="empty">{{ statsBusy ? '统计中…' : '点击「生成统计」查看结果' }}</div>
              </div>
            </section>
            <section v-if="tab === 'settings'" class="admin-panel active"><div class="section-head"><h1>活动设置</h1></div><form class="form admin-form" @submit.prevent="createActivity"><div class="form-grid two"><label>活动名称<input name="name" required></label><label>活动日期<input type="date" name="activity_date" required></label><label>地点<input name="location"></label><label>备注<textarea name="notes" rows="2"></textarea></label></div><button class="button primary" type="submit">创建活动</button></form></section>
            <section v-if="tab === 'shift'" class="admin-panel active"><div class="section-head"><h1>值班码</h1></div><form class="form admin-form" @submit.prevent="createShiftCode"><div class="form-grid two"><label>名称<input name="label" placeholder="如：5月大修值班码"></label><label>值班码<input name="code" autocomplete="off" required></label><label>过期时间<input type="datetime-local" name="expires_at"></label></div><button class="button primary" type="submit">保存当前大修值班码</button></form><div class="admin-list"><article v-for="code in shiftCodes" :key="code.id" class="admin-row"><div class="admin-row-main"><strong>{{ code.label }}</strong><span>值班码：{{ code.code_plain || '未记录' }}</span><span>{{ code.status === 'active' ? '启用中' : '已禁用' }} · {{ code.activity_name || '未绑定' }} · 使用 {{ Number(code.use_count || 0) }} 次</span><span>过期：{{ code.expires_at || '不过期' }}</span></div><button v-if="code.status === 'active'" class="button" type="button" @click="disableShiftCode(code, $event)">禁用</button></article></div></section>
            <section v-if="tab === 'technicians'" class="admin-panel active"><div class="section-head"><h1>技术员</h1><button class="button primary" type="button" @click="importTechnicians">从 fy_users 导入</button></div><form class="form admin-form" @submit.prevent="createTechnician($event)"><div class="form-grid three"><label>姓名<input name="display_name" required></label><label>手机号<input name="phone" inputmode="numeric"></label><label>校区<input name="campus"></label></div><button class="button primary" type="submit">新增技术员</button></form><div class="admin-list"><article v-for="tech in technicians" :key="tech.id" class="admin-row"><div class="admin-row-main"><strong>{{ tech.display_name }}</strong><span>{{ tech.phone || '未填手机号' }} · {{ tech.campus || '未填校区' }}</span><span>{{ tech.bound_at ? '已绑定微信' : '未绑定微信' }} · 当前活跃订单 {{ Number(tech.active_orders || 0) }} 单</span></div><button class="button" type="button" @click="bindToken(tech, $event)">生成绑定码</button></article></div></section>
          </section>
        </div>
        <div v-if="editOrder" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="editOrder = null"></div>
          <section class="modal-panel modal-panel-wide">
            <div class="section-head"><h1>编辑订单 {{ editOrder.order_no }}</h1><button class="button" type="button" @click="editOrder = null">关闭</button></div>
            <form class="form intake-form" @submit.prevent="submitEdit">
              <input type="hidden" name="order_id" :value="editOrder.id">
              <div class="form-strip"><label>录入位置<select name="position" :value="editOrder.station_no" required><option value="1">1号位</option><option value="4">4号位</option></select></label><label>维修编号<input type="text" :value="editOrder.order_no" readonly></label><label>订单状态<select name="status" :value="editOrder.status"><option value="waiting_assignment">待技术员接机</option><option value="assigned">已分配</option><option value="repairing">维修中</option><option value="ready_for_pickup">待通知</option><option value="notified">待取机</option><option value="completed">已完成</option><option value="cancelled">已取消</option></select></label></div>
              <p class="warn-line compact-warn">手动修改订单状态会写入操作日志（order_status_corrected），用于纠正误操作。正常流程请走各工位按钮。</p>
              <div class="form-grid two">
                <section class="form-section">
                  <h2>机主个人基本信息</h2>
                  <label>姓名<input type="text" name="customer_name" :value="editOrder.customer_name" required></label>
                  <div class="field-group"><span>性别</span><div class="choice-row"><label><input type="radio" name="gender" value="男" :checked="editOrder.gender === '男'"> 男</label><label><input type="radio" name="gender" value="女" :checked="editOrder.gender === '女'"> 女</label></div></div>
                  <label>手机号<input type="tel" name="customer_phone" :value="editOrder.customer_phone" autocomplete="tel" inputmode="numeric" required></label>
                  <label>备用联系人手机号<input type="tel" name="backup_phone" :value="editOrder.backup_phone" inputmode="numeric"></label>
                  <label>就读学院<input type="text" name="college" :value="editOrder.college"></label>
                  <label>居住宿舍<input type="text" name="dormitory" :value="editOrder.dormitory"></label>
                  <label>学号<input type="text" name="student_id" :value="editOrder.student_id"></label>
                  <label>QQ号码<input type="text" name="customer_qq" :value="editOrder.customer_qq" inputmode="numeric"></label>
                </section>
                <section class="form-section">
                  <h2>待修电脑基本信息</h2>
                  <label>设备类型<select name="device_type" :value="editOrder.device_type" required><option value="台式机">台式机</option><option value="笔记本">笔记本</option><option value="一体机">一体机</option><option value="其他">其他</option></select></label>
                  <label>品牌与型号<input type="text" name="device_model" :value="editOrder.device_model"></label>
                  <label>开机密码<input type="text" name="login_password" :value="editOrder.boot_password" autocomplete="off"></label>
                  <label>外带附件<textarea name="accessories" rows="2" maxlength="200" :value="editOrder.accessories"></textarea></label>
                  <label>电脑已经存在的外观及硬件损坏与缺陷<textarea name="existing_damage" rows="2" maxlength="200" :value="editOrder.existing_damage"></textarea></label>
                  <div class="field-group required-confirm"><span>设备保修状态</span><div class="choice-row"><label class="check-line"><input type="radio" name="confirmed_out_of_warranty" value="1" :checked="Number(editOrder.confirmed_out_of_warranty) === 1" required> 已过保</label><label class="check-line"><input type="radio" name="confirmed_out_of_warranty" value="0" :checked="Number(editOrder.confirmed_out_of_warranty) !== 1"> 仍在保修期内</label></div></div>
                </section>
              </div>
              <section class="form-section">
                <h2>所需服务</h2>
                <div class="checkbox-grid">
                  <label><input type="checkbox" name="service_type[]" value="硬件初级检修" :checked="serviceTypes(editOrder.service_types).includes('硬件初级检修')"> 硬件初级检修</label>
                  <label><input type="checkbox" name="service_type[]" value="拆机清洁" :checked="serviceTypes(editOrder.service_types).includes('拆机清洁')"> 拆机清洁</label>
                  <label><input type="checkbox" name="service_type[]" value="数据恢复" :checked="serviceTypes(editOrder.service_types).includes('数据恢复')"> 数据恢复</label>
                  <label><input type="checkbox" name="service_type[]" value="软件、驱动安装" :checked="serviceTypes(editOrder.service_types).includes('软件、驱动安装')"> 软件、驱动安装</label>
                  <label><input type="checkbox" name="service_type[]" value="病毒清除、系统修复" :checked="serviceTypes(editOrder.service_types).includes('病毒清除、系统修复')"> 病毒清除、系统修复</label>
                  <label><input type="checkbox" name="service_type[]" value="系统优化" :checked="serviceTypes(editOrder.service_types).includes('系统优化')"> 系统优化</label>
                </div>
                <div class="form-grid two">
                  <div class="field-group"><span>若维修进行中有必要是否可以采用系统重装</span><div class="choice-row"><label><input type="radio" name="allow_system_reinstall" value="是" :checked="Number(editOrder.allow_reinstall) === 1"> 是</label><label><input type="radio" name="allow_system_reinstall" value="否" :checked="Number(editOrder.allow_reinstall) === 0"> 否</label></div></div>
                  <div class="field-group"><span>在进行系统重装操作时是否可以清空硬盘</span><div class="choice-row"><label><input type="radio" name="allow_disk_format" value="是" :checked="Number(editOrder.allow_format) === 1"> 是</label><label><input type="radio" name="allow_disk_format" value="否" :checked="Number(editOrder.allow_format) === 0"> 否</label></div></div>
                </div>
                <label>故障描述 <span class="required">*</span><textarea name="problem_description" rows="3" required maxlength="500" :value="editOrder.problem_description"></textarea></label>
                <label>需要进行备份的重要数据<textarea name="important_data" rows="2" maxlength="200" :value="editOrder.important_data"></textarea></label>
                <label>对于故障或维修要求的补充描述<textarea name="repair_notes" rows="2" maxlength="200" :value="editOrder.repair_notes"></textarea></label>
              </section>
              <label>备注<textarea name="notes" rows="2" maxlength="200" :value="editOrder.notes"></textarea></label>
              <div class="form-actions"><button class="button" type="button" @click="editOrder = null">取消</button><button class="button primary" type="submit">保存订单</button></div>
            </form>
          </section>
        </div>
        <teleport to="body">
          <div v-if="currentActionOrder" class="floating-action-menu" :style="actionPopoverStyle" role="menu" @click.stop>
            <template v-if="!trash">
              <button class="button" type="button" role="menuitem" @click="openDetail(currentActionOrder)">详情</button>
              <button class="button" type="button" role="menuitem" @click="openEdit(currentActionOrder)">编辑</button>
              <a class="button" role="menuitem" :href="orderExportHref(currentActionOrder)" @click="closeOrderActions">导出</a>
              <button v-if="!['cancelled', 'completed'].includes(currentActionOrder.status)" class="button" type="button" role="menuitem" @click="openCancel(currentActionOrder)">取消订单</button>
              <button class="button danger-button" type="button" role="menuitem" @click="openDelete(currentActionOrder)">删除工单</button>
            </template>
            <template v-else>
              <button class="button" type="button" role="menuitem" @click="openDetail(currentActionOrder)">详情</button>
              <button class="button primary" type="button" role="menuitem" @click="restoreOrder(currentActionOrder, $event)">恢复工单</button>
              <button class="button danger-button" type="button" role="menuitem" @click="openPurge(currentActionOrder)">彻底删除</button>
            </template>
          </div>
        </teleport>
        <div v-if="cancelTarget" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="cancelTarget = null"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>取消订单 {{ cancelTarget.order_no }}</h1><button class="button" type="button" @click="cancelTarget = null">关闭</button></div>
            <form class="form" @submit.prevent="submitCancel">
              <input type="hidden" name="order_id" :value="cancelTarget.id">
              <label>取消原因<textarea name="reason" rows="3"></textarea></label>
              <div class="form-actions"><button class="button" type="button" @click="cancelTarget = null">返回</button><button class="button danger-button" type="submit">确认取消</button></div>
            </form>
          </section>
        </div>
        <div v-if="deleteTarget" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="deleteTarget = null"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>删除工单 {{ deleteTarget.order_no }}</h1><button class="button" type="button" @click="deleteTarget = null">关闭</button></div>
            <form class="form" @submit.prevent="submitDelete">
              <p class="warn-line">删除后工单进入<strong>回收站</strong>：数据和留证文件都会保留，可随时恢复。只有确认是误录/测试单才继续。</p>
              <div class="detail-grid compact-grid">
                <div class="field-row"><span>机主</span><strong>{{ ownerLine(deleteTarget) }}</strong></div>
                <div class="field-row"><span>设备</span><strong>{{ deviceLine(deleteTarget) }}</strong></div>
                <div class="field-row"><span>当前状态</span><strong>{{ statusLabel(deleteTarget.status) }}</strong></div>
                <div class="field-row"><span>留证数量</span><strong>{{ evidenceTotal(deleteTarget) }} 份</strong></div>
              </div>
              <label>删除原因（可选，会记入删除记录）<input v-model="deleteReason" type="text" maxlength="120" placeholder="如：测试单 / 重复录入"></label>
              <div class="form-actions"><button class="button" type="button" @click="deleteTarget = null">返回</button><button class="button danger-button" type="submit">移入回收站</button></div>
            </form>
          </section>
        </div>
        <div v-if="purgeTarget" class="modal" aria-hidden="false">
          <div class="modal-backdrop" @click="purgeTarget = null"></div>
          <section class="modal-panel">
            <div class="section-head"><h1>彻底删除 {{ purgeTarget.order_no }}</h1><button class="button" type="button" @click="purgeTarget = null">关闭</button></div>
            <form class="form" @submit.prevent="submitPurge">
              <p class="warn-line danger-line">此操作<strong>不可恢复</strong>：工单、维修记录、取机签字、短信记录和 {{ evidenceTotal(purgeTarget) }} 份留证文件都会被永久删除。</p>
              <label>请输入工单编号 <code>{{ purgeTarget.order_no }}</code> 确认<input v-model="purgeConfirmNo" type="text" autocomplete="off" :placeholder="purgeTarget.order_no"></label>
              <div class="form-actions"><button class="button" type="button" @click="purgeTarget = null">返回</button><button class="button danger-button" type="submit" :disabled="purgeConfirmNo !== purgeTarget.order_no">永久删除</button></div>
            </form>
          </section>
        </div>
        <div v-if="detail" class="modal" aria-hidden="false"><div class="modal-backdrop" @click="detail = null"></div><section class="modal-panel modal-panel-wide"><div class="section-head"><h1>订单 {{ detail.order.order_no }}</h1><button class="button" type="button" @click="detail = null">关闭</button></div><div class="detail-body"><section class="detail-block"><h2>订单信息</h2><div class="detail-grid"><div class="field-row" v-for="row in [['机主', ownerLine(detail.order)], ['手机号', detail.order.customer_phone], ['设备', deviceLine(detail.order)], ['状态', statusLabel(detail.order.status)], ['开机密码', detail.order.boot_password || '未填'], ['保修状态', Number(detail.order.confirmed_out_of_warranty) === 1 ? '已过保' : '保修期内'], ['故障描述', detail.order.problem_description], ['维修要求', detail.order.repair_notes || '未填'], ['创建时间', detail.order.created_at]]" :key="row[0]"><span>{{ row[0] }}</span><strong>{{ row[1] }}</strong></div></div></section><section class="detail-block"><h2>技术员分配</h2><div class="record-list"><article v-for="row in detail.assignments" class="record-item"><strong>{{ row.technician_name }}</strong><span>{{ assignmentStatusLabel(row.status) }} · {{ row.assigned_at }}</span><p>{{ row.notes || '' }}</p></article><div v-if="!detail.assignments.length" class="empty">暂无记录</div></div></section><section class="detail-block"><h2>维修记录</h2><div class="record-list"><article v-for="row in detail.repair_records" class="record-item"><strong>{{ row.technician_name }}</strong><span>{{ repairResultLabel(row.result) }} · {{ row.submitted_at }}</span><p>诊断：{{ row.diagnosis }}</p><p>方案：{{ row.solution }}</p><p>{{ row.notes || '' }}</p><img v-if="row.technician_signature" class="signature-preview" :src="row.technician_signature" alt="技术员签字"></article><div v-if="!detail.repair_records.length" class="empty">暂无记录</div></div></section><section class="detail-block"><h2>取机记录</h2><div class="record-list"><article v-for="row in detail.pickup_records" class="record-item"><strong>{{ row.pickup_time }}</strong><span>{{ row.handler_name || '系统/旧系统' }}</span><p>{{ row.notes || '' }}</p><img v-if="row.customer_signature" class="signature-preview" :src="row.customer_signature" alt="机主签字"></article><div v-if="!detail.pickup_records.length" class="empty">暂无记录</div></div></section><section class="detail-block"><h2>短信记录</h2><div class="record-list"><article v-for="row in detail.sms_logs" class="record-item"><strong>{{ smsStatusLabel(row.status) }}</strong><span>{{ row.sent_at || row.created_at }}</span><p>{{ row.phone_mask }} · {{ row.content }}</p></article><div v-if="!detail.sms_logs.length" class="empty">暂无记录</div></div></section></div></section></div>
      </main>
    `
  };

  const components = {
    home: HomePage,
    query: CustomerQueryPage,
    login: StaffLoginPage,
    adminLogin: AdminLoginPage,
    workbench: WorkbenchPage,
    intake: IntakePage,
    dispatch: DispatchPage,
    service: ServicePage,
    tech: TechPage,
    wechatOpen: WechatOpenPage,
    admin: AdminPage
  };

  createApp({
    components: { Topbar },
    data() {
      return {
        route: routeFromHash(),
        auth: { staff: null, technician: null, wechat: null },
        authLoaded: false
      };
    },
    computed: {
      pageComponent() {
        if (!this.authLoaded) return null;
        return components[this.route.page] || HomePage;
      },
      pageProps() {
        const staff = this.auth.staff;
        const claim = this.route.params.claim || '';
        if (this.route.page === 'workbench') {
          return {
            staff,
            roleLabel: roleLabelFor(staff),
            canUseOnsite: ['admin', 'duty'].includes(staff?.role || ''),
            stations: stationsFor(staff)
          };
        }
        if (this.route.page === 'tech') {
          return {
            technician: this.auth.technician,
            wechat: this.auth.wechat,
            error: this.route.params.error || '',
            claim,
            techNext: wechatStartHref(claim ? { claim } : {})
          };
        }
        if (this.route.page === 'admin') {
          return { staff, adminTab: this.route.adminTab, routeParams: this.route.params };
        }
        if (this.route.page === 'wechatOpen') {
          return {
            entry: this.route.params.entry || wechatStartHref(claim ? { claim } : {}),
            next: this.route.params.next || techNext(claim ? { claim } : {})
          };
        }
        return { staff };
      }
    },
    methods: {
      async loadAuth(options = {}) {
        const guard = options.guard !== false;
        const silent = options.silent === true;
        const data = await api('auth.me', null, 'GET');
        if (data.success) {
          this.auth = {
            staff: data.data?.staff || null,
            technician: data.data?.technician || null,
            wechat: data.data?.wechat || null
          };
        } else {
          if (!silent) {
            this.auth = { staff: null, technician: null, wechat: null };
            showGlobalMessage(data);
          }
        }
        this.authLoaded = true;
        if (guard) this.guardRoute();
        return this.auth;
      },
      syncRoute() {
        this.route = routeFromHash();
        this.guardRoute();
      },
      guardRoute() {
        if (!this.authLoaded) return;
        // 旧「请在微信内打开」页已废弃：微信内、微信外一律落到技术员登录表单
        if (this.route.page === 'wechatOpen') {
          go('/tech', true);
          return;
        }
        const staffPages = ['workbench', 'intake', 'dispatch', 'service'];
        if (staffPages.includes(this.route.page) && !this.auth.staff) {
          go('/login', true);
          return;
        }
        if (this.route.page === 'admin' && !this.auth.staff) {
          go('/admin-login', true);
          return;
        }
        if (this.route.page === 'admin' && this.auth.staff?.role !== 'admin') {
          go('/workbench', true);
          return;
        }
        if (this.route.page === 'admin' && this.route.slug === 'admin') {
          go('/admin/orders', true);
          return;
        }
        const role = this.auth.staff?.role || '';
        const routeRoles = {
          intake: ['admin', 'duty', 'intake'],
          dispatch: ['admin', 'duty', 'dispatcher'],
          service: ['admin', 'duty', 'service']
        };
        if (routeRoles[this.route.page] && !routeRoles[this.route.page].includes(role)) {
          go('/workbench', true);
          return;
        }
        // 技术员未登录时停留在 #/tech 显示统一口令登录表单，不再强制跳公众号授权
      }
    },
    mounted() {
      window.FDX_REFRESH_AUTH = (options) => this.loadAuth(options);
      window.FDX_GET_AUTH = () => this.auth;
      window.addEventListener('hashchange', this.syncRoute);
      if (!window.location.hash) {
        go('/', true);
      }
      this.loadAuth();
    },
    unmounted() {
      window.removeEventListener('hashchange', this.syncRoute);
      delete window.FDX_REFRESH_AUTH;
      delete window.FDX_GET_AUTH;
    },
    template: `
      <div>
        <main v-if="!authLoaded" class="shell compact"><section class="card"><h1>飞扬大修</h1></section></main>
        <component v-if="pageComponent" :is="pageComponent" v-bind="pageProps" :key="route.slug + ':' + route.queryString"></component>
      </div>
    `
  }).component('Topbar', Topbar).component('CurrentOrdersPanel', CurrentOrdersPanel).mount('#vueApp');
})();
