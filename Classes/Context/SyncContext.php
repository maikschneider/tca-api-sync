<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Context;

/**
 * State of the synchronisation that is running in this process: which source,
 * which local root page receives the records (the anchor) and which source
 * root page is read. Set when a configuration of the tca_api_sync group starts.
 */
final class SyncContext
{
    private static ?string $sourceId = null;

    private static int $anchor = 0;

    private static int $sourceRoot = 0;

    public static function start(string $sourceId, int $anchor, int $sourceRoot): void
    {
        self::$sourceId = $sourceId;
        self::$anchor = $anchor;
        self::$sourceRoot = $sourceRoot;
    }

    public static function stop(): void
    {
        self::$sourceId = null;
        self::$anchor = 0;
        self::$sourceRoot = 0;
    }

    public static function isActive(): bool
    {
        return self::$sourceId !== null;
    }

    public static function anchor(): int
    {
        return self::$anchor;
    }

    public static function sourceRoot(): int
    {
        return self::$sourceRoot;
    }
}
