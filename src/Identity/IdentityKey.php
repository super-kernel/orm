<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use BackedEnum;
use DateTimeInterface;

use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * Turns an id, as a criterion compares it, into the key of the entity in an identity map.
 *
 * @internal
 */
final class IdentityKey
{
    /** @return string|null The key, or null for an id that no key represents */
    public static function of(mixed $id): ?string
    {
        if ($id instanceof BackedEnum) {
            $id = $id->value;
        }

        return match (true) {
            is_int($id)                      => 'i:' . $id,
            is_string($id)                   => 's:' . $id,
            is_float($id)                    => 'f:' . $id,
            is_bool($id)                     => $id ? 'b:1' : 'b:0',
            $id instanceof DateTimeInterface => 'd:' . $id->format('U.u'),
            default                          => null,
        };
    }
}
