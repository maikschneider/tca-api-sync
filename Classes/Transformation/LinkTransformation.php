<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Transformation;

use Cobweb\ExternalImport\ImporterAwareInterface;
use Cobweb\ExternalImport\ImporterAwareTrait;
use MaikSchneider\TcaApiSync\Context\SyncContext;
use MaikSchneider\TcaApiSync\Step\FinalizeStep;
use MaikSchneider\TcaApiSync\Step\ImportFilesStep;
use MaikSchneider\TcaApiSync\Target\OriginColumn;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;

/**
 * Points t3:// links of a text or link field at the local records:
 *
 * - `t3://page` to the synchronised page (the source root to the anchor),
 *   a `#c<uid>` fragment to the synchronised content element or none,
 * - `t3://record` to the synchronised record of the table its identifier is
 *   mapped to,
 * - `t3://file` and `data-htmlarea-file-uid` to a file imported in this run.
 *
 * A page or record of the imported table that is created in this run keeps
 * its origin key as uid, which FinalizeStep replaces after the store.
 * Links to anything else are removed, their text stays.
 */
#[Autoconfigure(public: true)]
final class LinkTransformation implements ImporterAwareInterface
{
    use ImporterAwareTrait;

    public const PLACEHOLDER_PREFIX = 'tcaapisync-';

    public function __construct(
        private readonly ConnectionPool $connectionPool,
    ) {
    }

    /**
     * @param array<array-key, mixed> $record
     * @param array{sourceId: string, records?: array<string, string>} $parameters
     */
    public function rewriteTypolinks(array $record, string $index, array $parameters): string
    {
        $value = (string)($record[$index] ?? '');
        if (!str_contains($value, 't3://') && !str_contains($value, 'data-htmlarea-file-uid')) {
            return $value;
        }

        $value = (string)preg_replace_callback(
            '#<a\b([^>]*?)\bhref="(t3://[^"]*)"([^>]*)>(.*?)</a>#is',
            function (array $match) use ($parameters): string {
                $link = $this->localLink(html_entity_decode($match[2]), $parameters);

                return $link === null ? $match[4] : '<a' . $match[1] . 'href="' . htmlspecialchars($link) . '"' . $match[3] . '>' . $match[4] . '</a>';
            },
            $value,
        );
        $value = (string)preg_replace_callback(
            '#\sdata-htmlarea-file-uid="(\d+)"#',
            function (array $match) use ($parameters): string {
                $file = ImportFilesStep::localFile($parameters['sourceId'], (int)$match[1]);

                return $file === null ? '' : ' data-htmlarea-file-uid="' . $file . '"';
            },
            $value,
        );

        // A link field holds the typolink itself: "t3://page?uid=1 _blank - title"
        if (str_starts_with($value, 't3://')) {
            $parts = explode(' ', $value, 2);
            $local = $this->localLink($parts[0], $parameters);
            $value = $local === null ? '' : $local . (isset($parts[1]) ? ' ' . $parts[1] : '');
        }

        return $value;
    }

    /**
     * @param array{sourceId: string, records?: array<string, string>} $parameters
     */
    private function localLink(string $link, array $parameters): ?string
    {
        $type = (string)parse_url($link, PHP_URL_HOST);
        parse_str((string)parse_url($link, PHP_URL_QUERY), $query);
        $fragment = parse_url($link, PHP_URL_FRAGMENT);
        $uid = (int)($query['uid'] ?? 0);
        $sourceId = $parameters['sourceId'];

        switch ($type) {
            case 'page':
                $local = $uid === SyncContext::sourceRoot() ? SyncContext::anchor() : $this->localUid($sourceId, 'pages', $uid);
                break;
            case 'record':
                $identifier = $query['identifier'] ?? null;
                $table = \is_string($identifier) ? ($parameters['records'] ?? [])[$identifier] ?? null : null;
                if ($table === null) {
                    return null;
                }
                $local = $this->localUid($sourceId, $table, $uid);
                break;
            case 'file':
                $local = ImportFilesStep::localFile($sourceId, $uid);
                break;
            default:
                return null;
        }
        if ($local === null) {
            return null;
        }
        $query['uid'] = $local;
        if ($type === 'page' && \is_string($fragment) && preg_match('/^c(\d+)$/', $fragment, $content)) {
            $localContent = $this->localUid($sourceId, 'tt_content', (int)$content[1]);
            $fragment = $localContent === null ? null : 'c' . rawurlencode((string)$localContent);
        }

        return 't3://' . $type . '?' . http_build_query($query) . (\is_string($fragment) ? '#' . $fragment : '');
    }

    private function localUid(string $sourceId, string $table, int $uid): int|string|null
    {
        if ($uid <= 0 || !OriginColumn::isDefinedFor($table)) {
            return null;
        }
        // The imported table keeps exactly the records of this run, the others are deleted
        $importedTable = $table === $this->importer->getExternalConfiguration()->getTable();
        if ($importedTable && !isset($this->importer->getCurrentData()->getExtraData()[FinalizeStep::META][$uid])) {
            return null;
        }
        $qb = $this->connectionPool->getQueryBuilderForTable($table);
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction());
        $local = $qb->select('uid')
            ->from($table)
            ->where($qb->expr()->eq(OriginColumn::NAME, $qb->createNamedParameter(OriginColumn::key($sourceId, $table, $uid))))
            ->executeQuery()
            ->fetchOne();
        if ($local !== false) {
            return (int)$local;
        }

        return $importedTable ? self::PLACEHOLDER_PREFIX . OriginColumn::key($sourceId, $table, $uid) : null;
    }
}
