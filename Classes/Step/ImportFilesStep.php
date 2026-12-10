<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Step;

use Cobweb\ExternalImport\Exception\CriticalFailureException;
use Cobweb\ExternalImport\Step\AbstractStep;
use MaikSchneider\TcaApiSync\Transformation\LinkTransformation;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Resource\Enum\DuplicationBehavior;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Resource\StorageRepository;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs before the transformation: downloads the original file of every
 * synchronised file reference into a local folder and replaces the URL with
 * the local sys_file uid. A file with the same SHA1 in that folder is reused.
 * The file takes the title, description and alternative text of the source
 * file, which references inherit.
 *
 * Every failure aborts the run, because a missing file would remove the
 * reference. This is a step and not a transformation: external_import
 * swallows a CriticalFailureException thrown by a user function
 * (TransformDataStep::applyUserFunction()) and stores what it has.
 */
#[Autoconfigure(public: true, shared: false)]
final class ImportFilesStep extends AbstractStep
{
    /**
     * File references inherit these from the file wherever their own value is null.
     */
    public const METADATA_FIELDS = ['title', 'description', 'alternative'];

    /**
     * Reference properties the source has as null: external_import does not
     * pass null to child records, FinalizeStep clears them.
     */
    public const NULL_REFERENCE_FIELDS = 'tca_api_sync_null_reference_fields';

    /**
     * Column with the uid of the source reference on a synchronised file
     * reference. A field can reference the same file more than once.
     */
    public const SOURCE_UID = 'tx_tcaapisync_source_uid';

    /** @var array<string, int> "<source id>:<source file uid>" => local file uid, for links to files */
    private static array $importedFiles = [];

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly StorageRepository $storageRepository,
        private readonly ConnectionPool $connectionPool,
        private readonly ResourceFactory $resourceFactory,
        private readonly LinkTransformation $linkTransformation,
    ) {
    }

    public function run(): void
    {
        if ($this->importer->isPreview()) {
            return;
        }
        $sourceId = (string)$this->getParameter('sourceId');
        /** @var array<string, string> $folders file column => combined folder identifier */
        $folders = $this->getParameter('folders') ?? [];
        $records = $this->getData()->getRecords();
        $nullReferenceFields = [];
        $this->linkTransformation->setImporter($this->importer);
        $linkParameters = ['sourceId' => $sourceId, 'records' => $this->getParameter('records') ?? []];

        try {
            foreach ($records as $index => $record) {
                foreach ($folders as $column => $folder) {
                    $url = $record[$column] ?? null;
                    if (!\is_string($url) || $url === '') {
                        continue;
                    }
                    $uid = $this->import($folder, $url, (string)($record[$column . '_name'] ?? ''), (string)($record[$column . '_sha1'] ?? ''));
                    $this->updateMetadata($uid, $record, $column);
                    $records[$index][$column] = $uid;
                    self::$importedFiles[$sourceId . ':' . (int)($record[$column . '_uid'] ?? 0)] = $uid;
                    foreach ($record as $key => $value) {
                        if ($value === null && str_starts_with((string)$key, $column . '_ref_')) {
                            $nullReferenceFields[(int)($record['_sync']['uid'] ?? 0)][$column][(int)($record[$column . '_reference'] ?? 0)][] = substr((string)$key, \strlen($column . '_ref_'));
                        }
                    }
                }
            }
        } catch (CriticalFailureException $e) {
            $this->importer->addMessage($e->getMessage(), ContextualFeedbackSeverity::ERROR);
            $this->abortFlag = true;

            return;
        }

        // Links may point at any file of this run, so all of them are imported first
        foreach ($records as $index => $record) {
            foreach (array_keys($folders) as $column) {
                if (\is_int($record[$column] ?? null) && \is_string($record[$column . '_ref_link'] ?? null)) {
                    $records[$index][$column . '_ref_link'] = $this->linkTransformation->rewriteTypolinks($record, $column . '_ref_link', $linkParameters);
                }
            }
        }

        $this->getData()->setRecords($records);
        $this->getData()->addExtraData(self::NULL_REFERENCE_FIELDS, $nullReferenceFields);
    }

    /**
     * The local uid of a source file imported in this process, if any.
     */
    public static function localFile(string $sourceId, int $sourceFileUid): ?int
    {
        return self::$importedFiles[$sourceId . ':' . $sourceFileUid] ?? null;
    }

    /**
     * @param array<array-key, mixed> $record
     */
    private function updateMetadata(int $fileUid, array $record, string $column): void
    {
        $values = [];
        foreach (self::METADATA_FIELDS as $field) {
            $value = $record[$column . '_meta_' . $field] ?? null;
            if (\is_string($value)) {
                $values[$field] = $value;
            }
        }
        $metadata = $this->resourceFactory->getFileObject($fileUid)->getMetaData();
        if (array_diff_assoc($values, array_map(strval(...), array_intersect_key($metadata->get(), $values))) === []) {
            return;
        }
        try {
            $metadata->add($values)->save();
        } catch (\Throwable $e) {
            throw new CriticalFailureException(sprintf('The metadata of file %d could not be saved: %s', $fileUid, $e->getMessage()), 1796665004, $e);
        }
    }

    private function import(string $folderIdentifier, string $url, string $name, string $sha1): int
    {
        try {
            $folder = $this->folder($folderIdentifier);

            return $this->existingFile($folder, $sha1)
                ?? $this->download($folder, $url, $name !== '' ? $name : basename((string)parse_url($url, PHP_URL_PATH)), $sha1);
        } catch (CriticalFailureException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CriticalFailureException(sprintf('File %s could not be imported: %s', $url, $e->getMessage()), 1796665001, $e);
        }
    }

    private function folder(string $combinedIdentifier): Folder
    {
        [$storageUid, $path] = GeneralUtility::trimExplode(':', $combinedIdentifier, false, 2);
        $storage = $this->storageRepository->findByUid((int)$storageUid)
            ?? throw new CriticalFailureException(sprintf('The file storage of folder "%s" does not exist.', $combinedIdentifier), 1796665003);

        return $storage->hasFolder($path) ? $storage->getFolder($path) : $storage->createFolder($path);
    }

    private function existingFile(Folder $folder, string $sha1): ?int
    {
        if ($sha1 === '') {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable('sys_file');
        $uid = $qb->select('uid')
            ->from('sys_file')
            ->where(
                $qb->expr()->eq('storage', $qb->createNamedParameter($folder->getStorage()->getUid(), Connection::PARAM_INT)),
                $qb->expr()->eq('sha1', $qb->createNamedParameter($sha1)),
                $qb->expr()->like('identifier', $qb->createNamedParameter($qb->escapeLikeWildcards($folder->getIdentifier()) . '%')),
                $qb->expr()->eq('missing', 0),
            )
            ->setMaxResults(1)
            ->executeQuery()
            ->fetchOne();

        return $uid === false ? null : (int)$uid;
    }

    private function download(Folder $folder, string $url, string $name, string $sha1): int
    {
        $content = (string)$this->requestFactory->request($url)->getBody();
        if ($sha1 !== '' && sha1($content) !== $sha1) {
            throw new CriticalFailureException(sprintf('File %s does not match its SHA1 checksum.', $url), 1796665002);
        }
        $temporaryFile = GeneralUtility::tempnam('tca_api_sync_');
        GeneralUtility::writeFile($temporaryFile, $content);
        try {
            return $folder->addFile($temporaryFile, $name, DuplicationBehavior::RENAME)->getUid();
        } finally {
            if (is_file($temporaryFile) && str_starts_with($temporaryFile, Environment::getVarPath())) {
                unlink($temporaryFile);
            }
        }
    }
}
