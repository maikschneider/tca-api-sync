<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Target;

use Cobweb\ExternalImport\Step\ReadDataStep;
use Cobweb\ExternalImport\Step\StoreDataStep;
use Cobweb\ExternalImport\Step\TransformDataStep;
use MaikSchneider\TcaApiSync\EventListener\PrepareFileSubstructure;
use MaikSchneider\TcaApiSync\Step\FinalizeStep;
use MaikSchneider\TcaApiSync\Step\ImportFilesStep;
use MaikSchneider\TcaApiSync\Step\PrepareReferencesStep;
use MaikSchneider\TcaApiSync\Step\RequireAdminStep;
use MaikSchneider\TcaApiSync\Transformation\LinkTransformation;
use MaikSchneider\TcaApiSync\Transformation\OriginTransformation;

/**
 * Writes the external_import configuration that synchronises one table from a
 * TCA API source resource (see SourceResource) into the TCA. Call it in a TCA
 * override file:
 *
 *     SyncConfiguration::create(sourceId: 'manual', table: 'pages')
 *         ->endpoint(urlEnv: 'MANUAL_SYNC_URL', path: '/_api/manual-pages', apiKeyEnv: 'MANUAL_SYNC_KEY')
 *         ->anchor(sourceRootSetting: 'manual.sync.sourceRoot')
 *         ->priority(100)
 *         ->columns(['title', 'nav_title', 'doktype'])
 *         ->apply();
 *
 * pid, language and translation parent are always mapped from the `_sync`
 * block. URL, API key, anchor page and source root are resolved per run and
 * never land in the TCA.
 */
final class SyncConfiguration
{
    public const GROUP = 'tca_api_sync';

    private string $urlEnv = '';

    private string $path = '';

    private string $apiKeyEnv = '';

    private string $sourceRootSetting = '';

    private ?int $anchorDoktype = null;

    private int $priority = 1000;

    private int $itemsPerPage = 200;

    /** @var list<string> */
    private array $columns = [];

    /** @var array<string, mixed> */
    private array $constants = [];

    /** @var array<string, array{folder: string, referenceFields: list<string>}> */
    private array $files = [];

    /** @var list<string> */
    private array $linkColumns = [];

    /** @var array<string, string> */
    private array $recordLinks = [];

    /** @var array<string, string> */
    private array $parentFields = [];

    private function __construct(
        private readonly string $sourceId,
        private readonly string $table,
    ) {
        if (preg_match('/^[a-z0-9-]+$/', $sourceId) !== 1) {
            throw new \InvalidArgumentException(sprintf('The source id "%s" may only contain a-z, 0-9 and "-".', $sourceId), 1796663001);
        }
    }

    public static function create(string $sourceId, string $table): self
    {
        return new self($sourceId, $table);
    }

    /**
     * @param string $urlEnv environment variable with the base URL of the source site
     * @param string $path path of the source resource below that URL
     * @param string $apiKeyEnv environment variable with the API key
     */
    public function endpoint(string $urlEnv, string $path, string $apiKeyEnv): self
    {
        $this->urlEnv = $urlEnv;
        $this->path = $path;
        $this->apiKeyEnv = $apiKeyEnv;

        return $this;
    }

    /**
     * @param string $sourceRootSetting site setting with the uid of the source root page;
     *                                  the one site that sets it receives the records below its root page
     * @param int|null $doktype required doktype of that root page
     */
    public function anchor(string $sourceRootSetting, ?int $doktype = null): self
    {
        $this->sourceRootSetting = $sourceRootSetting;
        $this->anchorDoktype = $doktype;

        return $this;
    }

    /**
     * Configurations run in ascending priority: pages before the records on them.
     */
    public function priority(int $priority): self
    {
        $this->priority = $priority;

        return $this;
    }

    public function itemsPerPage(int $itemsPerPage): self
    {
        $this->itemsPerPage = $itemsPerPage;

        return $this;
    }

    /**
     * @param list<string> $columns columns copied as they are
     */
    public function columns(array $columns): self
    {
        $this->columns = [...$this->columns, ...$columns];

        return $this;
    }

    public function constant(string $column, mixed $value): self
    {
        $this->constants[$column] = $value;

        return $this;
    }

    /**
     * Points a column that exists only in SQL, like the foreign_field of inline
     * children, at the local record of the source uid in `_sync.<metaKey>`.
     * The source provides that value with a SyncMetaCallback subclass.
     */
    public function parentField(string $column, string $metaKey): self
    {
        $this->parentFields[$column] = $metaKey;

        return $this;
    }

    /**
     * Downloads the files of a file column, served by OriginalFileProcessor, into
     * a local folder and recreates the references with their own properties.
     *
     * @param string $folder combined identifier of the local folder, e.g. "1:/synchronised/"
     * @param list<string> $referenceFields sys_file_reference columns taken from the source reference
     */
    public function files(string $column, string $folder, array $referenceFields = ['title', 'description', 'alternative', 'link', 'crop']): self
    {
        $this->files[$column] = ['folder' => $folder, 'referenceFields' => $referenceFields];

        return $this;
    }

    /**
     * Points t3:// links in these columns (rich text or link fields) at the local records.
     *
     * @param list<string> $columns
     * @param array<string, string> $recordLinks link handler identifier => table, for t3://record links
     */
    public function links(array $columns, array $recordLinks = []): self
    {
        $this->linkColumns = [...$this->linkColumns, ...$columns];
        $this->recordLinks = $recordLinks + $this->recordLinks;

        return $this;
    }

    public function apply(): void
    {
        if ($this->urlEnv === '' || $this->sourceRootSetting === '') {
            throw new \InvalidArgumentException(sprintf('Synchronisation "%s" of "%s" needs endpoint() and anchor().', $this->sourceId, $this->table), 1796663002);
        }

        OriginColumn::addToTca($this->table);
        // external_import maps the pid like a column
        $GLOBALS['TCA'][$this->table]['columns']['pid'] ??= ['config' => ['type' => 'passthrough']];
        $GLOBALS['TCA'][$this->table]['external']['general'][$this->sourceId] = $this->generalConfiguration();
        $GLOBALS['TCA'][$this->table]['external']['additionalFields'][$this->sourceId] = [
            '_sync' => ['field' => '_sync'],
        ];
        foreach ($this->columnConfigurations() as $column => $configuration) {
            $GLOBALS['TCA'][$this->table]['columns'][$column]['external'][$this->sourceId] = $configuration;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function generalConfiguration(): array
    {
        $configuration = [
            'connector' => 'json',
            'parameters' => [
                // Completed with the base URL from the environment per run
                'uri' => $this->path,
                'paginator' => TcaApiPaginator::class,
                'queryParameters' => ['itemsPerPage' => $this->itemsPerPage],
            ],
            'data' => 'array',
            'arrayPath' => 'hydra:member',
            'referenceUid' => OriginColumn::NAME,
            'whereClause' => sprintf("%s LIKE '%s:%%'", OriginColumn::NAME, $this->sourceId),
            'minimumRecords' => 1,
            'priority' => $this->priority,
            'groups' => [self::GROUP, self::GROUP . ':' . $this->sourceId],
            'description' => sprintf('Synchronises %s from TCA API source "%s"', $this->table, $this->sourceId),
            'customSteps' => [
                ['class' => RequireAdminStep::class, 'position' => 'before:' . ReadDataStep::class],
                ['class' => PrepareReferencesStep::class, 'position' => 'before:' . TransformDataStep::class],
                [
                    'class' => FinalizeStep::class,
                    'position' => 'after:' . StoreDataStep::class,
                    'parameters' => ['sourceId' => $this->sourceId, 'parentFields' => $this->parentFields, 'linkColumns' => $this->linkColumns],
                ],
            ],
            self::GROUP => [
                'sourceId' => $this->sourceId,
                'urlEnv' => $this->urlEnv,
                'apiKeyEnv' => $this->apiKeyEnv,
                'sourceRootSetting' => $this->sourceRootSetting,
                'anchorDoktype' => $this->anchorDoktype,
            ],
        ];
        if ($this->hasSlugField()) {
            $configuration['updateSlugs'] = true;
        }
        if ($this->files !== []) {
            $configuration['customSteps'][] = [
                'class' => ImportFilesStep::class,
                'position' => 'before:' . TransformDataStep::class,
                'parameters' => ['sourceId' => $this->sourceId, 'folders' => array_map(static fn (array $file): string => $file['folder'], $this->files), 'records' => $this->recordLinks],
            ];
        }

        return $configuration;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function columnConfigurations(): array
    {
        $ctrl = $GLOBALS['TCA'][$this->table]['ctrl'] ?? [];
        $configurations = [
            OriginColumn::NAME => [
                'arrayPath' => '_sync/uid',
                'transformations' => [10 => $this->toOrigin($this->table)],
            ],
            'pid' => [
                'arrayPath' => '_sync/pid',
                'transformations' => [
                    10 => $this->toOrigin('pages'),
                    // The default, the anchor page, is set per run
                    20 => ['mapping' => ['table' => 'pages', 'referenceField' => OriginColumn::NAME, 'default' => 0]],
                ],
            ],
        ];
        if (isset($ctrl['languageField'])) {
            $configurations[$ctrl['languageField']] = ['arrayPath' => '_sync/lang'];
        }
        if (isset($ctrl['transOrigPointerField'])) {
            $configurations[$ctrl['transOrigPointerField']] = [
                'arrayPath' => '_sync/l10nParent',
                'transformations' => [
                    10 => $this->toOrigin($this->table),
                    20 => ['mapping' => ['table' => $this->table, 'referenceField' => OriginColumn::NAME, 'default' => 0]],
                ],
            ];
        }
        foreach ($this->columns as $column) {
            $configurations[$column] = ['field' => $column];
        }
        foreach ($this->constants as $column => $value) {
            $configurations[$column] = ['value' => $value];
        }
        foreach ($this->files as $column => $file) {
            $configurations[$column] = $this->fileColumn($column, $file['referenceFields']);
        }
        foreach ($this->linkColumns as $column) {
            $configurations[$column] ??= ['field' => $column];
            $configurations[$column]['transformations'][10] = [
                'userFunction' => [
                    'class' => LinkTransformation::class,
                    'method' => 'rewriteTypolinks',
                    'parameters' => ['sourceId' => $this->sourceId, 'records' => $this->recordLinks],
                ],
            ];
        }

        return $configurations;
    }

    /**
     * @param list<string> $referenceFields
     * @return array<string, mixed>
     */
    private function fileColumn(string $column, array $referenceFields): array
    {
        $substructure = [
            $column => ['field' => 'url'],
            $column . '_sha1' => ['field' => 'sha1'],
            $column . '_name' => ['field' => 'name'],
            $column . '_uid' => ['field' => 'uid'],
            $column . '_reference' => ['field' => 'refUid'],
            $column . '_sorting' => ['field' => 'sorting'],
        ];
        foreach (ImportFilesStep::METADATA_FIELDS as $field) {
            $substructure[$column . '_meta_' . $field] = ['arrayPath' => 'metadata/' . $field];
        }
        $children = [
            ImportFilesStep::SOURCE_UID => ['field' => $column . '_reference'],
            'uid_local' => ['field' => $column],
            'uid_foreign' => ['field' => '__parent.id__'],
            'tablenames' => ['value' => $this->table],
            'fieldname' => ['value' => $column],
        ];
        $languageField = $GLOBALS['TCA'][$this->table]['ctrl']['languageField'] ?? null;
        if ($languageField !== null) {
            $children['sys_language_uid'] = ['field' => $languageField];
        }
        foreach ($referenceFields as $field) {
            $substructure[$column . '_ref_' . $field] = ['field' => PrepareFileSubstructure::REFERENCE_PREFIX . $field];
            $children[$field] = ['field' => $column . '_ref_' . $field];
        }

        return [
            'field' => $column,
            'substructureFields' => $substructure,
            'children' => [
                'table' => 'sys_file_reference',
                'columns' => $children,
                'sorting' => ['source' => $column . '_sorting', 'target' => 'sorting_foreign'],
                'controlColumnsForUpdate' => ImportFilesStep::SOURCE_UID . ', uid_foreign, tablenames, fieldname',
                'controlColumnsForDelete' => 'uid_foreign, tablenames, fieldname',
            ],
        ];
    }

    /**
     * @return array{userFunction: array{class: class-string, method: string, parameters: array{sourceId: string, table: string}}}
     */
    private function toOrigin(string $table): array
    {
        return [
            'userFunction' => [
                'class' => OriginTransformation::class,
                'method' => 'toOrigin',
                'parameters' => ['sourceId' => $this->sourceId, 'table' => $table],
            ],
        ];
    }

    private function hasSlugField(): bool
    {
        foreach ($GLOBALS['TCA'][$this->table]['columns'] ?? [] as $column) {
            if (($column['config']['type'] ?? '') === 'slug') {
                return true;
            }
        }

        return false;
    }
}
