<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use MaikSchneider\TcaApiSync\Step\ImportFilesStep;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class TransformationsTest extends AbstractTargetTestCase
{
    private const SCREEN = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const SECOND = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z/C/HgAGgwJ/lK3Q6wAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/source_files.csv');
        // Both references point at the public storage
        $this->changeSource('sys_file', 1, ['sha1' => sha1((string)base64_decode(self::SCREEN))]);
        $this->changeSource('sys_file', 2, ['storage' => 1, 'identifier' => '/manual/second.png', 'name' => 'second.png', 'sha1' => sha1((string)base64_decode(self::SECOND))]);
        $this->sourceFiles = [
            '/fileadmin/manual/screen.png' => (string)base64_decode(self::SCREEN),
            '/fileadmin/manual/second.png' => (string)base64_decode(self::SECOND),
        ];
    }

    #[Test]
    public function filesAreDownloadedOnceAndReferencedWithTheSourceReferenceProperties(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $content = $this->synced('tt_content')['test:tt_content:1'];
        $references = $this->references((int)$content['uid']);
        self::assertCount(1, $references);
        self::assertSame('Overridden title', $references[0]['title']);
        self::assertNull($references[0]['alternative']);
        self::assertSame('{"x":0.25,"y":0.5}', $references[0]['tx_synctest_focus']);
        self::assertSame('{"default":{"cropArea":{"x":0,"y":0,"width":1,"height":0.5}}}', $references[0]['crop']);
        $file = $this->row('sys_file', (int)$references[0]['uid_local']);
        self::assertSame('/synchronised/screen.png', $file['identifier']);
        self::assertSame((string)base64_decode(self::SCREEN), file_get_contents($this->instancePath . '/fileadmin/synchronised/screen.png'));

        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertSame($references, $this->references((int)$content['uid']), 'second run keeps the reference');
        self::assertSame(2, $this->get(ConnectionPool::class)->getConnectionForTable('sys_file')->count('uid', 'sys_file', ['storage' => 1, 'missing' => 0]) - 2, 'no duplicate file');
    }

    #[Test]
    public function importedFilesTakeTheMetadataOfTheSourceFile(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $file = (int)$this->references((int)$this->synced('tt_content')['test:tt_content:1']['uid'])[0]['uid_local'];
        $metadata = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_metadata')
            ->select(['title', 'description', 'alternative'], 'sys_file_metadata', ['file' => $file, 'sys_language_uid' => 0])
            ->fetchAssociative();
        self::assertSame(['title' => 'Screen', 'description' => 'A screenshot', 'alternative' => 'Screenshot of the editor'], $metadata);
    }

    #[Test]
    public function aSingleFileFieldIsImportedLikeAList(): void
    {
        // TCA API serializes a field with maxitems 1 as a single object
        $this->alterSourceResponse = static function (array $data): array {
            foreach ($data['hydra:member'] as $index => $member) {
                if (\is_array($member['image'] ?? null) && \count($member['image']) === 1) {
                    $data['hydra:member'][$index]['image'] = $member['image'][0];
                }
            }

            return $data;
        };
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $references = $this->references((int)$this->synced('tt_content')['test:tt_content:1']['uid']);
        self::assertCount(1, $references);
        self::assertSame('Overridden title', $references[0]['title']);
    }

    #[Test]
    public function aReferenceOverrideRemovedInTheSourceIsRemovedOnTheTarget(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $content = (int)$this->synced('tt_content')['test:tt_content:1']['uid'];
        self::assertSame('Overridden title', $this->references($content)[0]['title']);

        $this->changeSource('sys_file_reference', 1, ['title' => null]);
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertNull($this->references($content)[0]['title']);
    }

    #[Test]
    public function referencesToTheSameFileKeepTheirOwnOverridesOnTheFirstImport(): void
    {
        $this->addSecondReferenceToTheSameFile();

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $this->assertBothReferencesKeepTheirOverrides((int)$this->synced('tt_content')['test:tt_content:1']['uid']);
    }

    #[Test]
    public function referencesToTheSameFileKeepTheirOwnOverridesOnUpdate(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $content = (int)$this->synced('tt_content')['test:tt_content:1']['uid'];
        $first = $this->references($content)[0]['uid'];

        $this->addSecondReferenceToTheSameFile();
        self::assertSyncSucceeded($this->sync('tt_content'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $references = $this->assertBothReferencesKeepTheirOverrides($content);
        self::assertSame($first, $references[0]['uid'], 'the existing reference is updated, not replaced');
    }

    #[Test]
    public function aReferenceLinkPointsAtTheLocalRecord(): void
    {
        $this->changeSource('sys_file_reference', 1, ['link' => 't3://page?uid=3 _blank']);
        $this->changeSource('sys_file_reference', 2, ['link' => 't3://record?identifier=synctest&uid=4']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $pages = $this->synced('pages');
        $content = $this->synced('tt_content');
        $links = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')
            ->select(['uid_foreign', 'link'], 'sys_file_reference', ['tablenames' => 'tt_content', 'deleted' => 0])
            ->fetchAllKeyValue();
        self::assertSame(sprintf('t3://page?uid=%d _blank', $pages['test:pages:3']['uid']), $links[$content['test:tt_content:1']['uid']]);
        self::assertSame(sprintf('t3://record?identifier=synctest&uid=%d', $content['test:tt_content:4']['uid']), $links[$content['test:tt_content:4']['uid']]);
    }

    #[Test]
    public function theReferenceIndexKnowsReferenceLinksToRecordsCreatedInTheSameRun(): void
    {
        $this->changeSource('sys_file_reference', 2, ['link' => 't3://record?identifier=tt_content&uid=4']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $content = (int)$this->synced('tt_content')['test:tt_content:4']['uid'];
        $references = $this->get(ConnectionPool::class)->getConnectionForTable('sys_refindex')
            ->select(['ref_uid'], 'sys_refindex', ['tablename' => 'sys_file_reference', 'recuid' => $this->references($content)[0]['uid'], 'field' => 'link', 'ref_table' => 'tt_content'])
            ->fetchFirstColumn();
        self::assertSame([$content], array_map(intval(...), $references));
    }

    #[Test]
    public function aReferenceLinkToAFileOfTheSameRunPointsAtTheLocalFile(): void
    {
        $this->changeSource('sys_file_reference', 1, ['link' => 't3://file?uid=2']);
        $this->changeSource('sys_file_reference', 2, ['link' => 't3://file?uid=1']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $content = $this->synced('tt_content');
        $references = [
            $this->references((int)$content['test:tt_content:1']['uid'])[0],
            $this->references((int)$content['test:tt_content:4']['uid'])[0],
        ];
        $links = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')
            ->select(['uid', 'link'], 'sys_file_reference', ['tablenames' => 'tt_content', 'deleted' => 0])
            ->fetchAllKeyValue();
        self::assertSame('t3://file?uid=' . $references[1]['uid_local'], $links[$references[0]['uid']]);
        self::assertSame('t3://file?uid=' . $references[0]['uid_local'], $links[$references[1]['uid']]);
    }

    #[Test]
    public function aPreviewDownloadsNoFiles(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));

        $this->sync('tt_content', ImportFilesStep::class);

        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable('sys_file');
        $files = $qb->count('uid')->from('sys_file')->where($qb->expr()->like('identifier', $qb->createNamedParameter('/synchronised/%')))->executeQuery()->fetchOne();
        self::assertSame(0, (int)$files);
    }

    #[Test]
    public function aFileThatCannotBeDownloadedAbortsTheRun(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        unset($this->sourceFiles['/fileadmin/manual/second.png']);

        self::assertSyncAborted($this->sync('tt_content'));
        self::assertSame([], $this->synced('tt_content'));
    }

    #[Test]
    public function linksPointAtLocalRecordsOrLoseTheirTarget(): void
    {
        $this->changeSource('tt_content', 2, ['bodytext' => '<p><a href="t3://page?uid=3">Section</a>, <a href="t3://page?uid=1#c1">Start</a>, <a href="t3://record?identifier=synctest&amp;uid=4">Section text</a>, <a href="t3://page?uid=11">Other</a> and <a href="t3://file?uid=1">Screen</a>.</p>']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $this->assertLocalLinks();

        self::assertSyncSucceeded($this->sync('tt_content'));
        $this->assertLocalLinks();
    }

    #[Test]
    public function aContentAnchorWithoutLocalContentIsDroppedUntilTheContentIsSynchronised(): void
    {
        $this->changeSource('pages', 2, ['abstract' => '<a href="t3://page?uid=3#c4">Section text</a>, <a href="t3://page?uid=3#top">Top</a>']);
        $this->changeSource('tt_content', 2, ['header_link' => 't3://page?uid=3#c6 _blank']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $page = $this->synced('pages')['test:pages:3']['uid'];
        self::assertSame(
            sprintf('<a href="t3://page?uid=%d">Section text</a>, <a href="t3://page?uid=%d#top">Top</a>', $page, $page),
            $this->synced('pages')['test:pages:2']['abstract'],
            'content is synchronised after the pages',
        );
        self::assertSame(
            sprintf('t3://page?uid=%d _blank', $page),
            $this->synced('tt_content')['test:tt_content:2']['header_link'],
            'content outside the synchronised tree',
        );

        self::assertSyncSucceeded($this->sync('pages'));

        self::assertSame(
            sprintf('<a href="t3://page?uid=%d#c%d">Section text</a>, <a href="t3://page?uid=%d#top">Top</a>', $page, $this->synced('tt_content')['test:tt_content:4']['uid'], $page),
            $this->synced('pages')['test:pages:2']['abstract'],
            'the next run restores the anchor',
        );
    }

    #[Test]
    public function aLinkFieldKeepsItsTypolink(): void
    {
        $this->changeSource('tt_content', 2, ['header_link' => 't3://page?uid=3 _blank']);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertSame(
            sprintf('t3://page?uid=%d _blank', $this->synced('pages')['test:pages:3']['uid']),
            $this->synced('tt_content')['test:tt_content:2']['header_link'],
        );
    }

    #[Test]
    public function aLinkToARecordDeletedInTheSameRunIsRemoved(): void
    {
        $this->changeSource('tt_content', 2, ['bodytext' => '<p><a href="t3://record?identifier=synctest&amp;uid=4">Section text</a></p>']);
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $this->changeSource('tt_content', 4, ['hidden' => 1]);
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertSame('<p>Section text</p>', $this->synced('tt_content')['test:tt_content:2']['bodytext']);
    }

    #[Test]
    public function pageLinksPointAtPagesCreatedInTheSameRun(): void
    {
        $this->changeSource('pages', 2, ['abstract' => '<a href="t3://page?uid=3">Section</a> and <a href="t3://page?uid=11">Other</a>']);

        self::assertSyncSucceeded($this->sync('pages'));

        $pages = $this->synced('pages');
        self::assertSame(
            sprintf('<a href="t3://page?uid=%d">Section</a> and Other', $pages['test:pages:3']['uid']),
            $pages['test:pages:2']['abstract'],
        );
    }

    private function assertLocalLinks(): void
    {
        $pages = $this->synced('pages');
        $content = $this->synced('tt_content');
        $file = (int)$this->references((int)$content['test:tt_content:1']['uid'])[0]['uid_local'];
        self::assertSame(
            sprintf(
                '<p><a href="t3://page?uid=%d">Section</a>, <a href="t3://page?uid=100#c%d">Start</a>, <a href="t3://record?identifier=synctest&amp;uid=%d">Section text</a>, Other and <a href="t3://file?uid=%d">Screen</a>.</p>',
                $pages['test:pages:3']['uid'],
                $content['test:tt_content:1']['uid'],
                $content['test:tt_content:4']['uid'],
                $file,
            ),
            $content['test:tt_content:2']['bodytext'],
        );
    }

    /**
     * A second reference to the file of reference 1 in the same field: it
     * inherits the title that reference 1 overrides, and overrides the
     * alternative text that reference 1 inherits.
     */
    private function addSecondReferenceToTheSameFile(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')->insert('sys_file_reference', [
            'pid' => 1,
            'uid_local' => 1,
            'uid_foreign' => 1,
            'tablenames' => 'tt_content',
            'fieldname' => 'image',
            'sorting_foreign' => 2,
            'title' => null,
            'alternative' => 'Own alternative',
        ]);
        $this->changeSource('tt_content', 1, ['image' => 2]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assertBothReferencesKeepTheirOverrides(int $content): array
    {
        $references = $this->references($content);
        usort($references, static fn (array $a, array $b): int => $a['sorting_foreign'] <=> $b['sorting_foreign']);
        self::assertCount(2, $references);
        self::assertSame($references[0]['uid_local'], $references[1]['uid_local'], 'one local file');
        self::assertSame(['Overridden title', null], [$references[0]['title'], $references[0]['alternative']]);
        self::assertSame([null, 'Own alternative'], [$references[1]['title'], $references[1]['alternative']]);

        return $references;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function references(int $contentUid): array
    {
        return $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_reference')->select(
            ['uid', 'uid_local', 'title', 'alternative', 'crop', 'tx_synctest_focus', 'sorting_foreign', 'sys_language_uid'],
            'sys_file_reference',
            ['uid_foreign' => $contentUid, 'tablenames' => 'tt_content', 'fieldname' => 'image', 'deleted' => 0],
        )->fetchAllAssociative();
    }
}
