<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional;

use Cobweb\ExternalImport\Importer;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use MaikSchneider\ApiKey\Key\ApiKeyCreator;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * Source and target live in one instance: site "source" (root 1) serves the
 * tree of Fixtures/source.csv, site "target" (root 100, the anchor) receives it
 * as configured in the sync_test fixture extension. be_users 2 is an admin.
 *
 * sync() first reads the source resource page by page through real frontend
 * sub-requests, then runs external_import against an HTTP mock that answers
 * with those responses, so the target sees exactly what the source serves.
 */
abstract class AbstractTargetTestCase extends AbstractSyncTestCase
{
    protected const RESOURCES = ['pages' => '/_api/sync-pages', 'tt_content' => '/_api/sync-content'];

    protected string $apiKey = '';

    /** @var list<RequestInterface> */
    protected array $requests = [];

    /** @var array<string, string> */
    private array $responses = [];

    /**
     * Changes a page of the source response before the target reads it.
     *
     * @var (\Closure(array<string, mixed>): array<string, mixed>)|null
     */
    protected ?\Closure $alterSourceResponse = null;

    /**
     * File contents the source serves, by URL path.
     *
     * @var array<string, string>
     */
    protected array $sourceFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/source.csv');
        $this->importCSVDataSet(__DIR__ . '/Fixtures/target.csv');
        $this->apiKey = $this->get(ApiKeyCreator::class)->create('Sync')->secret;
        putenv('SYNC_TEST_URL=http://localhost/');
        putenv('SYNC_TEST_KEY=' . $this->apiKey);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->setUpBackendUser(2));
    }

    protected function tearDown(): void
    {
        putenv('SYNC_TEST_URL');
        putenv('SYNC_TEST_KEY');
        SyncContext::reset();
        parent::tearDown();
    }

    /**
     * @return array<int, list<string>> external_import messages per severity
     */
    protected function sync(string $table, string $previewStep = ''): array
    {
        $this->readSource(self::RESOURCES[$table]);
        $this->requests = [];
        $GLOBALS['TYPO3_CONF_VARS']['HTTP']['handler']['tca_api_sync_test'] = fn (callable $handler): callable => function (RequestInterface $request): mixed {
            $this->requests[] = $request;
            if (isset($this->sourceFiles[$request->getUri()->getPath()])) {
                return Create::promiseFor(new Response(200, [], $this->sourceFiles[$request->getUri()->getPath()]));
            }
            $body = $request->getHeaderLine('X-API-Key') === $this->apiKey ? ($this->responses[$this->responseKey($request->getUri())] ?? null) : null;

            return Create::promiseFor($body === null ? new Response(404) : new Response(200, ['Content-Type' => 'application/ld+json'], $body));
        };

        $importer = $this->get(Importer::class);
        $importer->setPreviewStep($previewStep);

        return $importer->synchronize($table, 'test');
    }

    /**
     * @param array<int, list<string>> $messages
     */
    protected static function assertSyncSucceeded(array $messages): void
    {
        self::assertSame([], $messages[ContextualFeedbackSeverity::ERROR->value] ?? [], 'errors');
        self::assertSame([], $messages[ContextualFeedbackSeverity::WARNING->value] ?? [], 'warnings');
    }

    /**
     * @param array<int, list<string>> $messages
     */
    protected static function assertSyncAborted(array $messages): void
    {
        self::assertNotSame([], ($messages[ContextualFeedbackSeverity::ERROR->value] ?? []) + ($messages[ContextualFeedbackSeverity::WARNING->value] ?? []), 'abort message');
    }

    /**
     * @param array<string, array<int|string, array<string, mixed>>> $data
     * @param array<string, array<int|string, array<string, mixed>>> $commands
     */
    protected function dataHandler(array $data, array $commands = []): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, $commands);
        $dataHandler->process_datamap();
        $dataHandler->process_cmdmap();

        return $dataHandler;
    }

    /**
     * @param array<string, mixed> $values
     */
    protected function changeSource(string $table, int $uid, array $values): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable($table)->update($table, $values, ['uid' => $uid]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(string $table, int $uid): array
    {
        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $row = $qb->select('*')->from($table)->where($qb->expr()->eq('uid', $uid))->executeQuery()->fetchAssociative();
        self::assertIsArray($row, sprintf('%s:%d exists', $table, $uid));

        return $row;
    }

    /**
     * The live, not deleted rows of a table with the given origin prefix, keyed by origin.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function synced(string $table): array
    {
        $qb = $this->get(ConnectionPool::class)->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll();
        $rows = $qb->select('*')
            ->from($table)
            ->where($qb->expr()->like('tx_tcaapisync_origin', $qb->createNamedParameter('test:%')), $qb->expr()->eq('deleted', 0))
            ->orderBy('uid')
            ->executeQuery()
            ->fetchAllAssociative();

        return array_column($rows, null, 'tx_tcaapisync_origin');
    }

    /**
     * Follows hydra:next like the target's paginator and keeps every page.
     */
    private function readSource(string $path): void
    {
        $this->responses = [];
        $url = 'http://localhost' . $path . '?' . http_build_query(['itemsPerPage' => 2, 'filters' => ['root' => 1]]);
        while ($url !== null) {
            $response = $this->executeFrontendSubRequest((new InternalRequest($url))->withHeader('X-API-Key', $this->apiKey));
            self::assertSame(200, $response->getStatusCode(), (string)$response->getBody());
            $body = (string)$response->getBody();
            $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if ($this->alterSourceResponse !== null) {
                $body = json_encode(($this->alterSourceResponse)($data), JSON_THROW_ON_ERROR);
            }
            $this->responses[$this->responseKey((new InternalRequest($url))->getUri())] = $body;
            $next = $data['hydra:view']['hydra:next'] ?? null;
            $url = \is_string($next) ? 'http://localhost' . $next : null;
        }
    }

    private function responseKey(UriInterface $uri): string
    {
        parse_str($uri->getQuery(), $query);
        $query['page'] ??= '1';
        ksort($query);

        return $uri->getPath() . '?' . http_build_query($query);
    }
}
