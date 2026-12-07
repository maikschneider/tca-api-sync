<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Step;

use Cobweb\ExternalImport\Exception\CriticalFailureException;
use Cobweb\ExternalImport\Step\AbstractStep;
use Doctrine\DBAL\ArrayParameterType;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Runs before the transformation and makes every reference resolvable:
 *
 * - The list must be complete (every member of `hydra:totalItems`, every file
 *   reference of `_sync.fileRefCount`), or records would be deleted.
 * - Records on the source root move to the anchor, the root itself is not
 *   imported.
 * - A page whose parent is not imported moves to the anchor.
 * - A record on a page that does not exist locally is dropped.
 * - A translation without its original in the import is dropped.
 */
#[Autoconfigure(public: true, shared: false)]
final class PrepareReferencesStep extends AbstractStep
{
    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {
    }

    public function run(): void
    {
        $configuration = $this->importer->getExternalConfiguration();
        $table = $configuration->getTable();
        $sync = $configuration->getGeneralConfiguration()[SyncConfiguration::GROUP];
        $sourceId = (string)$sync['sourceId'];

        try {
            if (SyncContext::hasAborted($sourceId, (int)$configuration->getGeneralConfigurationProperty('priority'))) {
                throw new CriticalFailureException(sprintf('An earlier configuration of source "%s" aborted in this run.', $sourceId), 1796664001);
            }
            $this->assertCompleteList($this->getData()->getRawData());
            $records = $this->getData()->getRecords();
            $imported = [];
            foreach ($records as $record) {
                $imported[$this->meta($record)['uid']] = true;
            }

            $transOrigPointerField = $GLOBALS['TCA'][$table]['ctrl']['transOrigPointerField'] ?? null;
            $existingPages = $table === 'pages' ? [] : $this->existingPages($sourceId, $records);
            foreach ($records as $index => $record) {
                $meta = $this->meta($record);
                if ($transOrigPointerField !== null && $meta['l10nParent'] > 0 && !isset($imported[$meta['l10nParent']])) {
                    $this->notice(sprintf('%s %d is skipped: its original %d is not available.', $table, $meta['uid'], $meta['l10nParent']));
                    unset($records[$index]);
                    continue;
                }
                $pid = $meta['pid'];
                if ($pid === SyncContext::sourceRoot()) {
                    $records[$index]['pid'] = 0;
                } elseif ($table === 'pages' && !isset($imported[$pid])) {
                    $this->notice(sprintf('Page %d is placed on the root page: its parent %d is not available.', $meta['uid'], $pid));
                    $records[$index]['pid'] = 0;
                } elseif ($table !== 'pages' && !isset($existingPages[$pid])) {
                    $this->notice(sprintf('%s %d is skipped: its page %d is not available.', $table, $meta['uid'], $pid));
                    unset($records[$index]);
                }
            }
        } catch (CriticalFailureException $e) {
            $this->importer->addMessage($e->getMessage());
            $this->abortFlag = true;

            return;
        }

        $meta = [];
        foreach ($records as $record) {
            $meta[$this->meta($record)['uid']] = $record['_sync'];
        }
        $this->getData()->addExtraData(FinalizeStep::META, $meta);
        $this->getData()->setRecords(array_values($records));
    }

    /**
     * Compares the list with what the source announced. A short list would
     * delete the missing records on the target.
     */
    private function assertCompleteList(mixed $rawData): void
    {
        if (!\is_array($rawData) || !isset($rawData['hydra:totalItems'], $rawData['hydra:member']) || !\is_array($rawData['hydra:member'])) {
            throw new CriticalFailureException('The source answered without hydra:member and hydra:totalItems.', 1796664002);
        }
        if (\count($rawData['hydra:member']) !== (int)$rawData['hydra:totalItems']) {
            throw new CriticalFailureException(sprintf(
                'The source announced %d records but delivered %d.',
                (int)$rawData['hydra:totalItems'],
                \count($rawData['hydra:member']),
            ), 1796664003);
        }
        foreach ($rawData['hydra:member'] as $member) {
            foreach ($member['_sync']['fileRefCount'] ?? [] as $column => $count) {
                $files = $member[$column] ?? [];
                $delivered = \is_array($files) ? (array_is_list($files) ? \count($files) : 1) : 0;
                if ($delivered !== (int)$count) {
                    throw new CriticalFailureException(sprintf(
                        'Record %d has %d files in "%s" but the source delivered %d.',
                        (int)($member['_sync']['uid'] ?? 0),
                        (int)$count,
                        $column,
                        $delivered,
                    ), 1796664004);
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $record
     * @return array{uid: int, pid: int, l10nParent: int}
     */
    private function meta(array $record): array
    {
        $meta = $record['_sync'] ?? null;
        if (!\is_array($meta) || !isset($meta['uid'], $meta['pid'])) {
            throw new CriticalFailureException('A record of the source has no _sync block.', 1796664005);
        }

        return ['uid' => (int)$meta['uid'], 'pid' => (int)$meta['pid'], 'l10nParent' => (int)($meta['l10nParent'] ?? 0)];
    }

    /**
     * @param array<array-key, array<array-key, mixed>> $records
     * @return array<int, true> source page uids that exist on the target
     */
    private function existingPages(string $sourceId, array $records): array
    {
        $origins = [];
        foreach ($records as $record) {
            $origins[] = OriginColumn::key($sourceId, 'pages', $this->meta($record)['pid']);
        }
        if ($origins === []) {
            return [];
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $found = $qb->select(OriginColumn::NAME)
            ->from('pages')
            ->where($qb->expr()->in(OriginColumn::NAME, $qb->createNamedParameter(array_values(array_unique($origins)), ArrayParameterType::STRING)))
            ->executeQuery()
            ->fetchFirstColumn();

        $pages = [];
        foreach ($found as $origin) {
            $pages[(int)substr((string)$origin, strrpos((string)$origin, ':') + 1)] = true;
        }

        return $pages;
    }

    private function notice(string $message): void
    {
        $this->importer->addMessage($message, ContextualFeedbackSeverity::NOTICE);
    }
}
