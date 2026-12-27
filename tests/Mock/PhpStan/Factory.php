<?php
declare(strict_types=1);

namespace Tests\Mock\PhpStan;

use Fyre\ORM\Entity;
use Fyre\ORM\Factory;
use Tests\Mock\Entities\Post;
use Tests\Mock\Factories\PostsFactory;

use function PHPStan\Testing\assertType;

function factory(PostsFactory $posts): void
{
    assertType('Fyre\ORM\Model<Tests\Mock\Entities\Post>', $posts->getModel());

    assertType(Post::class, $posts->make());
    assertType(Post::class, $posts->published()->create());

    assertType('array<Tests\Mock\Entities\Post>', $posts->state(['title' => 'Example'])->makeMany(2));
    assertType('array<Tests\Mock\Entities\Post>', $posts->createMany(2));
}

function factoryFallback(Factory $factory): void
{
    assertType(Entity::class, $factory->make());
    assertType('array<Fyre\ORM\Entity>', $factory->createMany(2));
}
