<?php

declare(strict_types=1);

defined('TYPO3') or die();

// Inline children whose parent field exists only in SQL, like nested content elements of many extensions
$GLOBALS['TCA']['tt_content']['columns']['tx_synctest_children'] = [
    'label' => 'Children',
    'config' => [
        'type' => 'inline',
        'foreign_table' => 'tt_content',
        'foreign_field' => 'tx_synctest_parent',
        'foreign_sortby' => 'sorting',
    ],
];
$GLOBALS['TCA']['tt_content']['types']['text']['showitem'] .= ',tx_synctest_children';
