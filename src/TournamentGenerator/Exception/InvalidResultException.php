<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

final class InvalidResultException extends InvalidArgumentException implements TournamentException {}
