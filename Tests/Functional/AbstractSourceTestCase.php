<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional;

use MaikSchneider\ApiKey\Key\ApiKeyCreator;
use MaikSchneider\TcaApi\Loader\ApiDefinitionLoader;
use MaikSchneider\TcaApi\Registry\ApiRegistry;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Functional\Framework\Frontend\InternalRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Site "source" (http://localhost/, root 1) serves the resources of the
 * sync_test fixture extension from the page tree of Fixtures/source.csv.
 */
abstract class AbstractSourceTestCase extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['reactions', 'scheduler'];

    protected array $testExtensionsToLoad = [
        'maikschneider/api-key',
        'maikschneider/tca-api',
        'cobweb/svconnector',
        'cobweb/svconnector_json',
        'cobweb/external_import',
        'maikschneider/tca-api-sync',
        'typo3conf/ext/tca_api_sync/Tests/Functional/Fixtures/Extensions/sync_test',
    ];

    protected array $pathsToLinkInTestInstance = [
        'typo3conf/ext/tca_api_sync/Tests/Functional/Fixtures/Sites' => 'typo3conf/sites',
    ];

    protected string $apiKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        // The registry keeps its definitions in a static property, which outlives
        // the instance of a test class that loads other extensions.
        $this->get(ApiRegistry::class)->reset();
        $this->get(ApiDefinitionLoader::class)->load();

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
