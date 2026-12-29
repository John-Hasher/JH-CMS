<?php
use JH\Theme\Template as T;
use JH\Page\ViewFormat;

$latestPollId = (int) $DB->run('SELECT id FROM forum_polls WHERE closed = 0 AND (closes_at IS NULL OR closes_at > NOW()) ORDER BY id DESC LIMIT 1', null, 'COUNT');
if ($latestPollId > 0) {
    T::beginBlock('Poll');
    echo ViewFormat::pollWidget($latestPollId);
    T::endBlock();
}
