<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

/**
 * A saved state that can't be loaded, or a tournament that can't be saved.
 */
final class InvalidStateException extends InvalidArgumentException implements TournamentException {}
