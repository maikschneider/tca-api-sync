<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Hooks;

use MaikSchneider\TcaApiSync\Target\OriginColumn;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Copies and translations made in the backend are local records: they lose the
 * origin of the synchronised record they were made from. Otherwise the next
 * sync would treat them as duplicates of the source record.
 */
final class ClearOriginOnCopy
{
    public function processCmdmap_postProcess(string $command, string $table, int|string $id, mixed $value, DataHandler $dataHandler): void
    {
        foreach ($dataHandler->copyMappingArray as $copiedTable => $mapping) {
            if (!OriginColumn::isDefinedFor($copiedTable) || $mapping === []) {
                continue;
            }
            $qb = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($copiedTable);
            $qb->getRestrictions()->removeAll();
            $qb->update($copiedTable)
                ->set(OriginColumn::NAME, '')
                ->where(
                    $qb->expr()->in('uid', $qb->createNamedParameter(array_map(intval(...), array_values($mapping)), Connection::PARAM_INT_ARRAY)),
                    $qb->expr()->neq(OriginColumn::NAME, $qb->createNamedParameter('')),
                )
                ->executeStatement();
        }
    }
}
