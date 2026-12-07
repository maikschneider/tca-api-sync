<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Source;

use MaikSchneider\TcaApiSync\Tests\Functional\AbstractSourceTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class OriginalFileProcessorTest extends AbstractSourceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/source_files.csv');
    }

    #[Test]
    public function aReferenceComesWithItsOriginalFileAndRawReferenceProperties(): void
    {
        $members = $this->json($this->list('/_api/sync-content?filters[root]=1'))['hydra:member'];

        self::assertSame(['image' => 1], $members[0]['_sync']['fileRefCount']);
        self::assertSame([
            'uid' => 1,
            'url' => 'http://localhost/fileadmin/manual/screen.png',
            'sha1' => '0b8c9b1a6d3c5e4f2a7b8c9d0e1f2a3b4c5d6e7f',
            'name' => 'screen.png',
            'mimeType' => 'image/png',
            'size' => 68,
            'refUid' => 1,
            'sorting' => 1,
            'metadata' => ['title' => 'Screen', 'description' => 'A screenshot', 'alternative' => 'Screenshot of the editor'],
        ], array_diff_key($members[0]['image'][0], ['reference' => true]));

        $reference = $members[0]['image'][0]['reference'];
        self::assertSame('{"default":{"cropArea":{"x":0,"y":0,"width":1,"height":0.5}}}', $reference['crop']);
        self::assertSame('{"x":0.25,"y":0.5}', $reference['tx_synctest_focus']);
        self::assertSame('Overridden title', $reference['title']);
        self::assertNull($reference['alternative']);
        self::assertArrayNotHasKey('uid_local', $reference);
        self::assertArrayNotHasKey('hidden', $reference);
    }

    #[Test]
    public function aSchemeRelativeFileUrlKeepsItsHost(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_file_storage');
        $configuration = (string)$connection->select(['configuration'], 'sys_file_storage', ['uid' => 1])->fetchOne();
        $connection->update('sys_file_storage', [
            'configuration' => str_replace('</language>', '<field index="baseUri"><value index="vDEF">//cdn.example.test/files/</value></field></language>', $configuration),
        ], ['uid' => 1]);

        $members = $this->json($this->list('/_api/sync-content?filters[root]=1'))['hydra:member'];

        self::assertSame('http://cdn.example.test/files/manual/screen.png', $members[0]['image'][0]['url']);
    }

    #[Test]
    public function aFileOfANonPublicStorageIsDroppedButStillCounted(): void
    {
        $members = $this->json($this->list('/_api/sync-content?filters[root]=1'))['hydra:member'];
        $section = $members[array_search(4, array_column($members, 'uid'), true)];

        self::assertSame([], $section['image']);
        self::assertSame(['image' => 1], $section['_sync']['fileRefCount']);
    }
}
