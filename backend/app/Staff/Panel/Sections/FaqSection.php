<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

final class FaqSection extends ContentGuide
{
    public function order(): int
    { return 41; }
    protected function guide(): string
    { return 'faq'; }
}
