<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;
use JH\Language;
use JH\Common\Config;
use JH\Log;
use JH\Misc\Misc;
use JH\Network\Network;
use JH\Security\ApiKeyService;
use JH\Security\Csrf;
use JH\Security\SessionRegistry;
use JH\Theme\View;
use JH\User\AccountSettings;
use JH\User\HiddenCategories;
use JH\User\User;
use JH\Auth\TwoFactor;
use JH\Push\PushService;
use JH\Torrent\Category;
use JH\User\EmailChange;
use JH\Common\Time;

Init::loggedIn();
$currentUser = Http::getSession('CURUSER', []);
$userId = (int) ($currentUser['id'] ?? 0);
$lang = Language::service();
$service = new AccountSettings();
$account = $service->load($userId);
if ($account === null) Misc::showError();

$csrf = new Csrf('account_settings_token');
$passkeyCsrf = new Csrf('auth_token', 'HTTP_X_CSRF_TOKEN');
$gender = strtolower((string) ($account['gender'] ?? ''));
$values = [
    'birthday' => (string) ($account['age'] ?? ''),
    'gender' => in_array($gender, ['male', 'female', 'other'], true) ? $gender : '',
    'country' => (int) $account['country'],
    'avatar_choice' => 'keep',
    'signature' => (string) $account['signature'],
    'timezone' => (string) ($account['tz'] ?: 'UTC'),
    'language' => (int) ($account['language'] ?: (Config::siteConfig()['default_language'] ?? 1)),
    'shoutbox' => $account['hideshoutbox'] === 'yes' ? 'hide' : 'show',
    'online' => $account['privacy'] === 'strong' ? 'hide' : 'show',
    'acceptpms' => in_array($account['acceptpms'] ?? '', AccountSettings::MESSAGE_PRIVACY_LEVELS, true) ? (string) $account['acceptpms'] : 'all',
] + $service->visibility($userId);
if ($values['birthday'] === '0000-00-00') $values['birthday'] = '';
$alert = null;
$notice = null;
$recoveryCodes = null;
$twoFactor = new TwoFactor();
$activeTab = 'profile';
$resetUserCache = static function () use ($userId, $account): void {
    User::invalidateCache($userId, (string) $account['username']);
    Http::setSession('urefresh', 0);
};
$verifyCurrentPassword = static function (string $password) use ($userId): void {
    $auth = (new Dbexec(true))->run('SELECT password FROM auth WHERE id = ?', [$userId], 'FETCH');
    if (is_array($auth) && (string) ($auth['password'] ?? '') !== '') {
        if ($password === '' || strlen($password) > 256 || !password_verify($password, (string) $auth['password'])) {
            throw new InvalidArgumentException('settings.invalid.current.password');
        }
    }
};

if (Http::method() === 'POST') {
    $input = Http::request()->request->all();
    $action = is_string($input['action'] ?? null) ? $input['action'] : '';
    $activeTab = $action === 'privacy'
        ? 'privacy'
        : (in_array($action, ['hidden_categories', 'notification_prefs'], true)
            ? 'preferences'
            : (in_array($action, ['password', 'rename_passkey', 'revoke_passkey', 'revoke_session', 'revoke_other_sessions', 'request_api_key', 'revoke_api_key', 'email', '2fa_start', '2fa_enable', '2fa_disable'], true) ? 'security' : 'profile'));
    if ($action === 'profile' || $action === 'privacy') {
        $fields = $action === 'privacy' ? ['online', 'shoutbox', 'acceptpms', ...AccountSettings::VISIBILITY_FIELDS] : ['birthday', 'gender', 'country', 'avatar_choice', 'signature', 'timezone', 'language'];
        foreach ($fields as $key) {
            if (isset($input[$key]) && is_string($input[$key])) $values[$key] = $key === 'language' ? (int) $input[$key] : $input[$key];
        }
    }

    if (!$csrf->verifyRequest()) {
        $alert = $lang->trans('settings.csrf', [], 'account');
    } else {
        try {
            if ($action === 'profile') {
                $savedLang = $service->saveProfile($userId, $input);
                if ($savedLang !== null) {
                    Http::setSession('locale', $savedLang['locale']);
                    Http::setSession('locale_lng', (string) $savedLang['id']);
                    $currentUser['language'] = $savedLang['id'];
                    Http::setSession('CURUSER', $currentUser);
                    Http::setPreferenceCookie('site_lang', (string) $savedLang['id']);
                    Language::resetInstance();
                    $lang = Language::service();
                    Language::jsBundlePath($savedLang['locale']);
                }
                $resetUserCache();
                $message = 'settings.saved';
            } elseif ($action === 'privacy') {
                $service->savePrivacy($userId, $input);
                $resetUserCache();
                $message = 'settings.privacy.saved';
            } elseif ($action === 'hidden_categories') {
                HiddenCategories::save($userId, is_array($input['hidden_categories'] ?? null) ? $input['hidden_categories'] : []);
                $message = 'settings.preferences.saved';
            } elseif ($action === 'notification_prefs') {
                $notifSvc = new \JH\User\NotificationService();
                if (!permission('mod.panel')) {
                    $existing = $notifSvc->getPreferences($userId)['types']['mod_report'] ?? ['in_site' => true, 'push' => true];
                    $input['notif_in_site'] = \is_array($input['notif_in_site'] ?? null) ? $input['notif_in_site'] : [];
                    $input['notif_push'] = \is_array($input['notif_push'] ?? null) ? $input['notif_push'] : [];
                    if (!empty($existing['in_site'])) {
                        $input['notif_in_site']['mod_report'] = '1';
                    } else {
                        unset($input['notif_in_site']['mod_report']);
                    }
                    if (!empty($existing['push'])) {
                        $input['notif_push']['mod_report'] = '1';
                    } else {
                        unset($input['notif_push']['mod_report']);
                    }
                }
                $notifSvc->savePreferences($userId, $input);
                $message = 'settings.preferences.saved';
            } elseif ($action === 'password') {
                $attempts = Http::getSession('account_password_attempts', ['since' => time(), 'count' => 0]);
                if (!is_array($attempts) || time() - (int) ($attempts['since'] ?? 0) >= 900) {
                    $attempts = ['since' => time(), 'count' => 0];
                }
                if ((int) ($attempts['count'] ?? 0) >= 5) throw new InvalidArgumentException('settings.password.locked');
                try {
                    $token = $service->changePassword(
                        $userId,
                        is_string($input['current_password'] ?? null) ? $input['current_password'] : '',
                        is_string($input['new_password'] ?? null) ? $input['new_password'] : '',
                        is_string($input['confirm_password'] ?? null) ? $input['confirm_password'] : ''
                    );
                } catch (InvalidArgumentException $e) {
                    $attempts['count']++;
                    Http::setSession('account_password_attempts', $attempts);
                    throw $e;
                }
                Http::setSession('account_password_attempts', ['since' => time(), 'count' => 0]);
                Http::setSession('utoken', $token);
                unset($currentUser['token']);
                Http::setSession('CURUSER', $currentUser);
                $oldSid = Http::session()->getId();
                Http::session()->migrate(true);
                $newSid = Http::session()->getId();
                SessionRegistry::register($userId, $newSid, (string) Network::getIP(), (string) Http::request()->headers->get('User-Agent', ''), $oldSid);
                SessionRegistry::revokeOthers($userId, $newSid);
                $message = 'settings.password.saved';
            } elseif ($action === 'email') {
                $attempts = Http::getSession('account_email_attempts', ['since' => time(), 'count' => 0]);
                if (!is_array($attempts) || time() - (int) ($attempts['since'] ?? 0) >= 900) {
                    $attempts = ['since' => time(), 'count' => 0];
                }
                if ((int) ($attempts['count'] ?? 0) >= 3) throw new InvalidArgumentException('settings.email.locked');
                $attempts['count']++;
                Http::setSession('account_email_attempts', $attempts);
                $verifyCurrentPassword(is_string($input['current_password'] ?? null) ? $input['current_password'] : '');
                (new EmailChange())->request(
                    $userId,
                    is_string($input['new_email'] ?? null) ? $input['new_email'] : '',
                    !empty($input['confirm_email_change'])
                );
                $message = 'settings.email.sent';
            } elseif ($action === '2fa_start') {
                $twoFactor->beginSetup($userId);
                Http::setSession('twofa_open', 1);
                $message = 'settings.2fa.scan';
            } elseif ($action === '2fa_enable') {
                $attempts = Http::getSession('account_2fa_attempts', ['since' => time(), 'count' => 0]);
                if (!is_array($attempts) || time() - (int) ($attempts['since'] ?? 0) >= 900) {
                    $attempts = ['since' => time(), 'count' => 0];
                }
                if ((int) ($attempts['count'] ?? 0) >= 5) throw new InvalidArgumentException('settings.password.locked');
                try {
                    $verifyCurrentPassword(is_string($input['current_password'] ?? null) ? $input['current_password'] : '');
                    $recoveryCodes = $twoFactor->enable($userId, is_string($input['otp_code'] ?? null) ? $input['otp_code'] : '');
                } catch (InvalidArgumentException $e) {
                    $attempts['count']++;
                    Http::setSession('account_2fa_attempts', $attempts);
                    throw $e;
                }
                Http::setSession('account_2fa_attempts', ['since' => time(), 'count' => 0]);
                $oldSid = Http::session()->getId();
                Http::session()->migrate(true);
                SessionRegistry::register($userId, Http::session()->getId(), (string) Network::getIP(), (string) Http::request()->headers->get('User-Agent', ''), $oldSid);
                $message = 'settings.2fa.enabled';
            } elseif ($action === '2fa_disable') {
                $attempts = Http::getSession('account_2fa_attempts', ['since' => time(), 'count' => 0]);
                if (!is_array($attempts) || time() - (int) ($attempts['since'] ?? 0) >= 900) {
                    $attempts = ['since' => time(), 'count' => 0];
                }
                if ((int) ($attempts['count'] ?? 0) >= 5) throw new InvalidArgumentException('settings.password.locked');
                try {
                    $twoFactor->disable(
                        $userId,
                        is_string($input['current_password'] ?? null) ? $input['current_password'] : '',
                        is_string($input['otp_code'] ?? null) ? $input['otp_code'] : ''
                    );
                } catch (InvalidArgumentException $e) {
                    $attempts['count']++;
                    Http::setSession('account_2fa_attempts', $attempts);
                    throw $e;
                }
                Http::setSession('account_2fa_attempts', ['since' => time(), 'count' => 0]);
                $oldSid = Http::session()->getId();
                Http::session()->migrate(true);
                SessionRegistry::register($userId, Http::session()->getId(), (string) Network::getIP(), (string) Http::request()->headers->get('User-Agent', ''), $oldSid);
                $message = 'settings.2fa.disabled';
            } elseif ($action === 'revoke_session') {
                $sidHash = is_string($input['session_hash'] ?? null) ? trim($input['session_hash']) : '';
                if ($sidHash === '' || hash_equals(SessionRegistry::sidHash(Http::session()->getId()), $sidHash) || !SessionRegistry::revokeOne($userId, $sidHash)) {
                    throw new InvalidArgumentException('settings.sessions.not_found');
                }
                $message = 'settings.sessions.revoked';
            } elseif ($action === 'revoke_other_sessions') {
                SessionRegistry::revokeOthers($userId, Http::session()->getId());
                $message = 'settings.sessions.revoked_all';
            } elseif ($action === 'request_api_key') {
                if (!(bool) (Config::siteConfig()['api_enabled'] ?? true)) {
                    throw new InvalidArgumentException('settings.api.disabled');
                }
                $enabledApiScopes = ApiKeyService::enabledScopes();
                $scopes = is_array($input['api_scopes'] ?? null)
                    ? array_values(array_intersect($enabledApiScopes, $input['api_scopes']))
                    : $enabledApiScopes;
                (new ApiKeyService())->submitRequest(
                    $userId,
                    is_string($input['api_app_name'] ?? null) ? $input['api_app_name'] : '',
                    is_string($input['api_reason'] ?? null) ? $input['api_reason'] : '',
                    $scopes
                );
                $message = 'settings.api.requested';
            } elseif ($action === 'revoke_api_key') {
                $keyId = (int) ($input['api_key_id'] ?? 0);
                if ($keyId <= 0 || !(new ApiKeyService())->revokeKey($keyId, $userId, false)) {
                    throw new InvalidArgumentException('settings.api.not_found');
                }
                $message = 'settings.api.revoked';
            } elseif ($action === 'rename_passkey') {
                $passkeyId = filter_var($input['passkey_id'] ?? null, FILTER_VALIDATE_INT);
                $deviceName = is_string($input['device_name'] ?? null) ? $input['device_name'] : '';
                if ($passkeyId === false || $passkeyId === null || !$service->renamePasskey($userId, $passkeyId, $deviceName)) {
                    throw new InvalidArgumentException('settings.passkey.not.found');
                }
                $message = 'settings.passkey.renamed';
            } elseif ($action === 'revoke_passkey') {
                $passkeyId = filter_var($input['passkey_id'] ?? null, FILTER_VALIDATE_INT);
                if ($passkeyId === false || $passkeyId === null || !$service->revokePasskey($userId, $passkeyId)) {
                    throw new InvalidArgumentException('settings.passkey.not.found');
                }
                $message = 'settings.passkey.revoked';
            } else {
                throw new InvalidArgumentException('settings.invalid.input');
            }
            $csrf->refreshToken();
            if ($recoveryCodes !== null) {
                $notice = $lang->trans($message, [], 'account');
            } else {
                Http::flash('success', $lang->trans($message, [], 'account'));
                Http::redirect('/accountsettings/#' . $activeTab, 303);
            }
        } catch (InvalidArgumentException $e) {
            $alert = $lang->trans($e->getMessage(), [], 'account');
        } catch (Throwable $e) {
            (new Log())->error('account', 'Account settings operation failed', ['user_id' => $userId, 'action' => $action, 'error' => $e->getMessage()]);
            $alert = $lang->trans('settings.error', [], 'account');
        }
    }
}

//$timezones = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);

$twofa = ['enabled' => false, 'qr' => null, 'secret' => null, 'open' => false];
$twofa['open'] = (bool) Http::getSession('twofa_open', 0) || ($action ?? '') === '2fa_enable' && $alert !== null;
Http::setSession('twofa_open', 0);
try {
    $twofa['enabled'] = $twoFactor->isEnabled($userId);
    if (!$twofa['enabled'] && ($secret = $twoFactor->pendingSecret($userId)) !== null) {
        $siteName = (string) (Config::siteConfig()['SITENAME'] ?? 'JH');
        $twofa['secret'] = $secret;
        $twofa['qr'] = $twoFactor->qrSvg($twoFactor->provisioningUri($secret, (string) $account['username'], $siteName));
    }
} catch (Throwable $e) {
    (new Log())->error('account', 'Two-factor status failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
}

$pushEnabled = PushService::isEnabled();
$pushSubCount = $pushEnabled ? (new PushService())->countForUser($userId) : 0;

$apiKeySvc = new ApiKeyService();

Http::response(View::render('account/settings.latte', [
    'title' => $lang->trans('settings.title', [], 'account'),
    'account' => $account,
    'values' => $values,
    'countries' => Misc::printCountry("country", $values['country']),
    'galleryImages' => $service->galleryImages($userId),
    'canManageGallery' => permission('gallery'),
    'timezones' => Time::List('timezone', $values['timezone']),
    'languages' => Language::available(),
    'passkeys' => $service->passkeys($userId),
    'activeSessions' => SessionRegistry::listForUser($userId, Http::session()->getId()),
    'apiRequests' => $apiKeySvc->listRequestsForUser($userId),
    'apiKeys' => $apiKeySvc->listKeysForUser($userId),
    'apiScopes' => ApiKeyService::enabledScopes(),
    'apiEnabled' => (bool) (Config::siteConfig()['api_enabled'] ?? true),
    'parentCategories' => (new Category())->parentCats(),
    'hiddenCategoryIds' => HiddenCategories::getRawIds($userId),
    'notificationPrefs' => (new \JH\User\NotificationService())->getPreferences($userId),
    'notificationPrefTypes' => permission('mod.panel')
        ? \JH\User\NotificationService::PREF_TYPES
        : array_diff_key(\JH\User\NotificationService::PREF_TYPES, ['mod_report' => true]),
    'pushEnabled' => $pushEnabled,
    'pushPublicKey' => PushService::publicKey(),
    'pushSubCount' => $pushSubCount,
    'csrfKey' => 'account_settings_token',
    'csrfToken' => $csrf->getToken(),
    'passkeyToken' => $passkeyCsrf->getToken(),
    'activeTab' => $activeTab,
    'alert' => $alert,
    'notice' => $notice,
    'twofa' => $twofa,
    'recoveryCodes' => $recoveryCodes,
]));
