<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Attribute;

use Attribute;
use SuperKernel\Orm\Contract\ColumnTypeInterface;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;

use function str_contains;

/** Maps an entity property to a column of its table. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    /**
     * @param string|null                            $name The column name; null uses the property name
     * @param class-string<ColumnTypeInterface>|null $type The class that converts the column's values, which the
     *                                                     container creates; null uses the conversion of the
     *                                                     property's type
     *
     * @throws InvalidEntityArgumentException When a given name is empty or contains a NUL byte
     */
    public function __construct(public ?string $name = null, public ?string $type = null)
    {
        if (null !== $name && ('' === $name || str_contains($name, "\0"))) {
            throw new InvalidEntityArgumentException(
                'Column name must be non-empty and contain no NUL bytes when provided.',
            );
        }
    }
}
