<?php
declare(strict_types=1);

use JH\Auth\TwoFactor;
use JH\Common\Config;
use JH\Http;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Security\Csrf;
use JH\Staff\Moderation\History;
use JH\Staff\Moderation\ModPanel;
use JH\Staff\Moderation\ModPanelBoard;
use JH\Staff\Moderation\Report;
use JH\Theme\View;

Init::loggedIn();

$user = Http::getSession('CURUSER');
if (!is_array($user) || !permission('mod.panel')) {
    Misc::showError();
    exit;
}

if (Config::siteConfig()['staff_require_2fa'] ?? false) {
    if (!(new TwoFactor())->hasAnyFactor((int) ($user['id'] ?? 0))) {
        Http::redirect('/accountsettings/?require_2fa=1#security');
        exit;
    }
}

$tabs = [
    'torrents' => ['icon' => 'icon-torrent', 'label' => 'Torrents'],
    'users'    => ['icon' => 'bi-people-fill', 'label' => 'Users'],
    'blog'     => ['icon' => 'bi-journal-text', 'label' => 'Blog'],
    'comments' => ['icon' => 'bi-chat-dots-fill', 'label' => 'Comments'],
    'userwall' => ['icon' => 'bi-chat-square-text-fill', 'label' => 'User walls'],
    'forum'    => ['icon' => 'bi-chat-left-text-fill', 'label' => 'Forum'],
    'images'   => ['icon' => 'bi-images', 'label' => 'Images'],
    'history'  => ['icon' => 'bi-clock-history', 'label' => 'History'],
];

$board = new ModPanelBoard();
$canControl = permission('mod.panel.control');
$boardCsrf = new Csrf('modpanel_board_token');
$activeTab = (string) Http::attribute('pg', '');
$welcome = $activeTab === '';
$sectionData = null;
$sectionError = false;
$invalidTab = false;
$history = null;
$historyTypes = [];
$historyType = '';

if (Http::method() === 'POST' && $welcome) {
    if (!$canControl) {
        Misc::showError('Access Denied', 'You do not have permission to manage moderation alerts or context.');
        exit;
    }
    if (!$boardCsrf->verifyRequest()) {
        Http::flash('danger', 'Your session expired. Refresh the page and try again.');
        Http::redirect('/modpanel/', 303);
    }
    $actorId = (int) ($user['id'] ?? 0);
    $boardAction = (string) Http::post('action', '');
    try {
        switch ($boardAction) {
            case 'save_context':
                $board->saveContext($actorId, (string) Http::post('context_title', ''), (string) Http::post('context_body', ''));
                Http::flash('success', 'Moderation context updated.');
                break;
            case 'create_alert':
                $board->saveAlert($actorId, Http::request()->request->all(), null);
                Http::flash('success', 'Moderation alert added.');
                break;
            case 'update_alert':
                $board->saveAlert($actorId, Http::request()->request->all(), (int) Http::post('alert_id', 0));
                Http::flash('success', 'Moderation alert updated.');
                break;
            case 'toggle_alert':
                $board->toggleAlert($actorId, (int) Http::post('alert_id', 0));
                Http::flash('success', 'Moderation alert status updated.');
                break;
            case 'delete_alert':
                $board->deleteAlert($actorId, (int) Http::post('alert_id', 0));
                Http::flash('success', 'Moderation alert deleted.');
                break;
            default:
                throw new InvalidArgumentException('Invalid moderation action.');
        }
        $boardCsrf->refreshToken();
    } catch (InvalidArgumentException $e) {
        Http::flash('danger', $e->getMessage());
    }
    Http::redirect('/modpanel/', 303);
}

$permittedTypes = ModPanel::permittedTypes();
$pendingByTab = (new Report())->countPendingByType($permittedTypes);
$pinnedAlerts = $welcome ? [] : $board->activeAlerts(true);
$activeAlerts = $welcome ? $board->activeAlerts(false) : [];
$manageAlerts = ($welcome && $canControl) ? $board->allAlerts() : [];
$modContext = $welcome ? $board->getContext() : null;

if ($welcome) {
    // Landing state; alerts, context, and queue counters are loaded above.
} elseif ($activeTab === 'history') {
    foreach ($permittedTypes as $type) {
        $historyTypes[$type] = $type === 'forum_post' ? 'Forum posts' : $tabs[$type]['label'];
    }
    $historyType = Http::query('type', '');
    $pageInput = Http::query('page', '1');
    if (!is_string($historyType) || ($historyType !== '' && !isset($historyTypes[$historyType]))
        || (!is_string($pageInput) && !is_int($pageInput))
        || filter_var($pageInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        Misc::showError();
    }
    $history = (new History())->fetch(
        $historyType === '' ? array_keys($historyTypes) : [$historyType],
        (int) $pageInput
    );
} elseif (isset($tabs[$activeTab])) {
    $panel = new ModPanel($activeTab);
    if ($panel->statusCheck()) {
        $sectionData = $panel->fetchItems();
    } else {
        $sectionError = true;
    }
} else {
    $invalidTab = true;
}

$csrf = new Csrf('report_manage_token', 'HTTP_X_CSRF_TOKEN');

Http::response(View::render('modpanel/report-panel.latte', [
    'title'           => 'Mod Panel',
    'frame_caption'   => 'Moderation Panel',
    'show_blocks'     => false,
    'tabs'            => $tabs,
    'activeTab'       => $activeTab,
    'welcome'         => $welcome,
    'sectionData'     => $sectionData,
    'sectionHtml'     => null,
    'sectionError'    => $sectionError,
    'invalidTab'      => $invalidTab,
    'history'         => $history,
    'historyTypes'    => $historyTypes,
    'historyType'     => $historyType,
    'pendingByTab'    => $pendingByTab,
    'permittedTabs'   => array_values(array_intersect(array_keys($tabs), array_map(static fn(string $t): string => $t === 'forum_post' ? 'forum' : $t, $permittedTypes))),
    'reportCsrfToken' => $csrf->getToken(),
    'canControl'      => $canControl,
    'pinnedAlerts'    => $pinnedAlerts,
    'activeAlerts'    => $activeAlerts,
    'manageAlerts'    => $manageAlerts,
    'modContext'      => $modContext,
    'boardCsrfToken'  => $boardCsrf->getToken(),
]));
