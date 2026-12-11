<?php

declare(strict_types=1);

namespace Tkotosz\GraphQLFederation\Tests;

use PHPUnit\Framework\TestCase;

use function Safe\exec;
use function Safe\file_get_contents;
use function Safe\file_put_contents;
use function Safe\preg_match;
use function Safe\tempnam;
use function Safe\unlink;

/** The README's usage example runs and prints what the README says it prints. */
final class ReadmeTest extends TestCase
{
    public function testTheUsageExamplePrintsWhatTheReadmeShows(): void
    {
        $readme = file_get_contents(__DIR__ . '/../README.md');
        if (preg_match('/## Usage\s+```php\n(.*?)```\s+```text\n(.*?)```/s', $readme, $blocks) !== 1) {
            self::fail('The README has no usage example followed by its output.');
        }
        self::assertArrayHasKey(2, $blocks); // Safe's preg_match() doesn't tell PHPStan the groups

        $script = tempnam(sys_get_temp_dir(), 'readme');
        file_put_contents($script, str_replace(
            "require 'vendor/autoload.php';",
            'require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';',
            $blocks[1],
        ));
        try {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $output, $status);
        } finally {
            unlink($script);
        }

        self::assertIsArray($output);
        self::assertContainsOnlyString($output);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame($blocks[2], implode("\n", $output) . "\n");
    }
}
