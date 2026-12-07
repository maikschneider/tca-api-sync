<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Target;

/**
 * The column that holds the origin key `<sourceId>:<table>:<uid>` of a
 * synchronised record. A table takes part in synchronisation as soon as its
 * TCA defines this column; records with an empty origin are local.
 */
final class OriginColumn
{
    public const NAME = 'tx_tcaapisync_origin';

    public static function addToTca(string $table): void
    {
        $GLOBALS['TCA'][$table]['columns'][self::NAME] ??= [
            'config' => ['type' => 'passthrough'],
        ];
    }

    public static function isDefinedFor(string $table): bool
    {
        return isset($GLOBALS['TCA'][$table]['columns'][self::NAME]);
    }

    /**
     * @return list<string>
     */
    public static function tables(): array
    {
        $tables = [];
        foreach ($GLOBALS['TCA'] ?? [] as $table => $_) {
            if (self::isDefinedFor((string)$table)) {
                $tables[] = (string)$table;
            }
        }

        return $tables;
    }

    public static function key(string $sourceId, string $table, int $uid): string
    {
        return $sourceId . ':' . $table . ':' . $uid;
    }
}
