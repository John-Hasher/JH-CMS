<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\ConfigGroupSection;

final class MediaConfigSection extends ConfigGroupSection
{
    protected function groupKey(): string
    {
        return 'media';
    }
}
