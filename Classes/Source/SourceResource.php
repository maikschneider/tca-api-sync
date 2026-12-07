<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Source;

use MaikSchneider\TcaApi\Enum\AccessRole;

/**
 * Builds a TCA API resource definition a target can synchronise from: list
 * only, every language as stored, a stable order for paging, uncached, readable
 * with an API key only, and the `_sync` meta block on every record.
 */
final class SourceResource
{
    /**
     * @param array<int|string, string|array<string, mixed>> $columns column names, or column name => TCA API column options
     * @param array<string, mixed> $filters TCA API filter definitions
     * @param class-string<SyncMetaCallback> $metaCallback
     * @param array<string, mixed> $general additional TCA API `general` options, e.g. `enabledSetting`
     * @return array<string, mixed>
     */
    public static function define(
        string $table,
        string $resourceName,
        array $columns,
        array $filters = [],
        string $metaCallback = SyncMetaCallback::class,
        array $general = [],
    ): array {
        $exposedColumns = [];
        foreach ($columns as $key => $value) {
            if (\is_string($value)) {
                $exposedColumns[$value] = ['groups' => ['list']];
            } else {
                $exposedColumns[(string)$key] = ['groups' => ['list']] + $value;
            }
        }

        return [
            'general' => array_replace([
                'table' => $table,
                'resourceName' => $resourceName,
                'resourceType' => str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $resourceName))),
                'operations' => ['list'],
                'language' => ['mode' => 'ignore'],
            ], $general),
            'columns' => $exposedColumns,
            'virtualProperties' => [
                '_sync' => [
                    'callback' => [$metaCallback, 'build'],
                    'groups' => ['list'],
                ],
            ],
            'filters' => $filters,
            // Paging with LIMIT/OFFSET skips rows without a stable order, and a skipped row is deleted on the target.
            'order' => ['default' => ['uid' => 'asc']],
            'security' => ['list' => AccessRole::API_KEY],
            'cache' => ['enabled' => false],
        ];
    }
}
