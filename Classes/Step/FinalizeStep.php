<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Step;

use Cobweb\ExternalImport\Step\AbstractStep;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use MaikSchneider\TcaApiSync\Transformation\LinkTransformation;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Runs after the store and writes what DataHandler cannot take from a datamap,
 * directly to the database: the sorting of the source, parent fields that exist
 * only in SQL (inline children by foreign_field) and links to records created
 * in this run. Unchanged values are not written, so a run without changes in
 * the source leaves the records untouched.
 */
#[Autoconfigure(public: true, shared: false)]
final class FinalizeStep extends AbstractStep
{
    public const META = 'tca_api_sync_meta';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
    ) {
    }

    public function run(): void
    {
        $table = $this->importer->getExternalConfiguration()->getTable();
        $sourceId = (string)$this->getParameter('sourceId');
        /** @var array<string, string> $parentFields column => key in _sync */
        $parentFields = $this->getParameter('parentFields') ?? [];
        /** @var list<string> $linkColumns */
        $linkColumns = $this->getParameter('linkColumns') ?? [];
        /** @var array<int, array<string, mixed>> $meta _sync block by source uid */
        $meta = $this->getData()->getExtraData()[self::META] ?? [];
        $sortby = $GLOBALS['TCA'][$table]['ctrl']['sortby'] ?? null;

        $local = $this->localRecords($table, $sourceId);
        $connection = $this->connectionPool->getConnectionForTable($table);
        $changedSorting = false;
        foreach ($meta as $uid => $sync) {
            $row = $local[OriginColumn::key($sourceId, $table, $uid)] ?? null;
            if ($row === null) {
                continue;
            }
            $values = [];
            if ($sortby !== null) {
                // Translations follow their original, as DataHandler keeps them in line on every update
                $original = (int)($sync['l10nParent'] ?? 0);
                $values[$sortby] = (int)(($meta[$original] ?? $sync)['sorting'] ?? 0);
            }
            foreach ($parentFields as $column => $key) {
                $parent = (int)($sync[$key] ?? 0);
                $values[$column] = $parent > 0 ? (int)($local[OriginColumn::key($sourceId, $table, $parent)]['uid'] ?? 0) : 0;
            }
            foreach ($linkColumns as $column) {
                $values[$column] = $this->resolvePlaceholders((string)$row[$column], $local);
            }
            $values = array_diff_assoc(array_map(strval(...), $values), array_map(strval(...), array_intersect_key($row, $values)));
            if ($values === []) {
                continue;
            }
            $connection->update($table, $values, ['uid' => (int)$row['uid']]);
            $changedSorting = $changedSorting || ($sortby !== null && isset($values[$sortby]));
        }

        if ($changedSorting && $table === 'pages') {
            $this->cacheManager->flushCachesInGroup('pages');
        }
    }

    /**
     * @return array<string, array<string, mixed>> origin => row
     */
    private function localRecords(string $table, string $sourceId): array
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $rows = $qb->select('*')
            ->from($table)
            ->where($qb->expr()->like(OriginColumn::NAME, $qb->createNamedParameter($sourceId . ':' . $table . ':%')))
            ->executeQuery()
            ->fetchAllAssociative();

        return array_column($rows, null, OriginColumn::NAME);
    }

    /**
     * @param array<string, array<string, mixed>> $local
     */
    private function resolvePlaceholders(string $value, array $local): string
    {
        if (!str_contains($value, LinkTransformation::PLACEHOLDER_PREFIX)) {
            return $value;
        }

        return (string)preg_replace_callback(
            '/' . preg_quote(LinkTransformation::PLACEHOLDER_PREFIX, '/') . '([^"&#\s]+)/',
            static fn (array $match): string => (string)(int)($local[urldecode($match[1])]['uid'] ?? 0),
            $value,
        );
    }
}
