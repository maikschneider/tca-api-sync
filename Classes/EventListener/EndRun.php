<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use Cobweb\ExternalImport\Event\ReportEvent;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * external_import reports at the end of every run, also after an abort.
 */
#[AsEventListener('tca-api-sync/end-run')]
final class EndRun
{
    public function __invoke(ReportEvent $event): void
    {
        $importer = $event->getImporter();
        $sync = $importer->getExternalConfiguration()->getGeneralConfiguration()[SyncConfiguration::GROUP] ?? null;
        if ($sync === null) {
            return;
        }
        if ($importer->isProcessAborted()) {
            SyncContext::markAborted((string)$sync['sourceId'], (int)$importer->getExternalConfiguration()->getGeneralConfigurationProperty('priority'));
        }
        SyncContext::stop();
    }
}
