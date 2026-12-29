<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\RateLimit;
use JH\Routes\Route;
use JH\Staff\Panel\Panel;

final class ModerationController extends BaseController
{
    #[Route(['GET', 'POST'], '/staffpanel/[{section}/[{action}/[{id:\d+}/]]]', name: 'staff.panel')]
    public static function staffPanel(?string $section = null, ?string $action = null, ?int $id = null): void
    {
        Panel::dispatch($section, $action, $id);
    }

    #[Route('GET', '/report/pending-count/', name: 'report.pending_count')]
    public static function pendingReportCount(): void
    {
        self::requirePage('response/report/pending-count');
    }

    #[Route(['GET', 'POST'], '/modpanel/[{type}/]', name: 'modpanel')]
    public static function modPanel(?string $type = null): void
    {
        self::requirePage('modpanel/report-panel', ['pg' => $type]);
    }

    #[Route(['GET', 'POST'], '/uploadercontrol/[{type}/[{id:\d+}/]]', name: 'uploader.control')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    public static function uploaderControl(?string $type = null, ?int $id = null): void
    {
        self::requirePage('staff/ucontrol', ['sel' => $type, 'id' => $id]);
    }

    #[Route(['GET', 'POST'], '/request/uploaderstatus/', name: 'uploader.request')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    public static function requestUploaderStatus(): void
    {
        self::requirePage('request/usrequest');
    }

    #[Route(['GET', 'POST'], '/report/', name: 'report')]
    #[RateLimit(max: 15, window: 300, scope: 'user', ajax: true, postOnly: true)]
    public static function report(): void
    {
        self::requirePage('response/report/report');
    }

    #[Route(['GET', 'POST'], '/report/manage/', name: 'report.manage')]
    #[RateLimit(max: 60, window: 60, scope: 'user', ajax: true, postOnly: true)]
    public static function reportManage(): void
    {
        self::requirePage('response/report/manage');
    }

    #[Route('POST', '/report/bulk-close/', name: 'report.bulk_close')]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function reportBulkClose(): void
    {
        self::requirePage('response/report/bulk_close');
    }
}
