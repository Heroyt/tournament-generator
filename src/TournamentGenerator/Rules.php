<?php

declare(strict_types=1);

namespace TournamentGenerator;

use TournamentGenerator\Exception\InvalidStateException;
use TournamentGenerator\Order\GroupAfterGroup;
use TournamentGenerator\Order\TakingTurns;
use TournamentGenerator\Pairing\GamesPerEntrant;
use TournamentGenerator\Pairing\RoundRobin;
use TournamentGenerator\Progression\Best;
use TournamentGenerator\Progression\BestAcross;
use TournamentGenerator\Progression\Matching;
use TournamentGenerator\Progression\Rest;
use TournamentGenerator\Ranking\DirectEncounter;
use TournamentGenerator\Ranking\DrawingByLot;
use TournamentGenerator\Ranking\GotFurther;
use TournamentGenerator\Ranking\PointsPerGame;
use TournamentGenerator\Ranking\ScorePerGame;
use TournamentGenerator\Ranking\TotalPoints;
use TournamentGenerator\Ranking\TotalScore;
use TournamentGenerator\Ranking\Wins;

/**
 * The rule classes by their type names, and the way rules become plain data.
 *
 * @internal
 */
final readonly class Rules
{
    /** Every rule class of the library */
    private const array BUILT_IN = [
        RoundRobin::class,
        GamesPerEntrant::class,
        TakingTurns::class,
        GroupAfterGroup::class,
        Best::class,
        BestAcross::class,
        Matching::class,
        Rest::class,
        TotalPoints::class,
        PointsPerGame::class,
        TotalScore::class,
        ScorePerGame::class,
        Wins::class,
        DirectEncounter::class,
        DrawingByLot::class,
        GotFurther::class,
    ];

    /** @var array<class-string<Rule>> by type name */
    private array $classes;

    /**
     * @param array<class-string<Rule>> $own the rule classes of the application
     */
    public function __construct(array $own = []) {
        $classes = [];
        foreach ([...self::BUILT_IN, ...$own] as $class) {
            $classes = self::add($classes, $class);
        }
        $this->classes = $classes;
    }

    /**
     * @return bool whether it's a rule of the library, so what it does is known
     */
    public static function isBuiltIn(Rule $rule) : bool {
        return in_array($rule::class, self::BUILT_IN, true);
    }

    /**
     * @return null|class-string<Rule>
     */
    public function class(string $type) : ?string {
        return $this->classes[$type] ?? null;
    }

    /**
     * Turns every rule in the state into its type name and data, and refuses whatever wouldn't come back from JSON
     * as it is.
     *
     * @param array<string,mixed> $state
     *
     * @return array<string,mixed>
     */
    public function plain(array $state) : array {
        $classes = $this->classes;
        foreach ($state as $key => $value) {
            $state[$key] = self::write($value, $key, $classes);
        }

        return $state;
    }

    /**
     * @param array<class-string<Rule>> $classes all that were seen so far, no two of them may share a type name
     */
    private static function write(mixed $value, string $path, array &$classes) : mixed {
        if ($value instanceof Rule) {
            $classes = self::add($classes, $value::class);
            $data = $value->toState();
            if (array_key_exists('type', $data)) {
                throw new InvalidStateException("{$path}: the key 'type' is taken by the type name of the rule.");
            }
            $value = ['type' => $value::type()] + $data;
        }
        if (is_array($value)) {
            $isList = array_is_list($value);
            foreach ($value as $key => $item) {
                if (!$isList && !is_string($key)) {
                    throw new InvalidStateException("{$path}: a map can't have the number {$key} as a key.");
                }
                $value[$key] = self::write($item, "{$path}.{$key}", $classes);
            }

            return $value;
        }

        if (is_string($value) && 1 !== preg_match('//u', $value)) {
            throw new InvalidStateException("{$path}: a saved state can't hold text that isn't valid UTF-8.");
        }

        return null === $value || is_int($value) || is_string($value) || is_bool($value)
            ? $value
            : throw new InvalidStateException(sprintf("%s: a saved state can't hold %s.", $path, get_debug_type($value)));
    }

    /**
     * @param array<class-string<Rule>> $classes by type name
     * @param class-string<Rule>        $class
     *
     * @return array<class-string<Rule>>
     */
    private static function add(array $classes, string $class) : array {
        $type = $class::type();
        $other = $classes[$type] ?? $class;
        if ($other !== $class) {
            throw new InvalidStateException(
                sprintf('The rule classes %s and %s have the same type name %s.', $other, $class, var_export($type, true))
            );
        }
        $classes[$type] = $class;

        return $classes;
    }
}
