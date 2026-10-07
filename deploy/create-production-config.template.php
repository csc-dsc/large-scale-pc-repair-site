<?php
// 脱敏模板：真实凭据由服务端受控配置提供，不入库。
return array (
  'db' => array (
    'host' => 'mysql',
    'dbname' => 'foc',
    'username' => 'foc',
    'password' => getenv('FDX_DB_PASSWORD') ?: '',
    'charset' => 'utf8mb4',
  ),
  'wechat' => array (
    'appid' => getenv('FDX_WECHAT_APPID') ?: '',
    'secret' => getenv('FDX_WECHAT_SECRET') ?: '',
    'oauth_callback_base' => 'https://focapp.feiyang.ac.cn/api/index.php',
    'scope' => 'snsapi_base',
  ),
  'security' => array (
    'session_name' => 'FDXSESSID',
    'cookie_secure' => true,
    'encryption_key' => getenv('FDX_ENCRYPTION_KEY') ?: '',
  ),
  'fyauth' => array (
    'issuer' => 'https://account.feiyang.ac.cn',
    'client_secret' => getenv('FDX_FYAUTH_CLIENT_SECRET') ?: '',
    'redirect_uri' => 'https://focapp.feiyang.ac.cn/auth/callback.php',
  ),
  'fusion' => array (
    'owner_auth_mode' => 'bearer',
    'userinfo_url' => 'https://focapi.feiyang.ac.cn/v1/status/getSelf.php',
  ),
  'step06' => array (
    'enabled' => true,
    'legacy_426' => false,
    'duty_ttl_hours' => 4,
  ),
);
