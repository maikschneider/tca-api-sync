<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Target;

use Cobweb\ExternalImport\Domain\Repository\ConfigurationRepository;
use Cobweb\ExternalImport\Event\ProcessConnectorParametersEvent;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractTargetTestCase;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LogLevel;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Log\Writer\FileWriter;

final class SyncConfigurationTest extends AbstractTargetTestCase
{
    protected array $configurationToUseInTestInstance = [
        'LOG' => [
            'writerConfiguration' => [
                LogLevel::DEBUG => [FileWriter::class => ['logFileInfix' => 'sync-test']],
            ],
        ],
    ];

    #[Test]
    public function recordsArriveFromEveryPageOfTheSourceWithOriginKeys(): void
    {
        self::assertSyncSucceeded($this->sync('pages'));
        self::assertSyncSucceeded($this->sync('tt_content'));

        self::assertCount(3, $this->requests);
        foreach ($this->requests as $request) {
            parse_str($request->getUri()->getQuery(), $query);
            self::assertSame(['root' => '1'], $query['filters']);
            self::assertSame('2', $query['itemsPerPage']);
            self::assertSame('localhost', $request->getUri()->getHost());
        }

        $synced = $this->synced('tt_content');
        ksort($synced);
        self::assertSame(
            ['test:tt_content:1', 'test:tt_content:2', 'test:tt_content:3', 'test:tt_content:4', 'test:tt_content:5'],
            array_keys($synced),
        );
        self::assertSame('Kapiteltext', $synced['test:tt_content:5']['header']);
        self::assertSame(1, (int)$synced['test:tt_content:5']['sys_language_uid']);
        self::assertSame((int)$synced['test:tt_content:2']['uid'], (int)$synced['test:tt_content:5']['l18n_parent']);
        self::assertSame('Local text', $this->row('tt_content', 201)['header']);
    }

    #[Test]
    public function theApiKeyIsNeitherInTheTcaNorInTheLog(): void
    {
        $this->sync('tt_content');

        self::assertStringNotContainsString($this->apiKey, serialize($GLOBALS['TCA']));
        $logs = '';
        foreach (glob(Environment::getVarPath() . '/log/*.log') ?: [] as $logFile) {
            $logs .= file_get_contents($logFile);
        }
        self::assertStringContainsString('[DEBUG]', $logs, 'debug logging is on');
        self::assertStringNotContainsString($this->apiKey, $logs);
    }

    #[Test]
    public function aMissingEnvironmentVariableAbortsTheRun(): void
    {
        putenv('SYNC_TEST_KEY');

        $messages = $this->sync('tt_content');

        self::assertSyncAborted($messages);
        self::assertStringContainsString('"SYNC_TEST_KEY" is not set', implode("\n", array_merge(...array_values($messages))));
        self::assertSame([], $this->requests);
        self::assertSame([], $this->synced('tt_content'));
    }

    #[Test]
    public function theApiKeyStaysOutOfTheParametersOutsideARun(): void
    {
        // The external_import backend module shows the processed parameters of a configuration
        $configuration = $this->get(ConfigurationRepository::class)->findConfigurationObject('tt_content', 'test');
        $event = new ProcessConnectorParametersEvent($configuration->getGeneralConfigurationProperty('parameters'), $configuration);
        $this->get(EventDispatcherInterface::class)->dispatch($event);

        self::assertStringNotContainsString($this->apiKey, serialize($event->getParameters()));
    }

    #[Test]
    public function aHiddenTargetRootReceivesTheRecords(): void
    {
        $this->changeSource('pages', 100, ['hidden' => 1]);

        self::assertSyncSucceeded($this->sync('pages'));
        self::assertCount(4, $this->synced('pages'));
    }
}
