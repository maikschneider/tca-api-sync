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
        $dataHandler = $this->dataHandler([], ['pages' => [$localPage => ['localize' => 1]], 'tt_content' => [$localContent => ['localize' => 1]]]);
        self::assertSame([], $dataHandler->errorLog);
        $localPageTranslation = (int)$dataHandler->copyMappingArray_merged['pages'][$localPage];
        $localContentTranslation = (int)$dataHandler->copyMappingArray_merged['tt_content'][$localContent];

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
        self::assertSame($collection, (int)$this->row('pages', $localPageTranslation)['pid'], 'translations go with their original');
        self::assertSame(0, (int)$this->row('pages', $localPageTranslation)['deleted']);
        self::assertSame($collection, (int)$this->row('tt_content', $localContentTranslation)['pid']);
        self::assertSame(0, (int)$this->row('tt_content', $localContentTranslation)['deleted']);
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

    #[Test]
    public function aLocalTranslationOnADeletedPageIsRescuedWhenItsOriginalSurvives(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $dataHandler = $this->dataHandler([], ['tt_content' => [201 => ['localize' => 1]]]);
        self::assertSame([], $dataHandler->errorLog);
        $translation = (int)$dataHandler->copyMappingArray_merged['tt_content'][201];
        $dataHandler = $this->dataHandler([], ['tt_content' => [$translation => ['move' => $chapter]]]);
        self::assertSame([], $dataHandler->errorLog);
        self::assertSame($chapter, (int)$this->row('tt_content', $translation)['pid']);

        $this->changeSource('pages', 2, ['hidden' => 1]);
        self::assertSyncSucceeded($this->sync('pages'));

        self::assertSame(0, (int)$this->row('tt_content', $translation)['deleted']);
        $collection = (int)$this->row('tt_content', $translation)['pid'];
        self::assertSame('Orphaned local content', $this->row('pages', $collection)['title']);
        self::assertSame(102, (int)$this->row('tt_content', 201)['pid']);
    }

    #[Test]
    public function localContentInTheLanguageOfADeletedPageTranslationMovesToTheCollectionPage(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $dataHandler = $this->dataHandler([
            'tt_content' => [
                'NEW1' => ['pid' => $chapter, 'CType' => 'text', 'header' => 'Lokaler Hinweis', 'sys_language_uid' => 1],
                'NEW2' => ['pid' => $chapter, 'CType' => 'text', 'header' => 'Local note'],
            ],
        ]);
        self::assertSame([], $dataHandler->errorLog);
        $localTranslated = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $localDefault = (int)$dataHandler->substNEWwithIDs['NEW2'];

        $this->changeSource('pages', 5, ['hidden' => 1]);
        self::assertSyncSucceeded($this->sync('pages'));

        self::assertArrayNotHasKey('test:pages:5', $this->synced('pages'));
        self::assertSame(0, (int)$this->row('tt_content', $localTranslated)['deleted']);
        $collection = (int)$this->row('tt_content', $localTranslated)['pid'];
        self::assertSame('Orphaned local content', $this->row('pages', $collection)['title']);
        self::assertSame($chapter, (int)$this->row('tt_content', $localDefault)['pid'], 'other languages stay on the page');
        self::assertSame(0, (int)$this->row('tt_content', $localDefault)['deleted']);
    }

    #[Test]
    public function aLocalChildInTheLanguageOfADeletedPageTranslationIsRescuedWhenItsParentSurvives(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $dataHandler = $this->dataHandler([
            'tt_content' => [
                'NEW1' => ['pid' => $chapter, 'CType' => 'textpic', 'header' => 'Local note'],
                'NEW2' => ['pid' => $chapter, 'CType' => 'textpic', 'header' => 'Lokaler Hinweis', 'sys_language_uid' => 1],
            ],
        ]);
        self::assertSame([], $dataHandler->errorLog);
        $parentDefault = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $parentTranslated = (int)$dataHandler->substNEWwithIDs['NEW2'];
        // Core aligns a child's language with its parent on save, older records can still differ
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference');
        $connection->insert('sys_file_reference', ['pid' => $chapter, 'sys_language_uid' => 1, 'uid_local' => 1, 'uid_foreign' => $parentDefault, 'tablenames' => 'tt_content', 'fieldname' => 'image']);
        $mismatched = (int)$connection->lastInsertId();
        $connection->insert('sys_file_reference', ['pid' => $chapter, 'sys_language_uid' => 1, 'uid_local' => 1, 'uid_foreign' => $parentTranslated, 'tablenames' => 'tt_content', 'fieldname' => 'image']);
        $aligned = (int)$connection->lastInsertId();

        $this->changeSource('pages', 5, ['hidden' => 1]);
        self::assertSyncSucceeded($this->sync('pages'));

        $collection = (int)$this->row('tt_content', $parentTranslated)['pid'];
        self::assertSame('Orphaned local content', $this->row('pages', $collection)['title']);
        self::assertSame(0, (int)$this->row('sys_file_reference', $mismatched)['deleted']);
        self::assertSame($collection, (int)$this->row('sys_file_reference', $mismatched)['pid']);
        self::assertSame($parentDefault, (int)$this->row('sys_file_reference', $mismatched)['uid_foreign']);
        self::assertSame($chapter, (int)$this->row('tt_content', $parentDefault)['pid']);
        self::assertSame(0, (int)$this->row('sys_file_reference', $aligned)['deleted']);
        self::assertSame($collection, (int)$this->row('sys_file_reference', $aligned)['pid'], 'a child in scope goes with its parent');
    }

    #[Test]
    public function localTranslationsOfDeletedRecordsAreDeletedWithTheirOriginal(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['tca_api_sync']['deletion']['allowMass'] = 1;
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $section = (int)$this->synced('pages')['test:pages:3']['uid'];
        $content = (int)$this->synced('tt_content')['test:tt_content:4']['uid'];
        $dataHandler = $this->dataHandler([], ['pages' => [$section => ['localize' => 1]], 'tt_content' => [$content => ['localize' => 1]]]);
        self::assertSame([], $dataHandler->errorLog);
        $pageTranslation = (int)$dataHandler->copyMappingArray_merged['pages'][$section];
        $contentTranslation = (int)$dataHandler->copyMappingArray_merged['tt_content'][$content];

        $this->changeSource('pages', 2, ['deleted' => 1]);
        $messages = $this->sync('pages');

        self::assertSyncSucceeded($messages);
        self::assertStringNotContainsString('Moved local', implode("\n", array_merge(...array_values($messages))));
        self::assertSame(1, (int)$this->row('pages', $pageTranslation)['deleted']);
        self::assertSame(1, (int)$this->row('tt_content', $contentTranslation)['deleted']);
        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable('pages');
        self::assertSame(0, (int)$qb->count('uid')->from('pages')->where($qb->expr()->eq('title', $qb->createNamedParameter('Orphaned local content')))->executeQuery()->fetchOne(), 'no collection page without local records');
    }
}
