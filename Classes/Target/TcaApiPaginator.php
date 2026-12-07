<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\Target;

use Cobweb\SvconnectorJson\Paginator\AbstractPaginator;

/**
 * Pages through a TCA API (Hydra) collection and keeps every query parameter.
 *
 * svconnector_json's own "hydra" paginator replaces the whole queryParameters
 * array with the page number (AbstractPaginator::mergePagingParameter() merges
 * non-recursively), so from page 2 on filters and itemsPerPage are lost and
 * records go missing without an error. This paginator only replaces `page`.
 */
final class TcaApiPaginator extends AbstractPaginator
{
    public function getNextPage(): int
    {
        $next = $this->data['hydra:view']['hydra:next'] ?? null;
        if (!\is_string($next) || $next === '') {
            return $this->startPage;
        }
        parse_str((string)parse_url($next, PHP_URL_QUERY), $query);
        $page = (int)($query[$this->pagingParameter] ?? $this->startPage);

        $parameters = $this->connector->getParameters();
        $parameters['queryParameters'][$this->pagingParameter] = $page;
        $this->connector->setParameters($parameters);

        return $page;
    }

    /**
     * @param list<array<string, mixed>> $finalData
     * @return array<string, mixed>
     */
    public function aggregate(array $finalData): array
    {
        $members = [];
        foreach ($finalData as $page) {
            $members = [...$members, ...($page['hydra:member'] ?? [])];
        }
        $aggregated = $finalData[0] ?? [];
        $aggregated['hydra:member'] = $members;

        return $aggregated;
    }
}
