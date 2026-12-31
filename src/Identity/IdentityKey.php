<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Identity;

use BackedEnum;
use DateTimeInterface;

use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function strlen;

/**
 * Turns an id or another key, as a criterion compares it, into the key of the entity in an identity map or of a row
 * that a relation joins.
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

    /**
     * A key of one value is that value's key, and a key of several values joins their keys, each after its length, so
     * that no two lists of values share a key.
     *
     * @param list<mixed> $values The values of a key, at least one, in the order of its columns
     *
     * @return string|null The key, or null when a value is one that no key represents
     */
    public static function ofTuple(array $values): ?string
    {
        $keys = [];

        foreach ($values as $value) {
            $key = self::of($value);

            if (null === $key) {
                return null;
            }

            $keys[] = $key;
        }

        if (1 === count($keys)) {
            return $keys[0];
        }

        $tuple = 't:';

        foreach ($keys as $key) {
            $tuple .= strlen($key) . ':' . $key;
        }

        return $tuple;
    }
}
