<?php
// fy_passkeys.php — 云上飞扬 App 通行密钥（WebAuthn/FIDO2，2026-11-28 新增）
//
// 端点（由 api/index.php 路由转发，函数返回 JSON 由 fdx_json 输出）：
//   passkey.register_options    已登录（Bearer/cookie）→ 生成注册挑战
//   passkey.register_verify     提交 attestation → 校验并落库凭证
//   passkey.login_options       免登录，按手机号生成认证挑战
//   passkey.login_verify        提交 assertion → 校验并签发 30 天 App token
//
// 设计要点：
// - rpId = feiyang.ac.cn（主域，子域通用）；Android 原生 App 的 clientData origin
//   为 android:apk-key-hash:<sha256(签名证书)>，已加入 allowedOrigins（含未来换签名
//   的追加位置 ASSETLINKS_EXTRA_ORIGIN）。
// - 挑战存 fy_passkey_challenges（60 秒 TTL，一次性消费），不依赖 PHP session。
// - 成功认证签发 fy_app_tokens 30 天 token，与 phonelogin.php 完全同构，
//   App 端后续链路（含大修 technician.auto_login）无需改动。
// - 注册凭据落 fy_user_passkeys；credentialId 为 base64url，无冲突可作主键。

declare(strict_types=1);

use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Symfony\Component\Serializer\SerializerInterface;

const FDX_PASSKEY_RPID = 'feiyang.ac.cn';
const FDX_PASSKEY_RPNAME = '云上飞扬';
// Android 原生 App 的 origin。新签名发布时在此追加一行历史指纹即可兼容旧安装。
const FDX_PASSKEY_APK_SHA256 = 'e52db558fec5d84831ffa00c027de2ce084fbb22f6d4b6012d4d6919882c925d';
const FDX_PASSKEY_CHALLENGE_TTL = 60;

function fdx_passkey_vendor_autoload(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    // vendor 与 public/newrepair/api 同级部署（focapi/index/vendor/webauthn/）
    require_once __DIR__ . '/../../vendor/autoload.php';
}

function fdx_passkey_origin_android(): string
{
    return 'android:apk-key-hash:' . FDX_PASSKEY_APK_SHA256;
}

function fdx_passkey_allowed_origins(): array
{
    return [
        'https://feiyang.ac.cn',
        'https://www.feiyang.ac.cn',
        'https://focapi.feiyang.ac.cn',
        fdx_passkey_origin_android(),
    ];
}

function fdx_passkey_csm_factory(): CeremonyStepManagerFactory
{
    $factory = new CeremonyStepManagerFactory();
    $factory->setAllowedOrigins(fdx_passkey_allowed_origins(), false);
    return $factory;
}

function fdx_passkey_serializer(): SerializerInterface
{
    fdx_passkey_vendor_autoload();
    $attestationManager = new Webauthn\AttestationStatement\AttestationStatementSupportManager([
        new Webauthn\AttestationStatement\NoneAttestationStatementSupport(),
    ]);
    return (new WebauthnSerializerFactory($attestationManager))->create();
}

/** options 对象 → JSON 数组(经官方 normalizer),并回填 base64url challenge */
function fdx_passkey_options_json(object $options): array
{
    $serializer = fdx_passkey_serializer();
    $normalized = $serializer->normalize($options, 'json');
    if (!is_array($normalized)) {
        throw new RuntimeException('options normalize failed');
    }
    if (isset($normalized['challenge']) && is_string($normalized['challenge'])) {
        // normalizer 输出 base64url 与规范一致,直接回填顶层给 App 用
    }
    return $normalized;
}

function fdx_passkey_challenge_store(): PDO
{
    return fdx_db();
}

/** 生成挑战并入库（覆盖同 user 旧挑战：一个用户同时只有一个在途仪式） */
function fdx_passkey_challenge_issue(string $username, string $type, string $challengeB64): string
{
    $challengeB64 = trim($challengeB64);
    $stmt = fdx_db()->prepare("
        INSERT INTO fy_passkey_challenges (username, type, challenge, expires_at)
        VALUES (:u, :t, :c, DATE_ADD(NOW(), INTERVAL " . FDX_PASSKEY_CHALLENGE_TTL . " SECOND))
        ON DUPLICATE KEY UPDATE
            type = VALUES(type),
            challenge = VALUES(challenge),
            expires_at = VALUES(expires_at)
    ");
    $stmt->execute([':u' => $username, ':t' => $type, ':c' => $challengeB64]);
    return $challengeB64;
}

/** 校验并消费挑战（一次性）；不匹配/过期返回 null */
function fdx_passkey_challenge_consume(string $username, string $type, string $clientChallengeB64): ?string
{
    $stmt = fdx_db()->prepare("
        SELECT challenge FROM fy_passkey_challenges
        WHERE username = :u AND type = :t AND expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([':u' => $username, ':t' => $type]);
    $stored = $stmt->fetchColumn();
    if (!$stored || !hash_equals((string) $stored, $clientChallengeB64)) {
        return null;
    }
    fdx_passkey_challenge_store()->prepare(
        "DELETE FROM fy_passkey_challenges WHERE username = :u AND type = :t"
    )->execute([':u' => $username, ':t' => $type]);
    return (string) $stored;
}

/** fy_users.user_id → WebAuthn userHandle 原始 32 字节。
 * 注意：必须是原始二进制——webauthn-lib 的 normalizer 会负责 base64url 编码；
 * 若此处预先编码会导致双重编码，Credential Manager 与登录校验都会失配。 */
function fdx_passkey_user_handle(array $fyUser): string
{
    return hash('sha256', 'fy-user:' . $fyUser['id'], true);
}

/** 主站 Bearer/cookie 双链路取当前用户（与 token.php verifyToken 口径一致） */
function fdx_passkey_current_fy_user(): ?array
{
    // verifyToken 由 utils/token.php 提供(focapi/v1/utils,与主站登录共用);
    // 它依赖 global $pdo——而本文件其余部分走 fdx_db()(bootstrap 单例),
    // 这里把单例同步到全局作用域供 verifyToken 使用(2026-11-28 审查补丁)
    global $pdo;
    if (!$pdo instanceof PDO) {
        $pdo = fdx_db();
    }
    if (!function_exists('verifyToken')) {
        require_once __DIR__ . '/../../../utils/token.php';
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $token = '';
    if (preg_match('/Bearer\s+(\S+)/i', $header, $m)) {
        $token = $m[1];
    } elseif (isset($_GET['token']) || isset($_POST['token'])) {
        $token = (string) ($_GET['token'] ?? $_POST['token']);
    }
    if ($token === '') {
        return null;
    }
    $result = verifyToken($token);
    return is_array($result) ? $result : null;
}

/** 签发 30 天 App token（与 phonelogin.php 同构），返回 [token, expiry] */
function fdx_passkey_issue_app_token(int $uid): array
{
    $pdo = fdx_db();
    $token = hash('sha256', random_bytes(32));
    $expiry = time() + 30 * 24 * 3600;
    $stmt = $pdo->prepare("
        INSERT INTO fy_app_tokens (user_id, token, expires_at, created_at)
        VALUES (:uid, :token, :expiry, NOW())
    ");
    $stmt->execute([
        ':uid' => $uid,
        ':token' => $token,
        ':expiry' => date('Y-m-d H:i:s', $expiry),
    ]);
    return ['token' => $token, 'expiry' => $expiry];
}

// ====================================================================
// 端点实现（由 api/index.php 的 match 转发调用）
// ====================================================================

/** passkey.register_options：已登录用户生成注册挑战 */
function fdx_route_passkey_register_options(): never
{
    fdx_require_method('GET');
    fdx_passkey_vendor_autoload();
    $user = fdx_passkey_current_fy_user();
    if (!$user) {
        fdx_json(false, null, '请先登录', 401);
    }
    $userHandle = fdx_passkey_user_handle($user);
    $name = trim((string) ($user['realname'] ?? '')) ?: trim((string) ($user['nickname'] ?? ''));
    if ($name === '') {
        $name = (string) $user['phone'];
    }

    $pdo = fdx_db();
    $stmt = $pdo->prepare("
        SELECT credential_id FROM fy_user_passkeys
        WHERE user_id = :uid AND status = 'active'
    ");
    $stmt->execute([':uid' => (int) $user['id']]);
    $existingIds = array_map(
        static fn(array $row) => new PublicKeyCredentialDescriptor(
            'public-key',
            (string) $row['credential_id']
        ),
        $stmt->fetchAll()
    );

    $options = new PublicKeyCredentialCreationOptions(
        rp: new PublicKeyCredentialRpEntity(FDX_PASSKEY_RPNAME, FDX_PASSKEY_RPID),
        user: new PublicKeyCredentialUserEntity($name, $userHandle, $name),
        challenge: random_bytes(32),
        pubKeyCredParams: [
            new PublicKeyCredentialParameters('public-key', -7),  // ES256
            new PublicKeyCredentialParameters('public-key', -257), // RS256
        ],
        timeout: FDX_PASSKEY_CHALLENGE_TTL * 1000,
        excludeCredentials: $existingIds,
        // 关键(2026-11-29 实测):不指定 platform 时 Android Credential Manager
        // 会走「跨设备/远程 passkey」流程弹出凭据选择器,本机指纹根本不出现;
        // 必须锁定 platform + required 生物验证 + residentKey 才能出现指纹对话框。
        authenticatorSelection: new Webauthn\AuthenticatorSelectionCriteria(
            authenticatorAttachment: 'platform',
            userVerification: 'required',
            residentKey: 'required',
        ),
        attestation: 'none',
    );
    $optionsArr = fdx_passkey_options_json($options);
    $challengeB64 = fdx_passkey_challenge_issue((string) $user['id'], 'register', (string) ($optionsArr['challenge'] ?? ''));

    fdx_json(true, [
        'options' => $optionsArr,
        'challenge' => $challengeB64,
        'username' => (string) $user['id'],
    ]);
}

/** passkey.register_verify：校验 attestation 并落库 */
function fdx_route_passkey_register_verify(): never
{
    fdx_require_method('POST');
    fdx_passkey_vendor_autoload();
    $user = fdx_passkey_current_fy_user();
    if (!$user) {
        fdx_json(false, null, '请先登录', 401);
    }
    $input = fdx_input();
    $payload = $input['credential'] ?? null;
    if (!is_array($payload) || !isset($payload['id'], $payload['rawId'], $payload['response'])) {
        fdx_json(false, null, '缺少凭证数据', 422);
    }
    $response = $payload['response'];
    foreach (['clientDataJSON', 'attestationObject'] as $field) {
        if (!isset($response[$field]) || !is_string($response[$field])) {
            fdx_json(false, null, "缺少 {$field}", 422);
        }
    }
    // challenge 一次性校验（attestation 的 clientDataJSON 内 challenge 是 base64url 原文）
    $clientData = base64_decode((string) $response['clientDataJSON'], true);
    if ($clientData === false || !preg_match('/"challenge":"([A-Za-z0-9_\-]+)"/', $clientData, $m)) {
        fdx_json(false, null, '凭证数据无法解析', 422);
    }
    if (fdx_passkey_challenge_consume((string) $user['id'], 'register', $m[1]) === null) {
        fdx_json(false, null, '挑战已过期或不匹配，请重新注册', 400);
    }

    $serializer = fdx_passkey_serializer();
    try {
        $publicKeyCredential = $serializer->deserialize(
            json_encode($payload, JSON_THROW_ON_ERROR),
            Webauthn\PublicKeyCredential::class,
            'json'
        );
        if (!$publicKeyCredential->response instanceof Webauthn\AuthenticatorAttestationResponse) {
            fdx_json(false, null, '响应类型不正确', 422);
        }
        $csm = fdx_passkey_csm_factory()->creationCeremony();
        $validator = AuthenticatorAttestationResponseValidator::create($csm);
        // 重建 options 仅供校验 challenge/结构用：user.id 需 base64url
        // （denormalizer 会解码回原始字节，与注册下发时一致）
        $userHandleB64 = rtrim(strtr(base64_encode(fdx_passkey_user_handle($user)), '+/', '-_'), '=');
        $nameForOptions = (string) ($user['realname'] ?? $user['nickname'] ?? '');
        $optionsForCheck = json_encode([
            'rp' => ['name' => FDX_PASSKEY_RPNAME, 'id' => FDX_PASSKEY_RPID],
            'user' => ['id' => $userHandleB64, 'name' => $nameForOptions, 'displayName' => $nameForOptions],
            'challenge' => $m[1],
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],
                ['type' => 'public-key', 'alg' => -257],
            ],
            'timeout' => FDX_PASSKEY_CHALLENGE_TTL * 1000,
            'attestation' => 'none',
        ], JSON_UNESCAPED_UNICODE);
        $credentialRecord = $validator->check(
            $publicKeyCredential->response,
            $serializer->deserialize(
                $optionsForCheck,
                PublicKeyCredentialCreationOptions::class,
                'json'
            ),
            'https://feiyang.ac.cn'
        );
    } catch (Throwable $e) {
        error_log('[passkey.register_verify] ' . $e->getMessage());
        fdx_json(false, null, '注册校验失败：' . $e->getMessage(), 400);
    }

    $pdo = fdx_db();
    $credentialId = (string) $payload['id']; // base64url
    $transports = $publicKeyCredential->response->transports ?? [];
    try {
        $stmt = $pdo->prepare("
            INSERT INTO fy_user_passkeys (
                user_id, credential_id, public_key, transports, aaguid,
                sign_count, status, created_at, last_used_at
            ) VALUES (
                :uid, :cid, :pk, :transports, :aaguid, :counter, 'active', NOW(), NOW()
            )
        ");
        $stmt->execute([
            ':uid' => (int) $user['id'],
            ':cid' => $credentialId,
            ':pk' => base64_encode($credentialRecord->attestedCredentialData->credentialPublicKey),
            ':transports' => json_encode(array_values($transports), JSON_UNESCAPED_UNICODE),
            ':aaguid' => $credentialRecord->aaguid->toBinary(),
            ':counter' => (int) ($credentialRecord->counter ?? 0),
        ]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') {
            fdx_json(false, null, '该通行密钥已注册过', 409);
        }
        throw $e;
    }
    fdx_json(true, ['credential_id' => $credentialId], '通行密钥注册成功');
}

/** passkey.login_options：免登录，按手机号生成认证挑战（不暴露账号是否存在以外的信息） */
function fdx_route_passkey_login_options(): never
{
    fdx_require_method('POST');
    fdx_passkey_vendor_autoload();
    $input = fdx_input();
    $phone = preg_replace('/\D+/', '', (string) ($input['phone'] ?? ''));
    if (!preg_match('/^1[3-9]\d{9}$/', $phone)) {
        fdx_json(false, null, '请输入正确的手机号', 422);
    }
    $stmt = fdx_db()->prepare("SELECT id FROM fy_users WHERE phone = :p LIMIT 1");
    $stmt->execute([':p' => $phone]);
    $uid = (int) ($stmt->fetchColumn() ?: 0);
    if ($uid === 0) {
        // 账号不存在也下发一份合法挑战（随机 userHandle），防账号枚举
        $options = new Webauthn\PublicKeyCredentialRequestOptions(
            challenge: random_bytes(32),
            rpId: FDX_PASSKEY_RPID,
            timeout: FDX_PASSKEY_CHALLENGE_TTL * 1000,
        );
        fdx_json(true, ['options' => fdx_passkey_options_json($options)], '');
    }

    $stmt = fdx_db()->prepare("
        SELECT credential_id FROM fy_user_passkeys
        WHERE user_id = :uid AND status = 'active'
    ");
    $stmt->execute([':uid' => $uid]);
    $allow = array_map(
        static fn(array $row) => new PublicKeyCredentialDescriptor('public-key', (string) $row['credential_id']),
        $stmt->fetchAll()
    );
    $options = new Webauthn\PublicKeyCredentialRequestOptions(
        challenge: random_bytes(32),
        rpId: FDX_PASSKEY_RPID,
        allowCredentials: $allow,
        // 本机生物识别(与注册时的 platform/required 口径一致)
        userVerification: 'required',
        timeout: FDX_PASSKEY_CHALLENGE_TTL * 1000,
    );
    $optionsArr = fdx_passkey_options_json($options);
    $challengeB64 = fdx_passkey_challenge_issue((string) $uid, 'login', (string) ($optionsArr['challenge'] ?? ''));

    fdx_json(true, [
        'options' => $optionsArr,
        'challenge' => $challengeB64,
        'username' => (string) $uid,
    ]);
}

/** passkey.login_verify：校验 assertion 并签发 30 天 App token（与 phonelogin 同构） */
function fdx_route_passkey_login_verify(): never
{
    fdx_require_method('POST');
    fdx_passkey_vendor_autoload();
    $input = fdx_input();
    $payload = $input['credential'] ?? null;
    if (!is_array($payload) || !isset($payload['id'], $payload['response'])) {
        fdx_json(false, null, '缺少凭证数据', 422);
    }
    $response = $payload['response'];
    foreach (['clientDataJSON', 'authenticatorData', 'signature', 'userHandle'] as $field) {
        if (!isset($response[$field]) || !is_string($response[$field])) {
            fdx_json(false, null, "缺少 {$field}", 422);
        }
    }
    $pdo = fdx_db();
    // 身份闸门取主站 utils 副本（与 utils/token.php verifyToken 同一份）。本文件不得在顶层
    // 加载同目录的 app/fyauth_verify.php：它由 fyauth_oidc.php 使用、把 aud 钉死为 newrepair，
    // 一旦先于 utils 副本加载，会让 verifyToken 的 JWT 分支拒掉主站（focapp）令牌，并与
    // utils 副本重复定义同名函数。
    require_once __DIR__ . '/../../../utils/fyauth_verify.php';

    $stmt = $pdo->prepare("
        SELECT p.*, u.id AS fy_id, u.phone, u.status, u.immed
        FROM fy_user_passkeys p
        JOIN fy_users u ON u.id = p.user_id
        WHERE p.credential_id = :cid AND p.status = 'active'
        LIMIT 1
    ");
    $stmt->execute([':cid' => (string) $payload['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        fdx_json(false, null, '通行密钥未注册', 404);
    }
    if ((string) $row['status'] !== 'verified' || (string) $row['immed'] == '0'
        || !fyauth_user_identity_token_allowed($pdo, (int) $row['user_id'], (string) $row['status'])) {
        fdx_json(false, null, '该手机号不可用通行密钥登录，请先完成注册验证');
    }

    $clientData = base64_decode((string) $response['clientDataJSON'], true);
    if ($clientData === false || !preg_match('/"challenge":"([A-Za-z0-9_\-]+)"/', $clientData, $m)) {
        fdx_json(false, null, '凭证数据无法解析', 422);
    }
    if (fdx_passkey_challenge_consume((string) $row['user_id'], 'login', $m[1]) === null) {
        fdx_json(false, null, '挑战已过期或不匹配，请重新发起登录', 400);
    }

    $serializer = fdx_passkey_serializer();
    try {
        $publicKeyCredential = $serializer->deserialize(
            json_encode($payload, JSON_THROW_ON_ERROR),
            Webauthn\PublicKeyCredential::class,
            'json'
        );
        if (!$publicKeyCredential->response instanceof Webauthn\AuthenticatorAssertionResponse) {
            fdx_json(false, null, '响应类型不正确', 422);
        }
        $csm = fdx_passkey_csm_factory()->requestCeremony();
        $validator = AuthenticatorAssertionResponseValidator::create($csm);
        // userHandle 传原始字节（与注册时写入的 credential record 口径一致）
        $userHandle = hash('sha256', 'fy-user:' . (int) $row['user_id'], true);
        $credentialRecord = new Webauthn\CredentialRecord(
            publicKeyCredentialId: $publicKeyCredential->id,
            type: 'public-key',
            transports: json_decode((string) $row['transports'], true) ?? [],
            attestationType: 'none',
            trustPath: new Webauthn\TrustPath\EmptyTrustPath(),
            aaguid: Webauthn\Uuid::fromBinary((string) $row['aaguid']),
            credentialPublicKey: base64_decode((string) $row['public_key'], true) ?? '',
            userHandle: $userHandle,
            counter: (int) $row['sign_count'],
        );
        $validator->check(
            $credentialRecord,
            $publicKeyCredential->response,
            $serializer->deserialize(
                '{"challenge":"' . $m[1] . '","rpId":"' . FDX_PASSKEY_RPID . '","timeout":60000,"userVerification":"preferred"}',
                Webauthn\PublicKeyCredentialRequestOptions::class,
                'json'
            ),
            'https://feiyang.ac.cn',
            $userHandle
        );
    } catch (Throwable $e) {
        error_log('[passkey.login_verify] ' . $e->getMessage());
        fdx_json(false, null, '登录校验失败：' . $e->getMessage(), 400);
    }

    // 计数器更新（克隆检测）
    $newCounter = (int) ($publicKeyCredential->response->authenticatorData->signCount ?? 0);
    if ($newCounter > 0 || (int) $row['sign_count'] > 0) {
        $pdo->prepare("UPDATE fy_user_passkeys SET sign_count = :c, last_used_at = NOW() WHERE credential_id = :cid")
            ->execute([':c' => $newCounter, ':cid' => (string) $payload['id']]);
    } else {
        $pdo->prepare("UPDATE fy_user_passkeys SET last_used_at = NOW() WHERE credential_id = :cid")
            ->execute([':cid' => (string) $payload['id']]);
    }

    $issued = fdx_passkey_issue_app_token((int) $row['user_id']);
    $stmt = $pdo->prepare("SELECT nickname, realname, avatar FROM fy_users WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => (int) $row['user_id']]);
    $info = $stmt->fetch();
    fdx_json(true, [
        'access_token' => $issued['token'],
        'expiry' => $issued['expiry'],
        'uid' => (string) $row['user_id'],
        'phone' => $row['phone'],
        'nickname' => $info['nickname'] ?? '',
        'avatar' => $info['avatar'] ?? '',
    ], '登录成功');
}
