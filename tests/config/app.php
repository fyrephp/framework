<?php
declare(strict_types=1);

use Fyre\Cache\Handlers\Null\NullCacher;
use Fyre\DB\Handlers\Sqlite\SqliteConnection;
use Fyre\Log\Handlers\FileLogger;
use Fyre\Mail\Handlers\SendmailMailer;
use Fyre\Storage\Handlers\LocalStorage;
use Tests\Mock\Http\Session\Handlers\MockSessionHandler;

return [
    'App' => [
        'baseUri' => 'https://test.com/',
        'value' => 'Test',
    ],
    'Cache' => [
        'default' => [
            'className' => NullCacher::class,
        ],
        'null' => [
            'className' => NullCacher::class,
        ],
    ],
    'Csrf' => [
        'salt' => 'l2wyQow3eTwQeTWcfZnlgU8FnbiWljpGjQvNP2pL',
    ],
    'Database' => [
        'default' => [
            'className' => SqliteConnection::class,
        ],
        'other' => [
            'className' => SqliteConnection::class,
        ],
    ],
    'Error' => [
        'log' => false,
    ],
    'Log' => [
        'default' => [
            'className' => FileLogger::class,
        ],
        'other' => [
            'className' => FileLogger::class,
        ],
    ],
    'Mail' => [
        'default' => [
            'className' => SendmailMailer::class,
        ],
        'other' => [
            'className' => SendmailMailer::class,
        ],
    ],
    'Session' => [
        'className' => MockSessionHandler::class,
    ],
    'Storage' => [
        'default' => [
            'className' => LocalStorage::class,
            'path' => 'tmp/storage',
        ],
        'other' => [
            'className' => LocalStorage::class,
            'path' => 'tmp/uploads',
        ],
    ],
];
