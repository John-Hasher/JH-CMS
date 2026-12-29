<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequireLogin
{
    public function __construct(public readonly bool $ajax = false)
    {
    }
}
