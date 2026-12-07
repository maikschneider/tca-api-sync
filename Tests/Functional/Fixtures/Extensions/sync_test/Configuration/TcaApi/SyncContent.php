<?php

declare(strict_types=1);

use MaikSchneider\SyncTest\ContentMetaCallback;
use MaikSchneider\TcaApiSync\Filter\InPageTreeFilter;
use MaikSchneider\TcaApiSync\Source\OriginalFileProcessor;
use MaikSchneider\TcaApiSync\Source\SourceResource;

return SourceResource::define(
    table: 'tt_content',
    resourceName: 'sync-content',
    columns: ['CType', 'colPos', 'header', 'bodytext', 'image' => ['processor' => OriginalFileProcessor::class]],
    filters: [
        'root' => [InPageTreeFilter::class, ['mode' => 'records', 'rootDoktype' => 1, 'default' => 0]],
    ],
    metaCallback: ContentMetaCallback::class,
);
