<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

final class RulesSection extends ContentGuide
{
    public function order(): int
    { return 42; }
    protected function guide(): string
    { return 'rules'; }
}
