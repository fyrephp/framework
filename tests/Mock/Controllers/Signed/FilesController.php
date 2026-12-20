<?php
declare(strict_types=1);

namespace Tests\Mock\Controllers\Signed;

use Fyre\Router\Attributes\Get;
use Fyre\Router\Attributes\Route;

#[Route(as: 'files', signed: 900)]
class FilesController
{
    #[Get('files/{id}')]
    public function download(string $id): string
    {
        return $id;
    }

    #[Get('files', signed: false)]
    public function index(): string
    {
        return 'Files';
    }
}
