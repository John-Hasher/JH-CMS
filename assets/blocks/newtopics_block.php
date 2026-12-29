<?php
use JH\Http;
use JH\Theme\Template as T;
use JH\Community\Forum;

$forumUser = Http::getSession('CURUSER');
$forumUser = is_array($forumUser) ? $forumUser : \JH\Common\Config::GUESTS;

$forum = new Forum();
if ($forum->canVisit($forumUser)) {
    T::beginBlock($lang->trans('newtopics', [], 'blocks'));

    $expires = 300; // Cache time in seconds; the key follows the reader's class because topics are class-restricted
    $key = 'newtopics_block_v2_' . ((int) ($forumUser['id'] ?? 0) > 0 ? 'c' . (int) ($forumUser['class'] ?? 0) : 'guest');
    if (($topics = $cache->get($key, $expires)) === false) {
        $topics = $forum->newTopics($forumUser, 6);
        $cache->set($key, $topics, $expires);
    }

    if (!$topics) {
        echo '<div class="small fg-2">' . htmlspecialchars($lang->trans('topics.no', [], 'blocks'), ENT_QUOTES, 'UTF-8') . '</div>';
    } else {
        echo '<ul class="list-unstyled mb-0">';
        foreach ($topics as $i => $topic) {
            echo '<li>' . ($i > 0 ? '<hr class="my-2">' : '') . '<i class="bi bi-chat-left-text fg-primary me-1" aria-hidden="true"></i>'
                . '<a class="text-decoration-none text-break" href="/community/topic/' . htmlspecialchars($topic['topic_slug'], ENT_QUOTES, 'UTF-8') . '/1/">'
                . htmlspecialchars($topic['subject'], ENT_QUOTES, 'UTF-8') . '</a>'
                . '<div class="small fg-2">'
                . ($topic['author'] !== '' ? '<i class="bi bi-person me-1" aria-hidden="true"></i>' . htmlspecialchars($topic['author'], ENT_QUOTES, 'UTF-8') : '')
                . ($topic['created'] ? ' <i class="bi bi-clock ms-1 me-1" aria-hidden="true"></i>' . \JH\Common\Time::timeTag($topic['created']) : '')
                . '</div></li>';
        }
        echo '</ul>';
    }

    T::endBlock();
}
