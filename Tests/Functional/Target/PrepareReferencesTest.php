<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use Cobweb\ExternalImport\Step\ReportStep;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;

final class PrepareReferencesTest extends AbstractTargetTestCase
{
    #[Test]
    public function theTreeBelowTheSourceRootArrivesBelowTheAnchor(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $pages = $this->synced('pages');
        self::assertSame(['test:pages:2', 'test:pages:3', 'test:pages:4', 'test:pages:5'], $this->sorted(array_keys($pages)));
        self::assertSame(100, (int)$pages['test:pages:2']['pid']);
        self::assertSame(100, (int)$pages['test:pages:4']['pid']);
        self::assertSame((int)$pages['test:pages:2']['uid'], (int)$pages['test:pages:3']['pid']);
        self::assertSame((int)$pages['test:pages:2']['uid'], (int)$pages['test:pages:5']['l10n_parent']);
        self::assertSame(100, (int)$pages['test:pages:5']['pid']);

        $content = $this->synced('tt_content');
        self::assertSame(100, (int)$content['test:tt_content:1']['pid'], 'content of the source root lies on the anchor');
        self::assertSame((int)$pages['test:pages:2']['uid'], (int)$content['test:tt_content:2']['pid']);
        self::assertSame((int)$pages['test:pages:3']['uid'], (int)$content['test:tt_content:4']['pid']);
        self::assertSame((int)$content['test:tt_content:2']['uid'], (int)$content['test:tt_content:5']['l18n_parent']);
    }

    #[Test]
    public function withoutItsParentAPageMovesToTheAnchorAndRecordsOfThatPageAndOrphanedTranslationsStayOut(): void
    {
        $this->changeSource('pages', 2, ['hidden' => 1]);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        $pages = $this->synced('pages');
        self::assertSame(['test:pages:3', 'test:pages:4'], $this->sorted(array_keys($pages)));
        self::assertSame(100, (int)$pages['test:pages:3']['pid']);
        self::assertSame(['test:tt_content:1', 'test:tt_content:4'], $this->sorted(array_keys($this->synced('tt_content'))));
    }

    #[Test]
    public function recordsAreNotSynchronisedWhenTheirPagesAborted(): void
    {
        $this->alterSourceResponse = static function (array $data): array {
            array_pop($data['hydra:member']);

            return $data;
        };
        self::assertSyncAborted($this->sync('pages'));
        $this->alterSourceResponse = null;

        $messages = $this->sync('tt_content');

        self::assertSyncAborted($messages);
        self::assertStringContainsString('The pages of source "test" could not be synchronised', implode("\n", array_merge(...array_values($messages))));
        self::assertSame([], $this->synced('tt_content'));
    }

    #[Test]
    public function recordsWithTheSamePriorityAreNotSynchronisedWhenTheirPagesAborted(): void
    {
        $GLOBALS['TCA']['tt_content']['external']['general']['test']['priority'] = 100;
        $this->alterSourceResponse = static function (array $data): array {
            array_pop($data['hydra:member']);

            return $data;
        };
        self::assertSyncAborted($this->sync('pages'));
        $this->alterSourceResponse = null;

        self::assertSyncAborted($this->sync('tt_content'));
        self::assertSame([], $this->synced('tt_content'));
    }

    #[Test]
    public function aPreviewOfThePagesKeepsTheirAbort(): void
    {
        $this->alterSourceResponse = static function (array $data): array {
            array_pop($data['hydra:member']);

            return $data;
        };
        self::assertSyncAborted($this->sync('pages'));
        $this->alterSourceResponse = null;

        $this->sync('pages', ReportStep::class);

        self::assertSyncAborted($this->sync('tt_content'));
    }

    #[Test]
    public function recordsAreSynchronisedAgainOnceTheirPagesSucceed(): void
    {
        $this->alterSourceResponse = static function (array $data): array {
            array_pop($data['hydra:member']);

            return $data;
        };
        self::assertSyncAborted($this->sync('pages'));
        $this->alterSourceResponse = null;
        self::assertSyncAborted($this->sync('tt_content'));

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
    }

    #[Test]
    public function aListShorterThanAnnouncedAbortsWithoutChanges(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));
        $this->alterSourceResponse = static function (array $data): array {
            array_pop($data['hydra:member']);

            return $data;
        };

        self::assertSyncAborted($this->sync('tt_content'));
        self::assertCount(5, $this->synced('tt_content'));
    }

    #[Test]
    public function aFileTheSourceCouldNotSerializeAbortsTheRun(): void
    {
        $this->importCSVDataSet(__DIR__ . '/../Fixtures/source_files.csv');

        self::assertSyncAborted($this->sync('tt_content'));
        self::assertSame([], $this->synced('tt_content'));
    }

    /**
     * @param list<string> $origins
     * @return list<string>
     */
    private function sorted(array $origins): array
    {
        sort($origins);

        return $origins;
    }
}
