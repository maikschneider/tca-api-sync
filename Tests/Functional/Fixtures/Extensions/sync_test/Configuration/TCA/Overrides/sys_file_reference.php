<?php

declare(strict_types=1);

defined('TYPO3') or die();

// An extension field on file references, like focus points of image extensions
$GLOBALS['TCA']['sys_file_reference']['columns']['tx_synctest_focus'] = [
    'label' => 'Focus',
    'config' => ['type' => 'passthrough'],
];
