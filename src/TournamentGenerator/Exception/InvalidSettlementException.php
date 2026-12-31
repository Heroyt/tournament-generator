<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

/**
 * A tie can't be settled like this.
 */
final class InvalidSettlementException extends InvalidArgumentException implements TournamentException {}
