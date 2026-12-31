<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use InvalidArgumentException;

final class UnknownGroupException extends InvalidArgumentException implements TournamentException {}
