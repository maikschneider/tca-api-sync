<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Step;

use Cobweb\ExternalImport\Domain\Repository\TcaRepositoryInterface;
use Cobweb\ExternalImport\Step\AbstractStep;
use Cobweb\ExternalImport\Utility\SlugUtility;
use Doctrine\DBAL\ArrayParameterType;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use MaikSchneider\TcaApiSync\Transformation\LinkTransformation;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\ReferenceIndex;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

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
        private readonly TcaRepositoryInterface $tcaRepository,
        private readonly ReferenceIndex $referenceIndex,
    ) {
    }

    public function run(): void
    {
        if ($this->importer->isPreview()) {
            return;
        }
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
        if ($table === 'pages' && $this->moveToSourceParents($meta, $local, $sourceId)) {
            $local = $this->localRecords($table, $sourceId);
        }
        $connection = $this->connectionPool->getConnectionForTable($table);
        $changedPages = [];
        $pids = array_column($local, 'pid', 'uid');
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
            if ($sortby !== null && isset($values[$sortby])) {
                $changedPages['pageId_' . (int)$row['pid']] = true;
            }
            foreach (array_intersect_key($values, $parentFields) as $column => $parent) {
                foreach (array_filter([(int)$row['pid'], (int)($pids[(int)$row[$column]] ?? 0), (int)($pids[(int)$parent] ?? 0)]) as $pid) {
                    $changedPages['pageId_' . $pid] = true;
                }
            }
            if (array_intersect_key($values, array_flip($linkColumns)) !== []) {
                $this->referenceIndex->updateRefIndexTable($table, (int)$row['uid']);
            }
        }

        if ($changedPages !== []) {
            if ($table === 'pages') {
                $this->cacheManager->flushCachesInGroup('pages');
            } else {
                $this->cacheManager->flushCachesInGroupByTags('pages', array_keys($changedPages));
            }
        }
        $this->clearReferenceOverrides($table, $sourceId, $local);
        $this->resolveReferenceLinks($table, $local);
    }

    /**
     * @param array<string, array<string, mixed>> $local
     */
    private function resolveReferenceLinks(string $table, array $local): void
    {
        $uids = array_map(static fn (array $row): int => (int)$row['uid'], $local);
        if ($uids === []) {
            return;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $references = $qb->select('uid', 'link')
            ->from('sys_file_reference')
            ->where(
                $qb->expr()->eq('tablenames', $qb->createNamedParameter($table)),
                $qb->expr()->in('uid_foreign', $qb->createNamedParameter(array_values($uids), ArrayParameterType::INTEGER)),
                $qb->expr()->like('link', $qb->createNamedParameter('%' . $qb->escapeLikeWildcards(LinkTransformation::PLACEHOLDER_PREFIX) . '%')),
            )
            ->executeQuery()
            ->fetchAllAssociative();
        $connection = $this->connectionPool->getConnectionForTable('sys_file_reference');
        foreach ($references as $reference) {
            $connection->update('sys_file_reference', ['link' => $this->resolvePlaceholders((string)$reference['link'], $local)], ['uid' => (int)$reference['uid']]);
            $this->referenceIndex->updateRefIndexTable('sys_file_reference', (int)$reference['uid']);
        }
    }

    /**
     * Sets reference properties to null that are null in the source, so the
     * reference uses the metadata of its file again.
     *
     * @param array<string, array<string, mixed>> $local
     */
    private function clearReferenceOverrides(string $table, string $sourceId, array $local): void
    {
        /** @var array<int, array<string, array<int, list<string>>>> $nullFields source uid => column => source reference uid => fields */
        $nullFields = $this->getData()->getExtraData()[ImportFilesStep::NULL_REFERENCE_FIELDS] ?? [];
        foreach ($nullFields as $uid => $columns) {
            $row = $local[OriginColumn::key($sourceId, $table, $uid)] ?? null;
            if ($row === null) {
                continue;
            }
            foreach ($columns as $column => $references) {
                foreach ($references as $reference => $fields) {
                    foreach ($fields as $field) {
                        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
                        $qb->update('sys_file_reference')
                            ->set($field, null)
                            ->where(
                                $qb->expr()->eq('uid_foreign', $qb->createNamedParameter((int)$row['uid'], Connection::PARAM_INT)),
                                $qb->expr()->eq('tablenames', $qb->createNamedParameter($table)),
                                $qb->expr()->eq('fieldname', $qb->createNamedParameter($column)),
                                $qb->expr()->eq(ImportFilesStep::SOURCE_UID, $qb->createNamedParameter($reference, Connection::PARAM_INT)),
                                $qb->expr()->isNotNull($field),
                            )
                            ->executeStatement();
                    }
                }
            }
        }
    }

    /**
     * Moves pages whose local parent is not the copy of their source parent.
     * A page moving below a parent created in the same run gets the temporary
     * NEW key as pid, which external_import casts to 0 for its move command.
     * Translations follow their original.
     *
     * @param array<int, array<string, mixed>> $meta
     * @param array<string, array<string, mixed>> $local
     */
    private function moveToSourceParents(array $meta, array $local, string $sourceId): bool
    {
        $commands = [];
        foreach ($meta as $uid => $sync) {
            $row = $local[OriginColumn::key($sourceId, 'pages', $uid)] ?? null;
            if ($row === null || (int)($sync['lang'] ?? 0) > 0) {
                continue;
            }
            $parent = (int)($sync['pid'] ?? 0);
            $expected = $parent === SyncContext::sourceRoot()
                ? SyncContext::anchor()
                : (int)($local[OriginColumn::key($sourceId, 'pages', $parent)]['uid'] ?? SyncContext::anchor());
            if ($expected !== (int)$row['pid']) {
                $commands['pages'][(int)$row['uid']] = ['move' => $expected];
            }
        }
        if ($commands === []) {
            return false;
        }

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], $commands);
        $dataHandler->process_cmdmap();
        foreach ($dataHandler->errorLog as $error) {
            $this->importer->addMessage($error);
        }

        // The store built the slugs before the move; rebuild them top-down, below the new parents
        if ($this->importer->getExternalConfiguration()->getGeneralConfigurationProperty('updateSlugs')) {
            $parents = array_map(static fn (array $row): int => (int)$row['pid'], array_column($this->localRecords('pages', $sourceId), null, 'uid'));
            $affected = array_keys($commands['pages']);
            for ($i = 0; $i < \count($affected); $i++) {
                foreach (array_keys($parents, $affected[$i], true) as $child) {
                    if (!\in_array($child, $affected, true)) {
                        $affected[] = $child;
                    }
                }
            }
            $levels = [];
            foreach ($affected as $uid) {
                $depth = 0;
                for ($parent = $parents[$uid] ?? 0; isset($parents[$parent]); $parent = $parents[$parent]) {
                    $depth++;
                }
                $levels[$depth][] = $uid;
            }
            ksort($levels);
            $slugs = GeneralUtility::makeInstance(SlugUtility::class, $this->importer, $this->tcaRepository);
            $runtime = $this->cacheManager->getCache('runtime');
            foreach ($levels as $level) {
                // The parent slugs come from the cached rootlines of before the move
                $runtime->remove('backendUtilityBeGetRootLine');
                $runtime->remove('backendUtilityPageForRootLine');
                $slugs->updateAll('pages', $level);
            }
        }

        return true;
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
