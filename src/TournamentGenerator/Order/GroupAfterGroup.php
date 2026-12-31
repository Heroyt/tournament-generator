<?php

declare(strict_types=1);

namespace TournamentGenerator\Order;

use TournamentGenerator\SavedState;

/**
 * One group plays all its games, then the next one.
 */
final readonly class GroupAfterGroup implements GameOrder
{
    public static function type() : string {
        return 'group-after-group';
    }

    public function toState() : array {
        return [];
    }

    public static function fromState(SavedState $state) : static {
        return new self();
    }

    public function order(array $groups) : array {
        return array_merge(...$groups);
    }
}
