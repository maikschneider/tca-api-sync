<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Source;

use MaikSchneider\TcaApi\Configuration\ColumnDefinition;
use MaikSchneider\TcaApi\Serializer\FileProcessing\FileProcessorInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Resource\FileReference;

/**
 * Serializes a file reference with the original file, so a target can download
 * the file itself and recreate the reference with its own properties (crop,
 * overridden title, extension fields like focus points).
 *
 * Throws instead of returning partial data: TCA API then drops the file, and
 * the target detects the gap through the file reference count in `_sync`.
 */
final class OriginalFileProcessor implements FileProcessorInterface
{
    private const RELATION_COLUMNS = ['uid_local', 'uid_foreign', 'tablenames', 'fieldname', 'sorting_foreign'];

    /**
     * @return array<string, mixed>
     */
    public function process(FileReference $fileReference, ColumnDefinition $columnConfig): array
    {
        $file = $fileReference->getOriginalFile();
        if (!$file->getStorage()->isPublic()) {
            throw new \RuntimeException(sprintf('File %d lies in a non-public storage and cannot be synchronised.', $file->getUid()), 1796662001);
        }
        $metadata = $file->getMetaData()->get();

        return [
            'uid' => $file->getUid(),
            'url' => $this->absoluteUrl((string)$file->getPublicUrl()),
            'sha1' => $file->getSha1(),
            'name' => $file->getName(),
            'mimeType' => $file->getMimeType(),
            'size' => $file->getSize(),
            'refUid' => $fileReference->getUid(),
            'sorting' => (int)$fileReference->getReferenceProperty('sorting_foreign'),
            'metadata' => [
                'title' => $metadata['title'] ?? null,
                'description' => $metadata['description'] ?? null,
                'alternative' => $metadata['alternative'] ?? null,
            ],
            'reference' => $this->referenceProperties($fileReference),
        ];
    }

    /**
     * The stored reference values: null in title, description or alternative
     * means "use the file's metadata" and must stay null.
     *
     * @return array<string, mixed>
     */
    private function referenceProperties(FileReference $fileReference): array
    {
        $ctrl = $GLOBALS['TCA']['sys_file_reference']['ctrl'] ?? [];
        $excluded = [
            ...self::RELATION_COLUMNS,
            ...array_values($ctrl['enablecolumns'] ?? []),
            $ctrl['languageField'] ?? '',
            $ctrl['transOrigPointerField'] ?? '',
            $ctrl['transOrigDiffSourceField'] ?? '',
        ];
        $columns = array_diff(array_keys($GLOBALS['TCA']['sys_file_reference']['columns'] ?? []), $excluded);

        return array_intersect_key($fileReference->getReferenceProperties(), array_flip($columns));
    }

    private function absoluteUrl(string $publicUrl): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $publicUrl) === 1) {
            return $publicUrl;
        }
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        $normalizedParams = $request instanceof ServerRequestInterface ? $request->getAttribute('normalizedParams') : null;
        if (!$normalizedParams instanceof NormalizedParams) {
            throw new \RuntimeException('An absolute file URL needs the current request.', 1796662002);
        }
        if (str_starts_with($publicUrl, '//')) {
            return ($normalizedParams->isHttps() ? 'https:' : 'http:') . $publicUrl;
        }

        return rtrim($normalizedParams->getSiteUrl(), '/') . '/' . ltrim($publicUrl, '/');
    }
}
