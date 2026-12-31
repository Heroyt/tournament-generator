<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

/**
 * Several rounds are being played, and it isn't said which one is meant.
 */
final class AmbiguousRoundException extends InvalidArgumentException implements TournamentException {}
