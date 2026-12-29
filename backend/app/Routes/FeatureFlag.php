<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class FeatureFlag
{
    public function __construct(
        public readonly string $flag,
        public readonly bool $ajax = false,
        public readonly string $messageKey = '',
    )
    {
    }
}
