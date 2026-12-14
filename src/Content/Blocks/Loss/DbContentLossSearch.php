<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Blocks\Loss;

use Glueful\Database\Connection;
use Thallo\Contracts\Themes\ContentLoss;
use Thallo\Contracts\Themes\ContentLossSearch;
use Thallo\Contracts\Themes\ContentWouldDisappear;
use Thallo\Contracts\Themes\WorkspaceOutOfReach;
use Thallo\Core\Content\Blocks\BlockTypeRepository;
use Thallo\Core\Content\Blocks\Sources\EntryDraftsSource;
use Thallo\Core\Content\Blocks\Sources\LayoutsSource;
use Thallo\Core\Content\Blocks\Sources\PublishedEntriesSource;
use Thallo\Core\Content\Blocks\Sources\RegionsSource;
use Thallo\Core\Content\Blocks\Sources\SavedSectionsSource;

/**
 * Keeps the searches in the database, with a {@see SearchState} for each workspace. A state is true as long as
 * the marks of the documents and the schemas it went by are what they were.
 *
 * @phpstan-import-type Row from ContentLoss
 * @phpstan-import-type Place from SearchState
 */
final class DbContentLossSearch implements ContentLossSearch
{
    /** Everybody who publishes waits meanwhile. */
    private const READ_UNDER_THE_LOCK = 200;

    /** The order in which the places are shown, within what visitors see and within the rest. */
    private const SOURCES = [PublishedEntriesSource::ID, LayoutsSource::ID, RegionsSource::ID, EntryDraftsSource::ID,
        SavedSectionsSource::ID];

    public function __construct(
        private readonly Connection $db,
        private readonly BlockPlaceSearch $places,
        private readonly SearchRepository $searches,
        private readonly BlockTypeRepository $blockTypes,
        private readonly LossWorkspaces $workspaces,
    ) {
    }

    public function start(string $user, string $about, array $lost, float $seconds = 5.0): ContentLoss
    {
        $states = [];
        foreach ($this->byWorkspace($lost) as $workspace => $slugs) {
            $states[$workspace] = $this->workspaces->in(
                (string) $workspace,
                fn (): SearchState => SearchState::for($slugs, $this->places->schemasNow()),
            );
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
            foreach ($states as $workspace => $state) {
                $states[$workspace] = $this->workspaces->in(
                    (string) $workspace,
                    fn (): SearchState => $this->byTheSchemasNow($state),
                );
                $isTrue = $isTrue && $states[$workspace] === $state;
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
        $now = [];
        foreach ($lost as $workspace => $slugs) {
            $state = $before[$workspace] ?? null;
            $now[$workspace] = $this->workspaces->in(
                (string) $workspace,
                fn (): SearchState => $this->asItIsNow($state, $slugs),
            );
            if (!$now[$workspace]->complete) {
                $isTheList = false;
                $asks = true;
                continue;
            }
            $seen = self::seen($now[$workspace]);
            $asks = $asks || $seen !== [];
            $isTheList = $isTheList && $seen === self::seen($state);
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
        }
        if ($hasRead && !$this->searches->save($search, $user, $states, $kept['revision'])) {
            // Another request went on with it meanwhile, and may have finished it: what it has is what counts.
            $states = $this->searches->find($search, $user)['states'] ?? $states;
        }
        return $this->describe($search, $kept['about'], $states);
    }

    /**
     * Under the lock: what is there now, read again where it changed.
     *
     * @param list<string> $slugs
     * @return SearchState one that is not complete where that would take too long, or was never known
     */
    private function asItIsNow(?SearchState $state, array $slugs): SearchState
    {
        if ($state === null || $state->slugs !== $slugs) {
            return SearchState::for($slugs, $this->places->schemasNow());
        }
        $state = $this->byTheSchemasNow($state);
        if (!$state->complete) {
            return $state;
        }
        $marks = $this->places->marks();
        $changed = array_keys(array_diff_assoc($marks, $state->marks) + array_diff_key($state->marks, $marks));
        return count($changed) > self::READ_UNDER_THE_LOCK
            ? SearchState::for($slugs, $state->schemas)
            : $this->places->reread($state, array_map('strval', $changed));
    }

    /** The same one, or a new one to start with if it went by other schemas. */
    private function byTheSchemasNow(SearchState $state): SearchState
    {
        $schemas = $this->places->schemasNow();
        return $state->schemas === $schemas ? $state : SearchState::for($state->slugs, $schemas);
    }

    /**
     * What has to be confirmed: each place, and what was read there.
     *
     * @return array<string,array{Place, string}>
     */
    private static function seen(?SearchState $state): array
    {
        $seen = [];
        foreach ($state->places ?? [] as $name => $place) {
            if ($place['seen']) {
                $seen[$name] = [$place, $state->marks[$name]];
            }
        }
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
        $blocks = $found = $places = [];
        $totals = ['seen' => 0, 'drafts' => 0, 'saved_sections' => 0];
        $isComplete = true;
        $progress = 0;
        foreach ($states as $workspace => $state) {
            $labels = $this->workspaces->in(
                (string) $workspace,
                fn (): array => array_column($this->blockTypes->all(), 'label', 'slug'),
            );
            foreach ($state->slugs as $slug) {
                $blocks[$slug] ??= (string) ($labels[$slug] ?? $slug);
            }
            $places[(string) $workspace] = count($state->places);
            foreach ($state->places as $place) {
                $totals[match (true) {
                    $place['seen'] => 'seen',
                    $place['source'] === SavedSectionsSource::ID => 'saved_sections',
                    default => 'drafts',
                }]++;
                $found[] = self::row((string) $workspace, $place, $labels);
            }
            $isComplete = $isComplete && $state->complete;
            $progress += $state->progress;
        }
        ksort($blocks);
        $order = array_flip(self::SOURCES);
        usort($found, static fn (array $a, array $b): int => [!$a['seen'], $a['workspace'], $order[$a['source']],
            $a['id'], $a['locale']] <=> [!$b['seen'], $b['workspace'], $order[$b['source']], $b['id'], $b['locale']]);
        return new ContentLoss(
            $search,
            $about,
            $isComplete,
            $isComplete ? 100 : min(99, intdiv($progress, count($states))),
            $blocks,
            $totals,
            array_slice($found, max(0, $offset), max(0, $limit)),
            $totals['seen'] > 0,
            $places,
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
