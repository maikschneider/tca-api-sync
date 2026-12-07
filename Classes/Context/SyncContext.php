<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Context;

/**
 * State of the synchronisation that is running in this process: which source,
 * which local root page receives the records (the anchor) and which source
 * root page is read. Set when a configuration of the tca_api_sync group starts
 * and cleared when it ends, also after an abort.
 *
 * It also remembers aborted configurations: records of a source must not be
 * synchronised when the pages they live on could not be.
 */
final class SyncContext
{
    private static ?string $sourceId = null;

    private static int $anchor = 0;

    private static int $sourceRoot = 0;

    /** @var array<string, int> source id => lowest priority of an aborted configuration */
    private static array $aborted = [];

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

    public static function markAborted(string $sourceId, int $priority): void
    {
        self::$aborted[$sourceId] = min(self::$aborted[$sourceId] ?? PHP_INT_MAX, $priority);
    }

    /**
     * Whether a configuration of the source that runs before the given priority aborted.
     */
    public static function hasAborted(string $sourceId, int $priority): bool
    {
        return isset(self::$aborted[$sourceId]) && self::$aborted[$sourceId] < $priority;
    }

    public static function reset(): void
    {
        self::stop();
        self::$aborted = [];
    }
}
