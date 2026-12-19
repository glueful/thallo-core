<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Http\Controllers;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\ThemeBlocks\ThemeBlockRepairs;
use Thallo\Core\Content\Http\DTOs\Responses\Patterns\PatternListData;
use Thallo\Core\Content\Http\DTOs\Responses\Patterns\StarterPageData;
use Thallo\Core\Content\Patterns\PatternLibrary;
use Thallo\Core\Content\Patterns\StarterPageInserter;
use Thallo\Core\Content\Patterns\StarterPageNotReady;

/**
 * The section and page library, for the designer's Blocks tab. Read-only: a pattern is a tree of
 * ordinary blocks, and inserting one is an ordinary edit of the page, judged and saved as such.
 * With `surface` and `target`, the layout editor's library for that layout instead.
 */
final class PatternController
{
    /** @param ?\Closure(Request): bool $mayUpload whether the user may put a picture into the media library */
    public function __construct(
        private readonly PatternLibrary $library,
        private readonly ?StarterPageInserter $starterPages = null,
        private readonly ?ApplicationContext $context = null,
        private readonly ?\Closure $mayUpload = null,
        private readonly ?ThemeBlockRepairs $repairs = null,
    ) {
    }

    #[ApiOperation(
        summary: 'List the section and page library',
        tags: ['Thallo Admin'],
        description: 'Ready-made sections and starter pages, as block trees without ids. A pattern '
            . 'that uses a block type this site has switched off is not listed. With the query '
            . '`surface` and `target`, the layout editor\'s library for that layout instead: the '
            . 'surface\'s sections and templates built and validated for the target (a template with '
            . 'its Frame `settings`), then the sections saved for the surface; nothing for a target that '
            . 'cannot have a layout.',
    )]
    #[ApiResponse(200, schema: PatternListData::class, description: 'Sections, then pages.')]
    #[ApiResponse(422, description: 'A `surface` this site has no layout for.')]
    public function index(Request $request): Response
    {
        // A folder deployed by hand gets its blocks first, as the block list does, so its pages are not left out
        // for a block or field still to be written: one cached read when nothing changed, never a failure.
        $this->repairs?->ifChanged();
        $surface = $request->query->get('surface');
        if (!is_string($surface) || $surface === '') {
            return Response::success(['patterns' => $this->library->all()], 'Patterns retrieved.');
        }
        try {
            $patterns = $this->library->forLayout($surface, (string) $request->query->get('target', ''));
        } catch (\InvalidArgumentException $e) {
            return Response::validation(['surface' => $e->getMessage()]);
        }
        return Response::success(['patterns' => $patterns], 'Patterns retrieved.');
    }

    #[ApiOperation(
        summary: 'Get a starter page of the theme, ready to insert',
        tags: ['Thallo Admin'],
        description: 'For a library entry with `insert` true: the page of the theme in effect, its pictures '
            . 'copied into the media library (once per workspace, by their content) and its blocks checked as a '
            . 'page save checks them. Answers the blocks without ids, the page\'s `placeholders`, and '
            . '`without_pictures` when the user may not upload, so the pictures were left out. Makes no entry. '
            . 'When a picture cannot be copied nothing is given, and a second try uses what was copied.',
    )]
    #[ApiResponse(
        200,
        schema: StarterPageData::class,
        description: 'The blocks, their placeholders, and whether the pictures were left out.',
    )]
    #[ApiResponse(404, description: 'No such page in the library of this workspace.')]
    #[ApiResponse(422, description: 'The page would not save on this site; nothing was given.')]
    #[ApiResponse(503, description: 'A picture could not be copied; nothing was given. Try again.')]
    public function insert(Request $request, string $slug): Response
    {
        if ($this->starterPages === null) {
            return Response::notFound('No such starter page.');
        }
        $mayUpload = $this->mayUpload !== null
            ? ($this->mayUpload)($request)
            : $this->context === null || (bool) config($this->context, 'uploads.enabled', true);
        $user = $request->attributes->get('user');
        $user = is_array($user) && is_string($user['uuid'] ?? null) ? $user['uuid'] : null;
        try {
            $page = $this->starterPages->insert($slug, $mayUpload, $user);
        } catch (StarterPageNotReady $e) {
            return Response::error($e->getMessage(), $e->status);
        }
        return $page === null
            ? Response::notFound('No such starter page.')
            : Response::success($page, 'Starter page ready.');
    }
}
