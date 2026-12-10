<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\EntryVersionsSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;

/**
 * A named conversion stage (visual builder plan A4.5): its rows, the document sources it reads,
 * and how a document tells it is still pending. By default a document records the stages it
 * completed in `_schema.conversions`, and a later stage still runs on a document converted by an
 * earlier one. A stage may instead judge by content (`$pendingWhen`): layouts and saved sections
 * persist only their blocks, so a stamp cannot be their record of completion.
 */
final class ConversionStage
{
    /** The sources a stage reads unless it names its own. */
    public const DEFAULT_SOURCES = [EntryDraftsSource::ID, EntryVersionsSource::ID, RegionsSource::ID];

    /** @var array<string, array<string, ConversionRule>> block type => field => rule */
    private array $rules = [];

    /**
     * @param list<ConversionRule> $rules
     * @param array<string, list<string>> $retiredFields block type => the legacy fields the
     *        stage removes from the block type's schema once every document is converted
     * @param list<string> $sources the document source IDs the stage reads
     * @param (\Closure(array<string,mixed>): bool)|null $pendingWhen a document's fields => still
     *        pending; null = pending until the document's stamp lists the stage
     * @param array<string, list<array<string,mixed>>> $legacyDefinitions block type => the field
     *        definitions this release shipped; a type whose installed definitions differ (an
     *        author customised them) keeps its fields
     */
    public function __construct(
        public readonly string $name,
        array $rules,
        public readonly array $retiredFields = [],
        public readonly array $sources = self::DEFAULT_SOURCES,
        private readonly ?\Closure $pendingWhen = null,
        public readonly array $legacyDefinitions = [],
    ) {
        foreach ($rules as $rule) {
            $this->rules[$rule->blockType][$rule->field] = $rule;
        }
    }

    /** @return array<string, ConversionRule> field => rule */
    public function rulesFor(string $blockType): array
    {
        return $this->rules[$blockType] ?? [];
    }

    public function touches(string $blockType): bool
    {
        return isset($this->rules[$blockType]);
    }

    public function reads(string $sourceId): bool
    {
        return in_array($sourceId, $this->sources, true);
    }

    /** Whether completion is recorded in the document's stamp (or read from its content). */
    public function stamped(): bool
    {
        return $this->pendingWhen === null;
    }

    /** @param array<string,mixed> $fields a document's fields (with or without a `_schema` stamp) */
    public function isPending(array $fields): bool
    {
        if ($this->pendingWhen !== null) {
            return ($this->pendingWhen)($fields);
        }
        return !in_array($this->name, ConversionStages::completed($fields), true);
    }
}
