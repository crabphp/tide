<?php

declare(strict_types=1);

namespace Crab\Tide;

use Crab\Contracts\Http\HttpError;

/**
 * Thrown by save() and refresh() when the row of a stored model is not there
 * any more: someone else deleted it. Nothing was written. It is answered
 * with a 404 whose message names the model in words, as ModelNotFound is.
 */
final class RowGone extends \RuntimeException implements HttpError
{
    public readonly int $status;

    /**
     * @param class-string<Model> $model
     */
    public function __construct(
        public readonly string $model,
        public readonly int|string $id,
    ) {
        parent::__construct('This ' . str_replace('_', ' ', Names::snake($model)) . ' is gone.');
        $this->status = 404;
    }
}
