<?php

declare(strict_types=1);

// Types the tests use as output classes and tool inputs.

namespace OtterAgents\Tests;

use OtterAgents\Desc;
use OtterAgents\ListOf;

enum Category: string
{
    case Billing = 'billing';
    case Service = 'service';
    case Other = 'other';
}

final class Line
{
    public function __construct(public string $product, public float $amount)
    {
    }
}

final class Classification
{
    public function __construct(
        #[Desc('billing, service or other')] public Category $category,
        public bool $urgent,
        #[ListOf(Line::class)] public array $lines = [],
        public ?string $note = null,
    ) {
    }
}

final class Label
{
    public function __construct(public string $label, public int $score)
    {
    }
}

final class Node
{
    public function __construct(public string $name, public ?Node $parent = null)
    {
    }
}

final class NoConstructor
{
    public string $name = '';
}
