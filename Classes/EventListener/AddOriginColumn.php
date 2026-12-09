<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiSync\EventListener;

use MaikSchneider\TcaApiSync\Target\OriginColumn;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Database\Event\AlterTableDefinitionStatementsEvent;

#[AsEventListener('tca-api-sync/add-origin-column')]
final class AddOriginColumn
{
    public function __invoke(AlterTableDefinitionStatementsEvent $event): void
    {
        foreach (OriginColumn::tables() as $table) {
            $event->addSqlData(sprintf(
                'CREATE TABLE %s (%s varchar(255) DEFAULT \'\' NOT NULL, KEY tcaapisync_origin (%s));',
                $table,
                OriginColumn::NAME,
                OriginColumn::NAME,
            ));
        }
    }
}
