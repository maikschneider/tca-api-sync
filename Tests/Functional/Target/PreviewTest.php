<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use Cobweb\ExternalImport\Step\StoreDataStep;
use MaikSchneider\TcaApiSync\Step\FinalizeStep;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;

final class PreviewTest extends AbstractTargetTestCase
{
    #[Test]
    public function aPreviewOfTheFinalizationWritesNothing(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $before = $this->synced('pages');
        $this->changeSource('pages', 2, ['sorting' => 128]);

        $this->sync('pages', FinalizeStep::class);

        self::assertSame($before, $this->synced('pages'));
    }

    #[Test]
    public function aPreviewOfTheStoreMovesNoLocalRecords(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        $chapter = (int)$this->synced('pages')['test:pages:2']['uid'];
        $dataHandler = $this->dataHandler(['tt_content' => ['NEW1' => ['pid' => $chapter, 'CType' => 'text', 'header' => 'Local note']]]);
        $local = (int)$dataHandler->substNEWwithIDs['NEW1'];
        $this->changeSource('pages', 2, ['hidden' => 1]);

        $this->sync('pages', StoreDataStep::class);

        self::assertSame($chapter, (int)$this->row('tt_content', $local)['pid']);
    }
}
