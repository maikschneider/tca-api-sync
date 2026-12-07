<?php

declare(strict_types=1);

namespace MaikSchneider\SyncTest;

use MaikSchneider\TcaApiSync\Source\SyncMetaCallback;

/**
 * Adds the parent of an inline child, a column that exists only in SQL.
 */
final class ContentMetaCallback extends SyncMetaCallback
{
    protected function extraMeta(string $table, array $rawRow): array
    {
        return ['parent' => (int)$rawRow['tx_synctest_parent']];
    }
}
