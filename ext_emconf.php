<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'TCA API Sync',
    'description' => 'Synchronises TYPO3 records exposed by TCA API into other TYPO3 instances with external_import.',
    'category' => 'be',
    'author' => 'Maik Schneider',
    'author_email' => 'schneider.maik@me.com',
    'state' => 'alpha',
    'version' => '0.0.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.0-14.99.99',
            'backend' => '13.4.0-14.99.99',
            'tca_api' => '2.4.0-2.99.99',
            'api_key' => '1.1.0-1.99.99',
            'external_import' => '9.1.0-9.99.99',
            'svconnector_json' => '6.0.0-6.99.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
