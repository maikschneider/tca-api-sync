<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Core\Cache\Backend\Typo3DatabaseBackend;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\ServerRequest;

final class FinalizeTest extends AbstractTargetTestCase
{
    protected array $configurationToUseInTestInstance = [
        'SYS' => ['caching' => ['cacheConfigurations' => ['pages' => ['backend' => Typo3DatabaseBackend::class]]]],
    ];

    #[Test]
    public function theTargetFollowsTheSortingOfTheSourceWithoutTouchingUnchangedRecords(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSame([512, 256], $this->pageSorting());

        $this->changeSource('pages', 2, ['sorting' => 128]);
        $this->changeSource('pages', 4, ['sorting' => 1024]);
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSame([128, 1024], $this->pageSorting());

        $before = $this->synced('pages');
        $history = $this->get(ConnectionPool::class)->getConnectionForTable('sys_history')->count('uid', 'sys_history', []);
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSame($before, $this->synced('pages'), 'a run without changes writes nothing');
        self::assertSame($history, $this->get(ConnectionPool::class)->getConnectionForTable('sys_history')->count('uid', 'sys_history', []));
    }

    #[Test]
    public function aContentSortingChangeInvalidatesTheOwningPageCache(): void
    {
        $cacheManager = $this->get(CacheManager::class);
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $page = (int)$this->synced('tt_content')['test:tt_content:2']['pid'];
        $cache = $cacheManager->getCache('pages');
        $cache->set('content-sorting', 'cached', ['pageId_' . $page]);
        $cache->set('unrelated-page', 'untouched', ['pageId_102']);
        self::assertSame('cached', $cache->get('content-sorting'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        self::assertSame('cached', $cache->get('content-sorting'), 'unchanged sorting keeps the cache');

        $this->changeSource('tt_content', 2, ['sorting' => 1024]);
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertFalse($cache->get('content-sorting'));
        self::assertSame('untouched', $cache->get('unrelated-page'));
    }

    #[Test]
    public function anInlineParentChangeInvalidatesTheOwningPageCache(): void
    {
        $cacheManager = $this->get(CacheManager::class);
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $page = (int)$this->synced('tt_content')['test:tt_content:3']['pid'];
        $cache = $cacheManager->getCache('pages');
        $cache->set('inline-parent', 'cached', ['pageId_' . $page]);
        $cache->set('unrelated-page', 'untouched', ['pageId_102']);
        self::assertSyncSucceeded($this->sync('tt_content'));
        self::assertSame('cached', $cache->get('inline-parent'), 'an unchanged parent keeps the cache');

        $this->changeSource('tt_content', 3, ['tx_synctest_parent' => 0]);
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertSame(0, (int)$this->synced('tt_content')['test:tt_content:3']['tx_synctest_parent']);
        self::assertFalse($cache->get('inline-parent'));
        self::assertSame('untouched', $cache->get('unrelated-page'));
    }

    #[Test]
    public function slugsFollowMovesBelowPagesCreatedInTheSameRunAtEveryLevel(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        $connection->insert('pages', ['uid' => 7, 'pid' => 1, 'title' => 'Chapter 3', 'doktype' => 1, 'sorting' => 1024, 'slug' => '/chapter-3']);
        $connection->insert('pages', ['uid' => 9, 'pid' => 3, 'title' => 'New section', 'doktype' => 1, 'sorting' => 256, 'slug' => '/chapter-1/section-1-1/new-section']);
        $this->changeSource('pages', 3, ['pid' => 7]);
        $this->changeSource('pages', 4, ['pid' => 9]);

        self::assertSyncSucceeded($this->sync('pages'));

        $pages = $this->synced('pages');
        self::assertSame('/chapter-3/section-11', $pages['test:pages:3']['slug']);
        self::assertSame('/chapter-3/section-11/new-section', $pages['test:pages:9']['slug']);
        self::assertSame('/chapter-3/section-11/new-section/chapter-2', $pages['test:pages:4']['slug']);
    }

    #[Test]
    public function aPageMovesBelowAParentCreatedInTheSameRun(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 8, 'pid' => 3, 'title' => 'Topic', 'doktype' => 1, 'sorting' => 256, 'slug' => '/chapter-1/section-1-1/topic',
        ]);
        self::assertSyncSucceeded($this->sync('pages'));
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 7, 'pid' => 1, 'title' => 'Chapter 3', 'doktype' => 1, 'sorting' => 1024, 'slug' => '/chapter-3',
        ]);
        $this->changeSource('pages', 3, ['pid' => 7]);

        self::assertSyncSucceeded($this->sync('pages'));

        $pages = $this->synced('pages');
        self::assertSame((int)$pages['test:pages:7']['uid'], (int)$pages['test:pages:3']['pid']);
        self::assertSame(100, (int)$pages['test:pages:7']['pid']);
        self::assertSame('/chapter-3/section-11', $pages['test:pages:3']['slug']);
        self::assertSame('/chapter-3/section-11/topic', $pages['test:pages:8']['slug']);
    }

    #[Test]
    public function inlineChildrenGetTheirLocalParentAndShowInTheBackendInSourceOrder(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('tt_content')->insert('tt_content', [
            'uid' => 7, 'pid' => 2, 'CType' => 'text', 'header' => 'Step 2', 'sorting' => 64, 'tx_synctest_parent' => 2,
        ]);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $content = $this->synced('tt_content');
        $parent = (int)$content['test:tt_content:2']['uid'];
        self::assertSame($parent, (int)$content['test:tt_content:3']['tx_synctest_parent']);
        self::assertSame($parent, (int)$content['test:tt_content:7']['tx_synctest_parent']);
        self::assertSame(0, (int)$content['test:tt_content:2']['tx_synctest_parent']);

        $form = $this->get(FormDataCompiler::class)->compile(
            [
                'request' => (new ServerRequest('http://target.localhost/typo3/'))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE),
                'tableName' => 'tt_content',
                'vanillaUid' => $parent,
                'command' => 'edit',
            ],
            $this->get(TcaDatabaseRecord::class),
        );
        $children = $form['processedTca']['columns']['tx_synctest_children']['children'];
        self::assertSame(['Step 2', 'Step 1'], array_map(static fn (array $child): string => $child['databaseRow']['header'], $children));
    }

    #[Test]
    public function aLinkToARecordCreatedInTheSameRunPointsAtItAfterTheFirstRun(): void
    {
        $this->changeSource('tt_content', 2, ['bodytext' => '<p><a href="t3://record?identifier=synctest&amp;uid=4">Section text</a></p>']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $content = $this->synced('tt_content');
        self::assertSame(
            sprintf('<p><a href="t3://record?identifier=synctest&amp;uid=%d">Section text</a></p>', $content['test:tt_content:4']['uid']),
            $content['test:tt_content:2']['bodytext'],
        );
    }

    /**
     * @return list<int> local sorting of the copies of source pages 2 and 4
     */
    private function pageSorting(): array
    {
        $pages = $this->synced('pages');

        return [(int)$pages['test:pages:2']['sorting'], (int)$pages['test:pages:4']['sorting']];
    }
}
