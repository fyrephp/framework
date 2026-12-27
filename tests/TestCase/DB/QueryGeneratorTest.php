<?php
declare(strict_types=1);

namespace Tests\TestCase\DB;

use Fyre\DB\Expressions\ConditionExpression;
use Fyre\DB\Expressions\LiteralExpression;
use Fyre\DB\QueryGenerator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class QueryGeneratorTest extends TestCase
{
    public function testCombineConditionsValueCountInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Condition fields and values must contain the same number of elements.');

        QueryGenerator::combineConditions(['id', 'type'], [1]);
    }

    public function testNormalizeConditionsEmpty(): void
    {
        $this->assertNull(
            QueryGenerator::normalizeConditions(['id'], [])
        );
    }

    public function testNormalizeConditionsMixedValues(): void
    {
        $conditions = QueryGenerator::normalizeConditions(['id'], [
            [2],
            ['2'],
            [null],
            [1],
            ['02'],
            [2],
            [true],
            [1.0],
            ['2'],
            [null],
            [true],
        ]);

        $this->assertInstanceOf(
            ConditionExpression::class,
            $conditions
        );

        $this->assertSame(
            'OR',
            $conditions->getConjunction()
        );

        $parts = $conditions->getConditions();

        $this->assertCount(
            2,
            $parts
        );

        $this->assertIsArray(
            $parts[0]
        );

        $this->assertSame(
            'IN',
            $parts[0]['operator']
        );

        $this->assertSame(
            [2, '2', 1, '02', true, 1.0],
            $parts[0]['value']
        );

        $this->assertIsArray(
            $parts[1]
        );

        $this->assertSame(
            'IS',
            $parts[1]['operator']
        );

        $this->assertNull(
            $parts[1]['value']
        );
    }

    public function testNormalizeConditionsRepeatedExpression(): void
    {
        $first = new LiteralExpression('other_id');
        $second = new LiteralExpression('other_id');

        $conditions = QueryGenerator::normalizeConditions(['id'], [
            [$first],
            [$second],
            [$first],
        ]);

        $this->assertInstanceOf(
            ConditionExpression::class,
            $conditions
        );

        $parts = $conditions->getConditions();

        $this->assertIsArray(
            $parts[0]
        );

        $this->assertSame(
            [$first, $second],
            $parts[0]['value']
        );
    }

    public function testNormalizeConditionsRepeatedNull(): void
    {
        $this->assertEquals(
            new ConditionExpression('OR')->isNull('id'),
            QueryGenerator::normalizeConditions(['id'], [[null], [null]])
        );
    }

    public function testNormalizeConditionsRepeatedValue(): void
    {
        $this->assertEquals(
            new ConditionExpression('OR')->eq('id', 1),
            QueryGenerator::normalizeConditions(['id'], [[1], [1]])
        );
    }

    public function testNormalizeConditionsSingleValue(): void
    {
        $this->assertEquals(
            new ConditionExpression()->eq('id', 1),
            QueryGenerator::normalizeConditions(['id'], [[1]])
        );
    }

    public function testNormalizeConditionsValueCountInvalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs('Condition fields and values must contain the same number of elements.');

        QueryGenerator::normalizeConditions(['id'], [
            [1],
            [2, 3],
        ]);
    }
}
