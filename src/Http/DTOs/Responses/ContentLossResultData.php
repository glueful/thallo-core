<?php

declare(strict_types=1);

namespace Thallo\Core\Http\DTOs\Responses;

use Glueful\Http\Contracts\ResponseData;

/**
 * Doc-only envelope of both content-loss routes
 * ({@see \Thallo\Core\Content\Http\Controllers\ContentLossController}).
 */
final class ContentLossResultData implements ResponseData
{
    public function __construct(
        public readonly ContentLossData $loss,
    ) {
    }
}
