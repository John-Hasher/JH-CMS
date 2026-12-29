<?php
declare(strict_types=1);

use JH\Http;
use JH\Theme\View;
use JH\User\Achievement;

$user = Http::getSession('CURUSER');
$userId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;

$rawAchievements = Achievement::allWithEarnedStats($userId);

$categories = [];
$totalEarnedCount = 0;
$userEarnedCount = 0;

foreach ($rawAchievements as $ach) {
    $catKey = (string) $ach['category_key'];
    if (!isset($categories[$catKey])) {
        $categories[$catKey] = [
            'name' => (string) $ach['category_name'],
            'key' => $catKey,
            'style_class' => $ach['style_class'] ?? 'common',
            'achievements' => [],
        ];
    }

    $isEarned = (bool) ($ach['is_earned'] ?? false);
    if ($isEarned) {
        $userEarnedCount++;
    }
    $totalEarnedCount += (int) $ach['earned_count'];

    $categories[$catKey]['achievements'][] = [
        'id' => (int) $ach['id'],
        'name' => (string) $ach['name'],
        'description' => (string) $ach['description'],
        'task_name' => (string) $ach['task_name'],
        'task_type' => (string) $ach['task_type'],
        'target_value' => (string) $ach['target_value'],
        'task_unit' => (string) $ach['task_unit'],
        'earned_count' => (int) $ach['earned_count'],
        'is_earned' => $isEarned,
        'earned_at' => $ach['earned_at'] ?? null,
    ];
}

Http::response(View::render('other/achievements.latte', [
    'title' => lang()->trans('achievements.title', domain: 'common'),
    'show_blocks' => false,
    'categories' => $categories,
    'totalAchievements' => count($rawAchievements),
    'totalEarnedCount' => $totalEarnedCount,
    'userEarnedCount' => $userEarnedCount,
    'isLoggedIn' => $userId > 0,
]));
