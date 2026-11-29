<?php

declare(strict_types=1);

namespace ParaTest\Tests\Unit\WrapperRunner;

use ParaTest\Tests\TestBase;
use ParaTest\WrapperRunner\WrapperWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\TextUI\Configuration\Configuration;
use Symfony\Component\Console\Output\BufferedOutput;

use function preg_match;
use function str_replace;
use function unserialize;

#[CoversClass(WrapperWorker::class)]
final class WrapperWorkerTest extends TestBase
{
    public function testDisablesTestRunHistoryWithoutDeprecatedOption(): void
    {
        $output  = new BufferedOutput();
        $options = $this->createOptionsFromArgv([
            'path' => __FILE__,
            '--verbose' => true,
        ]);

        new WrapperWorker($output, $options, ['phpunit-wrapper'], 1, $this->tmpDir);

        $command = $output->fetch();
        self::assertStringContainsString('--do-not-record-test-run-history', $command);
        self::assertStringNotContainsString('--do-not-cache-result', $command);
    }

    public function testStopOnFailureThresholdIsForwardedToTheWorker(): void
    {
        $configuration = $this->buildWorkerConfiguration(['--stop-on-failure' => 2]);

        self::assertSame(2, $configuration->stopOnFailureThreshold());
        self::assertFalse($configuration->hasCliArguments());
    }

    public function testOptionValuesAreForwardedUnchangedToTheWorker(): void
    {
        $configuration = $this->buildWorkerConfiguration(['--bootstrap' => '/path/to/boot=strap/bootstrap.php']);

        self::assertSame('/path/to/boot=strap/bootstrap.php', $configuration->bootstrap());
    }

    public function testLeadingSpacesOfOptionValuesAreForwardedToTheWorker(): void
    {
        $configuration = $this->buildWorkerConfiguration(['--bootstrap' => '  bootstrap.php']);

        self::assertSame('  bootstrap.php', $configuration->bootstrap());
    }

    /** @param array<non-empty-string, non-empty-string|int|true> $argv */
    private function buildWorkerConfiguration(array $argv): Configuration
    {
        $output  = new BufferedOutput();
        $options = $this->createOptionsFromArgv(['--verbose' => true] + $argv);

        new WrapperWorker($output, $options, ['phpunit-wrapper'], 1, $this->tmpDir);

        self::assertSame(1, preg_match("/'--phpunit-argv' '((?:[^']|'\\\\'')*)'/", $output->fetch(), $matches));
        $phpunitArgv = unserialize(str_replace("'\\''", "'", $matches[1]), ['allowed_classes' => false]);
        self::assertIsArray($phpunitArgv);

        $arguments = [];
        foreach ($phpunitArgv as $argument) {
            self::assertIsString($argument);
            $arguments[] = $argument;
        }

        return $this->buildPhpunitConfiguration($arguments);
    }
}
