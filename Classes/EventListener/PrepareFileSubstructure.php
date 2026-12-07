<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use Cobweb\ExternalImport\Event\SubstructurePreprocessEvent;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * TCA API serializes a file field with maxitems 1 as a single object, while
 * external_import expects a list of substructures.
 */
#[AsEventListener('tca-api-sync/prepare-file-substructure')]
final class PrepareFileSubstructure
{
    public function __invoke(SubstructurePreprocessEvent $event): void
    {
        $substructure = $event->getSubstructure();
        $sync = $event->getImporter()->getExternalConfiguration()->getGeneralConfiguration()[SyncConfiguration::GROUP] ?? null;
        if ($sync !== null && \is_array($substructure) && $substructure !== [] && !array_is_list($substructure)) {
            $event->setSubstructure([$substructure]);
        }
    }
}
