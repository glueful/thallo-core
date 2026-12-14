<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Database\Connection;
use Thallo\Contracts\Themes\ContentLoss;
use Thallo\Contracts\Themes\ContentLossSearch;
use Thallo\Contracts\Themes\ContentLossUnavailable;
use Thallo\Contracts\Themes\ContentWouldDisappear;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;
use Thallo\Core\Content\Blocks\Sources\SavedSectionsSource;

/**
 * Keeps the searches in the database, with a {@see SearchState} for each workspace. A state is true as long as
 * the marks of the documents and the schemas it went by are what they were. Whether they are is asked for all the
 * workspaces at once, because everybody who publishes waits for the last answer.
 *
 * @phpstan-import-type Row from ContentLoss
 * @phpstan-import-type Place from FoundPlace
 */
final class DbContentLossSearch implements ContentLossSearch
{
    /** In all the workspaces together. Everybody who publishes waits meanwhile. */
    private const READ_UNDER_THE_LOCK = 200;

    /** What a document and a found place take at most while a search is stored or read, in bytes. */
    private const PER_DOCUMENT = 100;
    private const PER_PLACE = 600;

    /** The order in which the places are shown, within what visitors see and within the rest. */
    private const SOURCES = [PublishedEntriesSource::ID, LayoutsSource::ID, RegionsSource::ID, EntryDraftsSource::ID,
        SavedSectionsSource::ID];

    public function __construct(
        private readonly Connection $db,
        private readonly BlockPlaceSearch $places,
        private readonly SearchRepository $searches,
        private readonly LossWorkspaces $workspaces,
        /** In bytes; null = PHP's own limit, 0 = none. For tests. */
        private readonly ?int $memory = null,
    ) {
    }

    public function start(string $user, string $about, array $lost, float $seconds = 5.0): ContentLoss
    {
        $lost = $this->byWorkspace($lost);
        $schemas = $this->schemasNow($lost);
        $states = [];
        foreach ($lost as $workspace => $slugs) {
            $states[$workspace] = SearchState::for($slugs, $schemas[$workspace]);
        }
        return $this->store($user, $about, $states, $seconds);
    }

    public function resume(string $search, string $user, float $seconds = 5.0): ?ContentLoss
    {
        $kept = $this->searches->find($search, $user);
        if ($kept === null) {
            return null;
        }
        $states = $kept['states'];
        $isTrue = true;
        try {
            $schemas = $this->schemasNow($states);
            foreach ($states as $workspace => $state) {
                if ($state->schemas !== $schemas[$workspace]) {
                    $states[$workspace] = SearchState::for($state->slugs, $schemas[$workspace]);
                    $isTrue = false;
                }
            }
            return $isTrue
                ? $this->goOn($search, $user, $kept, $seconds)
                : $this->store($user, $kept['about'], $states, $seconds);
        } catch (WorkspaceOutOfReach) {
            return null;
        }
    }

    public function find(string $search, string $user, int $offset = 0, int $limit = self::ROWS): ?ContentLoss
    {
        $kept = $this->searches->find($search, $user);
        try {
            return $kept === null ? null : $this->describe($search, $kept['about'], $kept['states'], $offset, $limit);
        } catch (WorkspaceOutOfReach) {
            return null;
        }
    }

    public function assertConfirmed(
        string $search,
        bool $isConfirmed,
        string $user,
        string $about,
        array $lost,
    ): void {
        $lost = $this->byWorkspace($lost);
        $kept = $this->searches->find($search, $user);
        $before = $kept !== null && $kept['about'] === $about ? $kept['states'] : [];
        $isTheList = array_diff_key($before, $lost) === [];
        $asks = false;
        $now = $this->asTheyAreNow($before, $lost);
        foreach (array_keys($lost) as $workspace) {
            if (!$now[$workspace]->complete) {
                $isTheList = false;
                $asks = true;
                continue;
            }
            $seen = self::seen($now[$workspace]);
            $asks = $asks || $seen !== [];
            $isTheList = $isTheList && $seen === self::seen($before[$workspace]);
        }
        if ($asks && !($isConfirmed && $isTheList)) {
            throw new ContentWouldDisappear($user, $about, $now);
        }
    }

    public function keep(ContentWouldDisappear $refusal, float $seconds = 5.0): ContentLoss
    {
        if ($this->db->hasActiveTransaction()) {
            throw new \LogicException('The refused transaction has to end first: it would take the search with it.');
        }
        return $this->store($refusal->user, $refusal->about, $refusal->states, $seconds);
    }

    /** @param array<string,SearchState> $states */
    private function store(string $user, string $about, array $states, float $seconds): ContentLoss
    {
        $search = $this->searches->create($user, $about, $states);
        $kept = $this->searches->find($search, $user);
        return $this->goOn($search, $user, $kept, $seconds);
    }

    /** @param array{about: string, states: array<string,SearchState>, revision: string} $kept */
    private function goOn(string $search, string $user, array $kept, float $seconds): ContentLoss
    {
        $until = hrtime(true) + (int) ($seconds * 1e9);
        $states = $kept['states'];
        $hasRead = false;
        foreach ($states as $workspace => $state) {
            if ($state->complete) {
                continue;
            }
            $left = max(0.0, ($until - hrtime(true)) / 1e9);
            if ($hasRead && $left === 0.0) {
                break;
            }
            $states[$workspace] = $this->workspaces->in(
                (string) $workspace,
                fn (): SearchState => $this->places->go($state, $left),
            );
            $hasRead = true;
            $this->assertFits($states);
        }
        if ($hasRead && !$this->searches->save($search, $user, $states, $kept['revision'])) {
            // Another request went on with it meanwhile, and may have finished it: what it has is what counts.
            $states = $this->searches->find($search, $user)['states'] ?? $states;
        }
        return $this->describe($search, $kept['about'], $states);
    }

    /**
     * Said before PHP ends in the middle of it, and the owner gets an error that says nothing.
     *
     * @param array<string,SearchState> $states
     * @throws ContentLossUnavailable
     */
    private function assertFits(array $states): void
    {
        $limit = (string) ini_get('memory_limit');
        $bytes = $this->memory ?? max(0, ini_parse_quantity($limit));
        if ($bytes === 0) {
            return;
        }
        $needs = 0;
        foreach ($states as $state) {
            $needs += self::PER_DOCUMENT * $state->read() + self::PER_PLACE * count($state->found);
        }
        if (memory_get_usage() + $needs > $bytes) {
            throw ContentLossUnavailable::outOfMemory($this->memory === null ? $limit : "{$bytes} bytes");
        }
    }

    /**
     * Under the lock: what is there now, read again where it changed.
     *
     * @param array<string,SearchState> $states as they were found
     * @param array<string,list<string>> $lost
     * @return array<string,SearchState> for each that loses something. One that is not complete was never known,
     *         or it would take too long to read again what has changed there
     */
    private function asTheyAreNow(array $states, array $lost): array
    {
        $schemas = $this->schemasNow($lost);
        $now = $complete = [];
        foreach ($lost as $workspace => $slugs) {
            $state = $states[$workspace] ?? null;
            $isSame = $state !== null && $state->slugs === $slugs && $state->schemas === $schemas[$workspace];
            $now[$workspace] = $isSame ? $state : SearchState::for($slugs, $schemas[$workspace]);
            if ($now[$workspace]->complete) {
                $complete[] = (string) $workspace;
            }
        }
        $digests = $complete === [] ? [] : $this->workspaces->across(
            $complete,
            fn (): array => $this->places->digests($complete),
        );
        $left = self::READ_UNDER_THE_LOCK;
        foreach ($digests as $workspace => $sources) {
            $changed = $now[$workspace]->changedSources($sources);
            if ($changed === []) {
                continue;
            }
            [$now[$workspace], $read] = ($left === 0 ? null : $this->workspaces->in(
                (string) $workspace,
                fn (): ?array => $this->places->catchUp($now[$workspace], $changed, $left),
            )) ?? [SearchState::for($lost[$workspace], $schemas[$workspace]), 0];
            $left -= $read;
        }
        return $now;
    }

    /**
     * @param array<string,mixed> $of by workspace
     * @return array<string,string>
     */
    private function schemasNow(array $of): array
    {
        $workspaces = array_map('strval', array_keys($of));
        return $workspaces === [] ? [] : $this->workspaces->across(
            $workspaces,
            fn (): array => $this->places->schemasNow($workspaces),
        );
    }

    /**
     * What has to be confirmed: each place that visitors see, and by its mark what was read there.
     *
     * @return array<string,string>
     */
    private static function seen(?SearchState $state): array
    {
        $seen = array_filter($state->found ?? [], FoundPlace::isSeen(...));
        ksort($seen);
        return $seen;
    }

    /**
     * @param array<string,list<string>> $lost
     * @return array<string,list<string>> with the workspace of the request by its uuid, as it is stored: whoever
     *         resumes the search may be in another one
     */
    private function byWorkspace(array $lost): array
    {
        $named = [];
        foreach ($lost as $workspace => $slugs) {
            $workspace = (string) $workspace === '' ? $this->workspaces->here() : (string) $workspace;
            $named[$workspace] = SearchState::for([...$named[$workspace] ?? [], ...$slugs])->slugs;
        }
        ksort($named);
        return $named;
    }

    /** @param array<string,SearchState> $states */
    private function describe(
        string $search,
        string $about,
        array $states,
        int $offset = 0,
        int $limit = self::ROWS,
    ): ContentLoss {
        $blocks = $at = $places = [];
        $order = array_flip(self::SOURCES);
        $totals = ['seen' => 0, 'drafts' => 0, 'saved_sections' => 0];
        $isComplete = true;
        $progress = 0;
        $labelsOf = $this->labels($states);
        foreach ($states as $workspace => $state) {
            $labels = $labelsOf[$workspace] ?? [];
            foreach ($state->slugs as $slug) {
                $blocks[$slug] ??= (string) ($labels[$slug] ?? $slug);
            }
            $places[(string) $workspace] = count($state->found);
            foreach ($state->found as $name => $packed) {
                $source = FoundPlace::source($name);
                $isSeen = FoundPlace::isSeen($packed);
                $totals[match (true) {
                    $isSeen => 'seen',
                    $source === SavedSectionsSource::ID => 'saved_sections',
                    default => 'drafts',
                }]++;
                // A row for each would take too much memory, and only few are shown.
                $at[] = implode("\0", [(int) !$isSeen, $workspace, $order[$source], $name]);
            }
            $isComplete = $isComplete && $state->complete;
            $progress += $state->progress;
        }
        ksort($blocks);
        sort($at, SORT_STRING);
        $rows = [];
        foreach (array_slice($at, max(0, $offset), max(0, $limit)) as $one) {
            [, $workspace, , $name] = explode("\0", $one);
            $rows[] = self::row(
                $workspace,
                FoundPlace::read($name, $states[$workspace]->found[$name]),
                $labelsOf[$workspace] ?? [],
            );
        }
        return new ContentLoss(
            $search,
            $about,
            $isComplete,
            $isComplete ? 100 : min(99, intdiv($progress, count($states))),
            $blocks,
            $totals,
            $rows,
            $totals['seen'] > 0,
            $places,
        );
    }

    /**
     * @param array<string,SearchState> $states
     * @return array<string,array<string,string>> workspace => block type => its label, where it is still there
     */
    private function labels(array $states): array
    {
        $workspaces = array_map('strval', array_keys($states));
        $slugs = array_values(array_unique(array_merge(
            ...array_values(array_map(static fn (SearchState $state): array => $state->slugs, $states)),
        )));
        return $workspaces === [] ? [] : $this->workspaces->across(
            $workspaces,
            fn (): array => $this->places->labels($workspaces, $slugs),
        );
    }

    /**
     * @param Place $place
     * @param array<string,string> $labels
     * @return Row
     */
    private static function row(string $workspace, array $place, array $labels): array
    {
        return [
            'workspace' => $workspace,
            'source' => $place['source'],
            'id' => $place['id'],
            'locale' => $place['locale'],
            'blocks' => array_map(
                static fn (string $slug): string => (string) ($labels[$slug] ?? $slug),
                $place['blocks'],
            ),
            'seen' => $place['seen'],
            'scheduled_for' => $place['scheduled_for'],
            'title' => null,
            'link' => null,
            'workspace_name' => null,
        ];
    }
}
