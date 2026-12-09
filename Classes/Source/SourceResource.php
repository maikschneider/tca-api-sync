<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Source;

use MaikSchneider\TcaApi\Enum\AccessRole;
use MaikSchneider\TcaApiSync\Filter\InPageTreeFilter;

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
            [$column, $options] = \is_string($value) ? [$value, []] : [(string)$key, $value];
            if (($GLOBALS['TCA'][$table]['columns'][$column]['config']['type'] ?? '') === 'link') {
                $options['processor'] ??= RawValueProcessor::class;
            }
            $exposedColumns[$column] = ['groups' => ['list']] + $options;
        }
        foreach ($filters as $name => $filter) {
            // TCA API skips a filter the request does not send, unless it has a default
            if (\is_array($filter) && \is_string($filter[0] ?? null) && is_a($filter[0], InPageTreeFilter::class, true)) {
                $filters[$name][1]['default'] ??= 0;
            }
        }

        return [
            'general' => array_replace([
                'table' => $table,
                'resourceName' => $resourceName,
                'resourceType' => str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $resourceName))),
                'language' => ['mode' => 'ignore'],
            ], $general, ['operations' => ['list']]),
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
