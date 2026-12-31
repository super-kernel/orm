<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Constants;

/**
 * The kinds of relation that an entity property declares, each with the side of the relation that holds the foreign
 * key.
 *
 * @internal the entity mapping classifies relations with it; it is not part of the API
 */
enum RelationKind
{
    /** The declaring entity holds the foreign key, and the property one related entity or null. */
    case BelongsTo;

    /** The related entity holds the foreign key, and the property one related entity or null. */
    case HasOne;

    /** The related entities hold the foreign key, and the property a list of them. */
    case HasMany;
}
