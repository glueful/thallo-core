<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Patterns;

use Psr\Log\LoggerInterface;
use Thallo\Contracts\Capability\CapabilityRegistry;
use Thallo\Contracts\ThemeBlocks\StarterPage;
use Thallo\Contracts\ThemeBlocks\ThemeInEffect;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Validation\FieldValidator;
use Thallo\Core\Content\Validation\ValidationException;

/**
 * The starter pages of the theme in effect for the workspace that asks: those whose `needs` are switched on.
 * {@see PatternLibrary} resolves them as it does every page, and leaves out one whose blocks this site cannot
 * use or whose data a page save would refuse. A file that cannot be read is left out, and logged once.
 *
 * In a page a picture is `{"theme_asset": "img/a.jpg", "alt": "…"}` wherever a media id would be.
 */
final class ThemePages
{
    public const PREFIX = 'theme:';

    /** @var array<string,true> what was logged in this process, so a library asked every second says it once */
    private static array $logged = [];

    public function __construct(
        private readonly ?ThemeInEffect $theme = null,
        private readonly ?CapabilityRegistry $capabilities = null,
        private readonly ?FieldValidator $validator = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return list<array{slug:string,page:StarterPage}> in the order of their files
     */
    public function pages(): array
    {
        $name = $this->theme?->name();
        $parts = $name === null ? null : $this->theme?->parts();
        if ($parts === null) {
            return [];
        }
        foreach ($parts->problems as $problem) {
            if (str_starts_with($problem['file'], 'pages/')) {
                $this->once("{$name}|{$parts->digest}|{$problem['file']}", 'A starter page of the theme was left out', [
                    'theme' => $name, 'file' => $problem['file'], 'problem' => $problem['message'],
                ]);
            }
        }
        $out = [];
        foreach ($parts->pages as $page) {
            foreach ($page->needs as $id) {
                if (!($this->capabilities?->isEnabled($id) ?? false)) {
                    continue 2;
                }
            }
            $out[] = ['slug' => self::PREFIX . $name . ':' . $page->name, 'page' => $page];
        }
        return $out;
    }

    /** One of {@see pages()} by its slug; null for another theme's, an unknown name or one that is not on. */
    public function find(string $slug): ?StarterPage
    {
        if (!str_starts_with($slug, self::PREFIX)) {
            return null;
        }
        foreach ($this->pages() as $offered) {
            if ($offered['slug'] === $slug) {
                return $offered['page'];
            }
        }
        return null;
    }

    public function previewUrl(StarterPage $page): ?string
    {
        return $page->preview === null ? null : $this->theme?->assetUrl($page->preview);
    }

    /** The file of a picture the page names; null where the theme has none. */
    public function asset(string $path): ?string
    {
        return $this->theme?->asset($path);
    }

    /**
     * The blocks as a draft save cleans them, without ids; or what it refuses in them, by the field's path.
     *
     * @param list<array<string,mixed>> $blocks without ids
     * @return array{0:list<array<string,mixed>>,1:array<string,string>} the cleaned blocks and no errors, or
     *     the blocks as given and the errors
     */
    public function check(array $blocks): array
    {
        if ($this->validator === null) {
            return [$blocks, []];
        }
        $schema = ContentTypeSchema::fromArray([['name' => 'blocks', 'type' => 'blocks']]);
        try {
            $clean = $this->validator->validate($schema, ['blocks' => PatternLibrary::withIds($blocks)]);
            return [PatternLibrary::withoutIds((array) ($clean['blocks'] ?? [])), []];
        } catch (ValidationException $e) {
            return [$blocks, $e->errors()];
        }
    }

    /** A page the site cannot take, said once per page and version of the theme. */
    public function leftOut(string $slug, array $errors): void
    {
        $this->once($slug . '|' . md5(serialize($errors)), 'A starter page of the theme was left out', [
            'page' => $slug, 'problems' => array_slice($errors, 0, 5, true),
        ]);
    }

    /** @param array<string,mixed> $context */
    private function once(string $key, string $message, array $context): void
    {
        if (isset(self::$logged[$key])) {
            return;
        }
        self::$logged[$key] = true;
        $this->logger?->warning($message, $context);
    }

    /**
     * Each picture the blocks name, by its path in `assets/`.
     *
     * @return list<string>
     */
    public static function pictures(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        if (is_string($value['theme_asset'] ?? null)) {
            return [$value['theme_asset']];
        }
        $out = [];
        foreach ($value as $item) {
            array_push($out, ...self::pictures($item));
        }
        return array_values(array_unique($out));
    }

    /**
     * The blocks with every picture given its media id, or none.
     *
     * @param \Closure(string $path, string $alt): ?string $media the blob of a picture; null = none
     */
    public static function withMedia(mixed $value, \Closure $media): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (is_string($value['theme_asset'] ?? null)) {
            return $media($value['theme_asset'], is_string($value['alt'] ?? null) ? $value['alt'] : '');
        }
        $list = array_is_list($value);
        foreach ($value as $key => $item) {
            $value[$key] = self::withMedia($item, $media);
            if ($list && $value[$key] === null && is_array($item) && isset($item['theme_asset'])) {
                unset($value[$key]); // one of several pictures: the list is shorter
            }
        }
        return $list ? array_values($value) : $value;
    }
}
