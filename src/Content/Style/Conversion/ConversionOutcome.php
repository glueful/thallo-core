<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

/** What a conversion rule decided for one legacy field value (visual builder spec §7.2). */
final readonly class ConversionOutcome
{
    public const SETTING = 'setting';
    public const ADVANCED = 'advanced';
    public const DATA = 'data';
    public const DISCARD = 'discard';
    public const UNMAPPABLE = 'unmappable';
    public const KEPT = 'kept';
    public const MOVED = 'moved';
    public const RETAINED = 'retained';

    /**
     * @param array<string, array<string, array<string,mixed>>> $settings path => breakpoint => typed value
     * @param list<string> $removeFields
     */
    private function __construct(
        public string $kind,
        public ?string $target = null,
        public mixed $value = null,
        public string $breakpoint = 'base',
        public ?string $reason = null,
        public array $settings = [],
        public array $removeFields = [],
    ) {
    }

    /**
     * A block-level rule's verdict: write `$settings` into the block's own style, as given (the
     * rule has already weighed what the block holds), and remove `$removeFields` from its data.
     *
     * @param array<string, array<string, array<string,mixed>>> $settings path => breakpoint => typed value
     * @param list<string> $removeFields
     */
    public static function moved(array $settings, array $removeFields): self
    {
        return new self(self::MOVED, null, null, 'base', null, $settings, $removeFields);
    }

    /**
     * A block-level rule keeps the fields where they are, because moving them is not proven to
     * draw the same. Reported, never blocking: the document stays pending and is weighed again.
     */
    public static function retained(string $reason): self
    {
        return new self(self::RETAINED, null, null, 'base', $reason);
    }

    /** The value becomes a typed settings value at `$path` (`base` unless stated). */
    public static function setting(string $path, array $value, string $breakpoint = 'base'): self
    {
        return new self(self::SETTING, $path, $value, $breakpoint);
    }

    /** The value becomes an advanced setting (`anchor`, `css_classes`, `attributes`, `accessibility.label`). */
    public static function advanced(string $path, mixed $value): self
    {
        return new self(self::ADVANCED, $path, $value);
    }

    /** The value becomes (or rewrites) a data field: block semantics that stay in `data`. */
    public static function data(string $field, mixed $value): self
    {
        return new self(self::DATA, $field, $value);
    }

    public static function discard(): self
    {
        return new self(self::DISCARD);
    }

    /** Needs an author's decision: a token, a documented transformation, or an explicit discard. */
    public static function unmappable(string $reason): self
    {
        return new self(self::UNMAPPABLE, null, null, 'base', $reason);
    }

    public static function kept(): self
    {
        return new self(self::KEPT);
    }
}
