<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use Cobweb\ExternalImport\Event\DeleteRecordsPreprocessEvent;
use Cobweb\ExternalImport\Exception\CriticalFailureException;
use Cobweb\ExternalImport\Importer;
use Doctrine\DBAL\ArrayParameterType;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs before external_import deletes the records that are gone from the
 * source. Inserts and updates of the run are already written at this point.
 *
 * - Deleting more than max(deletion.minimum, deletion.ratio % of the
 *   synchronised records) aborts the run without any deletion, unless
 *   deletion.allowMass is set.
 * - Deleting a page would delete everything below it. Local pages and local
 *   records of any table on the deleted pages are moved to a collection page
 *   below the target root first. For a deleted page translation, these are
 *   the records in its language on the default language page.
 */
#[AsEventListener('tca-api-sync/deletion-guard')]
final readonly class DeletionGuard
{
    public function __construct(
        private ConnectionPool $connectionPool,
        private ExtensionConfiguration $extensionConfiguration,
    ) {
    }

    public function __invoke(DeleteRecordsPreprocessEvent $event): void
    {
        $importer = $event->getImporter();
        $configuration = $importer->getExternalConfiguration();
        $sync = $configuration->getGeneralConfiguration()[SyncConfiguration::GROUP] ?? null;
        $uids = array_values(array_map(intval(...), $event->getRecords()));
        if ($sync === null || $uids === []) {
            return;
        }

        $table = $configuration->getTable();
        $this->assertWithinLimit($importer, $table, (string)$sync['sourceId'], \count($uids));
        if ($table === 'pages' && !$importer->isPreview()) {
            $this->rescueLocalRecords($importer, $uids);
        }
    }

    private function assertWithinLimit(Importer $importer, string $table, string $sourceId, int $deletions): void
    {
        $settings = $this->extensionConfiguration->get('tca_api_sync');
        if ((bool)($settings['deletion']['allowMass'] ?? false)) {
            return;
        }
        $qb = $this->queryBuilder($table);
        $synchronised = (int)$qb->count('uid')
            ->from($table)
            ->where($qb->expr()->like(OriginColumn::NAME, $qb->createNamedParameter($sourceId . ':' . $table . ':%')))
            ->executeQuery()
            ->fetchOne();
        $allowed = max((int)($settings['deletion']['minimum'] ?? 5), (int)floor($synchronised * (int)($settings['deletion']['ratio'] ?? 20) / 100));
        if ($deletions > $allowed) {
            $message = sprintf(
                'Synchronisation of %s stopped before deleting %d of %d records, the limit is %d. Check the source, or set deletion.allowMass for one run.',
                $table,
                $deletions,
                $synchronised,
                $allowed,
            );
            $importer->addMessage($message);
            throw new CriticalFailureException($message, 1796666001);
        }
    }

    /**
     * @param list<int> $pages
     */
    private function rescueLocalRecords(Importer $importer, array $pages): void
    {
        $commands = [];
        $translations = [];
        $deletedPages = [];
        $tables = $this->tablesOnPages();
        $parents = $pages;
        $translatedPages = $this->translatedPages($pages);
        $languageRows = [];
        foreach (array_keys($tables) as $table) {
            foreach ($this->rowsInLanguages($table, $translatedPages) as $row) {
                $languageRows[$table][(int)$row['uid']] = $row;
            }
        }
        while ($parents !== []) {
            $deletedPages = [...$deletedPages, ...$parents];
            $next = [];
            foreach ($this->rowsOnPages('pages', $parents) as $page) {
                if ($this->isTranslation('pages', $page)) {
                    continue;
                }
                if ($page[OriginColumn::NAME] === '') {
                    // Moving the page takes everything below it along
                    $commands['pages'][(int)$page['uid']] = true;
                } else {
                    $next[] = (int)$page['uid'];
                }
            }
            foreach ($tables as $table => $parentFields) {
                $records = [];
                foreach ($this->rowsOnPages($table, $parents) as $record) {
                    if (array_filter(array_intersect_key($record, $parentFields)) === []) {
                        $records[] = $record;
                    }
                }
                foreach ($languageRows[$table] ?? [] as $record) {
                    // Core deletes every record in the language, also a child whose parent stays
                    if (!$this->hasParentIn($record, $parentFields, $languageRows)) {
                        $records[] = $record;
                    }
                }
                foreach ($records as $record) {
                    if (($record[OriginColumn::NAME] ?? '') !== '') {
                        continue;
                    }
                    if ($this->isTranslation($table, $record)) {
                        $translations[$table][] = $record;
                        continue;
                    }
                    $commands[$table][(int)$record['uid']] = true;
                }
            }
            $parents = $next;
            $languageRows = [];
        }
        foreach ($translations as $table => $records) {
            $pointerField = $GLOBALS['TCA'][$table]['ctrl']['transOrigPointerField'];
            foreach ($records as $record) {
                $original = (int)$record[$pointerField];
                $qb = $this->queryBuilder($table);
                $originalPid = $qb->select('pid')->from($table)
                    ->where($qb->expr()->eq('uid', $qb->createNamedParameter($original, Connection::PARAM_INT)))
                    ->executeQuery()->fetchOne();
                // Originals on deleted pages are either rescued or deleted with their translations
                if (isset($commands[$table][$original]) || ($originalPid !== false && \in_array((int)$originalPid, $deletedPages, true))) {
                    continue;
                }
                $commands[$table][(int)$record['uid']] = true;
            }
        }
        if ($commands === []) {
            return;
        }

        $target = $this->orphanPage();
        $cmdmap = [];
        foreach ($commands as $table => $uids) {
            foreach (array_keys($uids) as $uid) {
                $cmdmap[$table][$uid] = ['move' => $target];
            }
        }
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], $cmdmap);
        $dataHandler->process_cmdmap();
        if ($dataHandler->errorLog !== []) {
            throw new CriticalFailureException('Local records below deleted pages could not be moved: ' . implode(' ', $dataHandler->errorLog), 1796666002);
        }
        foreach ($commands as $table => $uids) {
            $importer->addMessage(
                sprintf('Moved local %s %s to page %d, because their page was deleted in the source.', $table, implode(', ', array_keys($uids)), $target),
                ContextualFeedbackSeverity::NOTICE,
            );
        }
    }

    /**
     * Tables whose records can lie on a page, with the fields that point at
     * an inline parent and the parent tables behind them. A record with an
     * inline parent goes with that parent. Inline children of synchronised
     * tables are local records of their own.
     *
     * @return array<string, array<string, array<string, string>>> table => parent field => parent table => foreign_table_field
     */
    private function tablesOnPages(): array
    {
        $parentFields = [];
        foreach ($GLOBALS['TCA'] as $parentTable => $columns) {
            foreach ($columns['columns'] ?? [] as $column) {
                $config = $column['config'] ?? [];
                if (\in_array($config['type'] ?? '', ['inline', 'file'], true) && isset($config['foreign_table'], $config['foreign_field'])) {
                    $parentFields[$config['foreign_table']][$config['foreign_field']][$parentTable] = $config['foreign_table_field'] ?? '';
                }
            }
        }
        $tables = [];
        foreach ($GLOBALS['TCA'] as $table => $configuration) {
            if ($table !== 'pages' && (int)($configuration['ctrl']['rootLevel'] ?? 0) !== 1) {
                $tables[$table] = OriginColumn::isDefinedFor($table) ? [] : $parentFields[$table] ?? [];
            }
        }

        return $tables;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, array<string, string>> $parentFields
     * @param array<string, array<int, array<string, mixed>>> $rows
     */
    private function hasParentIn(array $record, array $parentFields, array $rows): bool
    {
        foreach ($parentFields as $field => $parentTables) {
            foreach ($parentTables as $parentTable => $tableField) {
                if (($tableField === '' || ($record[$tableField] ?? '') === $parentTable) && isset($rows[$parentTable][(int)($record[$field] ?? 0)])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Translations go with their original: DataHandler moves them along with
     * a local original and deletes them with a synchronised one.
     *
     * @param array<string, mixed> $row
     */
    private function isTranslation(string $table, array $row): bool
    {
        $pointerField = $GLOBALS['TCA'][$table]['ctrl']['transOrigPointerField'] ?? null;

        return $pointerField !== null && (int)($row[$pointerField] ?? 0) > 0;
    }

    /**
     * Deleting a page translation deletes the records in its language on the
     * default language page, see DataHandler::deleteSpecificPage().
     *
     * @param list<int> $pages
     * @return array<int, list<int>> default language page => languages
     */
    private function translatedPages(array $pages): array
    {
        $ctrl = $GLOBALS['TCA']['pages']['ctrl'];
        $translatedPages = [];
        foreach ($this->rowsOnPages('pages', $pages, 'uid') as $page) {
            if ($this->isTranslation('pages', $page)) {
                $translatedPages[(int)$page[$ctrl['transOrigPointerField']]][] = (int)$page[$ctrl['languageField']];
            }
        }

        return $translatedPages;
    }

    /**
     * @param array<int, list<int>> $translatedPages
     * @return list<array<string, mixed>>
     */
    private function rowsInLanguages(string $table, array $translatedPages): array
    {
        $languageField = $GLOBALS['TCA'][$table]['ctrl']['languageField'] ?? null;
        if ($translatedPages === [] || $languageField === null) {
            return [];
        }
        $qb = $this->queryBuilder($table);
        $scopes = [];
        foreach ($translatedPages as $page => $languages) {
            $scopes[] = $qb->expr()->and(
                $qb->expr()->eq('pid', $qb->createNamedParameter($page, Connection::PARAM_INT)),
                $qb->expr()->in($languageField, $qb->createNamedParameter($languages, ArrayParameterType::INTEGER)),
            );
        }

        return $qb->select('*')
            ->from($table)
            ->where($qb->expr()->or(...$scopes))
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @param list<int> $pages
     * @return list<array<string, mixed>>
     */
    private function rowsOnPages(string $table, array $pages, string $field = 'pid'): array
    {
        $qb = $this->queryBuilder($table);

        return $qb->select('*')
            ->from($table)
            ->where($qb->expr()->in($field, $qb->createNamedParameter($pages, ArrayParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAllAssociative();
    }

    private function orphanPage(): int
    {
        $anchor = SyncContext::anchor();
        $title = (string)($this->extensionConfiguration->get('tca_api_sync', 'orphanPageTitle') ?: 'Orphaned local content');
        $qb = $this->queryBuilder('pages');
        $uid = $qb->select('uid')
            ->from('pages')
            ->where(
                $qb->expr()->eq('pid', $qb->createNamedParameter($anchor, Connection::PARAM_INT)),
                $qb->expr()->eq('title', $qb->createNamedParameter($title)),
                $qb->expr()->eq('sys_language_uid', 0),
                $qb->expr()->eq(OriginColumn::NAME, $qb->createNamedParameter('')),
            )
            ->executeQuery()
            ->fetchOne();
        if ($uid !== false) {
            return (int)$uid;
        }

        $doktype = (int)($this->connectionPool->getConnectionForTable('pages')->select(['doktype'], 'pages', ['uid' => $anchor])->fetchOne() ?: 1);
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => ['NEW_orphans' => ['pid' => $anchor, 'title' => $title, 'doktype' => $doktype, 'hidden' => 0]]], []);
        $dataHandler->process_datamap();
        $uid = (int)($dataHandler->substNEWwithIDs['NEW_orphans'] ?? 0);
        if ($uid === 0) {
            throw new CriticalFailureException('The page for local records of deleted pages could not be created: ' . implode(' ', $dataHandler->errorLog), 1796666003);
        }

        return $uid;
    }

    private function queryBuilder(string $table): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());

        return $qb;
    }
}
