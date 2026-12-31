<?php

declare(strict_types=1);

$EM_CONF[$_EXTKEY] = [
    'title' => 'HTML Text Importer',
    'description' => 'Import structured local HTML into native TYPO3 text content elements.',
    'category' => 'be',
    'author' => 'Marco Schmidt',
    'state' => 'alpha',
    'version' => '0.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '12.4.0-14.3.99',
            'php' => '8.2.0-8.5.99',
            'fluid_styled_content' => '12.4.0-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
