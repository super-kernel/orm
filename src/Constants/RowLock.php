<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Constants;

/**
 * The locks with which an entity query reads its rows.
 *
 * @internal the entity query records its lock with it; it is not part of the API
 */
enum RowLock
{
    /** FOR UPDATE: other transactions can neither change nor lock the rows. */
    case Update;

    /** FOR SHARE: other transactions can read but not change the rows. */
    case Share;
}
