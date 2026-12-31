<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Attribute;

use Attribute;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;

use function str_contains;

/** Maps an entity class to a table, read through the default configuration item or the named one. */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Table
{
    /**
     * @param string|null $connection The name of the MySQL configuration item; null selects the default
     *
     * @throws InvalidEntityArgumentException When the name, or a given connection, is empty or contains a NUL byte
     */
    public function __construct(public string $name, public ?string $connection = null)
    {
        if ('' === $name || str_contains($name, "\0")) {
            throw new InvalidEntityArgumentException('Table name must be non-empty and contain no NUL bytes.');
        }

        if (null !== $connection && ('' === $connection || str_contains($connection, "\0"))) {
            throw new InvalidEntityArgumentException(
                'Table connection must be non-empty and contain no NUL bytes when provided.',
            );
        }
    }
}
