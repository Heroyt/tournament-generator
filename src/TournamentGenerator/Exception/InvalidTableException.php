<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

final class InvalidTableException extends InvalidArgumentException implements TournamentException {}
