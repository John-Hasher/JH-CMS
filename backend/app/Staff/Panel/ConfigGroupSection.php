<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\Common\Config;
use JH\Language;
use JH\Security\SecretBox;

abstract class ConfigGroupSection extends Section
{
    private const array GROUPS = [
        'site' => [
            'key' => 'site-config',
            'permission' => 'staff.config.site',
            'icon' => 'bi-globe2',
            'order' => 60,
        ],
        'access' => [
            'key' => 'access-config',
            'permission' => 'staff.config.access',
            'icon' => 'bi-shield-lock-fill',
            'order' => 61,
        ],
        'torrents' => [
            'key' => 'torrents-config',
            'permission' => 'staff.config.torrents',
            'icon' => 'bi-cloud-arrow-up-fill',
            'order' => 62,
        ],
        'media' => [
            'key' => 'media-config',
            'permission' => 'staff.config.media',
            'icon' => 'bi-images',
            'order' => 63,
        ],
        'community' => [
            'key' => 'community-config',
            'permission' => 'staff.config.community',
            'icon' => 'bi-people-fill',
            'order' => 64,
        ],
        'features' => [
            'key' => 'features-config',
            'permission' => 'staff.config.features',
            'icon' => 'bi-toggles',
            'order' => 65,
        ],
        'cache' => [
            'key' => 'cache-config',
            'permission' => 'staff.config.cache',
            'icon' => 'bi-hdd-network-fill',
            'order' => 66,
        ],
        'email' => [
            'key' => 'email-config',
            'permission' => 'staff.config.email',
            'icon' => 'bi-envelope-fill',
            'order' => 67,
        ],
        'search' => [
            'key' => 'search-monitor',
            'permission' => 'staff.search.monitor',
            'icon' => 'bi-search',
            'order' => 81,
        ],
    ];

    private const array SUBGROUPS = [
        'site' => [
            'identity' => ['icon' => 'bi-globe2', 'keys' => ['SITENAME', 'URLNAME', 'SITEURL', 'SUBFOLDER', 'SITEEMAIL', 'description']],
            'localization' => ['icon' => 'bi-translate', 'keys' => ['default_language', 'SITE_TZ', 'CHARSET']],
            'notices' => ['icon' => 'bi-megaphone', 'keys' => ['SITE_ONLINE', 'OFFLINEMSG', 'SITENOTICEON', 'SITENOTICE', 'DISCLAIMERON', 'disclaimer_text']],
            'metadata' => ['icon' => 'bi-film', 'keys' => ['media_provider', 'omdb_api_key', 'tmdb_api_key', 'omdb_cache_ttl']],
            'safety' => ['icon' => 'bi-shield-check', 'keys' => ['external_link_whitelist', 'sentry_dsn']],
        ],
        'access' => [
            'security' => ['icon' => 'bi-shield-lock', 'keys' => ['csp_enforce', 'staff_require_2fa', 'audit_alert_webhook', 'audit_alert_email', 'clamav_enabled', 'clamav_socket', 'report_auto_hide_threshold', 'login_max_attempts', 'hibp_password_check', 'signup_spam_guard', 'disposable_email_domains', 'geoip_mmdb_path']],
            'captcha' => ['icon' => 'bi-robot', 'keys' => ['captcha', 'captcha_turnstile_publickey', 'captcha_turnstile_secretkey', 'captcha_hcaptcha_publickey', 'captcha_hcaptcha_secretkey']],
            'registration' => ['icon' => 'bi-person-check', 'keys' => ['MEMBERSONLY', 'UPLOADERSONLY', 'INVITEONLY', 'ENABLEINVITES', 'CONFIRMEMAIL', 'ACONFIRM', 'new_user_rank', 'maxusers']],
            'identities' => ['icon' => 'bi-person-badge', 'keys' => ['min_uname', 'max_uname', 'res_uname', 'botacc', 'GUESTS']],
        ],
        'torrents' => [
            'uploads' => ['icon' => 'bi-cloud-arrow-up', 'keys' => ['ALLOWEXTERNAL', 'ANONYMOUSUPLOAD', 'UPLOADSCRAPE', 'torrent_downloads_enabled', 'uploader_auto_promote', 'uploader_role_id', 'max_torrent_size', 'TORRENT_V2', 'TORRENT_HYBRID', 'UPLOADRULES']],
            'tracker' => ['icon' => 'bi-broadcast', 'keys' => ['announce', 'announce_url', 'tracker_refresh', 'peer_health_enabled', 'peer_health_history_enabled', 'insert_announce', 'max_trackers', 'announce_list', 'dead_announce_list']],
            'rewrites' => ['icon' => 'bi-file-earmark-zip', 'keys' => ['insert_prefix_name', 'prefix_name', 'torrent_comment']],
            'storage' => ['icon' => 'bi-folder2-open', 'keys' => ['torrent_dir', 'TORRENT_LOC', 'IMPORT_LOC']],
        ],
        'media' => [
            'layout' => ['icon' => 'bi-layout-three-columns', 'keys' => ['default_theme', 'LEFTNAV', 'RIGHTNAV', 'MIDDLENAV', 'torrenttable_columns', 'torrenttable_expand']],
            'images' => ['icon' => 'bi-image', 'keys' => ['image_max_filesize', 'allowed_image_types', 'ALLOW_EXT_IMAGE', 'de_avatar']],
            'effects' => ['icon' => 'bi-stars', 'keys' => ['site_effect', 'site_effect_intensity']],
            'directories' => ['icon' => 'bi-folder', 'keys' => ['IMAGE_FOLD', 'TMB_FOLD', 'THEME_LOC', 'LOG_LOC', 'blocks_dir']],
        ],
        'community' => [
            'modules' => ['icon' => 'bi-chat-dots', 'keys' => ['FORUMS', 'FORUMS_GUESTREAD', 'SHOUTBOX', 'NEWSON', 'DONATEON', 'OLD_CENSOR']],
            'welcome' => ['icon' => 'bi-envelope-heart', 'keys' => ['WELCOMEPMON', 'WELCOMEPMMSG']],
            'limits' => ['icon' => 'bi-list-ol', 'keys' => ['forum_topics_per_page', 'forum_replies_per_page', 'cmtlim', 'wall_lim', 'RESULT_BLOG', 'currency_symbol', 'rep']],
        ],
        'features' => [
            'modules' => ['icon' => 'bi-grid-1x2-fill', 'keys' => ['torrents_enabled', 'community_enabled', 'blog_enabled']],
            'toggles' => ['icon' => 'bi-toggles', 'keys' => ['comments_enabled', 'votes_enabled', 'search_enabled', 'registration_enabled', 'rss_enabled', 'api_enabled', 'insert_comment', 'sitol']],
            'webpush' => ['icon' => 'bi-bell', 'keys' => ['webpush_enabled', 'webpush_vapid_subject', 'webpush_vapid_public_key', 'webpush_vapid_private_key']],
        ],
        'cache' => [
            'driver' => ['icon' => 'bi-hdd-network', 'keys' => ['cache_type', 'messenger_transport', 'CACHE_PREFIX', 'CACHE_PREFIX_NAME', 'cache_dir']],
            'endpoints' => ['icon' => 'bi-server', 'keys' => ['cache_redis_host', 'cache_redis_port', 'cache_memcached_host', 'cache_memcached_port']],
            'guests' => ['icon' => 'bi-eye', 'keys' => ['record_guest', 'record_guest_type']],
        ],
        'email' => [
            'transport' => ['icon' => 'bi-envelope', 'keys' => ['mail_type', 'mail_smtp_host', 'mail_smtp_port', 'mail_smtp_encryption', 'mail_smtp_auth', 'mail_smtp_user', 'mail_smtp_pass']],
        ],
    ];

    private const array CHOICES = [
        'media_provider' => ['omdb', 'tmdb'],
        'captcha' => ['internal', 'turnstile', 'hcaptcha'],
        'record_guest_type' => ['db', 'redis'],
        'cache_type' => ['disk', 'redis', 'memcached'],
        'messenger_transport' => ['auto', 'redis', 'doctrine'],
        'mail_type' => ['php', 'smtp'],
        'mail_smtp_encryption' => ['', 'tls', 'ssl'],
        'site_effect' => ['none', 'snow', 'newyear', 'christmas', 'halloween', 'autumn', 'cherry', 'hearts', 'stars', 'matrix'],
        'site_effect_intensity' => ['low', 'medium', 'high'],
    ];

    abstract protected function groupKey(): string;

    private function definition(): array
    {
        return self::GROUPS[$this->groupKey()];
    }

    public function key(): string
    {
        return $this->definition()['key'];
    }

    public function title(): string
    {
        return Language::service()->trans('config.title.' . $this->groupKey(), [], 'staff');
    }

    public function icon(): string
    {
        return $this->definition()['icon'];
    }

    public function order(): int
    {
        return $this->definition()['order'];
    }

    public function permission(): string
    {
        return $this->definition()['permission'];
    }

    public function group(): string
    {
        $groupKey = $this->groupKey() === 'search' ? 'group.operations' : 'group.configuration';
        return Language::service()->trans($groupKey, [], 'staff');
    }

    public function description(): string
    {
        return Language::service()->trans('config.description.' . $this->groupKey(), [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        return Language::service()->trans('config.settings.count', ['%count%' => count($this->settingsKeys())], 'staff');
    }

    public function permissions(): array
    {
        return [$this->permission() => Language::service()->trans('config.permission.' . $this->groupKey(), [], 'staff')];
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action === 'save' && $ctx->isPost()) {
            return $this->save($ctx);
        }
        if ($ctx->action === 'reset-defaults' && $ctx->isPost()) {
            return $this->resetDefaults($ctx);
        }
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        return $this->form(Config::siteConfig());
    }

    protected function upsertSetting(Context $ctx, string $key, mixed $value, string $auditAction, string $target = ''): void
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ctx->db->begin();
        $ctx->db->run(
            'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_group = VALUES(setting_group), setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP',
            [$key, $this->groupKey(), $encoded, $ctx->userId()]
        );
        Audit::log($ctx, $auditAction, $target !== '' ? $target : $this->key(), ['key' => $key, 'value' => self::isSensitive($key) ? '[redacted]' : $value]);
        $ctx->db->commit();
        Config::reset();
    }

    private function resetDefaults(Context $ctx): Result
    {
        $defaults = Config::defaultSiteConfig();
        $resetKeys = [];
        foreach ($this->settingsKeys() as $key) {
            if (!array_key_exists($key, $defaults) || self::isSensitive($key)) {
                continue;
            }
            $resetKeys[] = $key;
        }
        if ($resetKeys === []) {
            return Result::redirect($ctx->baseUrl, Language::service()->trans('config.reset.none', [], 'staff'));
        }

        $placeholders = implode(', ', array_fill(0, count($resetKeys), '?'));
        $ctx->db->begin();
        $stmt = $ctx->db->run(
            "DELETE FROM app_config_settings WHERE setting_key IN ({$placeholders})",
            $resetKeys
        );
        $deleted = $stmt instanceof \PDOStatement ? $stmt->rowCount() : 0;
        if ($deleted > 0) {
            Audit::log($ctx, 'config.reset', $this->key(), ['keys' => $resetKeys, 'deleted' => $deleted]);
        }
        $ctx->db->commit();
        Config::reset();

        return Result::redirect(
            $ctx->baseUrl,
            $deleted > 0
                ? Language::service()->trans('config.reset.done', ['%count%' => $deleted], 'staff')
                : Language::service()->trans('config.reset.none', [], 'staff')
        );
    }

    private function save(Context $ctx): Result
    {
        $defaults = Config::defaultSiteConfig();
        $current = Config::siteConfig();
        $submitted = is_array($ctx->post['settings'] ?? null) ? $ctx->post['settings'] : [];
        $clear = is_array($ctx->post['clear_secret'] ?? null) ? $ctx->post['clear_secret'] : [];
        $changes = [];
        $errors = [];

        foreach ($this->settingsKeys() as $key) {
            if (!array_key_exists($key, $defaults)) {
                continue;
            }
            $default = $defaults[$key];
            if (self::isSensitive($key) && ($clear[$key] ?? '') === '1') {
                $changes[$key] = '';
                continue;
            }
            if (!array_key_exists($key, $submitted)) {
                continue;
            }
            if (self::isSensitive($key) && $submitted[$key] === '') {
                continue;
            }

            [$valid, $value, $error] = self::normalizeValue($key, $default, $submitted[$key]);
            if (!$valid) {
                $errors[$key] = $error;
                continue;
            }
            $changes[$key] = $value;
        }

        if ($errors !== []) {
            return $this->form($current, $submitted, $errors);
        }

        $changed = [];
        foreach ($changes as $key => $value) {
            if (($current[$key] ?? null) !== $value) {
                $changed[$key] = $value;
            }
        }
        if ($changed === []) {
            return Result::redirect($ctx->baseUrl, Language::service()->trans('config.no.changes', [], 'staff'));
        }

        $tuples = [];
        $bind = [];
        foreach ($changed as $key => $value) {
            if (self::isSensitive((string) $key) && is_string($value) && $value !== '') {
                $value = SecretBox::encrypt($value);
            }
            $tuples[] = '(?, ?, ?, ?)';
            $bind[] = $key;
            $bind[] = $this->groupKey();
            $bind[] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $bind[] = $ctx->userId();
        }

        $ctx->db->begin();
        $ctx->db->run(
            'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by) VALUES ' . implode(', ', $tuples) . '
             ON DUPLICATE KEY UPDATE setting_group = VALUES(setting_group), setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP',
            $bind
        );
        Audit::log($ctx, 'config.update', $this->key(), ['keys' => array_keys($changed)]);
        $ctx->db->commit();
        Config::reset();

        return Result::redirect($ctx->baseUrl, Language::service()->trans('config.saved', [], 'staff'));
    }

    protected function form(array $values, array $submitted = [], array $errors = []): Result
    {
        $defaults = Config::defaultSiteConfig();
        $settings = [];
        $byKey = [];
        $modifiedCount = 0;

        foreach ($this->settingsKeys() as $key) {
            if (!array_key_exists($key, $defaults)) {
                continue;
            }
            $default = $defaults[$key];
            $currentVal = array_key_exists($key, $values) ? $values[$key] : $default;
            $field = self::field(
                $key,
                $currentVal,
                $default,
                $submitted[$key] ?? null,
                array_key_exists($key, $submitted),
                $errors[$key] ?? null
            );
            $settings[] = $field;
            $byKey[$key] = $field;
            if ($field['modified']) {
                $modifiedCount++;
            }
        }

        $settingGroups = $this->buildSettingGroups($byKey);

        return Result::view('sections/config.latte', [
            'sectionTitle' => $this->title(),
            'sectionIcon' => $this->icon(),
            'settings' => $settings,
            'settingGroups' => $settingGroups,
            'valueCount' => count($settings),
            'modifiedCount' => $modifiedCount,
            'errors' => array_values($errors),
            'quickControls' => null,
            'cacheDiagnostics' => null,
            'cacheControls' => false,
            'pushControls' => null,
            'emailTestControls' => null,
        ]);
    }

    /**
     * Organizes flat setting fields into titled sub-group cards without dropping any unmapped keys.
     * @param array<string, array<string, mixed>> $byKey
     * @return list<array{key:string,title:string,icon:string,items:list<array<string,mixed>>}>
     */
    private function buildSettingGroups(array $byKey): array
    {
        $lang = Language::service();
        $defs = self::SUBGROUPS[$this->groupKey()] ?? [];
        $groups = [];
        $assigned = [];

        foreach ($defs as $subKey => $def) {
            $items = [];
            foreach ($def['keys'] as $key) {
                if (isset($byKey[$key])) {
                    $items[] = $byKey[$key];
                    $assigned[$key] = true;
                }
            }
            if ($items === []) {
                continue;
            }
            $tKey = 'config.subgroup.' . $this->groupKey() . '.' . $subKey;
            $translated = $lang->trans($tKey, [], 'staff');
            $groups[] = [
                'key' => $subKey,
                'title' => $translated !== $tKey ? $translated : ucwords(str_replace('_', ' ', $subKey)),
                'icon' => $def['icon'],
                'items' => $items,
            ];
        }

        $remaining = [];
        foreach ($byKey as $key => $field) {
            if (!isset($assigned[$key])) {
                $remaining[] = $field;
            }
        }
        if ($remaining !== []) {
            $groups[] = [
                'key' => 'other',
                'title' => $defs === [] ? $this->title() : $lang->trans('config.subgroup.other', [], 'staff'),
                'icon' => $this->icon(),
                'items' => $remaining,
            ];
        }

        return $groups;
    }

    private function settingsKeys(): array
    {
        return Config::settingsInGroup($this->groupKey());
    }

    private static function field(string $key, mixed $value, mixed $default, mixed $posted, bool $wasPosted, ?string $error): array
    {
        $sensitive = self::isSensitive($key);
        $inputValue = $wasPosted && is_string($posted) ? $posted : self::inputValue($value);
        $choices = self::dynamicChoices($key, $inputValue);

        if ($sensitive) {
            $type = 'password';
            $inputValue = '';
        } elseif ($choices !== []) {
            $type = 'select';
        } elseif (is_bool($value)) {
            $type = 'boolean';
        } elseif (is_int($value) || is_float($value)) {
            $type = 'number';
        } elseif (is_array($value)) {
            $type = 'json';
        } elseif ($value === null) {
            $type = 'nullable';
        } elseif (is_string($value) && (strlen($value) > 120 || str_contains($value, "\n") || $key === 'external_link_whitelist' || $key === 'disclaimer_text' || $key === 'SITENOTICE' || $key === 'UPLOADRULES')) {
            $type = 'textarea';
        } else {
            $type = 'text';
        }

        $lang = Language::service();
        $labelKey = 'config.key.' . $key;
        $translatedLabel = $lang->trans($labelKey, [], 'staff');
        $label = $translatedLabel !== $labelKey
            ? $translatedLabel
            : ucwords(str_replace('_', ' ', $key));

        $helpKey = $labelKey . '.help';
        $translatedHelp = $lang->trans($helpKey, [], 'staff');
        $help = $translatedHelp !== $helpKey ? $translatedHelp : null;

        return [
            'key' => $key,
            'label' => $label,
            'help' => $help,
            'type' => $type,
            'value' => $inputValue,
            'choices' => $choices,
            'checked' => $wasPosted ? $posted === '1' : $value === true,
            'configured' => $value !== '' && $value !== null,
            'modified' => !$sensitive && ($value !== $default),
            'error' => $error,
        ];
    }

    /** @return list<string|array{value:string,label:string}> */
    private static function dynamicChoices(string $key, string $currentValue): array
    {
        if ($key === 'site_effect') {
            return [
                ['value' => 'none', 'label' => 'None (Disabled)'],
                ['value' => 'snow', 'label' => 'Winter Snowfall'],
                ['value' => 'newyear', 'label' => 'New Year Fireworks & Confetti'],
                ['value' => 'christmas', 'label' => 'Christmas Lights & Snow'],
                ['value' => 'halloween', 'label' => 'Halloween (Ghosts, Bats & Embers)'],
                ['value' => 'autumn', 'label' => 'Autumn Falling Leaves'],
                ['value' => 'cherry', 'label' => 'Spring Cherry Blossoms'],
                ['value' => 'hearts', 'label' => 'Valentine Floating Hearts'],
                ['value' => 'stars', 'label' => 'Twinkling Starfield'],
                ['value' => 'matrix', 'label' => 'Matrix Digital Rain'],
            ];
        }

        if ($key === 'site_effect_intensity') {
            return [
                ['value' => 'low', 'label' => 'Subtle (Low)'],
                ['value' => 'medium', 'label' => 'Balanced (Medium)'],
                ['value' => 'high', 'label' => 'Festive (High)'],
            ];
        }

        if (isset(self::CHOICES[$key])) {
            return self::CHOICES[$key];
        }

        if ($key === 'uploader_role_id' || $key === 'new_user_rank') {
            $choices = $key === 'uploader_role_id'
                ? [['value' => '0', 'label' => 'Disabled (manual role assignment)']]
                : [];
            try {
                $roleRows = (new \JH\DB\Dbexec(true))->run('SELECT id, name FROM roles ORDER BY id ASC', null, 'ALL') ?: [];
                foreach ($roleRows as $rr) {
                    $choices[] = [
                        'value' => (string) $rr['id'],
                        'label' => '#' . $rr['id'] . ' — ' . (string) $rr['name'],
                    ];
                }
            } catch (\Throwable) {
            }
            return count($choices) > ($key === 'uploader_role_id' ? 1 : 0) ? $choices : [];
        }

        if ($key === 'default_language') {
            $choices = [];
            try {
                foreach (Language::available() as $langRow) {
                    $choices[] = [
                        'value' => (string) $langRow['id'],
                        'label' => '#' . $langRow['id'] . ' — ' . $langRow['name'] . ' (' . $langRow['locale'] . ')',
                    ];
                }
            } catch (\Throwable) {
            }
            return $choices;
        }

        if ($key === 'SITE_TZ') {
            try {
                $tzList = \DateTimeZone::listIdentifiers();
                if ($currentValue !== '' && !in_array($currentValue, $tzList, true)) {
                    array_unshift($tzList, $currentValue);
                }
                return $tzList;
            } catch (\Throwable) {
                return [];
            }
        }

        return [];
    }

    private static function inputValue(mixed $value): string
    {
        if (is_array($value)) {
            return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        return $value === null ? '' : (string) $value;
    }

    private static function isSensitive(string $key): bool
    {
        return Config::isSensitiveKey($key);
    }

    private static function normalizeValue(string $key, mixed $default, mixed $raw): array
    {
        if (!is_string($raw)) {
            return [false, null, Language::service()->trans('config.error.value', [], 'staff')];
        }

        if (isset(self::CHOICES[$key])) {
            return in_array($raw, self::CHOICES[$key], true)
                ? [true, $raw, null]
                : [false, null, Language::service()->trans('config.error.choice', [], 'staff')];
        }
        if (is_bool($default)) {
            return in_array($raw, ['0', '1'], true)
                ? [true, $raw === '1', null]
                : [false, null, Language::service()->trans('config.error.boolean', [], 'staff')];
        }
        if (is_int($default)) {
            $value = filter_var($raw, FILTER_VALIDATE_INT);
            if ($value !== false && $key === 'uploader_role_id' && $value < 0) {
                return [false, null, Language::service()->trans('config.error.integer.range', [], 'staff')];
            }
            if ($value !== false && $key === 'omdb_cache_ttl' && ($value < 0 || $value > 2592000)) {
                return [false, null, Language::service()->trans('config.error.omdb.ttl', [], 'staff')];
            }
            if ($value !== false && $key === 'search_port' && ($value < 1 || $value > 65535)) {
                return [false, null, Language::service()->trans('config.error.port', [], 'staff')];
            }
            if ($value !== false && in_array($key, ['forum_topics_per_page', 'forum_replies_per_page'], true) && ($value < 1 || $value > 100)) {
                return [false, null, Language::service()->trans('config.error.integer.range', [], 'staff')];
            }
            return $value !== false
                ? [true, $value, null]
                : [false, null, Language::service()->trans('config.error.integer', [], 'staff')];
        }
        if (is_float($default)) {
            return is_numeric($raw)
                ? [true, (float) $raw, null]
                : [false, null, Language::service()->trans('config.error.number', [], 'staff')];
        }
        if ($default === null) {
            if (trim($raw) === '' || strtolower(trim($raw)) === 'null') {
                return [true, null, null];
            }
            $value = filter_var($raw, FILTER_VALIDATE_INT);
            return $value !== false && $value >= 0
                ? [true, $value, null]
                : [false, null, Language::service()->trans('config.error.nullable', [], 'staff')];
        }
        if (is_array($default)) {
            try {
                $value = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return [false, null, Language::service()->trans('config.error.json', [], 'staff')];
            }
            return is_array($value)
                ? [true, $value, null]
                : [false, null, Language::service()->trans('config.error.json.type', [], 'staff')];
        }
        if (!is_string($default) || strlen($raw) > 100000) {
            return [false, null, Language::service()->trans('config.error.type', [], 'staff')];
        }
        if ($key === 'audit_alert_webhook' && trim($raw) !== '' && !\JH\Security\InputValidator::isSafeWebhookUrl(trim($raw))) {
            return [false, null, 'Webhook URL must be a valid public HTTPS endpoint.'];
        }
        return [true, $raw, null];
    }
}
