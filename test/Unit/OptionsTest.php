<?php

declare(strict_types=1);

namespace ParaTest\Tests\Unit;

use InvalidArgumentException;
use ParaTest\Options;
use ParaTest\Tests\TestBase;
use ParaTest\WrapperRunner\ShardDistribution;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\TextUI\Configuration\Configuration;
use SebastianBergmann\Environment\Console;

use function mt_rand;
use function sprintf;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/** @internal */
#[CoversClass(Options::class)]
final class OptionsTest extends TestBase
{
    private Options $options;
    /** @var array<non-empty-string, non-empty-string|list<non-empty-string>>  */
    private array $unfiltered;

    public function setUpTest(): void
    {
        $this->unfiltered = [
            '--processes' => '5',
            '--group' => ['group1'],
            '--exclude-group' => ['group2'],
            '--bootstrap' => '/path/to/bootstrap',
            'path' => '/path/to/tests',
        ];

        $this->options = $this->createOptionsFromArgv($this->unfiltered);
    }

    public function testFilteredOptionsShouldContainExtraneousOptions(): void
    {
        self::assertEquals(['group1'], $this->options->phpunitOptions['group']);
        self::assertEquals('/path/to/bootstrap', $this->options->phpunitOptions['bootstrap']);
    }

    public function testAutoProcessesMode(): void
    {
        $options = $this->createOptionsFromArgv(['--processes' => 'auto']);

        self::assertEquals(Options::getNumberOfCPUCores(), $options->processes);
    }

    public function testAutoProcessesModeWithMaxProcesses(): void
    {
        $options = $this->createOptionsFromArgv(['--processes' => 'auto', '--max-processes' => '0']);

        self::assertSame(0, $options->processes);
    }

    public function testPassthru(): void
    {
        $argv = ['--passthru-php' => "'-d' 'zend_extension=xdebug.so'"];

        $options = $this->createOptionsFromArgv($argv);

        $expectedPassthruPhp = ['-d', 'zend_extension=xdebug.so'];

        self::assertSame($expectedPassthruPhp, $options->passthruPhp);
    }

    public function testDefaultOptions(): void
    {
        $options = $this->createOptionsFromArgv([], __DIR__);

        self::assertSame(__DIR__, $options->cwd);
        self::assertNotEmpty($options->phpunitOptions);
        self::assertSame(0, $options->maxBatchSize);
        self::assertFalse($options->noTestTokens);
        self::assertSame(['-d', 'zend.assertions=1'], $options->passthruPhp);
        self::assertStringContainsString('phpunit', $options->phpunit);
        self::assertSame(PROCESSES_FOR_TESTS, $options->processes);
        self::assertSame('WrapperRunner', $options->runner);
        self::assertSame($this->tmpDir, $options->tmpDir);
        self::assertFalse($options->verbose);
    }

    public function testRetryAndRepeatAreForwardedToWorkersOnlyWhenGiven(): void
    {
        self::assertArrayNotHasKey('retry', $this->options->phpunitOptions);
        self::assertArrayNotHasKey('repeat', $this->options->phpunitOptions);

        $options = $this->createOptionsFromArgv(['--retry' => '3']);
        self::assertSame('3', $options->phpunitOptions['retry']);
        self::assertSame(3, $options->configuration->retry());

        $options = $this->createOptionsFromArgv(['--repeat' => '2']);
        self::assertSame('2', $options->phpunitOptions['repeat']);
        self::assertSame(2, $options->configuration->repeat());
    }

    public function testRandomSeedIsForwardedToWorkers(): void
    {
        $options = $this->createOptionsFromArgv(['--random-seed' => '42']);

        self::assertTrue($options->configuration->seedRandomNumberGenerators());
        self::assertSame(42, $options->configuration->randomSeed());
        self::assertSame('42', $options->phpunitOptions['random-seed']);
    }

    public function testDeprecatedRandomOrderSeedIsForwardedToWorkersAsRandomSeed(): void
    {
        $options = $this->createOptionsFromArgv([
            '--order-by' => 'random',
            '--random-order-seed' => '42',
        ]);

        self::assertTrue($options->configuration->seedRandomNumberGenerators());
        self::assertSame(42, $options->configuration->randomSeed());
        self::assertArrayNotHasKey('random-order-seed', $options->phpunitOptions);
        self::assertSame('42', $options->phpunitOptions['random-seed']);
    }

    public function testDeprecatedRandomOrderSeedDoesNotSeedRandomNumberGeneratorsWithoutRandomOrder(): void
    {
        $options = $this->createOptionsFromArgv(['--random-order-seed' => '42']);

        self::assertFalse($options->configuration->seedRandomNumberGenerators());
        self::assertArrayNotHasKey('random-order-seed', $options->phpunitOptions);
        self::assertArrayNotHasKey('random-seed', $options->phpunitOptions);
    }

    public function testRandomSeedPickedByPhpunitIsForwardedToWorkers(): void
    {
        $options = $this->createOptionsFromArgv(['--order-by' => 'random']);

        self::assertTrue($options->configuration->seedRandomNumberGenerators());
        self::assertSame((string) $options->configuration->randomSeed(), $options->phpunitOptions['random-seed']);
    }

    public function testRandomSeedIsNotForwardedToWorkersWhenRandomNumberGeneratorsAreNotSeeded(): void
    {
        self::assertFalse($this->options->configuration->seedRandomNumberGenerators());
        self::assertArrayNotHasKey('random-seed', $this->options->phpunitOptions);
    }

    public function testInvalidRandomSeedIsNotForwardedToWorkers(): void
    {
        $options = $this->createOptionsFromArgv(['--random-seed' => '0']);

        self::assertFalse($options->configuration->seedRandomNumberGenerators());
        self::assertArrayNotHasKey('random-seed', $options->phpunitOptions);
    }

    public function testColorsDefaultsToConfigurationFile(): void
    {
        $options = $this->createOptionsFromArgv([
            '--configuration' => $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH1101' . DIRECTORY_SEPARATOR . 'phpunit.xml'),
        ]);

        self::assertTrue($options->configuration->colors());
    }

    public function testColorsNeverOverridesConfigurationFile(): void
    {
        $options = $this->createOptionsFromArgv([
            '--configuration' => $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH1101' . DIRECTORY_SEPARATOR . 'phpunit.xml'),
            '--colors' => Configuration::COLOR_NEVER,
        ]);

        self::assertFalse($options->configuration->colors());
    }

    public function testColorsAlways(): void
    {
        $options = $this->createOptionsFromArgv(['--colors' => Configuration::COLOR_ALWAYS]);

        self::assertTrue($options->configuration->colors());
    }

    public function testColorsWithoutValueMeansAuto(): void
    {
        $options = $this->createOptionsFromArgv([
            '--configuration' => $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH1101' . DIRECTORY_SEPARATOR . 'phpunit.xml'),
            '--colors' => null,
        ]);

        self::assertSame((new Console())->hasColorSupport(), $options->configuration->colors());
    }

    /** @param non-empty-string $filter */
    #[DataProvider('provideFilterValues')]
    public function testOptionValuesAreForwardedUnchangedToPhpunit(string $filter): void
    {
        $options = $this->createOptionsFromArgv([
            '--bootstrap' => '/path/to/boot=strap/bootstrap.php',
            '--filter' => $filter,
            '--group' => ['a=b', 'c'],
        ]);

        self::assertSame($filter, $options->configuration->filter());
        self::assertSame(['a=b', 'c'], $options->configuration->groups());
        self::assertSame('/path/to/boot=strap/bootstrap.php', $options->configuration->bootstrap());
    }

    /** @return iterable<string, array{non-empty-string}> */
    public static function provideFilterValues(): iterable
    {
        yield 'with equals sign' => ['test_with_data_set_name#key=value'];
        yield 'with several equals signs' => ['a=b=c'];
        yield 'starting with a dash' => ['--not-an-option'];
        yield 'with spaces' => ['with some spaces'];
    }

    public function testLeadingSpacesOfOptionValuesAreForwardedToPhpunit(): void
    {
        $options = $this->createOptionsFromArgv(['--log-junit' => ' report.xml']);

        self::assertSame(' report.xml', $options->configuration->logfileJunit());
    }

    public function testStopOnFailureThresholdIsForwardedToPhpunit(): void
    {
        $options = $this->createOptionsFromArgv(['--stop-on-failure' => 2]);

        self::assertSame(2, $options->configuration->stopOnFailureThreshold());
        self::assertFalse($options->configuration->hasCliArguments());
    }

    public function testWhitespaceOnlyValueDoesNotTakeTheNextOptionAsItsValue(): void
    {
        $options = $this->createOptionsFromArgv([
            '--filter' => ' ',
            '--group' => ['group1'],
        ]);

        self::assertSame('', $options->configuration->filter());
        self::assertSame(['group1'], $options->configuration->groups());
    }

    public function testProvidedOptions(): void
    {
        $argv = [
            '--max-batch-size' => 5,
            '--no-test-tokens' => true,
            '--passthru-php' => '-d a=1',
            '--processes' => '999',
            '--runner' => 'MYRUNNER',
            '--tmp-dir' => ($tmpDir = uniqid($this->tmpDir . DIRECTORY_SEPARATOR . 't')),
            '--verbose' => true,
            'path' => 'PATH',
        ];

        $options = $this->createOptionsFromArgv($argv, __DIR__);

        self::assertSame(5, $options->maxBatchSize);
        self::assertTrue($options->noTestTokens);
        self::assertSame(['-d', 'a=1'], $options->passthruPhp);
        self::assertSame('PATH', $options->configuration->cliArguments()[0]);
        self::assertSame(999, $options->processes);
        self::assertSame('MYRUNNER', $options->runner);
        self::assertSame($tmpDir, $options->tmpDir);
        self::assertTrue($options->verbose);
    }

    public function testFillEnvWithTokens(): void
    {
        $options = $this->createOptionsFromArgv(['--no-test-tokens' => false]);

        $inc = mt_rand(10, 99);
        $env = $options->fillEnvWithTokens($inc);

        self::assertSame(1, $env['PARATEST']);
        self::assertArrayHasKey(Options::ENV_KEY_TOKEN, $env);
        self::assertSame($inc, $env[Options::ENV_KEY_TOKEN]);
        self::assertArrayHasKey(Options::ENV_KEY_UNIQUE_TOKEN, $env);
        self::assertStringContainsString($inc . '_', $env[Options::ENV_KEY_UNIQUE_TOKEN]);

        $options = $this->createOptionsFromArgv(['--no-test-tokens' => true]);

        $inc = mt_rand(10, 99);
        $env = $options->fillEnvWithTokens($inc);

        self::assertSame(1, $env['PARATEST']);
        self::assertArrayNotHasKey(Options::ENV_KEY_TOKEN, $env);
        self::assertArrayNotHasKey(Options::ENV_KEY_UNIQUE_TOKEN, $env);
    }

    public function testNeedsTeamcityGetsActivatedBothByLogTeamcityAndTeamcityFlags(): void
    {
        $options = $this->createOptionsFromArgv(['--teamcity' => true], __DIR__);

        self::assertTrue($options->needsTeamcity);

        $options = $this->createOptionsFromArgv(['--log-teamcity' => 'LOG-TEAMCITY'], __DIR__);

        self::assertTrue($options->needsTeamcity);
    }

    public function testNeedsTestdoxGetsActivatedBothByTestdoxOutputOrATestdoxLogFile(): void
    {
        $options = $this->createOptionsFromArgv(['--testdox' => true], __DIR__);

        self::assertTrue($options->needsTestdox);

        $options = $this->createOptionsFromArgv(['--testdox-text' => 'LOG-TESTDOX-TEXT'], __DIR__);

        self::assertTrue($options->needsTestdox);

        $options = $this->createOptionsFromArgv(['--testdox-html' => 'LOG-TESTDOX-HTML'], __DIR__);

        self::assertTrue($options->needsTestdox);
    }

    public function testShardOptionsDefaultValues(): void
    {
        $options = $this->createOptionsFromArgv([], __DIR__);

        self::assertSame(0, $options->currentShard);
        self::assertSame(0, $options->totalShards);
        self::assertFalse($options->hasShard());
    }

    public function testValidShardOption(): void
    {
        $options = $this->createOptionsFromArgv(['--shard' => '2/5'], __DIR__);

        self::assertSame(2, $options->currentShard);
        self::assertSame(5, $options->totalShards);
        self::assertTrue($options->hasShard());
    }

    public function testValidShardOptionLargeNumbers(): void
    {
        $options = $this->createOptionsFromArgv(['--shard' => '42/100'], __DIR__);

        self::assertSame(42, $options->currentShard);
        self::assertSame(100, $options->totalShards);
        self::assertTrue($options->hasShard());
    }

    #[DataProvider('provideInvalidShardOptionFormats')]
    public function testInvalidShardOptionFormats(string $shard): void
    {
        self::assertNotEmpty($shard);
        $this->expectException(InvalidArgumentException::class);

        $this->createOptionsFromArgv(['--shard' => $shard], __DIR__);
    }

    /** @return iterable<list<non-empty-string>> */
    public static function provideInvalidShardOptionFormats(): iterable
    {
        yield ['invalid'];
        yield ['1'];
        yield ['1/'];
        yield ['/5'];
        yield ['1/5/extra'];
        yield ['a/b'];
        yield ['1/0'];
        yield ['0/1'];
        yield ['0/0'];
        yield ['6/5'];
        yield ['1/1'];
    }

    public function testShardOptionNotProvided(): void
    {
        $options = $this->createOptionsFromArgv(['--verbose' => true], __DIR__);

        self::assertSame(0, $options->currentShard);
        self::assertSame(0, $options->totalShards);
        self::assertFalse($options->hasShard());
    }

    public function testShardTestDistributionDefaultsToSequential(): void
    {
        $options = $this->createOptionsFromArgv([], __DIR__);

        self::assertSame(ShardDistribution::Sequential, $options->shardDistribution);
    }

    public function testShardTestDistributionSequentialExplicit(): void
    {
        $options = $this->createOptionsFromArgv(['--shard-test-distribution' => ShardDistribution::Sequential->value], __DIR__);

        self::assertSame(ShardDistribution::Sequential, $options->shardDistribution);
    }

    public function testShardTestDistributionRoundRobin(): void
    {
        $options = $this->createOptionsFromArgv(['--shard-test-distribution' => ShardDistribution::RoundRobin->value], __DIR__);

        self::assertSame(ShardDistribution::RoundRobin, $options->shardDistribution);
    }

    public function testShardTestDistributionInvalidValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Invalid shard-test-distribution value: invalid');

        $this->createOptionsFromArgv(['--shard-test-distribution' => 'invalid'], __DIR__);
    }

    public function testShardTestDistributionRandom(): void
    {
        $options = $this->createOptionsFromArgv([
            '--shard-test-distribution' => ShardDistribution::Random->value,
            '--shard-test-distribution-seed' => '42',
        ], __DIR__);

        self::assertSame(ShardDistribution::Random, $options->shardDistribution);
        self::assertSame(42, $options->shardDistributionSeed);
    }

    public function testShardTestDistributionRandomDefaultsToZeroSeed(): void
    {
        $options = $this->createOptionsFromArgv([
            '--shard-test-distribution' => ShardDistribution::Random->value,
        ], __DIR__);

        self::assertSame(ShardDistribution::Random, $options->shardDistribution);
        self::assertSame(0, $options->shardDistributionSeed);
    }

    public function testShardTestDistributionSeedOnlyWithRandom(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains('Shard test distribution seed can only be used with random distribution');

        $this->createOptionsFromArgv([
            '--shard-test-distribution' => ShardDistribution::Sequential->value,
            '--shard-test-distribution-seed' => '42',
        ], __DIR__);
    }

    /** @return iterable<list<non-empty-string>> */
    public static function provideInvalidShardTestDistributionSeedValues(): iterable
    {
        yield ['abc'];
        yield ['3.14'];
    }

    /** @param non-empty-string $seed */
    #[DataProvider('provideInvalidShardTestDistributionSeedValues')]
    public function testShardTestDistributionSeedMustBeInteger(string $seed): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIsOrContains(sprintf('Shard test distribution seed must be an integer between %s and %s, value %s provided', PHP_INT_MIN, PHP_INT_MAX, $seed));

        $this->createOptionsFromArgv([
            '--shard-test-distribution' => ShardDistribution::Random->value,
            '--shard-test-distribution-seed' => $seed,
        ], __DIR__);
    }

    public function testShardTestDistributionSeedAcceptsNegativeValues(): void
    {
        $options = $this->createOptionsFromArgv([
            '--shard-test-distribution' => ShardDistribution::Random->value,
            '--shard-test-distribution-seed' => '-42',
        ], __DIR__);

        self::assertSame(-42, $options->shardDistributionSeed);
    }

    public function testShardTestDistributionSeedDefaultsToZero(): void
    {
        $options = $this->createOptionsFromArgv([], __DIR__);

        self::assertSame(0, $options->shardDistributionSeed);
    }
}
