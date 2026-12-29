<?php
declare(strict_types=1);

namespace JH\Maintenance;

/**
 * Scheduled Symfony Messenger command for periodic cache, temp, guest, and session cleanup.
 */
final readonly class RunMaintenance
{
    public function __construct(public bool $manual = false)
    {
    }
}
