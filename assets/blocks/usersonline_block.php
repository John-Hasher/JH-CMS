<?php
declare(strict_types=1);

use JH\Common\Time;
use JH\Init\Init;
use JH\Theme\Template as T;
use JH\User\User;

T::beginBlock($lang->trans('onlineusers', [], 'blocks'));

$expires = 120; // 2-minute cache for live feel without hammering the DB
$cacheKey = 'usersonline_block_v2';

if (($rows = $cache->get($cacheKey, $expires)) === false) {
    $rows = $DB->run(
        "SELECT id FROM users
          WHERE enabled = 'yes'
            AND status = 'confirmed'
            AND privacy != 'strong'
            AND COALESCE(deleted, 0) = 0
            AND last_access >= DATE_SUB(?, INTERVAL 15 MINUTE)
          ORDER BY last_access DESC",
        [Time::datetimeNow()],
        'ALL'
    );
    $rows = is_array($rows) ? $rows : [];
    $cache->set($cacheKey, $rows, $expires);
}

$ids = array_values(array_filter(array_map(static fn(array $r): int => (int) ($r['id'] ?? 0), $rows)));
if ($ids !== []) {
    User::preload($ids);
}

$onlineUsers = [];
foreach ($ids as $uid) {
    $u = new User('id', $uid);
    if ($u->status()) {
        $onlineUsers[] = $u;
    }
}

$memberCount = count($onlineUsers);
$guestCount  = (int) Init::guestCount();
$membersLbl  = htmlspecialchars($lang->trans('online.members', [], 'blocks'), ENT_QUOTES, 'UTF-8');
$guestsLbl   = htmlspecialchars($lang->trans('online.guests', [], 'blocks'), ENT_QUOTES, 'UTF-8');

echo '<div id="uOnline" class="uonline-block">';
echo '<div class="uonline-stats">';
echo '<span class="uonline-stat">'
    . '<span class="avatar-status status-online position-static d-inline-block" style="--bs-avatar-status-size:.5rem;--bs-avatar-status-border-width:0;" aria-hidden="true"></span>'
    . '<span class="fg-2">' . $membersLbl . '</span>'
    . '<strong>' . $memberCount . '</strong>'
    . '</span>';
echo '<span class="uonline-stat">'
    . '<i class="bi bi-person fg-2" aria-hidden="true"></i>'
    . '<span class="fg-2">' . $guestsLbl . '</span>'
    . '<strong>' . $guestCount . '</strong>'
    . '</span>';
echo '</div>';

if ($onlineUsers === []) {
    echo '<p class="small fg-2 mb-0">' . htmlspecialchars($lang->trans('online.no', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</p>';
} else {
    echo '<div class="uonline-list">';
    foreach ($onlineUsers as $u) {
        $url    = htmlspecialchars($u->url(), ENT_QUOTES, 'UTF-8');
        $alt    = htmlspecialchars($u->name(), ENT_QUOTES, 'UTF-8');
        $avatar = htmlspecialchars($u->avatar(), ENT_QUOTES, 'UTF-8');
        echo '<a href="' . $url . '" class="uonline-chip" title="' . $alt . '">'
            . '<span class="avatar uonline-avatar">'
            . '<img src="' . $avatar . '" alt="' . $alt . '" class="avatar-img" loading="lazy">'
            . '<span class="avatar-status status-online" aria-hidden="true"></span>'
            . '</span>'
            . '<span class="uonline-name">' . $u->name(true) . '</span>'
            . '</a>';
    }
    echo '</div>';
}

echo '</div>';

T::endBlock();
