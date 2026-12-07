<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Filter;

use Doctrine\DBAL\ArrayParameterType;
use MaikSchneider\TcaApi\Filter\FilterContext;
use MaikSchneider\TcaApi\Filter\FilterInterface;
use MaikSchneider\TcaApi\Filter\FilterValueException;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Database\Query\Restriction\WorkspaceRestriction;

/**
 * Limits a collection to the page tree below a site root page given as filter
 * value. Mode `pages` returns the pages below the root (without the root),
 * mode `records` the records on the root and every page below it.
 *
 * Hidden pages count as part of the tree: the resource itself decides which
 * records are visible. The optional `rootDoktype` restricts the root to pages
 * of one type, so a client cannot read other trees of the instance.
 */
final readonly class InPageTreeFilter implements FilterInterface
{
    public function __construct(
        private ConnectionPool $connectionPool,
    ) {
    }

    public function apply(QueryBuilder $qb, FilterContext $context): void
    {
        $root = $this->validatedRoot($context);
        $pages = $this->pagesBelow($root);

        if ($context->option('mode', 'records') === 'pages') {
            $column = 't.uid';
            $uids = $pages;
        } else {
            $column = 't.pid';
            $uids = [$root, ...$pages];
        }

        if ($uids === []) {
            $qb->andWhere('1 = 0');

            return;
        }
        $qb->andWhere($qb->expr()->in($column, $qb->createNamedParameter($uids, ArrayParameterType::INTEGER)));
    }

    private function validatedRoot(FilterContext $context): int
    {
        $value = $context->value;
        $root = \is_string($value) && ctype_digit($value) ? (int)$value : (\is_int($value) ? $value : 0);
        if ($root <= 0) {
            throw new FilterValueException(sprintf('Filter "%s" needs the uid of a root page.', $context->column), 1796660101);
        }

        $qb = $this->queryBuilder();
        $page = $qb->select('doktype', 'is_siteroot')
            ->from('pages')
            ->where($qb->expr()->eq('uid', $qb->createNamedParameter($root, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();
        $doktype = $context->option('rootDoktype');
        if ($page === false || !$page['is_siteroot'] || ($doktype !== null && (int)$page['doktype'] !== (int)$doktype)) {
            throw new FilterValueException(sprintf('Page %d is not a root page this resource serves.', $root), 1796660102);
        }

        return $root;
    }

    /**
     * Every page row below the root in every language: a page translation shares
     * the pid of its default-language page.
     *
     * @return list<int>
     */
    private function pagesBelow(int $root): array
    {
        $pages = [];
        $parents = [$root];
        while ($parents !== []) {
            $qb = $this->queryBuilder();
            $children = $qb->select('uid')
                ->from('pages')
                ->where($qb->expr()->in('pid', $qb->createNamedParameter($parents, ArrayParameterType::INTEGER)))
                ->executeQuery()
                ->fetchFirstColumn();
            $parents = array_values(array_diff(array_map(intval(...), $children), $pages, [$root]));
            $pages = [...$pages, ...$parents];
        }

        return $pages;
    }

    private function queryBuilder(): QueryBuilder
    {
        $qb = $this->connectionPool->getQueryBuilderForTable('pages');
        $qb->getRestrictions()->removeAll()->add(new DeletedRestriction())->add(new WorkspaceRestriction());

        return $qb;
    }
}
