<?php
declare(strict_types=1);

namespace Tests\TestCase\DB;

use Fyre\DB\StatementResultSet;
use Fyre\DB\TypeParser;
use Override;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class StatementResultSetTest extends TestCase
{
    public function testAllUsesCustomReader(): void
    {
        $statement = $this->createStub(PDOStatement::class);
        $statement->method('fetch')->willReturn(['id' => 1], ['id' => 2], false);

        $result = new class ($statement, $this->createStub(TypeParser::class)) extends StatementResultSet
        {
            #[Override]
            protected function read(): mixed
            {
                $row = parent::read();

                return $row === null ? null : ['key' => $row['id']];
            }
        };

        $this->assertArraysAreIdentical(
            [
                ['key' => 1],
                ['key' => 2],
            ],
            $result->all()
        );
    }
}
