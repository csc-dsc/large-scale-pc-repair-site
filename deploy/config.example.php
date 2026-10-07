<?php
return [
    'db' => [
        'host' => 'mysql',
        'dbname' => 'foc',
        'username' => 'foc',
        'password' => getenv('FDX_DB_PASSWORD') ?: '',
        'charset' => 'utf8mb4',
    ],
    'wechat' => [
        'appid' => getenv('FDX_WECHAT_APPID') ?: '',
        'secret' => getenv('FDX_WECHAT_SECRET') ?: '',
        'oauth_callback_base' => 'https://focapp.feiyang.ac.cn/public/newrepair/api/index.php',
        'scope' => 'snsapi_base',
    ],
    'security' => [
        'session_name' => 'FDXSESSID',
        'cookie_secure' => true,
        'bind_token_ttl_minutes' => 30,
        'technician_cookie_name' => 'FDXTECH',
        'technician_cookie_ttl_seconds' => 60 * 60 * 24 * 30,
        'auth_cookie_key' => getenv('FDX_AUTH_COOKIE_KEY') ?: '',
        'encryption_key' => getenv('FDX_ENCRYPTION_KEY') ?: '',
    ],
];
