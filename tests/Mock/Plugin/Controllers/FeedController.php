<?php
declare(strict_types=1);

namespace Tests\Mock\Plugin\Controllers;

use Fyre\Router\Attributes\Get;
use Tests\Mock\Plugin\Feed;

class FeedController
{
    #[Get('feed', as: 'feed')]
    public function index(Feed $feed): string
    {
        return $feed->render();
    }
}
