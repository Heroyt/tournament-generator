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
 * PHPStan knows that these are all of them: a match over what changes() gives needs no default arm and knows the class
 * of your entrants in every arm. A method of your own that takes one change has to call its type AnyChange<Team>, not
 * Change<Team>, or PHPStan reports the match as incomplete. Import it on your class with "@phpstan-import-type AnyChange
 * from \TournamentGenerator\Change".
 *
 * @template-covariant TEntrant of Entrant = Entrant the class of the entrants
 *
 * @phpstan-type AnyChange<TOf of Entrant = Entrant> CancelledGame<TOf>|AddedGame<TOf>|MovedGame<TOf>|AddedDecidingGame<TOf>|OrderByHand<TOf>|PointsAdjustment<TOf>|LateEntrant<TOf>|WithdrawnEntrant<TOf>|ReplacedEntrant<TOf>|CorrectedResult<TOf>|PlanChange
 *
 * @phpstan-sealed CancelledGame|AddedGame|MovedGame|AddedDecidingGame|OrderByHand|PointsAdjustment|LateEntrant|WithdrawnEntrant|ReplacedEntrant|CorrectedResult|PlanChange
 */
interface Change {}
