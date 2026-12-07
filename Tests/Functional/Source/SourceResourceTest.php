<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Tests\Functional\Source;

use MaikSchneider\TcaApiSync\Source\SourceResource;
use MaikSchneider\TcaApiSync\Tests\Functional\AbstractSourceTestCase;
use PHPUnit\Framework\Attributes\Test;

final class SourceResourceTest extends AbstractSourceTestCase
{
    #[Test]
    public function pagesBelowTheRootComeWithSyncMetaInUidOrder(): void
    {
        $response = $this->list('/_api/sync-pages?filters[root]=1');

        self::assertSame(200, $response->getStatusCode());
        $members = $this->json($response)['hydra:member'];
        self::assertSame([2, 3, 4, 5], array_column($members, 'uid'));
        self::assertSame(
            ['uid' => 3, 'pid' => 2, 'sorting' => 256, 'lang' => 0, 'l10nParent' => 0, 'fileRefCount' => []],
            $members[1]['_sync'],
        );
        self::assertSame(['lang' => 1, 'l10nParent' => 2], array_intersect_key($members[3]['_sync'], ['lang' => 0, 'l10nParent' => 0]));
        self::assertSame('Kapitel 1', $members[3]['title']);
    }

    #[Test]
    public function recordsOnTheRootAndBelowCarryExtraMeta(): void
    {
        $members = $this->json($this->list('/_api/sync-content?filters[root]=1'))['hydra:member'];

        self::assertSame([1, 2, 3, 4, 5], array_column($members, 'uid'));
        self::assertSame(1, $members[0]['_sync']['pid']);
        self::assertSame(2, $members[2]['_sync']['parent']);
        self::assertSame(128, $members[2]['_sync']['sorting']);
        self::assertSame(0, $members[1]['_sync']['parent']);
    }

    #[Test]
    public function aSecondRootServesOnlyItsOwnTree(): void
    {
        self::assertSame([11], array_column($this->json($this->list('/_api/sync-pages?filters[root]=10'))['hydra:member'], 'uid'));
        self::assertSame([6], array_column($this->json($this->list('/_api/sync-content?filters[root]=10'))['hydra:member'], 'uid'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidRoots(): iterable
    {
        yield 'no root' => ['/_api/sync-pages'];
        yield 'page that is no site root' => ['/_api/sync-pages?filters[root]=20'];
        yield 'site root of another doktype' => ['/_api/sync-pages?filters[root]=30'];
        yield 'missing page' => ['/_api/sync-content?filters[root]=999'];
        yield 'no number' => ['/_api/sync-content?filters[root]=abc'];
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRoots')]
    public function anythingButAServedRootIsABadRequest(string $path): void
    {
        self::assertSame(400, $this->list($path)->getStatusCode());
    }

    #[Test]
    public function generalOptionsCannotEnableMoreThanTheList(): void
    {
        $definition = SourceResource::define('pages', 'sync-pages', ['title'], general: ['operations' => ['list', 'show'], 'enabledSetting' => 'sync.enabled']);

        self::assertSame(['list'], $definition['general']['operations']);
        self::assertSame('sync.enabled', $definition['general']['enabledSetting']);
    }

    #[Test]
    public function anApiKeyIsRequired(): void
    {
        self::assertContains($this->list('/_api/sync-pages?filters[root]=1', 'invalid')->getStatusCode(), [401, 403]);
    }
}
