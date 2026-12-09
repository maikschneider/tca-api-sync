..  _target:

======
Target
======

..  _target-configuration:

Configuration
=============

Describe each synchronised table with :php:`SyncConfiguration` in a TCA
override. It writes the external_import configuration and adds the origin
column. Pages must run before the records on them, so give them the lower
priority.

..  code-block:: php
    :caption: EXT:my_manual/Configuration/TCA/Overrides/zz_sync.php

    use MaikSchneider\TcaApiSync\Target\SyncConfiguration;

    SyncConfiguration::create(sourceId: 'manual', table: 'pages')
        ->endpoint(urlEnv: 'MANUAL_SYNC_URL', path: '/_api/sync-pages', apiKeyEnv: 'MANUAL_SYNC_KEY')
        ->anchor(sourceRootSetting: 'manual.sync.sourceRoot', doktype: 1)
        ->priority(100)
        ->columns(['title', 'nav_title', 'doktype'])
        ->apply();

    SyncConfiguration::create(sourceId: 'manual', table: 'tt_content')
        ->endpoint(urlEnv: 'MANUAL_SYNC_URL', path: '/_api/sync-content', apiKeyEnv: 'MANUAL_SYNC_KEY')
        ->anchor(sourceRootSetting: 'manual.sync.sourceRoot', doktype: 1)
        ->priority(200)
        ->columns(['CType', 'colPos', 'header', 'bodytext'])
        ->files('image', '1:/manual/')
        ->links(['bodytext'])
        ->apply();

``endpoint()``
    Names of the environment variables with the base URL of the source site
    and the API key, plus the resource path. The values are read on every run
    and never stored.

``anchor()``
    Name of the site setting with the uid of the source root page. Exactly one
    site may set it; its root page becomes the anchor. ``doktype`` makes the
    run fail on any other kind of root page.

``columns()``, ``constant()``
    Columns copied as they are, and columns set to a fixed value.

``files()``
    A file field and the local folder (combined identifier) for the
    downloaded originals. The files take the title, description and
    alternative text of the source file. Files with the same SHA1 in that
    folder or its subfolders are reused, including locally managed files.
    Byte-identical source files therefore become one local file; each
    metadata field keeps the last non-null source value synchronised.
    Use a dedicated folder to avoid overwriting metadata of local files.
    The folder match follows the database collation: with a case-insensitive
    collation, a sibling folder that differs only in case (``/SYNC/`` next to
    ``/sync/``) counts as part of the folder.
    Each local reference stores the uid of its source reference in
    ``sys_file_reference.tx_tcaapisync_source_uid``, so a field can reference
    the same file more than once, each reference with its own properties.

``links()``
    Columns whose ``t3://`` links are rewritten. Map link handler
    identifiers to tables for ``t3://record`` links.

``parentField()``
    A column that holds the uid of a parent record but is not a TCA relation,
    filled from a value of the ``_sync`` block.

``itemsPerPage()``
    Page size of the API requests.

..  _target-site:

Site and environment
====================

Define the setting in a site set of your extension and set it in the site of
the anchor:

..  code-block:: yaml
    :caption: config/sites/main/settings.yaml

    manual:
      sync:
        sourceRoot: 12

..  code-block:: bash
    :caption: .env

    MANUAL_SYNC_URL=https://source.example.com
    MANUAL_SYNC_KEY=...

TYPO3 does not read ``.env`` files. Load it with a dotenv loader such as
``helhum/dotenv-connector``, or set the variables in the environment of the
CLI and the scheduler.

..  _target-run:

Running
=======

Every configuration belongs to the groups ``tca_api_sync`` and
``tca_api_sync:<sourceId>``. Run one source from the CLI or a scheduler task:

..  code-block:: bash

    vendor/bin/typo3 externalimport:sync --group=tca_api_sync:manual

A synchronisation must run as administrator. The CLI and the scheduler do;
in the backend module other users are refused, because DataHandler would
silently drop their excluded fields.

A run stops before storing anything when the source list is incomplete
(fewer records than ``hydra:totalItems``, missing file references), and for
records other than pages when the last pages run of the same source stopped.

The JSON connectors log every call on level INFO, the API key included. The
extension raises their log level to NOTICE.

..  _target-lock:

Editing in the target
=====================

*   Synchronised records open read-only, with a note on their source.
    DataHandler refuses to change, move or delete them directly. Deleting a
    local page above them still deletes them, see :ref:`known-problems`.
*   Editors can create records next to them and below synchronised pages.
*   Copies and translations made in the target are local records.
