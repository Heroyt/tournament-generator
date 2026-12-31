<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The PHP code of the readme, run as it says: the first block is a program, the others are added to its end. A text
 * block after a PHP block is what that one prints.
 *
 * @internal
 */
#[CoversNothing]
final class ReadmeTest extends TestCase
{
    public function testTheCodeOfTheReadmeRunsAndPrintsWhatItShows() : void {
        $readme = (string) file_get_contents(__DIR__ . '/../readme.md');
        preg_match_all('/^```(php|text)\n(.*?)^```$/ms', $readme, $matches, PREG_SET_ORDER);

        $code = $shown = [];
        foreach ($matches as [, $language, $content]) {
            if ('php' === $language) {
                $code[] = $content;
                $shown[] = '';
            } else {
                self::assertNotSame([], $code, 'The readme shows output before any code.');
                $shown[count($shown) - 1] .= $content;
            }
        }
        self::assertStringStartsWith('<?php', $code[0] ?? '');

        // A null byte between the blocks tells apart what each of them prints
        self::assertSame($shown, explode("\0", self::runScript(implode('echo "\0";' . "\n", $code))));
    }

    /**
     * Runs the script in a PHP of its own, from the root of the package.
     *
     * @return string what it printed, it mustn't fail nor raise a warning or a deprecation
     */
    private static function runScript(string $script) : string {
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($process);

        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        self::assertSame('', $errors);
        self::assertSame(0, proc_close($process), $output);

        return $output;
    }
}
