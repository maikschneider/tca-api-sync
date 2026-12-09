..  _source:

======
Source
======

..  _source-resources:

Resources
=========

Define one list resource per synchronised table with
:php:`SourceResource::define()`. It returns a TCA API resource definition that
lists every language as stored, pages in a stable order, is never cached and
can only be read with an API key.

..  code-block:: php
    :caption: EXT:my_manual/Configuration/TcaApi/SyncPages.php

    use MaikSchneider\TcaApiSync\Filter\InPageTreeFilter;
    use MaikSchneider\TcaApiSync\Source\SourceResource;

    return SourceResource::define(
        table: 'pages',
        resourceName: 'sync-pages',
        columns: ['title', 'nav_title', 'doktype'],
        filters: [
            'root' => [InPageTreeFilter::class, ['mode' => 'pages', 'rootDoktype' => 1]],
        ],
    );

..  code-block:: php
    :caption: EXT:my_manual/Configuration/TcaApi/SyncContent.php

    use MaikSchneider\TcaApiSync\Filter\InPageTreeFilter;
    use MaikSchneider\TcaApiSync\Source\OriginalFileProcessor;
    use MaikSchneider\TcaApiSync\Source\SourceResource;

    return SourceResource::define(
        table: 'tt_content',
        resourceName: 'sync-content',
        columns: [
            'CType', 'colPos', 'header', 'bodytext',
            'image' => ['processor' => OriginalFileProcessor::class],
        ],
        filters: [
            'root' => [InPageTreeFilter::class, ['mode' => 'records', 'rootDoktype' => 1]],
        ],
    );

``InPageTreeFilter``
    Limits the list to the tree below the root page the target passes as
    ``filters[root]``. Mode ``pages`` returns the pages below the root,
    ``records`` the records on the root and below it. The root must be a site
    root; ``rootDoktype`` additionally restricts its doktype. A request
    without a root is a bad request. Hidden pages
    belong to the tree, the resource decides which records are visible.

``OriginalFileProcessor``
    Serves file references with the original file URL, its SHA1 and the
    reference fields, instead of processed images.

``RawValueProcessor``
    Serves the stored value. ``SourceResource`` sets it for link fields, so
    the target receives the typolink instead of a URL of the source site.

``_sync``
    Every record gets this virtual property. For values of columns that are
    not in the TCA, extend :php:`SyncMetaCallback`, override
    :php:`extraMeta()` and pass the class as ``metaCallback``.

..  _source-api-key:

API key
=======

Create a service key without a user and hand its secret to the target:

..  code-block:: bash

    vendor/bin/typo3 apikey:create --title="Manual sync" --site=main

Optionally restrict it with ``--allowed-ip`` and ``--expires``.
