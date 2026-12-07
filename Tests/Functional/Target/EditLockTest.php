<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\Form\FormDataCompiler;
use TYPO3\CMS\Backend\Form\FormDataGroup\TcaDatabaseRecord;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessageService;

final class EditLockTest extends AbstractTargetTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/target_synced.csv');
    }

    #[Test]
    public function aSynchronisedRecordCannotBeEdited(): void
    {
        $this->dataHandler(['pages' => [101 => ['title' => 'Changed']]]);

        self::assertSame('Synced chapter', $this->row('pages', 101)['title']);
        $messages = $this->get(FlashMessageService::class)->getMessageQueueByIdentifier()->getAllMessages();
        self::assertStringContainsString('pages 101 is synchronised from "test"', $messages[0]->getMessage());
    }

    #[Test]
    public function aSynchronisedRecordCannotBeMovedOrDeleted(): void
    {
        $this->dataHandler([], ['pages' => [101 => ['move' => 102]], 'tt_content' => [200 => ['delete' => 1]]]);

        self::assertSame(100, (int)$this->row('pages', 101)['pid']);
        self::assertSame(0, (int)$this->row('tt_content', 200)['deleted']);
    }

    #[Test]
    public function localRecordsOnASynchronisedPageCanBeCreatedButNotGivenAnOrigin(): void
    {
        $dataHandler = $this->dataHandler([
            'pages' => ['NEW1' => ['pid' => 101, 'title' => 'Local subchapter', 'tx_tcaapisync_origin' => 'test:pages:99']],
            'tt_content' => [201 => ['header' => 'Local text changed', 'tx_tcaapisync_origin' => 'test:tt_content:99']],
        ]);

        $page = $this->row('pages', (int)$dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame(101, (int)$page['pid']);
        self::assertSame('', $page['tx_tcaapisync_origin']);
        self::assertSame('Local text changed', $this->row('tt_content', 201)['header']);
        self::assertSame('', $this->row('tt_content', 201)['tx_tcaapisync_origin']);
    }

    #[Test]
    public function aRunningSynchronisationMayChangeSynchronisedRecords(): void
    {
        SyncContext::start('test', 100, 1);

        $this->dataHandler(['pages' => [101 => ['title' => 'Changed']]], ['tt_content' => [200 => ['delete' => 1]]]);

        self::assertSame('Changed', $this->row('pages', 101)['title']);
        self::assertSame(1, (int)$this->row('tt_content', 200)['deleted']);
    }

    #[Test]
    public function theEditFormOfASynchronisedRecordIsReadOnly(): void
    {
        self::assertTrue($this->editForm('pages', 101)['processedTca']['columns']['title']['config']['readOnly'] ?? false);
        self::assertFalse($this->editForm('pages', 102)['processedTca']['columns']['title']['config']['readOnly'] ?? false);
        $messages = $this->get(FlashMessageService::class)->getMessageQueueByIdentifier()->getAllMessages();
        self::assertCount(1, $messages);
        self::assertSame('Synchronised from "test"', $messages[0]->getTitle());
    }

    #[Test]
    public function onlyAdministratorsCanRunASynchronisation(): void
    {
        $editor = $this->setUpBackendUser(3);
        // Table rights pass the own check of external_import
        $editor->groupData['tables_modify'] = 'pages';
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($editor);

        $messages = $this->sync('pages');

        self::assertSyncAborted($messages);
        self::assertStringContainsString('Only administrators', implode("\n", array_merge(...array_values($messages))));
        self::assertSame([], $this->requests);
    }

    /**
     * @return array<string, mixed>
     */
    private function editForm(string $table, int $uid): array
    {
        return $this->get(FormDataCompiler::class)->compile(
            [
                'request' => (new ServerRequest('http://target.localhost/typo3/'))->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE),
                'tableName' => $table,
                'vanillaUid' => $uid,
                'command' => 'edit',
            ],
            $this->get(TcaDatabaseRecord::class),
        );
    }
}
