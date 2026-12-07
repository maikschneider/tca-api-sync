<?php

declare(strict_types=1);

use MaikSchneider\TcaApiSync\Target\OriginColumn;

defined('TYPO3') or die();

OriginColumn::addToTca('pages');
OriginColumn::addToTca('tt_content');
