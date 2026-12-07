<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Unit\Target;

use Cobweb\ExternalImport\Step\ReadDataStep;
use Cobweb\ExternalImport\Step\StoreDataStep;
use Cobweb\ExternalImport\Step\TransformDataStep;
use MaikSchneider\TcaApiSync\Step\FinalizeStep;
use MaikSchneider\TcaApiSync\Step\PrepareReferencesStep;
use MaikSchneider\TcaApiSync\Step\RequireAdminStep;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use MaikSchneider\TcaApiSync\Target\TcaApiPaginator;
use MaikSchneider\TcaApiSync\Transformation\OriginTransformation;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class SyncConfigurationTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TCA']['tx_demo'] = [
            'ctrl' => ['languageField' => 'sys_language_uid', 'transOrigPointerField' => 'l10n_parent'],
            'columns' => [
                'title' => ['config' => ['type' => 'input']],
                'slug' => ['config' => ['type' => 'slug']],
            ],
        ];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TCA']);
        parent::tearDown();
    }

    #[Test]
    public function applyWritesTheExternalImportConfiguration(): void
    {
        SyncConfiguration::create('demo-source', 'tx_demo')
            ->endpoint(urlEnv: 'DEMO_URL', path: '/_api/demo', apiKeyEnv: 'DEMO_KEY')
            ->anchor(sourceRootSetting: 'demo.sourceRoot', doktype: 701)
            ->priority(300)
            ->columns(['title'])
            ->constant('hidden', 0)
            ->apply();

        $tca = $GLOBALS['TCA']['tx_demo'];
        self::assertSame([
            'connector' => 'json',
            'parameters' => [
                'uri' => '/_api/demo',
                'paginator' => TcaApiPaginator::class,
                'queryParameters' => ['itemsPerPage' => 200],
            ],
            'data' => 'array',
            'arrayPath' => 'hydra:member',
            'referenceUid' => 'tx_tcaapisync_origin',
            'whereClause' => "tx_tcaapisync_origin LIKE 'demo-source:%'",
            'minimumRecords' => 1,
            'priority' => 300,
            'groups' => ['tca_api_sync', 'tca_api_sync:demo-source'],
            'description' => 'Synchronises tx_demo from TCA API source "demo-source"',
            'customSteps' => [
                ['class' => RequireAdminStep::class, 'position' => 'before:' . ReadDataStep::class],
                ['class' => PrepareReferencesStep::class, 'position' => 'before:' . TransformDataStep::class],
                [
                    'class' => FinalizeStep::class,
                    'position' => 'after:' . StoreDataStep::class,
                    'parameters' => ['sourceId' => 'demo-source', 'parentFields' => [], 'linkColumns' => []],
                ],
            ],
            'tca_api_sync' => [
                'sourceId' => 'demo-source',
                'urlEnv' => 'DEMO_URL',
                'apiKeyEnv' => 'DEMO_KEY',
                'sourceRootSetting' => 'demo.sourceRoot',
                'anchorDoktype' => 701,
            ],
            'updateSlugs' => true,
        ], $tca['external']['general']['demo-source']);
        self::assertSame(['_sync' => ['field' => '_sync']], $tca['external']['additionalFields']['demo-source']);

        $toOrigin = static fn (string $table): array => ['userFunction' => [
            'class' => OriginTransformation::class,
            'method' => 'toOrigin',
            'parameters' => ['sourceId' => 'demo-source', 'table' => $table],
        ]];
        $external = array_map(static fn (array $column): array => $column['external']['demo-source'] ?? [], $tca['columns']);
        self::assertSame([
            'title' => ['field' => 'title'],
            'slug' => [],
            'tx_tcaapisync_origin' => ['arrayPath' => '_sync/uid', 'transformations' => [10 => $toOrigin('tx_demo')]],
            'pid' => ['arrayPath' => '_sync/pid', 'transformations' => [
                10 => $toOrigin('pages'),
                20 => ['mapping' => ['table' => 'pages', 'referenceField' => 'tx_tcaapisync_origin', 'default' => 0]],
            ]],
            'sys_language_uid' => ['arrayPath' => '_sync/lang'],
            'l10n_parent' => ['arrayPath' => '_sync/l10nParent', 'transformations' => [
                10 => $toOrigin('tx_demo'),
                20 => ['mapping' => ['table' => 'tx_demo', 'referenceField' => 'tx_tcaapisync_origin', 'default' => 0]],
            ]],
            'hidden' => ['value' => 0],
        ], $external);
        self::assertSame(['type' => 'passthrough'], $tca['columns']['tx_tcaapisync_origin']['config']);
    }

    #[Test]
    public function aSourceIdWithCharactersThatNeedEscapingInLikeIsRejected(): void
    {
        $this->expectExceptionCode(1796663001);
        SyncConfiguration::create('demo_source', 'tx_demo');
    }
}
