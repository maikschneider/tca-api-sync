<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional;

use MaikSchneider\ApiKey\Key\ApiKeyCreator;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;

/**
 * Site "source" (http://localhost/, root 1) serves the resources of the
 * sync_test fixture extension from the page tree of Fixtures/source.csv.
 */
abstract class AbstractSourceTestCase extends AbstractSyncTestCase
{
    protected string $apiKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->importCSVDataSet(__DIR__ . '/Fixtures/source.csv');
        $this->apiKey = $this->get(ApiKeyCreator::class)->create('Sync')->secret;
    }

    protected function list(string $path, ?string $apiKey = null): ResponseInterface
    {
        return $this->executeFrontendSubRequest(
            (new InternalRequest('http://localhost' . $path))->withHeader('X-API-Key', $apiKey ?? $this->apiKey),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(ResponseInterface $response): array
    {
        $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
