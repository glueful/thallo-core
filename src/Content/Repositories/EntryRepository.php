<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Repositories;

use Thallo\Contracts\Content\LiveContentLock;
use Thallo\Core\Content\Live\LiveWrite;
use Thallo\Core\Content\Palette\ColorTokenWalker;
use Thallo\Core\Content\Palette\Normalized;
use Thallo\Core\Content\Palette\PaletteOutcome;
use Thallo\Core\Content\Palette\PaletteFence;
use Thallo\Core\Content\Palette\PaletteNormalizer;
use Thallo\Core\Content\Palette\PaletteSnapshot;
use Thallo\Core\Content\Blocks\Migration\BlockInstanceWalker;
use Thallo\Core\Content\Events\AssetAttached;
use Thallo\Core\Content\Events\AssetDetached;
use Thallo\Core\Content\Events\EntryCreated;
use Thallo\Core\Content\Events\EntryDeleted;
use Thallo\Core\Content\Events\EntryUpdated;
use Thallo\Core\Content\Localization\LocaleFieldSeeder;
use Thallo\Core\Content\Pipeline\PublishEventEmitter;
use Thallo\Core\Content\Schema\ContentTypeSchema;
use Thallo\Core\Content\Support\OptimisticLockException;
use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Helpers\Utils;

final class EntryRepository
{
    public function __construct(
        private readonly Connection $db,
        private readonly ApplicationContext $context,
        private readonly ContentTypeRepository $types,
        private readonly ?PublishEventEmitter $events = null,
        private readonly LocaleFieldSeeder $seeder = new LocaleFieldSeeder(),
        /** Style class references a save introduces are checked at the write (spec §4.5); null = unchecked. */
        private readonly ?\Thallo\Core\Content\Style\Classes\StyleClassReferenceGuard $guard = null,
        /** Finds images placed inside blocks; without it only top-level asset fields count. */
        private readonly ?BlockInstanceWalker $blocks = null,
        /** The palette fence (custom palette spec §4.3); null = unfenced (tests, minimal wiring). */
        private readonly ?PaletteFence $fence = null,
        private readonly ?PaletteNormalizer $normalizer = null,
        /** The lock on live content; null = not taken (tests, minimal wiring). */
        private readonly ?LiveContentLock $live = null,
    ) {
    }

    /**
     * Create entry identity + an empty draft for the locale. Returns entry uuid. Without the lock on live
     * content: nobody can publish or schedule an entry that is not committed yet.
     */
    public function createEntry(string $contentTypeUuid, string $locale, int $schemaVersion, ?string $actor): string
    {
        $uuid = Utils::generateNanoID(12);
        $this->db->table('entries')->insert([
            'uuid' => $uuid,
            'content_type_uuid' => $contentTypeUuid,
            'status' => 'active',
            'created_by' => $actor,
            'created_at' => $this->now(),
            'updated_at' => $this->now(),
        ]);
        $this->db->table('entry_drafts')->insert([
            'entry_uuid' => $uuid,
            'locale' => $locale,
            'fields' => json_encode([], JSON_THROW_ON_ERROR),
            'schema_version' => $schemaVersion,
            'lock_version' => 0,
            'updated_by' => $actor,
            'updated_at' => $this->now(),
        ]);
        // No surrounding transaction here, so afterCommit dispatches immediately —
        // unless an outer transaction is active, in which case it binds to that commit.
        $this->events?->emitAfterCommit(new EntryCreated(
            entry: $uuid,
            type: $contentTypeUuid,
            locale: $locale,
            version: null,
            actor: $actor,
        ));
        return $uuid;
    }

    /**
     * Save a draft through the palette fence (custom palette spec §4.3, §4.5): the submitted fields are
     * normalised — a running replacement's source mapped, a fresh reference to a cleared brand colour
     * refused (PaletteRefusal) — against the draft as stored, which is the trusted basis. Returns what
     * normalisation changed, for the editor to adopt.
     *
     * The draft's persisted restore basis (the brand colours of the version last restored into it) is
     * part of the basis too; a restore passes the restored version as `$extraBasis` and records it with
     * `$recordRestoreBasis`.
     *
     * @param array<string,mixed> $fields
     * @param array<string,list<string>> $extraBasis
     * @param array<string,list<string>>|null $recordRestoreBasis
     */
    public function saveDraft(
        string $entryUuid,
        string $locale,
        array $fields,
        int $schemaVersion,
        int $expectedLockVersion,
        ?string $actor,
        array $extraBasis = [],
        ?array $recordRestoreBasis = null,
    ): PaletteOutcome {
        if ($this->fence === null || $this->normalizer === null) {
            $this->persistDraft(
                $entryUuid,
                $locale,
                $fields,
                $schemaVersion,
                $expectedLockVersion,
                $actor,
                $recordRestoreBasis,
            );
            return new PaletteOutcome([], 0);
        }
        $schema = $this->entrySchema($entryUuid);
        $last = null;
        $held = 0;
        $this->fence->write(
            function (PaletteSnapshot $s) use ($entryUuid, $locale, $fields, $schema, $extraBasis, &$last): Normalized {
                // The ORIGINAL submitted fields, every time; the basis re-read, so a second call sees the
                // draft as stored under the held lock.
                return $last = $this->normalizer->normalize(
                    ColorTokenWalker::KIND_ENTRY,
                    $fields,
                    $s,
                    $this->normalizer->mergeBasis(
                        $this->normalizer->basisOf(
                            ColorTokenWalker::KIND_ENTRY,
                            $schema,
                            $this->draftFields($entryUuid, $locale),
                        ),
                        $this->restoreBasis($entryUuid, $locale),
                        $extraBasis,
                    ),
                    $schema,
                );
            },
            function (
                array $doc,
                PaletteSnapshot $s
            ) use (
                $entryUuid,
                $locale,
                $schemaVersion,
                $expectedLockVersion,
                $actor,
                $recordRestoreBasis,
                &$held,
            ): void {
                $held = $s->generation;
                $this->persistDraft(
                    $entryUuid,
                    $locale,
                    $doc,
                    $schemaVersion,
                    $expectedLockVersion,
                    $actor,
                    $recordRestoreBasis,
                );
            },
        );
        return new PaletteOutcome($last?->rewrites ?? [], $held);
    }

    /**
     * The brand colours of the version last restored into this draft, by block (custom palette spec
     * §4.5): stored with the draft, so retention pruning the version cannot take it away.
     *
     * @return array<string,list<string>>
     */
    public function restoreBasis(string $entryUuid, string $locale): array
    {
        $row = $this->db->table('entry_drafts')->select(['restore_basis'])
            ->where('entry_uuid', '=', $entryUuid)->where('locale', '=', $locale)->first();
        $raw = $row['restore_basis'] ?? null;
        $basis = is_string($raw) ? json_decode($raw, true) : $raw;
        return is_array($basis) ? $basis : [];
    }

    /** The entry's content type schema, or null. */
    private function entrySchema(string $entryUuid): ?ContentTypeSchema
    {
        $entry = $this->findEntry($entryUuid);
        $type = $entry === null ? null : $this->types->findByUuid((string) $entry['content_type_uuid']);
        return $type === null ? null : ContentTypeSchema::fromArray((array) $type['schema']);
    }

    /**
     * Save the draft working copy under optimistic concurrency. The caller passes the
     * lock_version it last read; if the row has moved on, throw (controller -> 409).
     *
     * The optimistic-lock CAS runs inside one transaction (V1_DESIGN §4): a stale save
     * (0 affected) throws OptimisticLockException and rolls back. Reference projection is
     * intentionally not touched here because it indexes published versions, not drafts.
     *
     * @param array<string,mixed> $fields already-validated, cleaned payload
     */
    private function persistDraft(
        string $entryUuid,
        string $locale,
        array $fields,
        int $schemaVersion,
        int $expectedLockVersion,
        ?string $actor,
        ?array $recordRestoreBasis = null,
    ): void {
        // Capture the PRIOR persisted draft's asset-field targets BEFORE the write, so we
        // can diff old-vs-new after a successful commit (V1_DESIGN §8 "where is this asset
        // used"). Read here, before the CAS overwrites the row; the diff/emit happens only
        // on the success path below, so a stale-lock 409 (which throws inside the
        // transaction) emits nothing.
        $oldFields = $this->draftFields($entryUuid, $locale);
        $oldAssets = $this->assetTargets($entryUuid, $oldFields);
        $changed = $oldFields != $fields;

        $store = function () use (
            $entryUuid,
            $locale,
            $fields,
            $oldFields,
            $schemaVersion,
            $expectedLockVersion,
            $actor,
            $recordRestoreBasis,
        ): void {
            if ($this->guard !== null) {
                $entry = $this->findEntry($entryUuid);
                $type = $entry === null ? null : $this->types->findByUuid((string) $entry['content_type_uuid']);
                if ($type !== null) {
                    $schema = ContentTypeSchema::fromArray((array) $type['schema']);
                    $this->guard->assertWritable($oldFields, $fields, $schema);
                }
            }
            $affected = $this->db->table('entry_drafts')
                ->where('entry_uuid', '=', $entryUuid)
                ->where('locale', '=', $locale)
                ->where('lock_version', '=', $expectedLockVersion)
                ->update([
                    'fields' => json_encode($fields, JSON_THROW_ON_ERROR),
                    'schema_version' => $schemaVersion,
                    'lock_version' => $expectedLockVersion + 1,
                    'updated_by' => $actor,
                    'updated_at' => $this->now(),
                ] + ($recordRestoreBasis === null ? [] : [
                    'restore_basis' => json_encode($recordRestoreBasis, JSON_THROW_ON_ERROR),
                ]));
            if ($affected < 1) {
                // Stale save: throw inside the transaction so it rolls back before any
                // projection write. Controller maps OptimisticLockException -> 409.
                throw new OptimisticLockException();
            }

            // Reference projection is a published-content index. Draft saves deliberately
            // do not update it; publish rebuilds it from the immutable version snapshot.
        };
        // Taken for a draft without a schedule too: it may be getting one at this very moment.
        db($this->context)->transaction(fn () => LiveWrite::under($this->live, $store));

        // Reached only if the CAS succeeded (a stale save throws inside the transaction
        // above and never gets here, so no event fires on the 409 path). Emit the primary
        // update only for a content change; a client retry that writes identical fields may
        // advance the optimistic lock, but downstream consumers do not need reprocessing.
        $entry = $this->findEntry($entryUuid);
        if ($changed) {
            $this->events?->emitAfterCommit(new EntryUpdated(
                entry: $entryUuid,
                type: $entry === null ? '' : (string) $entry['content_type_uuid'],
                locale: $locale,
                version: $expectedLockVersion + 1,
                actor: $actor,
            ));
        }

        // ADDITIVE asset-delta events (V1_DESIGN §8): diff the prior draft's asset-field
        // targets against the new ones and emit one event per changed blob. These are
        // ADDITIONAL to — and do not affect — the single primary EntryUpdated above. They
        // emit after the transaction returns (only reached on success), so a 409 discards
        // them along with the primary event; on success they all fire post-commit.
        $newAssets = $this->assetTargets($entryUuid, $fields);
        foreach (array_diff($newAssets, $oldAssets) as $blob) {
            $this->events?->emitAfterCommit(new AssetAttached(
                asset: $blob,
                entry: $entryUuid,
                actor: $actor,
            ));
        }
        foreach (array_diff($oldAssets, $newAssets) as $blob) {
            $this->events?->emitAfterCommit(new AssetDetached(
                asset: $blob,
                entry: $entryUuid,
                actor: $actor,
            ));
        }
    }

    /**
     * The deduped set of blob uuids referenced by the entry's asset-type fields in the
     * given draft fields, and by the asset fields of the blocks inside them. Asset-type
     * fields are resolved from the content type schema;
     * each value is normalized to a list of uuids via the same logic the reference
     * projection uses, so asset-target parsing stays identical across both.
     *
     * @param array<string,mixed> $fields
     * @return list<string>
     */
    private function assetTargets(string $entryUuid, array $fields): array
    {
        $entry = $this->findEntry($entryUuid);
        $type = $entry === null
            ? null
            : $this->types->findByUuid((string) $entry['content_type_uuid']);
        $schema = $type === null
            ? ContentTypeSchema::fromArray([])
            : ContentTypeSchema::fromArray($type['schema']);

        $targets = [];
        foreach ($schema->fields() as $f) {
            if ($f->type !== 'asset') {
                continue;
            }
            foreach (ReferenceProjectionRepository::targets($fields[$f->name] ?? null) as $blob) {
                $targets[$blob] = true;
            }
        }
        // Images inside blocks, where the Design view puts them, are the entry's too.
        foreach ($this->blocks?->assetsIn($fields, $schema) ?? [] as $blob) {
            $targets[$blob] = true;
        }
        return array_keys($targets);
    }

    /**
     * The prior persisted draft's raw fields (empty array if the draft does not yet exist).
     *
     * @return array<string,mixed>
     */
    private function draftFields(string $entryUuid, string $locale): array
    {
        $draft = $this->findDraft($entryUuid, $locale);
        return $draft === null ? [] : (array) $draft['fields'];
    }

    /** @return array<string,mixed>|null */
    /**
     * The entry LIST's display-title rule for ONE entry (admin surfaces that
     * hold only a uuid — e.g. the homepage setting card): default-locale
     * draft title, else the entry's first route slug, else the uuid.
     */
    public function displayTitle(string $uuid, string $defaultLocale): string
    {
        $draft = $this->db->table('entry_drafts')->select(['fields'])
            ->where('entry_uuid', '=', $uuid)->where('locale', '=', $defaultLocale)->first();
        $fields = is_string($draft['fields'] ?? null)
            ? (json_decode((string) $draft['fields'], true) ?? [])
            : (array) ($draft['fields'] ?? []);
        $title = $fields['title'] ?? null;
        if (is_string($title) && trim($title) !== '') {
            return $title;
        }
        $route = $this->db->table('entry_routes')->select(['slug'])
            ->where('entry_uuid', '=', $uuid)->orderBy('locale', 'ASC')->first();
        return (string) (($route['slug'] ?? '') ?: $uuid);
    }

    public function findEntry(string $uuid): ?array
    {
        return $this->db->table('entries')->where('uuid', '=', $uuid)->first() ?: null;
    }

    /** @return array<string,mixed>|null */
    public function findDraft(string $entryUuid, string $locale): ?array
    {
        $row = $this->db->table('entry_drafts')
            ->where('entry_uuid', '=', $entryUuid)->where('locale', '=', $locale)->first();
        if ($row === null) {
            return null;
        }
        $row['fields'] = is_string($row['fields'] ?? null)
            ? (json_decode((string) $row['fields'], true) ?? [])
            : (array) ($row['fields'] ?? []);
        $row['lock_version'] = (int) $row['lock_version'];
        $row['schema_version'] = (int) $row['schema_version'];
        // The restore basis is the server's own trust record (custom palette spec §4.5): never handed out.
        unset($row['restore_basis']);
        return $row;
    }

    /**
     * Create a draft row for a locale that does not yet have one. When a source locale
     * is supplied, copy its current draft fields; otherwise create an empty working copy.
     *
     * @return array<string,mixed>
     */
    public function createLocaleDraft(
        string $entryUuid,
        string $locale,
        int $schemaVersion,
        ?string $actor,
        ?string $sourceLocale = null,
        bool $overwrite = false,
        ?ContentTypeSchema $schema = null,
    ): array {
        $existing = $this->findDraft($entryUuid, $locale);
        if ($existing !== null && !$overwrite) {
            throw new \RuntimeException('Draft already exists for locale.');
        }

        $seeded = function () use ($entryUuid, $sourceLocale, $schema): array {
            if ($sourceLocale === null) {
                return [];
            }
            $source = $this->findDraft($entryUuid, $sourceLocale);
            if ($source === null) {
                throw new \InvalidArgumentException('Source draft not found.');
            }
            return $schema === null
                ? (array) $source['fields']
                : $this->seeder->seed((array) $source['fields'], $schema);
        };

        $write = function (array $fields) use ($entryUuid, $locale, $schemaVersion, $actor): void {
            $store = function () use ($entryUuid, $locale, $fields, $schemaVersion, $actor): void {
                $data = [
                    'entry_uuid' => $entryUuid,
                    'locale' => $locale,
                    'fields' => json_encode($fields, JSON_THROW_ON_ERROR),
                    'schema_version' => $schemaVersion,
                    'lock_version' => 0,
                    'updated_by' => $actor,
                    'updated_at' => $this->now(),
                ];
                $current = $this->findDraft($entryUuid, $locale);
                if ($current === null) {
                    $this->db->table('entry_drafts')->insert($data);
                    return;
                }
                // An overwrite is conditional on the row it read (custom palette plan ruling 13): a save
                // that landed in between wins, and this copy is refused rather than clobbering it.
                $lock = (int) ($current['lock_version'] ?? 0);
                $affected = $this->db->table('entry_drafts')
                    ->where('entry_uuid', '=', $entryUuid)
                    ->where('locale', '=', $locale)
                    ->where('lock_version', '=', $lock)
                    ->update(['lock_version' => $lock + 1] + $data);
                if ($affected < 1) {
                    throw new OptimisticLockException();
                }
            };
            $this->db->transaction(fn () => LiveWrite::under($this->live, $store));
        };

        if ($this->fence === null || $this->normalizer === null) {
            $write($seeded());
        } else {
            // The palette fence (custom palette spec §4.3): the copy is the source locale's draft, re-read
            // on every call, and that draft is its trusted basis.
            $typeSchema = $schema ?? $this->entrySchema($entryUuid);
            $this->fence->write(
                function (PaletteSnapshot $s) use ($seeded, $typeSchema): Normalized {
                    $fields = $seeded();
                    return $this->normalizer->normalize(
                        ColorTokenWalker::KIND_ENTRY,
                        $fields,
                        $s,
                        $this->normalizer->basisOf(ColorTokenWalker::KIND_ENTRY, $typeSchema, $fields),
                        $typeSchema,
                    );
                },
                fn (array $doc) => $write($doc),
            );
        }

        return $this->findDraft($entryUuid, $locale) ?? [];
    }

    /**
     * Summarize the localized working/publication state for an entry, sorted by locale.
     *
     * @return list<array{
     *   locale:string,
     *   has_draft:bool,
     *   is_published:bool,
     *   route_slug:?string,
     *   draft_updated_at:?string,
     *   published_at:?string,
     *   scheduled:array{publish:?string,unpublish:?string,last_failure:?array}
     * }>
     */
    public function localeSummary(string $entryUuid): array
    {
        $locales = [];

        foreach ($this->db->table('entry_drafts')->where('entry_uuid', '=', $entryUuid)->get() as $row) {
            $locale = (string) $row['locale'];
            $locales[$locale] ??= [
                'locale' => $locale,
                'has_draft' => false,
                'is_published' => false,
                'route_slug' => null,
                'draft_updated_at' => null,
                'published_at' => null,
                'scheduled' => $this->emptyScheduleSummary(),
            ];
            $locales[$locale]['has_draft'] = true;
            $locales[$locale]['draft_updated_at'] = $row['updated_at'] ?? null;
        }

        foreach ($this->db->table('entry_publications')->where('entry_uuid', '=', $entryUuid)->get() as $row) {
            $locale = (string) $row['locale'];
            $locales[$locale] ??= [
                'locale' => $locale,
                'has_draft' => false,
                'is_published' => false,
                'route_slug' => null,
                'draft_updated_at' => null,
                'published_at' => null,
                'scheduled' => $this->emptyScheduleSummary(),
            ];
            $locales[$locale]['is_published'] = true;
            $locales[$locale]['published_at'] = $row['published_at'] ?? null;
        }

        foreach ($this->db->table('entry_routes')->where('entry_uuid', '=', $entryUuid)->get() as $row) {
            $locale = (string) $row['locale'];
            $locales[$locale] ??= [
                'locale' => $locale,
                'has_draft' => false,
                'is_published' => false,
                'route_slug' => null,
                'draft_updated_at' => null,
                'published_at' => null,
                'scheduled' => $this->emptyScheduleSummary(),
            ];
            $locales[$locale]['route_slug'] = $row['slug'] ?? null;
        }

        foreach ($this->db->table('entry_schedules')->where('entry_uuid', '=', $entryUuid)->get() as $row) {
            $locale = (string) $row['locale'];
            $locales[$locale] ??= [
                'locale' => $locale,
                'has_draft' => false,
                'is_published' => false,
                'route_slug' => null,
                'draft_updated_at' => null,
                'published_at' => null,
                'scheduled' => $this->emptyScheduleSummary(),
            ];

            if (($row['status'] ?? null) === 'pending') {
                $action = (string) $row['action'];
                if ($action === 'publish' || $action === 'unpublish') {
                    $locales[$locale]['scheduled'][$action] = $this->isoUtc($row['run_at'] ?? null);
                }
            }

            if (($row['status'] ?? null) === 'failed' && $row['failure_reason'] !== null) {
                $locales[$locale]['scheduled']['last_failure'] ??= [
                    'action' => (string) $row['action'],
                    'run_at' => $this->isoUtc($row['run_at'] ?? null),
                    'reason' => (string) $row['failure_reason'],
                ];
            }
        }

        ksort($locales);
        return array_values($locales);
    }

    /**
     * Draft-inclusive admin list for one content type. Returns a page of entries (any
     * editorial state — draft/scheduled/published), newest-updated first, each carrying a
     * derived display title, an editorial status, the set of locales present, and
     * updated_at. `$q` filters on the derived display title (case-insensitive substring).
     *
     * Unlike the delivery repository (which reads only the publication spine), this reads
     * the `entries` identity table so unpublished drafts are included — that is the whole
     * point of the admin list. The per-entry aggregates (draft titles, publications,
     * routes, schedules) are gathered in bounded follow-up queries keyed by the page's
     * entry uuids, so this is O(1) round-trips, not N+1.
     *
     * LIMITATION (a): All active entries for the content type are loaded into memory before
     * the page slice is applied. This is correct and bounded by per-type entry count, which
     * is manageable for Phase 1. Revisit with SQL-level LIMIT/OFFSET paging if any single
     * content type grows large (thousands of entries).
     *
     * LIMITATION (b): The display title is derived from the `title` field of the default-locale
     * draft. Content types that use a different field as their display label will fall back to
     * the route slug (if assigned) or the entry uuid. A configurable display-field name can
     * be added to the content type schema when needed.
     *
     * @return array{
     *   entries: list<array{uuid:string,display_title:string,status:string,locales:list<string>,updated_at:?string}>,
     *   total:int, current_page:int, per_page:int
     * }
     */
    public function listForType(string $typeUuid, string $defaultLocale, int $page, int $perPage, ?string $q): array
    {
        $base = $this->db->table('entries')
            ->where('content_type_uuid', '=', $typeUuid)
            ->where('status', '=', 'active');

        $total = (int) $base->count();

        $entryRows = $this->db->table('entries')
            ->select(['uuid', 'updated_at'])
            ->where('content_type_uuid', '=', $typeUuid)
            ->where('status', '=', 'active')
            ->orderBy('updated_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get();

        $uuids = array_map(static fn (array $r): string => (string) $r['uuid'], $entryRows);
        if ($uuids === []) {
            return ['entries' => [], 'total' => 0, 'current_page' => $page, 'per_page' => $perPage];
        }

        // Bounded aggregates keyed by entry uuid (no per-row queries).
        $draftsByEntry = [];   // entry => [locale => fields[]]
        foreach ($this->db->table('entry_drafts')->whereIn('entry_uuid', $uuids)->get() as $row) {
            $raw = $row['fields'] ?? [];
            $fields = is_string($raw) ? (json_decode($raw, true) ?: []) : (array) $raw;
            $draftsByEntry[(string) $row['entry_uuid']][(string) $row['locale']] = $fields;
        }

        $localesByEntry = [];  // entry => set of locales (from drafts ∪ publications)
        foreach ($draftsByEntry as $entry => $byLocale) {
            foreach (array_keys($byLocale) as $loc) {
                $localesByEntry[$entry][$loc] = true;
            }
        }

        $publishedEntries = [];
        foreach ($this->db->table('entry_publications')->whereIn('entry_uuid', $uuids)->get() as $row) {
            $entry = (string) $row['entry_uuid'];
            $publishedEntries[$entry] = true;
            $localesByEntry[$entry][(string) $row['locale']] = true;
        }

        $scheduledEntries = [];
        foreach (
            $this->db->table('entry_schedules')
                ->whereIn('entry_uuid', $uuids)
                ->where('status', '=', 'pending')
                ->where('action', '=', 'publish')
                ->get() as $row
        ) {
            $scheduledEntries[(string) $row['entry_uuid']] = true;
        }

        $routeSlugByEntry = []; // entry => default-locale slug
        foreach (
            $this->db->table('entry_routes')
                ->whereIn('entry_uuid', $uuids)
                ->where('locale', '=', $defaultLocale)
                ->get() as $row
        ) {
            $routeSlugByEntry[(string) $row['entry_uuid']] = (string) ($row['slug'] ?? '');
        }

        $items = [];
        foreach ($entryRows as $row) {
            $uuid = (string) $row['uuid'];
            $draftTitle = $draftsByEntry[$uuid][$defaultLocale]['title'] ?? null;
            $routeFallback = ($routeSlugByEntry[$uuid] ?? '') ?: $uuid;
            $display = (is_string($draftTitle) && trim($draftTitle) !== '')
                ? $draftTitle
                : $routeFallback;

            $status = isset($publishedEntries[$uuid])
                ? 'published'
                : (isset($scheduledEntries[$uuid]) ? 'scheduled' : 'draft');

            $locales = array_keys($localesByEntry[$uuid] ?? []);
            sort($locales);

            if ($q !== null && $q !== '' && stripos($display, $q) === false) {
                continue;
            }

            $items[] = [
                'uuid' => $uuid,
                'display_title' => (string) $display,
                'status' => $status,
                'locales' => array_values($locales),
                'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
            ];
        }

        // Page the post-filter list (filtering is on the derived title, so it happens in PHP).
        $filteredTotal = $q !== null && $q !== '' ? count($items) : $total;
        $offset = ($page - 1) * $perPage;
        $items = array_slice($items, $offset, $perPage);

        return [
            'entries' => array_values($items),
            'total' => $filteredTotal,
            'current_page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Count content that exists in a locale — used to warn before disabling it.
     * Only active (non-soft-deleted) entries are counted; softDelete() sets
     * entries.status='deleted' without removing child draft/publication rows, so
     * we join back to entries to exclude orphaned rows from deleted entries.
     *
     * @return array{published_entries:int,draft_entries:int}
     */
    public function localeUsage(string $locale): array
    {
        return [
            'published_entries' => (int) $this->db->table('entry_publications')
                ->join('entries', 'entry_publications.entry_uuid', '=', 'entries.uuid')
                ->where('entry_publications.locale', '=', $locale)
                ->where('entries.status', '=', 'active')
                ->count(),
            'draft_entries' => (int) $this->db->table('entry_drafts')
                ->join('entries', 'entry_drafts.entry_uuid', '=', 'entries.uuid')
                ->where('entry_drafts.locale', '=', $locale)
                ->where('entries.status', '=', 'active')
                ->count(),
        ];
    }

    /**
     * @return array{publish:?string,unpublish:?string,last_failure:?array}
     */
    private function emptyScheduleSummary(): array
    {
        return ['publish' => null, 'unpublish' => null, 'last_failure' => null];
    }

    public function softDelete(string $uuid): void
    {
        $entry = $this->findEntry($uuid);
        $assets = $this->draftAssetTargetsForEntry($uuid);

        LiveWrite::under($this->live, function () use ($uuid): void {
            $this->db->table('entries')->where('uuid', '=', $uuid)
                ->update(['status' => 'deleted', 'updated_at' => $this->now()]);
            (new ReferenceProjectionRepository($this->db))->clearForEntry($uuid);
        });

        foreach ($assets as $blob) {
            $this->events?->emitAfterCommit(new AssetDetached(
                asset: $blob,
                entry: $uuid,
                actor: null,
            ));
        }

        $this->events?->emitAfterCommit(new EntryDeleted(
            entry: $uuid,
            type: $entry === null ? '' : (string) $entry['content_type_uuid'],
            locale: null,
            version: null,
            actor: null,
        ));
    }

    /**
     * The blobs an entry's drafts reference, in any language: its asset fields and the asset fields
     * of the blocks inside them. The "Used in" index is kept to exactly this.
     *
     * @return list<string>
     */
    public function draftAssetTargetsForEntry(string $entryUuid): array
    {
        $rows = $this->db->table('entry_drafts')
            ->where('entry_uuid', '=', $entryUuid)
            ->get();

        $targets = [];
        foreach ($rows as $row) {
            $raw = $row['fields'] ?? [];
            $fields = is_string($raw)
                ? (json_decode($raw, true) ?: [])
                : (array) $raw;

            foreach ($this->assetTargets($entryUuid, $fields) as $blob) {
                $targets[$blob] = true;
            }
        }

        return array_keys($targets);
    }

    public function discardDraft(string $entryUuid, string $locale): void
    {
        LiveWrite::under($this->live, fn () => $this->db->table('entry_drafts')
            ->where('entry_uuid', '=', $entryUuid)
            ->where('locale', '=', $locale)
            ->delete());
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function isoUtc(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z');
        } catch (\Exception) {
            return (string) $value;
        }
    }
}
