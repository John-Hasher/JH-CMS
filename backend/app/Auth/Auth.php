<?php
declare(strict_types=1);
namespace JH\Auth;

use JH\Http;
use JH\DB\Dbexec;
use JH\Misc\RandomStringGenerator as RSG;
use JH\Common\Time as T;
use JH\Common\Config;
use lbuchs\WebAuthn\WebAuthn;
use JH\Common\Mail;
use JH\Language;
use JH\Log;
use JH\Init\Init;
use JH\Network\Network;
use JH\Security\SessionRegistry;
use JH\User\AccountControl;
use JH\User\AccountSettings;

class Auth
{

public static function logoutCookie():void
{
    $CURUSER = HTTP::getSession('CURUSER');
    $sid = HTTP::session()->getId();
    if ($CURUSER && isset($CURUSER['id'])) {
        SessionRegistry::remove((int) $CURUSER['id'], $sid);
        Init::invalidateAuthState((int) $CURUSER['id']);
        new Dbexec()->run("UPDATE users SET last_login = ? WHERE id = ?",[T::datetimeNow(), $CURUSER['id']],"STATUS");
    }
    HTTP::session()->invalidate();
}

protected static function loginCookie(int $id, bool $udb = true): void
{
    $db = new Dbexec(true);

    // Regenerate session ID to prevent session fixation attacks
    $oldSid = HTTP::session()->getId();
    HTTP::session()->migrate(true);

    // Set standard session attributes
    HTTP::setSession('uid', $id);
    $ua = (string) HTTP::request()->headers->get('User-Agent', '');
    HTTP::setSession('uagent', $ua);
    HTTP::setSession('logged', 'yes');
    HTTP::setSession('ltime', time());

    // Generate random session token & separate AJAX CSRF token
    $gen = new RSG();
    $token = $gen->generate(26);
    HTTP::setSession('ajax_csrf', bin2hex(random_bytes(32)));

    if ($token) {
        HTTP::setSession('utoken', $token);
        $db->run("UPDATE auth SET token = ? WHERE id = ?", [$token, $id], "STATUS");
    }
    HTTP::setSession('urefresh', 0);
    Init::invalidateAuthState($id);
    SessionRegistry::register($id, HTTP::session()->getId(), (string) Network::getIP(), $ua, $oldSid);

    // Update database records if requested
    if ($udb) { // Fixed: Changed from isset($udb) so boolean false is respected
        $db->run("UPDATE users SET last_login = ? WHERE id = ?", [T::datetimeNow(), $id], "STATUS");
    }
}

public static function authUser(string $t): int
{
    $expected = self::getAToken();
    if (!\is_string($expected) || $expected === '' || $t === '') {
        return 0;
    }
    return hash_equals($expected, $t) ? 1 : 0;
}

public static function getAToken(): string|false
{
    $CURUSER = Http::getSession('CURUSER');
    if (!\is_array($CURUSER) || (int) ($CURUSER['id'] ?? 0) <= 0) {
        return false;
    }
    $ajaxToken = Http::getSession('ajax_csrf');
    if (!\is_string($ajaxToken) || $ajaxToken === '') {
        $ajaxToken = bin2hex(random_bytes(32));
        Http::setSession('ajax_csrf', $ajaxToken);
    }
    return $ajaxToken;
}

public static function twoFactorPending(): bool
{
    $p = Http::getSession('twofa_pending', null);
    if (!\is_array($p) || time() - (int) ($p['time'] ?? 0) >= 300 || (int) ($p['tries'] ?? 0) >= 5) {
        return false;
    }
    $uid = (int) ($p['id'] ?? 0);
    if ($uid <= 0) {
        return false;
    }
    $cacheTries = (int) (Init::cache()->Get('twofa_tries_' . $uid) ?: 0);
    return $cacheTries < 5;
}

public static function cancelTwoFactor(): void
{
    Http::setSession('twofa_pending', null);
}

/** Second login step: a valid authenticator or recovery code completes the pending login. */
public static function completeTwoFactor(string $code): array
{
    $lang = Language::service();
    if (!self::twoFactorPending()) {
        self::cancelTwoFactor();
        return ["status" => false, "expired" => true, "msg" => $lang->trans('login.2fa.expired', [], 'auth')];
    }
    $p   = Http::getSession('twofa_pending');
    $uid = (int) ($p['id'] ?? 0);
    $cache = Init::cache();
    $triesKey = 'twofa_tries_' . $uid;

    if (!(new TwoFactor())->verify($uid, $code)) {
        $p['tries'] = (int) ($p['tries'] ?? 0) + 1;
        Http::setSession('twofa_pending', $p);
        $cache->Set($triesKey, (int) ($cache->Get($triesKey) ?: 0) + 1, 300);
        return ["status" => false, "msg" => $lang->trans('login.2fa.invalid', [], 'auth')];
    }

    // Re-check account status/bans immediately before issuing session
    $db = new Dbexec(true);
    $acct = $db->run("SELECT status, enabled FROM users WHERE id = ?", [$uid], 'FETCH');
    if (!\is_array($acct) || ($acct['status'] ?? '') !== 'confirmed' || ($acct['enabled'] ?? 'no') !== 'yes'
        || ($blocked = (new AccountControl($db))->loginBlock($uid)) !== null) {
        self::cancelTwoFactor();
        return ["status" => false, "msg" => $blocked ?? $lang->trans('login.disabled', [], 'auth')];
    }

    $cache->delete($triesKey);
    self::cancelTwoFactor();
    self::loginCookie($uid);
    return ["status" => true, "msg" => "success"];
}

public static function userLogin(string $name, string $pass, string $method = "NORM"): array
{
    $db = new Dbexec();
    $lang = Language::service();
    $config = Config::siteConfig();
    $maxAttempts = max(0, (int) ($config['login_max_attempts'] ?? 5));

    // Rate-limit password attempts by IP (max 20 failures per 15 minutes)
    $cache = Init::cache();
    $ipKey = 'login_ip_' . hash('sha256', (string) Network::getIP());
    if ((int) ($cache->Get($ipKey) ?: 0) >= 20) {
        return ["status" => false, "msg" => $lang->trans('login.incorrect', [], 'auth')];
    }

    // Fetch user record
    $row = $db->run(
        "SELECT users.id AS id, users.username, users.email, auth.password, users.status, users.enabled,
                COALESCE(auth.failed_logins, 0) AS failed_logins,
                COALESCE(auth.password_locked, 0) AS password_locked,
                auth.locked_until
         FROM users
         LEFT JOIN auth ON users.id = auth.id
         WHERE username = ?",
        [$name],
        "FETCH"
    );

    // Always run Argon2id verify to normalize timing even when username does not exist
    $dummyHash = '$argon2id$v=19$m=65536,t=4,p=1$AAAAAAAAAAAAAAAAAAAAAA$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    $hashToCheck = \is_array($row) && !empty($row['password']) ? (string) $row['password'] : $dummyHash;
    $verifiedHash = password_verify($pass, $hashToCheck);
    $isValidPassword = \is_array($row) && !empty($row['password']) && $verifiedHash;

    if (\is_array($row) && $maxAttempts > 0) {
        $lockedUntilRaw = $row['locked_until'] ?? null;
        $lockedUntilTs = is_string($lockedUntilRaw) && $lockedUntilRaw !== '' ? strtotime($lockedUntilRaw) : false;
        $isTempLocked = $lockedUntilTs !== false && $lockedUntilTs > time();
        $isManualLocked = (int) ($row['password_locked'] ?? 0) === 1 && ($lockedUntilRaw === null || $lockedUntilRaw === '');
        if ($isTempLocked || $isManualLocked) {
            return [
                "status" => false,
                "locked" => true,
                "msg" => $lang->trans('login.incorrect', [], 'auth'),
            ];
        }
        if ($lockedUntilTs !== false && $lockedUntilTs <= time()) {
            $db->run("UPDATE auth SET password_locked = 0, locked_until = NULL WHERE id = ?", [(int) $row['id']]);
            $row['password_locked'] = 0;
            $row['locked_until'] = null;
        }
    }

    // 2. Clear Routing Logic
    if (!$row || !$isValidPassword) {
        $cache->Set($ipKey, (int) ($cache->Get($ipKey) ?: 0) + 1, 900);
        if (\is_array($row) && $maxAttempts > 0) {
            $userId = (int) $row['id'];
            $prevAttempts = (int) ($row['failed_logins'] ?? 0);
            $nextAttempts = $prevAttempts + 1;
            if ($nextAttempts >= $maxAttempts) {
                $step = min(2, intdiv($nextAttempts - $maxAttempts, $maxAttempts));
                $lockMinutes = [15, 30, 60][$step] ?? 60;
                $db->run(
                    "UPDATE auth SET failed_logins = ?, password_locked = 1, locked_until = DATE_ADD(NOW(), INTERVAL {$lockMinutes} MINUTE) WHERE id = ?",
                    [$nextAttempts, $userId]
                );
                $ip = (string) Network::getIP();
                (new Log())->warning('auth', 'Password login temporarily locked after max failed attempts', [
                    'user_id'      => $userId,
                    'username'     => (string) $row['username'],
                    'ip'           => $ip,
                    'attempts'     => $nextAttempts,
                    'lock_minutes' => $lockMinutes,
                ]);
                $email = trim((string) ($row['email'] ?? ''));
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $recoveryUrl = rtrim((string) $config['SITEURL'], '/') . '/account/recovery/';
                    $mailContent = \JH\Mail\MailTemplates::loginLockout([
                        'name'     => (string) $row['username'],
                        'url'      => $recoveryUrl,
                        'sitename' => (string) $config['SITENAME'],
                        'attempts' => $nextAttempts,
                        'ip'       => $ip,
                        'time'     => T::datetimeNow(),
                    ]);
                    Mail::send($email, (string) $row['username'], $mailContent['subject'], $mailContent['body'], $mailContent['alt']);
                }
                return [
                    "status" => false,
                    "locked" => true,
                    "msg" => $lang->trans('login.incorrect', [], 'auth'),
                ];
            }
            $db->run("UPDATE auth SET failed_logins = failed_logins + 1 WHERE id = ?", [$userId]);
        }
        return [
            "status" => false,
            "msg" => $lang->trans('login.incorrect', [], 'auth')
        ];
    }

    if ($row["status"] === "pending") {
        return [
            "status" => false,
            "msg" => $lang->trans('login.pending', [], 'auth')
        ];
    }

    if ($row["enabled"] === "no") {
        return [
            "status" => false,
            "msg" => $lang->trans('login.disabled', [], 'auth')
        ];
    }

    // 2b. Banned or deleted accounts cannot sign in
    if (($blocked = (new AccountControl($db))->loginBlock((int) $row['id'])) !== null) {
        return ["status" => false, "msg" => $blocked];
    }

    // Clear any prior failed password attempts once the password is verified
    if ((int) ($row['failed_logins'] ?? 0) > 0 || (int) ($row['password_locked'] ?? 0) > 0 || !empty($row['locked_until'])) {
        $db->run("UPDATE auth SET failed_logins = 0, password_locked = 0, locked_until = NULL WHERE id = ?", [(int) $row['id']]);
    }

    // 3. Two-factor: finish the login only after the code was entered
    if ((new TwoFactor())->isEnabled((int) $row['id'])) {
        Http::setSession('twofa_pending', ['id' => (int) $row['id'], 'time' => time(), 'tries' => 0]);
        return ["status" => false, "twofa" => true, "msg" => $lang->trans('login.2fa.required', [], 'auth')];
    }

    // 4. Success State
    self::loginCookie($row["id"]);

    // Optional: Reset your login_try counter here
    // Http::setSession('login_try', 0);

    return [
        "status" => true,
        "msg" => "success"
    ];
}
/**
 * Initiates Passkey Registration
 * @return array|array{error: string|\stdClass}
 */
public static function passkeyRegister(): mixed
{
    $lang = Language::service();
    $config = Config::siteConfig();
    $CURUSER = Http::getSession('CURUSER');
    $uid = (int)($CURUSER['id'] ?? 0);
    if ($uid <= 0) {
        return ["error" => $lang->trans('not.logged.in', [], 'auth')];
    }
    $existing = [];
    try {
        $stmt = new Dbexec(true)->run("SELECT credential_id FROM pkauth WHERE userid = ?", [$uid]);
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $existing[] = $row['credential_id'];
        }
    } catch (\Throwable $e) {
        (new Log())->error('auth', 'Passkey registration lookup failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
        return ["error" => $lang->trans('db.error', [], 'auth')];
    }

    try {
        $webAuthn = new WebAuthn($config['SITENAME'], $config['URLNAME']);

        $createArgs = $webAuthn->getCreateArgs(
            (string) $uid,
            $CURUSER['email'],
            $CURUSER['username'],
            20,       // Timeout
            false,    // Require Resident Key
            true,     // Require User Verification (biometric/PIN => MFA on its own)
            null,     // Attestation
            $existing // Exclude credentials
        );
        $regId = bin2hex(random_bytes(8));
        $now = time();
        $challenges = array_filter(
            (array) Http::getSession('pk_registration_challenges', []),
            static fn($c): bool => \is_array($c) && (int) ($c['expires'] ?? 0) >= $now
        );
        $challenges[$regId] = [
            'challenge' => $webAuthn->getChallenge()->getBinaryString(),
            'expires'   => $now + 300 // 5-minute expiry
        ];

        Http::setSession('pk_registration_challenges', $challenges);

        $createArgs->registrationId = $regId;
        return $createArgs;
    } catch (\Exception $e) {
        return ["error" => $lang->trans('pk.error.device', [], 'auth')];
    }
}
/**
 * Summary of passkeyCreate
 * @param mixed $input
 * @return array{msg: string, status: bool}
 */
public static function passkeyCreate(mixed $input): array
{
    $lang = Language::service();
    $config = Config::siteConfig();
    $webAuthn = new WebAuthn($config['SITENAME'], $config['URLNAME']);
    $CURUSER = Http::getSession('CURUSER');
    $uid = $CURUSER['id'] ?? 0;

    if ($uid <= 0) {
        return ["status" => false, "msg" => $lang->trans('not.logged.in', domain: 'auth')];
    }

    $regId = $input['registrationId'] ?? null;
    $clientData = $input['response']['clientDataJSON'] ?? null;
    $attestation = $input['response']['attestationObject'] ?? null;
    if (!is_string($regId) || !preg_match('/^[a-f0-9]{16}$/D', $regId)
        || !is_string($clientData) || !is_string($attestation) || $clientData === '' || $attestation === '') {
        return ["status" => false, "msg" => $lang->trans('request.invalid', [], 'auth')];
    }
    $clientDataJSON = base64_decode(strtr($clientData, '-_', '+/'), true);
    $attestationObject = base64_decode(strtr($attestation, '-_', '+/'), true);
    if ($clientDataJSON === false || $attestationObject === false) {
        return ["status" => false, "msg" => $lang->trans('request.invalid', [], 'auth')];
    }
    $stat = false;
    $challenges = Http::getSession('pk_registration_challenges', []);
    if (empty($regId) || !isset($challenges[$regId]) || $challenges[$regId]['expires'] < time()) {
        return ["status" => false, "msg" => $lang->trans('challenge.expired', [], 'auth')];
    }

    $challenge = $challenges[$regId]['challenge'];
    unset($challenges[$regId]);
    Http::setSession('pk_registration_challenges', $challenges);

    try {
        $result = $webAuthn->processCreate(
            $clientDataJSON,
            $attestationObject,
            $challenge,
            true,  // requireUserVerification
            true,  // requireUserPresent
            false,
            false
        );

        $credentialId = $result->credentialId;
        $db = new Dbexec(true);
        $chk = $db->run("SELECT id FROM pkauth WHERE credential_id = ?", [$credentialId], "FETCH");
        if ($chk) {
            $msg = $lang->trans('pk.device.excist', [], 'auth');
        } else {
            $rawDeviceName = is_string($input['deviceName'] ?? null) ? $input['deviceName'] : '';
            $ua = (string) Http::request()->headers->get('User-Agent', '');
            $deviceName = AccountSettings::normalizePasskeyDeviceName($rawDeviceName, $ua);
            $db->run(
                "INSERT INTO pkauth (userid, credential_id, public_key, counter, device_name) VALUES (?, ?, ?, ?, ?)",
                [
                    $uid,
                    $credentialId,
                    $result->credentialPublicKey,
                    (int) ($result->signatureCounter ?? 0),
                    $deviceName
                ]
            );
            $msg = "success";
            $stat = true;
        }
    } catch (\Throwable $e) {
        (new Log())->error('auth', 'Passkey registration failed', ['user_id' => $uid, 'error' => $e->getMessage()]);
        $msg = $lang->trans('register.failed', [], 'auth');
    }
    return ["status" => $stat, "msg" => $msg];
}
/**
 * Summary of passkeyLogin
 * @param string $name
 * @return array{msg: string, status: bool|array{msg: string|\stdClass, status: bool}}
 */
public static function passkeyLogin(string $name): mixed
{
    $lang = Language::service();
    $config = Config::siteConfig();
    $webAuthn = new WebAuthn($config['SITENAME'], $config['URLNAME']);
    $db = new Dbexec();
    $stat = false;
    $msg = '';
    $uname = $db->run("SELECT id, status, enabled FROM users WHERE username = ?", [$name], "FETCH");
    if (!$uname || ($uname['status'] ?? '') !== 'confirmed' || ($uname['enabled'] ?? 'no') !== 'yes'
        || (new AccountControl($db))->loginBlock((int) $uname['id']) !== null) {
        $msg = $lang->trans('pk.error.noreg', [], 'auth');
    } else {
        $uid = (int) $uname['id'];
        $stmt = $db->run("SELECT credential_id FROM pkauth WHERE userid = ?", [$uid]);
        $cids = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $cids[] = $row['credential_id'];
        }
        if (empty($cids)) {
            $msg = $lang->trans('pk.error.noreg', [], 'auth');
        } else {
            $stat = true;
            $msg = $webAuthn->getGetArgs($cids, requireUserVerification: true);
            Http::setSession('pkchallenge', [
                'challenge' => $webAuthn->getChallenge()->getBinaryString(),
                'uid'       => $uid,
                'expires'   => time() + 300,
            ]);
        }
    }
    return ["status" => $stat, "msg" => $msg];
}

public static function passkeyVerify(mixed $input): array
{
    $lang = Language::service();
    $config = Config::siteConfig();
    $msg = '';
    $stat = false;

    $challengeData = Http::getSession('pkchallenge');
    Http::setSession('pkchallenge', null); // Always consume immediately

    if (!\is_array($challengeData) || empty($challengeData['challenge']) || (int) ($challengeData['expires'] ?? 0) < time()) {
        return ["status" => false, "msg" => $lang->trans('challenge.expired', [], 'auth')];
    }
    if (!\is_array($input)
        || !\is_string($input['id'] ?? null) || $input['id'] === ''
        || !\is_array($input['response'] ?? null)
        || !\is_string($input['response']['clientDataJSON'] ?? null)
        || !\is_string($input['response']['authenticatorData'] ?? null)
        || !\is_string($input['response']['signature'] ?? null)) {
        return ["status" => false, "msg" => $lang->trans('request.invalid', [], 'auth')];
    }

    $clientDataJSON    = base64_decode(strtr($input['response']['clientDataJSON'], '-_', '+/'), true);
    $authenticatorData = base64_decode(strtr($input['response']['authenticatorData'], '-_', '+/'), true);
    $signature         = base64_decode(strtr($input['response']['signature'], '-_', '+/'), true);
    $credentialId      = base64_decode(strtr($input['id'], '-_', '+/'), true);
    if ($clientDataJSON === false || $authenticatorData === false || $signature === false || $credentialId === false) {
        return ["status" => false, "msg" => $lang->trans('request.invalid', [], 'auth')];
    }

    $webAuthn = new WebAuthn($config['SITENAME'], $config['URLNAME']);
    $db = new Dbexec();
    $do = $db->run(
        "SELECT pkauth.*, users.status AS account_status, users.enabled AS account_enabled
           FROM pkauth
           JOIN users ON users.id = pkauth.userid
          WHERE pkauth.credential_id = ?",
        [$credentialId],
        'FETCH'
    );
    if (!$do || (int) $do['userid'] !== (int) ($challengeData['uid'] ?? 0)) {
        $msg = $lang->trans('pk.error.noreg', [], 'auth');
    } elseif ($do['account_status'] !== 'confirmed' || $do['account_enabled'] !== 'yes' || (new AccountControl($db))->loginBlock((int) $do['userid']) !== null) {
        $msg = $lang->trans('auth.failed', [], 'auth');
    } else {
        $credentialPublicKey = $do['public_key'];
        $prevCounter         = (int) $do['counter'];
        $challenge           = $challengeData['challenge'];
        try {
            $webAuthn->processGet(
                    $clientDataJSON,
                    $authenticatorData,
                    $signature,
                    $credentialPublicKey,
                    $challenge,
                    $prevCounter,
                    true,  // requireUserVerification
                    true   // requireUserPresent
            );
            $counter = (int) $webAuthn->getSignatureCounter();
            $db->run("UPDATE pkauth SET counter = ?, last_used_at = NOW(), updated_at = NOW() WHERE id = ?", [$counter, $do['id']]);
            $msg = "success";
            $stat = true;
            self::loginCookie((int) $do['userid']);
        } catch (\Throwable) {
            $msg = $lang->trans('auth.failed', [], 'auth');
        }
    }
    return ["status" => $stat, "msg" => $msg];
}

    public static function recoveryPassword(?string $email):void
    {
        $email = strtolower(trim((string) $email));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        // Rate limit per IP (5 / 15 min) and per email (3 / 15 min) to prevent mail bombing
        $cache = Init::cache();
        $ipKey = 'pwreset_ip_' . hash('sha256', (string) Network::getIP());
        $emKey = 'pwreset_em_' . hash('sha256', $email);
        $ipHits = (int) ($cache->Get($ipKey) ?: 0);
        $emHits = (int) ($cache->Get($emKey) ?: 0);
        if ($ipHits >= 5 || $emHits >= 3) {
            (new Log())->warning('auth', 'Password recovery rate limit reached', ['ip' => Network::getIP()]);
            return;
        }
        $cache->Set($ipKey, $ipHits + 1, 900);
        $cache->Set($emKey, $emHits + 1, 900);

        $db = new Dbexec();
        $config = Config::siteConfig();
        $uid = $db->run("SELECT id, username, status, enabled FROM users WHERE email = ?", [$email], 'FETCH');
        if (!\is_array($uid) || empty($uid['id'])) {
            return;
        }
        $userId = (int) $uid['id'];
        if (($uid['enabled'] ?? 'no') !== 'yes' || ($uid['status'] ?? '') === 'pending' || (new AccountControl($db))->loginBlock($userId) !== null) {
            return;
        }

        $name = (string) $uid['username'];
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $expiry = T::now()->addHour();
        // Store only the SHA-256 hash of the token; email the raw token to the user
        $db->run("UPDATE auth SET ptoken = ?, expiry = ? WHERE id = ?", [$tokenHash, $expiry, $userId]);
        $link = rtrim((string) $config['SITEURL'], '/') . "/account/reset/{$token}/";
        $mailContent = \JH\Mail\MailTemplates::passwordReset([
            'name'     => htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            'url'      => $link,
            'sitename' => $config['SITENAME'],
        ]);
        Mail::send($email, $name, $mailContent['subject'], $mailContent['body'], $mailContent['alt']);
    }

    public static function recoveryCheck(?string $token):array
    {
        if (!\is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return ['status' => false, 'id' => 0];
        }
        $db = new Dbexec();
        $check = $db->run(
            "SELECT a.id, a.expiry, u.enabled, u.status, u.deleted, u.banned, u.ban_until
               FROM auth a
               JOIN users u ON u.id = a.id
              WHERE a.ptoken = ?",
            [hash('sha256', $token)],
            'FETCH'
        );
        if (\is_array($check)) {
            $ok = !T::isPast($check['expiry'])
                && ($check['enabled'] ?? 'no') === 'yes'
                && ($check['status'] ?? '') === 'confirmed'
                && (int) ($check['deleted'] ?? 0) === 0
                && !AccountControl::banActive($check);
            return ['status' => $ok, 'id' => $ok ? (int) $check['id'] : 0];
        }
        return ['status' => false, 'id' => 0];
    }

}
