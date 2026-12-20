<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Export;

use Glueful\Database\Connection;
use Thallo\Tenancy\System\SystemFlags;

/**
 * The last look before a file goes into a theme's zip: every id of this workspace's entries, media, style classes,
 * menus, products and categories that the file holds, wherever it is. Only ids the workspace has count, so an
 * ordinary word of the same length is none. A JSON file is named by the path to the value; any other file, a
 * template, by its line.
 */
final class WorkspaceIds
{
    /** kind => [table, column]. Commerce's tables are there only where Commerce is installed. */
    private const TABLES = [
        'entry' => ['entries', 'uuid'],
        'media' => ['blobs', 'uuid'],
        'style class' => ['style_classes', 'id'],
        'menu' => ['navigation_menus', 'uuid'],
        'product' => ['commerce_products', 'uuid'],
        'category' => ['commerce_categories', 'uuid'],
    ];

    /**
     * With workspaces, a file is the workspace's by its row here: `blobs` is every workspace's. A word that is
     * another's file is no id of this one.
     */
    private const MEDIA_OF_WORKSPACE = ['media_assets', 'blob_uuid'];

    /** A run of letters, digits, `-` and `_`, as an id is made, however long: an id may be anywhere in it. */
    private const WORD = '/[A-Za-z0-9_-]{8,}/';

    /** The longest id looked for. */
    private const LONGEST = 64;

    private const CHUNK = 500;

    /** @var array<string,bool> */
    private array $tables = [];

    public function __construct(private readonly Connection $db, private readonly ?SystemFlags $flags = null)
    {
    }

    /** @return list<array{kind:string,id:string,at:string}> in the order of the file */
    public function in(string $file): array
    {
        $places = [];
        $decoded = json_decode($file, true);
        if ($decoded !== null && json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            self::strings($decoded, '', $places);
        } else {
            foreach (preg_split('/\R/', $file) ?: [] as $i => $line) {
                $places[] = ['line ' . ($i + 1), $line];
            }
        }
        // An id written escaped, as in `%2FAbCdEfGh1234` of an address, is that id: it is looked at as read too.
        foreach ($places as [$at, $text]) {
            foreach (array_unique([rawurldecode($text), html_entity_decode($text, ENT_QUOTES | ENT_HTML5)]) as $read) {
                $read === $text ?: $places[] = [$at, $read];
            }
        }
        $known = $this->among(array_column($places, 1));
        $found = [];
        foreach ($places as $i => [$at, $text]) {
            foreach (self::words($text) as $word) {
                if (isset($known[(string) $word])) {
                    $found["{$at}\n{$word}"] = ['kind' => $known[(string) $word], 'id' => (string) $word, 'at' => $at];
                }
            }
        }
        return array_values($found);
    }

    /**
     * Each string of the file, keys included, with the path to it.
     *
     * @param array<mixed> $value
     * @param list<array{0:string,1:string}> $places
     */
    private static function strings(array $value, string $path, array &$places): void
    {
        foreach ($value as $key => $item) {
            $at = $path === '' ? (string) $key : "{$path}.{$key}";
            if (is_string($key)) {
                $places[] = [$at, $key];
            }
            if (is_array($item)) {
                self::strings($item, $at, $places);
            } elseif (is_string($item)) {
                $places[] = [$at, $item];
            }
        }
    }

    /**
     * The words of a text that could be an id: each run, and every stretch of it from one `-` or `_` to another,
     * so that an id inside a long name is found, with `-` or `_` of its own or none.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        preg_match_all(self::WORD, $text, $matches);
        $words = [];
        foreach ($matches[0] as $run) {
            $parts = preg_split('/([-_])/', $run, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
            // Parts at even places, the `-` or `_` between them at odd ones.
            for ($from = 0; $from < count($parts); $from += 2) {
                $word = '';
                for ($to = $from; $to < count($parts) && strlen($word) <= self::LONGEST; $to += 2) {
                    $word .= ($to > $from ? $parts[$to - 1] : '') . $parts[$to];
                    if (strlen($word) >= 8 && strlen($word) <= self::LONGEST) {
                        $words[$word] = true;
                    }
                }
            }
        }
        return array_map('strval', array_keys($words));
    }

    /**
     * The ids of this workspace in these texts.
     *
     * @param list<string> $texts
     * @param array<string,string|false> $seen words looked up before in the same export => their kind, or false
     * @return array<string,string> id => its kind
     */
    public function among(array $texts, array &$seen = []): array
    {
        $words = [];
        foreach ($texts as $text) {
            foreach (self::words($text) as $word) {
                $words[$word] = true;
            }
        }
        $words = array_map('strval', array_keys($words));
        $ask = array_values(array_filter($words, static fn (string $word): bool => !array_key_exists($word, $seen)));
        foreach ($ask as $word) {
            $seen[$word] = false;
        }
        $tables = self::TABLES;
        $this->flags?->tenancyEnabled() !== true ?: $tables['media'] = self::MEDIA_OF_WORKSPACE;
        foreach ($ask === [] ? [] : $tables as $kind => [$table, $column]) {
            if (!$this->has($table)) {
                continue;
            }
            foreach (array_chunk($ask, self::CHUNK) as $chunk) {
                foreach ($this->db->table($table)->select([$column])->whereIn($column, $chunk)->get() as $row) {
                    $id = (string) $row[$column];
                    if (($seen[$id] ?? false) === false) {
                        $seen[$id] = $kind;
                    }
                }
            }
        }
        $known = [];
        foreach ($words as $word) {
            if (($seen[$word] ?? false) !== false) {
                $known[$word] = (string) $seen[$word];
            }
        }
        return $known;
    }

    /**
     * Whether the table is there: Commerce's are only where it is installed. Asked of the schema, once, and never
     * by a query that fails, which would end a transaction the export reads in.
     */
    private function has(string $table): bool
    {
        return $this->tables[$table] ??= $this->db->getSchemaBuilder()->hasTable($table);
    }
}
