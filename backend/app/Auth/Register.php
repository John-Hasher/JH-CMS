<?php
declare(strict_types=1);
namespace JH\Auth;
use JH\DB\Dbexec;
use JH\Common\Mail;
use JH\Common\Time as T;
use JH\Network\Network as N;
use JH\Security\PasswordStrength;
use JH\Security\SignupSpamGuard;
use JH\Language;
class Register
{
    private Dbexec $db;
    private array $config;
    private array $errors;
    private object $lang;
    private bool $promotedToAdmin = false;

    /**
     * DB extention
     */
    public function __construct()
    {
        $this->config = \JH\Common\Config::siteConfig();
        $this->db = new Dbexec(true);
        $this->errors = [];
        $this->lang = Language::service();
    }

    public function wasPromotedToAdmin(): bool
    {
        return $this->promotedToAdmin;
    }

    public static function resolveAdminRoleId(Dbexec $db): int
    {
        $roleId = $db->run(
            "SELECT r.id
             FROM roles r
             INNER JOIN role_permissions rp ON rp.role_id = r.id
             INNER JOIN permissions p ON p.id = rp.permission_id
             WHERE p.perm_key = 'admin.full'
             ORDER BY r.id DESC
             LIMIT 1",
            null,
            'COUNT'
        );
        return (is_numeric($roleId) && (int) $roleId > 0) ? (int) $roleId : 7;
    }

    /**
     * register method will check the data, with the help of other methods and add new user to db
     * @param string $username
     * @param string $email
     * @param string $password
     * @return bool
     */
    public function register(string $username,string $email,string $password)
    {
        $username = trim($username);
        $email = $email
                |> trim(...)
                |> strtolower(...);
        if (!$this->validateUsername($username)) return false;
        if (!$this->validateEmail($email)) return false;
        if (!$this->validatePassword($password, [$username, $email])) return false;

        $spam = SignupSpamGuard::assess($email, $username, $password, (string) N::getIP(), $this->db, $this->config);
        if (!$spam['allowed']) {
            $this->errors[] = $this->lang->trans($spam['errorKey'] ?? 'signup.spam.blocked', [], 'auth');
            return false;
        }

        $hashedPassword = password_hash($password, PASSWORD_ARGON2ID);
        return $this->registerUser($username, $email, $hashedPassword);
    }

    /**
     * To check the exact error caused while registering new user
     * @return array
     */
    public function getErrors()
    {
        return $this->errors;
    }

    /**
     * Validate (Alphanumeric, 3-20 chars, allowewd special chars (_.-)), check for excisting, reserved username
     * @param string $username
     * @param bool $excist default is true, will cross with reserved names and with database for excisting
     * @return bool
     */
    public function validateUsername(string $username,bool $excist=true):bool
    {
        if (empty($username)) {
            $this->errors[] = $this->lang->trans('username.req',[],'auth');
            return false;
        }
        $minLen = max(3, (int) ($this->config['min_uname'] ?? 3));
        $maxLen = max($minLen, min(40, (int) ($this->config['max_uname'] ?? 20)));
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{' . ($minLen - 1) . ',' . ($maxLen - 1) . '}$/', $username)) {
            $this->errors[] = $this->lang->trans('requirement.username',domain:'auth');
            return false;
        }
        if($excist){
        $uname = strtolower($username);
        if(\in_array($uname,$this->config['res_uname'])){
            $this->errors[] = $this->lang->trans('name.excist',[],'auth');
            return false;
        }
        $cmd = $this->db->run("SELECT 1 FROM users WHERE username = ? LIMIT 1",[$uname]);
        $res =  (bool)$cmd->fetchColumn();
        if($res){
            $this->errors[] = $this->lang->trans('name.excist',[],'auth');
        }
        return (!$res)?true:false;
        }else{
            return true;
        }
    }
    /**
     * Validate, excisting, blacklisted email address
     * @param string $email
     * @return bool
     */
    public function validateEmail(string $email):bool
    {
        if (empty($email)) {
            $this->errors[] = $this->lang->trans('email.req',[],'auth');
            return false;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->errors[] = $this->lang->trans('email.invalid',[],'auth');
            return false;
        }
        $mail = strtolower(trim($email));
        $maildomain = substr(strrchr($mail, "@"), 1);
        $blacklist = $this->db->run("SELECT 1 FROM email_blacklist WHERE value = ? OR value = ? LIMIT 1",[$mail,$maildomain]);
        $blist = (bool)$blacklist->fetchColumn();
        if($blist){
            $this->errors[] = $this->lang->trans('email.ban',[],'auth');
            return false;
        }
        $cmd = $this->db->run("SELECT 1 FROM users WHERE email = ? LIMIT 1",[$mail]);
        $res =  (bool)$cmd->fetchColumn();
        if($res){
            $this->errors[] = $this->lang->trans('email.excist',[],'auth');
        }
        return (!$res)?true:false;
    }

    /**
     * Validate password strength (Min 8 chars,Max 256 chars(to save the CPU!), 1 letter, 1 number, 1 special character)
     * @param string $password
     * @return bool
     */
    private function validatePassword(string $password, array $userInputs = []):bool
    {
        if (empty($password)) {
            $this->errors[] = $this->lang->trans('password.req',[],'auth');
            return false;
        }
        if (!self::passwordMeetsRequirements($password)) {
            $this->errors[] = $this->lang->trans('requirement.password',[],'auth');
            return false;
        }
        $strength = PasswordStrength::check($password, $userInputs);
        if (!$strength['ok']) {
            $this->errors[] = $this->lang->trans($strength['errorKey'] ?? 'password.weak', [], 'auth');
            return false;
        }
        return true;
    }

    public static function passwordMeetsRequirements(string $password): bool
    {
        return \strlen($password) >= 8 && \strlen($password) <= 256
            && preg_match('/[A-Za-z]/', $password) === 1
            && preg_match('/[0-9]/', $password) === 1
            && preg_match('/[^A-Za-z0-9]/', $password) === 1;
    }

    private function ensureVerificationTable(): void
    {
        $this->db->run(
            "CREATE TABLE IF NOT EXISTS `email_verifications` (
                `user_id` int(10) UNSIGNED NOT NULL,
                `token_hash` char(64) NOT NULL,
                `expires_at` datetime NOT NULL,
                `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`user_id`),
                KEY `idx_expires_at` (`expires_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /**
     * registerUser will insert the new user to db and send confirmation mail
     * @param string $username
     * @param string $email
     * @param string $hpass
     * @return bool
     */
    private function registerUser(string $username,string $email,string $hpass):bool
    {
        $this->promotedToAdmin = false;
        $this->ensureVerificationTable();
        $siteUrl = rtrim((string) $this->config['SITEURL'], '/');

        try {
            $this->db->begin();
            $isFirstUser = ((int) $this->db->run('SELECT COUNT(*) FROM users FOR UPDATE', null, 'COUNT')) === 0;
            $confirmRequired = $isFirstUser ? false : !empty($this->config['CONFIRMEMAIL']);
            $status = $confirmRequired ? 'pending' : 'confirmed';
            $class  = $isFirstUser ? self::resolveAdminRoleId($this->db) : (int) ($this->config['new_user_rank'] ?? 1);
            $theme  = (int) ($this->config['default_theme'] ?? 1);
            $langId = (string) ($this->config['default_language'] ?? '1');
            $now    = T::datetimeNow();
            $verified = $isFirstUser ? $now : null;
            $token  = bin2hex(random_bytes(32));

            $qry = (int) $this->db->run(
                "INSERT INTO users (username, email, status, added, verified, last_access, stylesheet, language, class, ip)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$username, $email, $status, $now, $verified, $now, $theme, $langId, $class, N::getIP()],
                'ID'
            );
            if ($qry <= 0) {
                throw new \RuntimeException('Failed to create user record');
            }

            $this->db->run("INSERT INTO auth (id, password, token) VALUES (?, ?, NULL)", [$qry, $hpass]);
            if ($confirmRequired) {
                $expires = date('Y-m-d H:i:s', time() + 172800); // 48 hours
                $this->db->run(
                    "REPLACE INTO email_verifications (user_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?)",
                    [$qry, hash('sha256', $token), $expires, $now]
                );
            }

            $link  = $siteUrl . "/account/verify/?id={$qry}&t={$token}";
            $login = $siteUrl . "/login/";
            $mailContents = $confirmRequired
                ? \JH\Mail\MailTemplates::registration(['name' => $username, 'sitename' => $this->config['SITENAME'], 'url' => $link])
                : \JH\Mail\MailTemplates::registrationCompleted(['name' => $username, 'sitename' => $this->config['SITENAME'], 'url' => $login]);

            if ($isFirstUser) {
                try {
                    Mail::send(
                        $email,
                        $username,
                        $mailContents['subject'],
                        $mailContents['body'],
                        $mailContents['alt']
                    );
                } catch (\Throwable) {
                    // Best-effort welcome email for the initial administrator account
                }
                $this->db->commit();
                $this->promotedToAdmin = true;
                return true;
            }

            $cmail = Mail::send(
                $email,
                $username,
                $mailContents['subject'],
                $mailContents['body'],
                $mailContents['alt']
            );
            if (!$cmail) {
                $this->db->rollBack();
                $this->errors[] = $this->lang->trans('mail.failed', [], 'auth');
                return false;
            }
            $this->db->commit();
            return true;
        } catch (\Throwable) {
            $this->db->rollBack();
            $this->errors[] = $this->lang->trans('server.error', [], 'auth');
            return false;
        }
    }

    public function verifytoken(?int $id,?string $token):bool
    {
        if (!$id || $id <= 0 || !\is_string($token) || !preg_match('/^[a-f0-9]{32,64}$/i', $token)) {
            return false;
        }
        $this->ensureVerificationTable();
        $res = $this->db->run(
            "SELECT token_hash, expires_at FROM email_verifications WHERE user_id = ?",
            [$id],
            "FETCH"
        );
        if (!\is_array($res) || empty($res['token_hash']) || strtotime((string) $res['expires_at']) < time()) {
            return false;
        }
        return hash_equals((string) $res['token_hash'], hash('sha256', $token));
    }

    public function verifyAccount(?int $id,?string $token):bool
    {
        if (!$this->verifytoken($id, $token)) {
            return false;
        }
        try {
            $this->db->begin();
            $updated = $this->db->run(
                "UPDATE users SET status = 'confirmed', verified = ? WHERE id = ? AND status = 'pending'",
                [T::datetimeNow(), $id],
                'COUNT'
            );
            $this->db->run("DELETE FROM email_verifications WHERE user_id = ?", [$id]);
            $this->db->commit();
            if ((int) $updated > 0) {
                \JH\Init\Init::invalidateAuthState((int) $id);
            }
            return (int) $updated > 0;
        } catch (\Throwable) {
            $this->db->rollBack();
            return false;
        }
    }

    public function resetPassword(?string $password,?int $id):bool
    {
        if (!$id || $id <= 0 || $password === null || !$this->validatePassword($password)) return false;
        $newPassword = password_hash($password, PASSWORD_ARGON2ID);
        // Rotate auth.token (signs out existing sessions) and clear any password login lockout
        $newSessionToken = bin2hex(random_bytes(13));
        $update = $this->db->run(
            "UPDATE auth SET password=?, ptoken=NULL, expiry=NULL, token=?, failed_logins=0, password_locked=0 WHERE id = ?",
            [$newPassword, $newSessionToken, $id],
            "STATUS"
        );
        if ($update) {
            \JH\Init\Init::invalidateAuthState((int) $id);
        }
        return (bool) $update;
    }
}
