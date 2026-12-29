<?php
declare(strict_types=1);
namespace JH\Theme;

use Latte\Engine;
use Latte\Runtime\Template as LatteTemplate;

final class Layout
{
    public function __construct(private array $standalone)
    {}

    public function register(Engine $latte): void
    {
        $latte->addProvider('coreParentFinder', function (LatteTemplate $t): ?string {
            if ($t->getReferenceType() !== null || \in_array($t->getName(), $this->standalone, true)) {
                return null;
            }
            return str_repeat('../', substr_count($t->getName(), '/')) . 'layout.latte';
        });
    }
}
