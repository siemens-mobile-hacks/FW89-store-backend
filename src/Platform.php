<?php

declare(strict_types=1);

namespace Store;

final class Platform
{
    public const MODELS = [
        'sgold2-240x320' => ['e71', 'el71'],
        'sgold2-132x176' => ['s75', 's68', 'c81'],
        'sgold' => [
            's66',
            's65',
            'sp65',
            'cx65',
            'cx70',
            'm65',
            'c65',
            'c6v',
            'c72',
            'sl65',
            'c75',
            'me75',
            'cf75',
            'cx75',
            'm75',
            'sk65',
        ],
    ];
    public const SCREENS = ['128x160', '130x130', '132x176', '240x320'];
}
