<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class DeletionGuardTest extends AbstractTargetTestCase
{
    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'tca_api_sync' => [
                'deletion' => ['minimum' => 2, 'ratio' => 20, 'allowMass' => 0],
                'orphanPageTitle' => 'Orphaned local content',
            ],
        ],
    ];

    #[Test]
    public function deletingMoreThanTheLimitAbortsWithoutDeletingAnything(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $this->changeSource('pages', 2, ['hidden' => 1]);
        $this->changeSource('pages', 4, ['hidden' => 1]);

        $messages = $this->sync('pages');

        self::assertSyncAborted($messages);
        self::assertStringContainsString('stopped before deleting 3 of 4 records, the limit is 2', implode("\n", array_merge(...array_values($messages))));
        self::assertCount(4, $this->synced('pages'));
    }

    #[Test]
    public function allowMassDeletionLiftsTheLimit(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $this->changeSource('pages', 2, ['hidden' => 1]);
        $this->changeSource('pages', 4, ['hidden' => 1]);
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['tca_api_sync']['deletion']['allowMass'] = 1;

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSame(['test:pages:3'], array_keys($this->synced('pages')));
    }

    #[Test]
    public function localRecordsOfADeletedPageMoveToTheCollectionPage(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $dataHandler = $this->dataHandler([
            'pages' => ['NEW1' => ['pid' => $chapter, 'title' => 'Local subchapter']],
            'tt_content' => ['NEW2' => ['pid' => $chapter, 'CType' => 'text', 'header' => 'Local note']],
        ]);
        self::assertSame([], $dataHandler->errorLog);
        $localPage = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $localContent = (int)$dataHandler->substNEWwithIDs['NEW2'];

        $this->changeSource('pages', 2, ['hidden' => 1]);
        $messages = $this->sync('pages');

        self::assertSyncSucceeded($messages);
        self::assertArrayNotHasKey('test:pages:2', $this->synced('pages'));
        $collection = (int)$this->row('pages', $localPage)['pid'];
        self::assertSame('Orphaned local content', $this->row('pages', $collection)['title']);
        self::assertSame(100, (int)$this->row('pages', $collection)['pid']);
        self::assertSame('', $this->row('pages', $collection)['tx_tcaapisync_origin']);
        self::assertSame(0, (int)$this->row('pages', $localPage)['deleted']);
        self::assertSame($collection, (int)$this->row('tt_content', $localContent)['pid']);
        self::assertSame(0, (int)$this->row('tt_content', $localContent)['deleted']);
        self::assertSame('Local text', $this->row('tt_content', 201)['header'], 'the local record elsewhere stays untouched');
    }

    #[Test]
    public function localRecordsOfTablesWithoutSynchronisationMoveToTheCollectionPage(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $content = (int)$this->synced('tt_content')['test:tt_content:2']['uid'];
        $dataHandler = $this->dataHandler([
            'sys_category' => ['NEW1' => ['pid' => $chapter, 'title' => 'Local category']],
        ]);
        self::assertSame([], $dataHandler->errorLog);
        $category = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');
        $connection->insert('sys_file_reference', ['pid' => $chapter, 'uid_local' => 1, 'uid_foreign' => $content, 'tablenames' => 'tt_content', 'fieldname' => 'image']);
        $reference = (int)$connection->lastInsertId();

        $this->changeSource('pages', 2, ['hidden' => 1]);
        self::assertSyncSucceeded($this->sync('pages'));

        $collection = (int)$this->row('sys_category', $category)['pid'];
        self::assertSame('Orphaned local content', $this->row('pages', $collection)['title']);
        self::assertSame(0, (int)$this->row('sys_category', $category)['deleted']);
        self::assertNotSame($collection, (int)$this->row('sys_file_reference', $reference)['pid'], 'a child record goes with its parent');
    }
}
