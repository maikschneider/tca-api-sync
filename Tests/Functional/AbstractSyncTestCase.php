<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional;

use MaikSchneider\TcaApi\Loader\ApiDefinitionLoader;
use MaikSchneider\TcaApi\Registry\ApiRegistry;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Loads tca_api_sync with both roles and the sync_test fixture extension, which
 * defines source resources and a target configuration for pages and content.
 */
abstract class AbstractSyncTestCase extends FunctionalTestCase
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

    protected function setUp(): void
    {
        parent::setUp();

        // The registry keeps its definitions in a static property, which outlives
        // the instance of a test class that loads other extensions.
        $this->get(ApiRegistry::class)->reset();
        $this->get(ApiDefinitionLoader::class)->load();
    }
}
