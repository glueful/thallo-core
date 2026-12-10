<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Style\Conversion;

use Glueful\Extensions\Contracts\Tenancy\TenantContextRunner;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Migration\BlockMigrationRepository;
use Thallo\Core\Content\Blocks\Sources\BlockDocumentSource;
use Thallo\Core\Content\Blocks\Sources\BlockDocumentSources;
use Thallo\Core\Content\Blocks\Sources\DocumentRef;

/**
 * The conversion run (visual builder spec §7.3): evaluate every block-bearing document each stage
 * reads against its pending stages (the dry run), then persist each converted document atomically
 * only while it is still what was read. A live run refuses while any diagnostic is unresolved,
 * and runs only while no block-type migration is in progress.
 *
 * Per workspace (overlay control spec, Part 3): with workspaces on, each workspace's documents,
 * style classes, block types and template verdicts are read and written in its own context, and a
 * report line names its workspace; a single site runs once.
 */
final class SettingsConversion
{
    /**
     * @param (\Closure(): void)|null $enterWorkspace drops what a previous workspace left memoised
     *        (the settings store, which names the active theme)
     */
    public function __construct(
        private readonly BlockDocumentSources $sources,
        private readonly Converter $converter,
        private readonly BlockMigrationRepository $migrations,
        private readonly ConversionStages $stages,
        private readonly ?BlockTypeRepository $blockTypes = null,
        private readonly ?TenantContextRunner $runner = null,
        private readonly bool $tenancyEnabled = false,
        private readonly ?\Closure $enterWorkspace = null,
    ) {
    }

    /**
     * @return array{
     *   report: DiagnosticsReport,
     *   documents: list<array{
     *     source: BlockDocumentSource, ref: DocumentRef, converted: ConvertedDocument, workspace: ?string
     *   }>,
     *   unresolved: int, pending: int
     * }
     */
    public function evaluate(DecisionsFile $decisions): array
    {
        $report = new DiagnosticsReport();
        $documents = [];
        $unresolved = 0;
        $this->eachWorkspace(function (?string $workspace) use ($decisions, $report, &$documents, &$unresolved): void {
            $this->converter->forWorkspace($workspace);
            $stages = $this->liveStages();
            if ($stages->all() === []) {
                return;
            }
            $this->sources->only(...$stages->sources())->each(
                function (
                    BlockDocumentSource $source,
                    DocumentRef $ref,
                ) use (
                    $decisions,
                    $report,
                    $workspace,
                    $stages,
                    &$documents,
                    &$unresolved,
                ): void {
                    $pending = $stages->pending($ref->fields, $source->id());
                    if ($pending === []) {
                        return;
                    }
                    $converted = $this->converter->convert($ref, $pending, $decisions, $report);
                    $unresolved += $converted->unresolved;
                    $documents[] = [
                        'source' => $source,
                        'ref' => $ref,
                        'converted' => $converted,
                        'workspace' => $workspace,
                    ];
                },
            );
        });
        return [
            'report' => $report,
            'documents' => $documents,
            'unresolved' => $unresolved,
            'pending' => count($documents),
        ];
    }

    /**
     * The stages with work left in the workspace in context. A stamp-based stage always is (its
     * stamps say which documents are done); a stage judged by content is only while some block
     * type still defines the fields it retires — once they are retired, scanning every document
     * on every provision would find only keys written since, which the template still draws.
     */
    private function liveStages(): ConversionStages
    {
        return new ConversionStages(...array_values(array_filter(
            $this->stages->all(),
            function (ConversionStage $stage): bool {
                if ($stage->stamped() || $stage->retiredFields === [] || $this->blockTypes === null) {
                    return true;
                }
                foreach ($stage->retiredFields as $slug => $fields) {
                    $row = $this->blockTypes->findBySlug($slug);
                    $names = $row === null ? [] : array_column((array) $row['schema'], 'name');
                    if (array_intersect($fields, $names) !== []) {
                        return true;
                    }
                }
                return false;
            },
        )));
    }

    /**
     * Where provision writes an evaluation's report: a new dated file when the run converts
     * something or needs a decision; one file, overwritten, when it only keeps blocks it kept
     * before — so a site that keeps a block does not gain a report on every deploy.
     *
     * @param array{documents: list<array{converted: ConvertedDocument}>, unresolved: int} $evaluation
     */
    public static function reportPath(array $evaluation, string $basePath): string
    {
        $changes = $evaluation['unresolved'] > 0;
        foreach ($evaluation['documents'] as $document) {
            $changes = $changes || $document['converted']->changed;
        }
        return $basePath . '/storage/conversion/'
            . ($changes ? 'report-' . gmdate('Ymd-His') . '.jsonl' : 'retained.jsonl');
    }

    /** A block-type migration in progress owns the block trees: the converter waits. */
    public function blockedBy(): ?string
    {
        $active = $this->migrations->activeAny();
        return $active === [] ? null : (string) ($active[0]['slug'] ?? 'a block type');
    }

    /**
     * Persist an evaluation with no unresolved diagnostics. Each document is written atomically
     * (stamp and converted tree together), in its own workspace, only while it is still at the
     * revision it was read at. A document whose blocks did not change is never written.
     *
     * @param array{
     *   documents: list<array{
     *     source: BlockDocumentSource, ref: DocumentRef, converted: ConvertedDocument, workspace?: ?string
     *   }>,
     *   unresolved: int
     * } $evaluation
     * @return array{
     *   converted: int, unchanged: int, changed: list<string>,
     *   kept_definitions: list<array{workspace: ?string, block_type: string, fields: list<string>, reason: string}>
     * } `changed` = documents that moved on; `kept_definitions` = retired fields left on a block type
     */
    public function apply(array $evaluation, ?string $actor = null): array
    {
        if ($evaluation['unresolved'] > 0) {
            throw new \LogicException('refusing to apply a conversion with unresolved diagnostics');
        }
        $converted = 0;
        $unchanged = 0;
        $changed = [];
        $kept = [];
        $this->eachWorkspace(function (
            ?string $workspace,
        ) use (
            $evaluation,
            $actor,
            &$converted,
            &$unchanged,
            &$changed,
            &$kept,
        ): void {
            $moved = [];
            foreach ($evaluation['documents'] as $document) {
                if (($document['workspace'] ?? null) !== $workspace) {
                    continue;
                }
                if (!$document['converted']->changed) {
                    $unchanged++;
                    continue;
                }
                if ($document['source']->persist($document['ref'], $document['converted']->fields, $actor)) {
                    $converted++;
                } else {
                    $moved[] = ($workspace === null ? '' : $workspace . '/') . $document['ref']->identity();
                }
            }
            $changed = [...$changed, ...$moved];
            if ($moved === []) {
                foreach ($this->retireFields() as $definition) {
                    $kept[] = ['workspace' => $workspace] + $definition;
                }
            }
        });
        return [
            'converted' => $converted, 'unchanged' => $unchanged, 'changed' => $changed, 'kept_definitions' => $kept,
        ];
    }

    /**
     * One line per kept definition, for the console (overlay control spec, Part 3: "the migration
     * reports it").
     *
     * @param list<array{workspace: ?string, block_type: string, fields: list<string>, reason: string}> $kept
     * @return list<string>
     */
    public static function keptDefinitionLines(array $kept): array
    {
        $lines = [];
        foreach ($kept as $k) {
            $lines[] = sprintf(
                '%sThe %s block type keeps its %s field%s: %s.',
                $k['workspace'] === null ? '' : "Workspace {$k['workspace']}: ",
                $k['block_type'],
                implode(' and ', $k['fields']),
                count($k['fields']) === 1 ? '' : 's',
                $k['reason'] === 'customised'
                    ? 'their definitions were customised, so they are left for you to remove'
                    : 'blocks still use them (the report lists each with its reason)',
            );
        }
        return $lines;
    }

    /** @param callable(?string): void $fn called once per workspace, in its context (once, with null, on a single site) */
    private function eachWorkspace(callable $fn): void
    {
        if (!$this->tenancyEnabled || $this->runner === null) {
            $fn(null);
            return;
        }
        $this->runner->forEachTenant(function (string $workspace) use ($fn): void {
            if ($this->enterWorkspace !== null) {
                ($this->enterWorkspace)();
            }
            $fn($workspace);
        });
    }

    /**
     * Once a stage's documents are converted, its legacy fields leave the block type rows too, so
     * the editor stops offering them (the starter definitions no longer carry them either). A
     * stage that records the definitions it retires removes them only while the installed ones
     * are exactly those (an author's customisation stays), and a stage judged by content only
     * when a fresh scan of its sources finds no document still carrying them (a retained block,
     * this run's or an earlier one's, keeps them). Returns the definitions it kept, and why
     * (`customised` or `in_use`), so the migration reports them.
     *
     * @return list<array{block_type: string, fields: list<string>, reason: string}>
     */
    private function retireFields(): array
    {
        $kept = [];
        if ($this->blockTypes === null) {
            return $kept;
        }
        foreach ($this->stages->all() as $stage) {
            foreach ($stage->retiredFields as $slug => $fields) {
                $row = $this->blockTypes->findBySlug($slug);
                if ($row === null) {
                    continue;
                }
                $installed = array_values(array_filter(
                    (array) $row['schema'],
                    static fn (array $f): bool => in_array($f['name'] ?? null, $fields, true),
                ));
                if ($installed === []) {
                    continue;
                }
                if (
                    isset($stage->legacyDefinitions[$slug])
                    && !self::sameDefinitions($installed, $stage->legacyDefinitions[$slug])
                ) {
                    $kept[] = ['block_type' => $slug, 'fields' => array_values($fields), 'reason' => 'customised'];
                    continue;
                }
                if (!$stage->stamped() && $this->stillCarried($stage)) {
                    $kept[] = ['block_type' => $slug, 'fields' => array_values($fields), 'reason' => 'in_use'];
                    continue;
                }
                $schema = array_values(array_filter(
                    (array) $row['schema'],
                    static fn (array $f): bool => !in_array($f['name'] ?? null, $fields, true),
                ));
                // The additive-only guard exists so a removed field never silently strips
                // stored data; every live document was just converted, so this is the migration
                // flow's guard-exempt path with the same justification.
                $this->blockTypes->applyMigratedSchema((string) $row['uuid'], $schema);
            }
        }
        return $kept;
    }

    /** Whether any document the stage reads, in the workspace in context, is still pending. */
    private function stillCarried(ConversionStage $stage): bool
    {
        $found = false;
        $this->sources->only(...$stage->sources)->each(
            static function (BlockDocumentSource $source, DocumentRef $ref) use ($stage, &$found): void {
                $found = $found || $stage->isPending($ref->fields);
            },
        );
        return $found;
    }

    /**
     * @param list<array<string,mixed>> $installed
     * @param list<array<string,mixed>> $legacy
     */
    private static function sameDefinitions(array $installed, array $legacy): bool
    {
        $byName = static fn (array $defs): array => array_column($defs, null, 'name');
        $a = $byName($installed);
        $b = $byName($legacy);
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($b as $name => $def) {
            if (!isset($a[$name]) || $a[$name] != $def) {
                return false;
            }
        }
        return true;
    }
}
