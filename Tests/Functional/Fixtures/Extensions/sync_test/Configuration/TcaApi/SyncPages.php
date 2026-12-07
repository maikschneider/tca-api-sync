<?php

declare(strict_types=1);

use MaikSchneider\TcaApiSync\Filter\InPageTreeFilter;
use MaikSchneider\TcaApiSync\Source\SourceResource;

return SourceResource::define(
    table: 'pages',
    resourceName: 'sync-pages',
    columns: ['title', 'nav_title', 'doktype', 'abstract'],
    filters: [
        'root' => [InPageTreeFilter::class, ['mode' => 'pages', 'rootDoktype' => 1, 'default' => 0]],
    ],
);
