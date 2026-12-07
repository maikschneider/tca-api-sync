<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;

final class OriginColumnTest extends AbstractTargetTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/target_synced.csv');
    }

    #[Test]
    public function everyTableWithTheOriginInItsTcaGetsAnIndexedColumn(): void
    {
        $schemaManager = $this->get(ConnectionPool::class)->getConnectionForTable('pages')->createSchemaManager();
        foreach (['pages', 'tt_content'] as $table) {
            self::assertArrayHasKey('tx_tcaapisync_origin', $schemaManager->listTableColumns($table));
            self::assertArrayHasKey('tcaapisync_origin', $schemaManager->listTableIndexes($table));
        }
        self::assertArrayNotHasKey('tx_tcaapisync_origin', $schemaManager->listTableColumns('sys_category'));
    }

    #[Test]
    public function aCopiedPageAndItsContentAreLocal(): void
    {
        $dataHandler = $this->dataHandler([], ['pages' => [101 => ['copy' => 102]]]);

        $pageCopy = (int)$dataHandler->copyMappingArray_merged['pages'][101];
        $contentCopy = (int)$dataHandler->copyMappingArray_merged['tt_content'][200];
        self::assertSame('', $this->row('pages', $pageCopy)['tx_tcaapisync_origin']);
        self::assertSame('', $this->row('tt_content', $contentCopy)['tx_tcaapisync_origin']);
        self::assertSame('test:pages:2', $this->row('pages', 101)['tx_tcaapisync_origin']);
        self::assertSame('test:tt_content:2', $this->row('tt_content', 200)['tx_tcaapisync_origin']);
    }

    #[Test]
    public function aTranslationMadeInTheBackendIsLocal(): void
    {
        $dataHandler = $this->dataHandler([], ['tt_content' => [200 => ['localize' => 1]]]);

        $translation = (int)$dataHandler->copyMappingArray_merged['tt_content'][200];
        self::assertSame(1, (int)$this->row('tt_content', $translation)['sys_language_uid']);
        self::assertSame('', $this->row('tt_content', $translation)['tx_tcaapisync_origin']);
    }
}
