<?php

declare(strict_types=1);

use MaikSchneider\TcaApiSync\Target\SyncConfiguration;

defined('TYPO3') or die();

SyncConfiguration::create(sourceId: 'test', table: 'pages')
    ->endpoint(urlEnv: 'SYNC_TEST_URL', path: '/_api/sync-pages', apiKeyEnv: 'SYNC_TEST_KEY')
    ->anchor(sourceRootSetting: 'syncTest.sourceRoot', doktype: 1)
    ->priority(100)
    ->itemsPerPage(2)
    ->columns(['title', 'nav_title', 'doktype'])
    ->links(['abstract'])
    ->constant('hidden', 0)
    ->apply();

SyncConfiguration::create(sourceId: 'test', table: 'tt_content')
    ->endpoint(urlEnv: 'SYNC_TEST_URL', path: '/_api/sync-content', apiKeyEnv: 'SYNC_TEST_KEY')
    ->anchor(sourceRootSetting: 'syncTest.sourceRoot', doktype: 1)
    ->priority(200)
    ->itemsPerPage(2)
    ->columns(['CType', 'colPos', 'header', 'bodytext'])
    ->files('image', '1:/synchronised/', ['title', 'description', 'alternative', 'link', 'crop', 'tx_synctest_focus'])
    ->links(['bodytext', 'header_link'], ['synctest' => 'tt_content', 'tt_content' => 'tt_content'])
    ->parentField('tx_synctest_parent', 'parent')
    ->apply();
