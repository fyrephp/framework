<?php
declare(strict_types=1);

use Fyre\Router\Router;

/** @var Router $router */
$router->discoverRoutes([
    'Tests\Mock\Plugin\Controllers',
]);
