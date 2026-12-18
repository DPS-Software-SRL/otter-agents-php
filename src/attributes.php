<?php

declare(strict_types=1);

// Attributes that add to the JSON Schema what PHP's types can't say.

namespace OtterAgents;

/** The description the model sees for a field of an output class or a parameter of a tool. */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final class Desc
{
    public function __construct(public readonly string $text)
    {
    }
}

/**
 * What goes in an array field, because PHP's array has no item type: #[ListOf('string')] or
 * #[ListOf(Item::class)]. Without it the field is a list of anything.
 */
#[\Attribute(\Attribute::TARGET_PARAMETER | \Attribute::TARGET_PROPERTY)]
final class ListOf
{
    public function __construct(public readonly string $type)
    {
    }
}
