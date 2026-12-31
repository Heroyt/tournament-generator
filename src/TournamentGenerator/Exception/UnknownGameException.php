<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

final class UnknownGameException extends InvalidArgumentException implements TournamentException {}
