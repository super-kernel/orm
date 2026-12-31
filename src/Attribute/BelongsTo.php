<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Attribute;

use Attribute;
use SuperKernel\Orm\Exception\InvalidEntityArgumentException;

/**
 * Relates an entity to the one entity that its foreign key names, such as a post to its author: the property is typed
 * with the related class, nullable, and stays uninitialized until a load asks for it.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class BelongsTo
{
    /**
     * @param class-string $target     The related entity class
     * @param string       $foreignKey A column property of this entity that holds the related entity's key
     * @param string|null  $ownerKey   The related entity's column property that the foreign key holds; null for its id
     *
     * @throws InvalidEntityArgumentException When the target or the foreign key, or a given owner key, is empty
     */
    public function __construct(public string $target, public string $foreignKey, public ?string $ownerKey = null)
    {
        if ('' === $target || '' === $foreignKey || '' === $ownerKey) {
            throw new InvalidEntityArgumentException(
                'A relation must name its target class and its foreign key, and a given owner key must not be empty.',
            );
        }
    }
}
