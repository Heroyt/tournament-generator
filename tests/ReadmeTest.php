<?php

declare(strict_types=1);

namespace TournamentGenerator\Tests;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * The PHP code of the readme, taken as it says: the first block is a program, the others are added to its end. A text
 * block after a PHP block is what that one prints.
 *
 * @internal
 */
#[CoversNothing]
final class ReadmeTest extends TestCase
{
    public function testTheCodeOfTheReadmeRunsAndPrintsWhatItShows() : void {
        [$code, $shown] = self::readme();

        // A null byte between the blocks tells apart what each of them prints
        [$exit, $output, $errors] = self::runPhp(
            ['-d', 'error_reporting=-1', '-d', 'display_errors=stderr'],
            implode('echo "\0";' . "\n", $code),
        );

        self::assertSame('', $errors);
        self::assertSame(0, $exit, $output);
        self::assertSame($shown, explode("\0", $output));
    }

    /**
     * An application at the highest level of PHPStan can take the code over as it stands.
     */
    public function testPhpStanHasNothingToSayAboutTheCodeOfTheReadme() : void {
        $script = implode('', self::readme()[0]);
        self::assertStringNotContainsString('@phpstan', $script, 'The readme mustn\'t silence PHPStan.');

        $file = sys_get_temp_dir() . '/readme-' . bin2hex(random_bytes(8)) . '.php';
        file_put_contents($file, $script);

        try {
            [$exit, $output, $errors] = self::runPhp(
                ['vendor/bin/phpstan', 'analyse', '-c', 'phpstan.neon', '--error-format=raw', '--no-progress', $file],
            );
        } finally {
            unlink($file);
        }

        self::assertSame(0, $exit, $output . $errors);
    }

    /**
     * @return array{list<string>,array<string>} the PHP blocks, and what each of them is shown to print
     */
    private static function readme() : array {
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

        return [$code, $shown];
    }

    /**
     * Runs a PHP of its own, from the root of the package.
     *
     * @param list<string> $arguments
     *
     * @return array{int,string,string} its exit code and what it wrote to its output and its errors
     */
    private static function runPhp(array $arguments, string $input = '') : array {
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
        );
        self::assertIsResource($process);

        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
