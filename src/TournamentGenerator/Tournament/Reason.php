<?php

declare(strict_types=1);

namespace TournamentGenerator\Tournament;

/**
 * Why the organiser did something by hand: a text that isn't empty and that can be saved as JSON.
 *
 * @internal
 */
final readonly class Reason
{
    /**
     * @param string $of what has the reason, for example "an order by hand"
     *
     * @return null|string what's wrong with the reason, null if nothing
     */
    public static function problem(string $reason, string $of) : ?string {
        return match (true) {
            '' === trim($reason)             => "{$of} needs a reason.",
            1 !== preg_match('//u', $reason) => "the reason of {$of} has to be valid UTF-8 text.",
            default                          => null,
        };
    }
}
