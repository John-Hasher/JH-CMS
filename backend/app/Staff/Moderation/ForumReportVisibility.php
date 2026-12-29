<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Community\Forum;
use JH\DB\Dbexec;

final class ForumReportVisibility
{
    public static function condition(array $user, Dbexec $db): array
    {
        if (!(new Forum($db))->canVisit($user)) {
            return ["r.type <> 'forum_post'", []];
        }

        return [
            "(r.type <> 'forum_post' OR EXISTS (
                SELECT 1 FROM forum_posts fp
                JOIN forum_topics ft ON ft.id = fp.topicid
                JOIN forum_forums ff ON ff.id = ft.forumid
                JOIN forum_groups fg ON fg.id = ff.group_id
                WHERE fp.id = r.votedfor
                  AND GREATEST(COALESCE(fg.minclassread, 1), COALESCE(ff.minclassread, 1), COALESCE(ft.minclassread, 0)) <= ?
            ))",
            [(int) ($user['class'] ?? 0)],
        ];
    }
}
