<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Transformation;

use MaikSchneider\TcaApiSync\Target\OriginColumn;

/**
 * Turns a source uid into an origin key, so external_import's `mapping` can
 * find the local record by its origin column.
 */
final class OriginTransformation
{
    /**
     * @param array<string, mixed> $record
     * @param array{sourceId: string, table: string} $parameters
     */
    public function toOrigin(array $record, string $index, array $parameters): string
    {
        $uid = (int)($record[$index] ?? 0);

        return $uid > 0 ? OriginColumn::key($parameters['sourceId'], $parameters['table'], $uid) : '';
    }
}
