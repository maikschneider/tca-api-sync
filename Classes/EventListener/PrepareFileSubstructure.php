<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use Cobweb\ExternalImport\Event\SubstructurePreprocessEvent;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use TYPO3\CMS\Core\Attribute\AsEventListener;

/**
 * Prepares the file references of a record for external_import:
 *
 * - TCA API serializes a file field with maxitems 1 as a single object,
 *   external_import expects a list.
 * - external_import skips a value an `arrayPath` finds as null, so a reference
 *   property that goes back to null (use the file's metadata) would keep its
 *   old override. The reference properties are lifted to the top level, where
 *   a `field` mapping keeps null.
 */
#[AsEventListener('tca-api-sync/prepare-file-substructure')]
final class PrepareFileSubstructure
{
    public const REFERENCE_PREFIX = 'reference_';

    public function __invoke(SubstructurePreprocessEvent $event): void
    {
        $substructure = $event->getSubstructure();
        $sync = $event->getImporter()->getExternalConfiguration()->getGeneralConfiguration()[SyncConfiguration::GROUP] ?? null;
        if ($sync === null || !\is_array($substructure) || $substructure === []) {
            return;
        }
        if (!array_is_list($substructure)) {
            $substructure = [$substructure];
        }
        foreach ($substructure as $index => $file) {
            foreach (\is_array($file['reference'] ?? null) ? $file['reference'] : [] as $property => $value) {
                $substructure[$index][self::REFERENCE_PREFIX . $property] = $value;
            }
        }
        $event->setSubstructure($substructure);
    }
}
