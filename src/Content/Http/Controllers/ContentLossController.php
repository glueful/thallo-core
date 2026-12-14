<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Http\Controllers;

use Glueful\Http\Response;
use Glueful\Routing\Attributes\ApiOperation;
use Glueful\Routing\Attributes\ApiResponse;
use Glueful\Routing\Attributes\QueryParam;
use Symfony\Component\HttpFoundation\Request;
use Thallo\Contracts\Themes\ContentLoss;
use Thallo\Contracts\Themes\ContentLossSearch;
use Thallo\Contracts\Themes\ContentLossTitles;
use Thallo\Contracts\Themes\ContentLossUnavailable;
use Thallo\Core\Http\DTOs\Responses\ContentLossResultData;
use Thallo\Core\Support\ActorHelper;

/**
 * The search for the content that a change of theme would hide, for whoever started it. It is started by what
 * refuses the change, and never here.
 */
final class ContentLossController
{
    private const MOST_ROWS = 200;

    public function __construct(
        private readonly ContentLossSearch $searches,
        private readonly ContentLossTitles $titles,
    ) {
    }

    #[ApiOperation(
        summary: 'Go on with a search for content that would disappear',
        description: 'A change of theme that would hide content is refused with a search. On a large site it takes '
            . 'several requests: send this until `complete` is true, and go on with the id of the last answer, '
            . 'which is another one where the block types have changed. Only for the user who started it, for an '
            . 'hour. Without `content.view` there are no rows, and `rows_hidden` says how many. Requires '
            . '`content.manage` or `templates.manage`.',
        tags: ['Thallo Admin'],
    )]
    #[ApiResponse(200, schema: ContentLossResultData::class, description: 'What it has found so far.')]
    #[ApiResponse(404, description: 'No such search: unknown, another user\'s, or more than an hour old.')]
    #[ApiResponse(409, description: 'The server has to be put right first, and the message says how: the migrations of '
        . 'an update have not run, or PHP has too little memory for the list.')]
    public function advance(Request $request, string $search): Response
    {
        $user = ActorHelper::uuidFromRequest($request);
        return $this->answer(
            fn (): ?ContentLoss => $user === null ? null : $this->searches->resume($search, $user),
            $request,
        );
    }

    #[ApiOperation(
        summary: 'The places where content would disappear',
        description: 'What a search has found so far, and the rows from `offset` on, those that visitors see first. '
            . 'Only for the user who started it, for an hour. Without `content.view` there are no rows, and '
            . '`rows_hidden` says how many. Requires `content.manage` or `templates.manage`.',
        tags: ['Thallo Admin'],
    )]
    #[QueryParam('offset', type: 'integer', description: 'The first row, from 0. Default 0.')]
    #[QueryParam('limit', type: 'integer', description: 'How many rows, 1 to 200. Default 50.')]
    #[ApiResponse(200, schema: ContentLossResultData::class, description: 'The search, and those rows.')]
    #[ApiResponse(404, description: 'No such search: unknown, another user\'s, or more than an hour old.')]
    #[ApiResponse(409, description: 'The server has to be put right first, and the message says how: the migrations of '
        . 'an update have not run, or PHP has too little memory for the list.')]
    public function show(Request $request, string $search): Response
    {
        $user = ActorHelper::uuidFromRequest($request);
        $query = $request->query->all();
        $number = static fn (string $name, int $default): int => is_numeric($query[$name] ?? null)
            ? (int) $query[$name]
            : $default;
        return $this->answer(fn (): ?ContentLoss => $user === null ? null : $this->searches->find(
            $search,
            $user,
            max(0, $number('offset', 0)),
            min(self::MOST_ROWS, max(1, $number('limit', ContentLossSearch::ROWS))),
        ), $request);
    }

    /** @param \Closure(): ?ContentLoss $search */
    private function answer(\Closure $search, Request $request): Response
    {
        try {
            $loss = $search();
        } catch (ContentLossUnavailable $e) {
            return Response::error($e->getMessage(), 409);
        }
        return $loss === null
            ? Response::notFound('This search is not there any more. Start again.')
            : Response::success(['loss' => $this->titles->for($loss, $request)->toArray()]);
    }
}
