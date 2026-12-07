<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Site "target" (http://target.localhost/, root 100) holds the synchronised
 * tree of Fixtures/target.csv; be_users 2 is an admin.
 */
abstract class AbstractTargetTestCase extends AbstractSyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/target.csv');
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->setUpBackendUser(2));
    }

    /**
     * @param array<string, array<int|string, array<string, mixed>>> $data
     * @param array<string, array<int|string, array<string, mixed>>> $commands
     */
    protected function dataHandler(array $data, array $commands = []): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, $commands);
        $dataHandler->process_datamap();
        $dataHandler->process_cmdmap();

        return $dataHandler;
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(string $table, int $uid): array
    {
        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')->from($table)->where($qb->expr()->eq('uid', $uid))->executeQuery()->fetchAssociative();
        self::assertIsArray($row, sprintf('%s:%d exists', $table, $uid));

        return $row;
    }
}
