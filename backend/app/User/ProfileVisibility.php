<?php
declare(strict_types=1);

namespace JH\User;

/**
 * Per-user staff-controlled visibility overrides for profile tabs, reputation, grid, wall, and action buttons.
 */
final class ProfileVisibility
{
    public const array HIDEABLE_TABS = ['friends', 'blog', 'uploads', 'reputation'];

    /**
     * @return array{
     *   hide_tabs: bool,
     *   hidden_tabs: list<string>,
     *   hide_message: bool,
     *   hide_report: bool,
     *   hide_add_friend: bool,
     *   hide_reputation: bool,
     *   hide_profile_grid: bool,
     *   hide_profile_wall: bool
     * }
     */
    public static function defaults(): array
    {
        return [
            'hide_tabs'         => false,
            'hidden_tabs'       => [],
            'hide_message'      => false,
            'hide_report'       => false,
            'hide_add_friend'   => false,
            'hide_reputation'   => false,
            'hide_profile_grid' => false,
            'hide_profile_wall' => false,
        ];
    }

    /**
     * @return array{
     *   hide_tabs: bool,
     *   hidden_tabs: list<string>,
     *   hide_message: bool,
     *   hide_report: bool,
     *   hide_add_friend: bool,
     *   hide_reputation: bool,
     *   hide_profile_grid: bool,
     *   hide_profile_wall: bool
     * }
     */
    public static function decode(?string $raw): array
    {
        $defaults = self::defaults();
        if ($raw === null || trim($raw) === '') {
            return $defaults;
        }
        $decoded = json_decode($raw, true);
        if (!\is_array($decoded)) {
            return $defaults;
        }
        $tabs = [];
        if (\is_array($decoded['hidden_tabs'] ?? null)) {
            foreach ($decoded['hidden_tabs'] as $t) {
                $t = (string) $t;
                if (\in_array($t, self::HIDEABLE_TABS, true) && !\in_array($t, $tabs, true)) {
                    $tabs[] = $t;
                }
            }
        }
        return [
            'hide_tabs'         => !empty($decoded['hide_tabs']),
            'hidden_tabs'       => $tabs,
            'hide_message'      => !empty($decoded['hide_message']),
            'hide_report'       => !empty($decoded['hide_report']),
            'hide_add_friend'   => !empty($decoded['hide_add_friend']),
            'hide_reputation'   => !empty($decoded['hide_reputation']),
            'hide_profile_grid' => !empty($decoded['hide_profile_grid']),
            'hide_profile_wall' => !empty($decoded['hide_profile_wall']),
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    public static function encode(array $options): ?string
    {
        $clean = self::decode(json_encode($options) ?: null);
        if (
            !$clean['hide_tabs']
            && $clean['hidden_tabs'] === []
            && !$clean['hide_message']
            && !$clean['hide_report']
            && !$clean['hide_add_friend']
            && !$clean['hide_reputation']
            && !$clean['hide_profile_grid']
            && !$clean['hide_profile_wall']
        ) {
            return null;
        }
        return json_encode($clean, JSON_UNESCAPED_SLASHES) ?: null;
    }

    /**
     * @param array<string, mixed> $post
     * @return array{
     *   hide_tabs: bool,
     *   hidden_tabs: list<string>,
     *   hide_message: bool,
     *   hide_report: bool,
     *   hide_add_friend: bool,
     *   hide_reputation: bool,
     *   hide_profile_grid: bool,
     *   hide_profile_wall: bool
     * }
     */
    public static function fromPost(array $post): array
    {
        $rawTabs = \is_array($post['profile_hidden_tabs'] ?? null) ? $post['profile_hidden_tabs'] : [];
        $tabs = [];
        foreach ($rawTabs as $t) {
            $t = (string) $t;
            if (\in_array($t, self::HIDEABLE_TABS, true) && !\in_array($t, $tabs, true)) {
                $tabs[] = $t;
            }
        }
        return [
            'hide_tabs'         => ($post['profile_hide_tabs'] ?? '0') === '1',
            'hidden_tabs'       => $tabs,
            'hide_message'      => ($post['profile_hide_message'] ?? '0') === '1',
            'hide_report'       => ($post['profile_hide_report'] ?? '0') === '1',
            'hide_add_friend'   => ($post['profile_hide_add_friend'] ?? '0') === '1',
            'hide_reputation'   => ($post['profile_hide_reputation'] ?? '0') === '1',
            'hide_profile_grid' => ($post['profile_hide_grid'] ?? '0') === '1',
            'hide_profile_wall' => ($post['profile_hide_wall'] ?? '0') === '1',
        ];
    }

    /**
     * @param array{
     *   hide_tabs: bool,
     *   hidden_tabs: list<string>,
     *   hide_message: bool,
     *   hide_report: bool,
     *   hide_add_friend: bool,
     *   hide_reputation: bool,
     *   hide_profile_grid: bool,
     *   hide_profile_wall: bool
     * } $options
     */
    public static function isTabHidden(array $options, string $tab): bool
    {
        if ($tab === 'profile' || $tab === 'prcontrol') {
            return false;
        }
        if ($options['hide_tabs']) {
            return true;
        }
        if ($tab === 'reputation' && $options['hide_reputation']) {
            return true;
        }
        return \in_array($tab, $options['hidden_tabs'], true);
    }
}
