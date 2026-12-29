<?php
declare(strict_types=1);
namespace JH\Staff\Moderation;

use JH\DB\Dbexec;
use JH\Language;
use Symfony\Component\Translation\Translator;

class Moderation
{

protected const ALLOWED_TYPES = [
    'torrents', 'comments', 'userwall', 'users', 'blog', 'thread', 'forum', 'forum_post', 'images', 'other'
];
protected const ALLOWED_TABLES = [
    'torrents', 'comments', 'userwall', 'users', 'blog', 'thread', 'forum', 'forum_post', 'images'
];

protected Dbexec $db;
protected Translator $lang;

protected static function resourceTable(string $type): string
{
    return $type === 'forum_post' ? 'forum_post_report_state' : $type;
}

public function __construct(?Dbexec $db = null)
{
    $this->db = $db ?? new Dbexec(true);
    $this->lang = Language::service();
}

}
