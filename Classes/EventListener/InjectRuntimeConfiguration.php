<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use Cobweb\ExternalImport\Domain\Model\Configuration;
use Cobweb\ExternalImport\Event\ChangeConfigurationBeforeRunEvent;
use Cobweb\ExternalImport\Event\ProcessConnectorParametersEvent;
use Cobweb\ExternalImport\Exception\CriticalFailureException;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Target\SyncConfiguration;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Resolves what a synchronisation must not keep in the TCA cache: the target
 * site and its root page (the anchor), the source root, the URL and the API key.
 */
final readonly class InjectRuntimeConfiguration
{
    public function __construct(
        private SiteFinder $siteFinder,
        private ConnectionPool $connectionPool,
    ) {
    }

    #[AsEventListener('tca-api-sync/start-run')]
    public function startRun(ChangeConfigurationBeforeRunEvent $event): void
    {
        $configuration = $event->getConfiguration();
        $sync = $this->syncConfiguration($configuration);
        if ($sync === null) {
            return;
        }

        try {
            [$anchor, $sourceRoot] = $this->anchorAndSourceRoot($sync);
            // external_import drops the message of an exception thrown while it processes the connector parameters
            $this->environment($sync['urlEnv']);
            $this->environment($sync['apiKeyEnv']);
        } catch (CriticalFailureException $e) {
            SyncContext::finish($sync['sourceId'], $configuration->getTable(), true);
            throw $e;
        }
        $configuration->setStoragePid($anchor);
        $columns = $configuration->getRawColumnsConfiguration();
        $columns['pid']['transformations'][20]['mapping']['default'] = $anchor;
        $event->setColumnsConfiguration($columns);

        SyncContext::start($sync['sourceId'], $anchor, $sourceRoot);
    }

    #[AsEventListener('tca-api-sync/connector-parameters')]
    public function connectorParameters(ProcessConnectorParametersEvent $event): void
    {
        $sync = $this->syncConfiguration($event->getExternalConfiguration());
        // The external_import backend module processes the parameters to display them
        if ($sync === null || !SyncContext::isActive()) {
            return;
        }

        $parameters = $event->getParameters();
        $parameters['uri'] = rtrim($this->environment($sync['urlEnv']), '/') . '/' . ltrim((string)$parameters['uri'], '/');
        $parameters['queryParameters']['filters']['root'] = SyncContext::sourceRoot();
        $parameters['requestOptions']['headers']['X-API-Key'] = $this->environment($sync['apiKeyEnv']);
        $event->setParameters($parameters);
    }

    /**
     * @return array{sourceId: string, urlEnv: string, apiKeyEnv: string, sourceRootSetting: string, anchorDoktype: ?int}|null
     */
    private function syncConfiguration(Configuration $configuration): ?array
    {
        return $configuration->getGeneralConfiguration()[SyncConfiguration::GROUP] ?? null;
    }

    /**
     * @param array{sourceId: string, sourceRootSetting: string, anchorDoktype: ?int} $sync
     * @return array{int, int}
     */
    private function anchorAndSourceRoot(array $sync): array
    {
        $candidates = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $sourceRoot = (int)$site->getSettings()->get($sync['sourceRootSetting'], 0);
            if ($sourceRoot > 0) {
                $candidates[] = [$site->getRootPageId(), $sourceRoot];
            }
        }
        if (\count($candidates) !== 1) {
            throw new CriticalFailureException(sprintf(
                'Synchronisation "%s" needs exactly one site with the setting "%s", found %d.',
                $sync['sourceId'],
                $sync['sourceRootSetting'],
                \count($candidates),
            ), 1796663101);
        }

        $anchor = $candidates[0][0];
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $page = $qb->select('doktype')
            ->from('pages')
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($anchor, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();
        if ($page === false || ($sync['anchorDoktype'] !== null && (int)$page['doktype'] !== $sync['anchorDoktype'])) {
            throw new CriticalFailureException(sprintf('The root page %d of the target site is missing or not of doktype %d.', $anchor, (int)$sync['anchorDoktype']), 1796663102);
        }

        return $candidates[0];
    }

    private function environment(string $name): string
    {
        $value = getenv($name);
        if (!\is_string($value) || $value === '') {
            throw new CriticalFailureException(sprintf(
                'The environment variable "%s" is not set. PHP-FPM drops the environment unless clear_env is off.',
                $name,
            ), 1796663103);
        }

        return $value;
    }
}
