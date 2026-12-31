<?php

declare(strict_types=1);

namespace TournamentGenerator\Exception;

use RuntimeException;

final class CannotFinishRoundException extends RuntimeException implements TournamentException {}
