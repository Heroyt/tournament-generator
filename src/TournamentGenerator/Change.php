<?php

declare(strict_types=1);

namespace TournamentGenerator;

/**
 * Something the organiser did by hand to a running tournament, as Tournament::changes() lists it. There's one class for
 * every kind, so that an application can tell them apart with instanceof or match, and each has what an application
 * needs to say it in its own words:
 *
 * CancelledGame, AddedGame, MovedGame, AddedDecidingGame, OrderByHand, PointsAdjustment, LateEntrant, WithdrawnEntrant,
 * ReplacedEntrant, CorrectedResult and PlanChange.
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of the entrants
 *
 * @phpstan-sealed CancelledGame|AddedGame|MovedGame|AddedDecidingGame|OrderByHand|PointsAdjustment|LateEntrant|WithdrawnEntrant|ReplacedEntrant|CorrectedResult|PlanChange
 */
interface Change {}
