<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * An entrant who joined a group of a round that had already started, see Tournament::addLateEntrant().
 *
 * @template-covariant TEntrant of Entrant = Entrant
 *
 * @implements Change<TEntrant>
 */
final readonly class LateEntrant implements Change
{
    /**
     * @internal a tournament makes it
     *
     * @param int|string $group   id of the group
     * @param TEntrant   $entrant
     * @param int|string $id      the entrant's id as it was when it joined
     */
    public function __construct(
        public int|string $group,
        public Entrant $entrant,
        private int|string $id,
    ) {}

    /**
     * @internal
     *
     * @return int|string the entrant's id as it was when it joined
     */
    public function id() : int|string {
        return $this->id;
    }

    /**
     * @internal
     */
    public function isOf(int|string $group, int|string $entrant) : bool {
        return $this->group === $group && $this->id === $entrant;
    }
}
