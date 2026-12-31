<?php

declare(strict_types=1);

namespace SuperKernel\Orm\Relation;

/**
 * Merges trees of relations to load, keyed by property name at each level.
 *
 * @internal
 */
final class EagerRelations
{
    /**
     * A relation in both trees keeps the constraint of the second tree, when it has one, and the relations below it in
     * either tree.
     *
     * @param array<string, EagerRelation> $tree
     * @param array<string, EagerRelation> $other
     *
     * @return array<string, EagerRelation>
     */
    public static function merge(array $tree, array $other): array
    {
        foreach ($other as $property => $relation) {
            $existing = $tree[$property] ?? null;
            $tree[$property] = null === $existing ? $relation : new EagerRelation(
                $existing->relation,
                $relation->constraint ?? $existing->constraint,
                self::merge($existing->children, $relation->children),
            );
        }

        return $tree;
    }
}
