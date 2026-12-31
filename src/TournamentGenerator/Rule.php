<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * A rule that's saved with its tournament. The saved state holds its type name, never the name of its class.
 */
interface Rule
{
    /**
     * A short name that no other rule class has. Saved states keep it, so it mustn't change.
     */
    public static function type() : string;

    /**
     * The settings of the rule, from which fromState() makes it again: whole numbers, texts, booleans, null, and
     * lists and maps of these. Rules among them are saved like this one, a group by its id. The key "type" is taken.
     *
     * @return array<string,mixed>
     */
    public function toState() : array;

    /**
     * The rule as it was saved. The state can be changed by anybody, so read it with the typed methods, and throw
     * if a value is impossible. A key that the returned rule doesn't save is refused.
     */
    public static function fromState(SavedState $state) : static;
}
