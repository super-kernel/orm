<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Tests\Fixture\Type;

use InvalidArgumentException;
use SuperKernel\Orm\ColumnContext;
use SuperKernel\Orm\Contract\ColumnTypeInterface;

use function is_int;
use function sprintf;

/** Stores Money as its cents in an integer column. */
final class MoneyType implements ColumnTypeInterface
{
    /** @var list<string> The columns whose values it converted, with the zone it received */
    public array $contexts = [];

    public function toProperty(mixed $value, ColumnContext $context): Money
    {
        $this->contexts[] = $context->property->getName() . ' ' . $context->column . ' '
            . $context->timeZone->getName();

        return new Money((int) $value);
    }

    public function toDatabase(mixed $value, ColumnContext $context): int
    {
        return $value instanceof Money ? $value->cents : throw new InvalidArgumentException('No Money was given.');
    }

    /** @throws InvalidArgumentException When the value is neither Money nor cents */
    public function toCriterion(mixed $value, ColumnContext $context): int
    {
        return match (true) {
            $value instanceof Money => $value->cents,
            is_int($value)          => $value,
            default                 => throw new InvalidArgumentException(sprintf(
                'The criterion for %s must be Money or cents.',
                $context->column,
            )),
        };
    }
}
