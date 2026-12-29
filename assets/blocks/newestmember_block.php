<?php
use JH\Theme\Template as T;

T::beginBlock('Newest Members');

$expires = 600;
if (($rows = $cache->get('newestmember_block_v2', $expires)) === false) {
    $rows = $DB->run(
        "SELECT username FROM users
          WHERE enabled = 'yes' AND status = 'confirmed' AND privacy != 'strong' AND COALESCE(deleted, 0) = 0
          ORDER BY id DESC LIMIT 5",
        null,
        'ALL'
    );
    $rows = is_array($rows) ? $rows : [];
    $cache->set('newestmember_block_v2', $rows, $expires);
}

if (!$rows) {
    echo '<div class="small fg-2">—</div>';
} else {
    echo '<ul class="list-unstyled mb-0">';
    foreach ($rows as $row) {
        $u = (string) $row['username'];
        echo '<li class="mb-1"><i class="bi bi-person me-1 fg-2" aria-hidden="true"></i>'
            . '<a class="text-decoration-none small fw-semibold" href="/user/' . rawurlencode($u) . '/">'
            . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '</a></li>';
    }
    echo '</ul>';
}

T::endBlock();
