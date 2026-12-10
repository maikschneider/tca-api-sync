<?php

declare(strict_types=1);

use MaikSchneider\TcaApiSync\Step\ImportFilesStep;

defined('TYPO3') or die();

$GLOBALS['TCA']['sys_file_reference']['columns'][ImportFilesStep::SOURCE_UID] = [
    'config' => ['type' => 'passthrough'],
];
