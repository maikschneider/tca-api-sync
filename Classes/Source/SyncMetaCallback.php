<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Source;

use MaikSchneider\TcaApi\Registry\ApiRegistry;
use TYPO3\CMS\Core\Resource\FileRepository;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Builds the `_sync` virtual property: the raw database values a target needs
 * to rebuild tree, order, translations and file references.
 *
 * Extend it and override extraMeta() to add values of columns that are not in
 * the TCA, then pass the subclass to SourceResource::define().
 */
class SyncMetaCallback
{
    /**
     * @param array<string, mixed> $serializedRow
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    public function build(array $serializedRow, array $rawRow): array
    {
        $table = $this->tableOfResourceType((string)($serializedRow['@type'] ?? ''));
        $ctrl = $GLOBALS['TCA'][$table]['ctrl'] ?? [];
        $uid = (int)$rawRow['uid'];

        $meta = [
            'uid' => $uid,
            'pid' => (int)$rawRow['pid'],
            'sorting' => isset($ctrl['sortby']) ? (int)$rawRow[$ctrl['sortby']] : 0,
            'lang' => isset($ctrl['languageField']) ? (int)$rawRow[$ctrl['languageField']] : 0,
            'l10nParent' => isset($ctrl['transOrigPointerField']) ? (int)$rawRow[$ctrl['transOrigPointerField']] : 0,
            'fileRefCount' => $this->fileReferenceCounts($table, $uid, $serializedRow),
        ];

        return $meta + $this->extraMeta($table, $rawRow);
    }

    /**
     * @param array<string, mixed> $rawRow
     * @return array<string, mixed>
     */
    protected function extraMeta(string $table, array $rawRow): array
    {
        return [];
    }

    /**
     * Counts the references of every exposed file column as the serializer reads
     * them. A target compares the count with the files it received, because a
     * failing file processor drops a file without an error.
     *
     * @param array<string, mixed> $serializedRow
     * @return array<string, int>
     */
    private function fileReferenceCounts(string $table, int $uid, array $serializedRow): array
    {
        $fileRepository = GeneralUtility::makeInstance(FileRepository::class);
        $counts = [];
        foreach ($GLOBALS['TCA'][$table]['columns'] ?? [] as $column => $columnConfiguration) {
            if (($columnConfiguration['config']['type'] ?? '') !== 'file' || !\array_key_exists($column, $serializedRow)) {
                continue;
            }
            $counts[$column] = \count($fileRepository->findByRelation($table, $column, $uid));
        }

        return $counts;
    }

    private function tableOfResourceType(string $resourceType): string
    {
        foreach (GeneralUtility::makeInstance(ApiRegistry::class)->getAll() as $definition) {
            if ($definition->resourceType === $resourceType) {
                return $definition->table;
            }
        }

        throw new \UnexpectedValueException(sprintf('No TCA API resource has the type "%s".', $resourceType), 1796659901);
    }
}
