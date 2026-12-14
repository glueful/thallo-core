<?php

declare(strict_types=1);

namespace Thallo\Core\Setup\Doctor;

/** One environment check's result. */
final class Check
{
    public const OK = 'ok';
    public const WARN = 'warning';
    public const FAIL = 'fail';

    public function __construct(
        public readonly string $name,
        public readonly string $status,
        public readonly string $message,
        private readonly bool $isAboutTheSite = true,
    ) {
    }

    public static function ok(string $name, string $message): self
    {
        return new self($name, self::OK, $message);
    }

    public static function warn(string $name, string $message): self
    {
        return new self($name, self::WARN, $message);
    }

    /**
     * A warning about the content, which an editor can change at any time: it is shown, and fails no command, so
     * that it never stops a deploy.
     */
    public static function warnOfContent(string $name, string $message): self
    {
        return new self($name, self::WARN, $message, false);
    }

    /** @param bool $strict whether a warning fails the command too */
    public function fails(bool $strict): bool
    {
        return $this->status === self::FAIL
            || ($strict && $this->status === self::WARN && $this->isAboutTheSite);
    }

    public static function fail(string $name, string $message): self
    {
        return new self($name, self::FAIL, $message);
    }
}
