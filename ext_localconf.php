<?php

defined('TYPO3') or die();

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass']['tca_api_sync_clear_origin']
    = \MaikSchneider\TcaApiSync\Hooks\ClearOriginOnCopy::class;

// The connectors log every call parameter on level INFO, the API key header included
foreach (['Svconnector', 'SvconnectorJson'] as $connectorNamespace) {
    $GLOBALS['TYPO3_CONF_VARS']['LOG']['Cobweb'][$connectorNamespace]['writerConfiguration'] = [
        \Psr\Log\LogLevel::NOTICE => [\TYPO3\CMS\Core\Log\Writer\FileWriter::class => []],
    ];
}
