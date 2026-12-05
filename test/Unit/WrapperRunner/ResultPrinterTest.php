<?php

declare(strict_types=1);

namespace ParaTest\Tests\Unit\WrapperRunner;

use ParaTest\Options;
use ParaTest\Tests\fixtures\custom_coverage_driver\CustomDriver;
use ParaTest\Tests\fixtures\custom_coverage_driver\CustomDriverWithFilter;
use ParaTest\Tests\fixtures\custom_coverage_driver\NonInstantiableCustomDriver;
use ParaTest\Tests\TestBase;
use ParaTest\WrapperRunner\ResultPrinter;
use ParaTest\WrapperRunner\ShardDistribution;
use PHPUnit\Event\Code\TestDox;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\TestData\TestDataCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestStatus\TestStatus;
use PHPUnit\Logging\TestDox\TestResult as TestDoxTestResult;
use PHPUnit\Logging\TestDox\TestResultCollection as TestDoxTestResultCollection;
use PHPUnit\Metadata\MetadataCollection;
use PHPUnit\TestRunner\TestResult\TestResult;
use PHPUnit\TextUI\Configuration\Configuration;
use SebastianBergmann\Environment\Runtime;
use SplFileInfo;
use stdClass;
use Symfony\Component\Console\Output\BufferedOutput;

use function file_get_contents;
use function file_put_contents;
use function phpversion;
use function sprintf;
use function str_repeat;
use function touch;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const PHP_VERSION;

/** @internal */
#[CoversClass(ResultPrinter::class)]
final class ResultPrinterTest extends TestBase
{
    private ResultPrinter $printer;
    private BufferedOutput $output;
    private Options $options;

    protected function setUpTest(): void
    {
        $this->output  = new BufferedOutput();
        $this->options = $this->createOptionsFromArgv(['--verbose' => true], __DIR__);
        $this->printer = new ResultPrinter($this->output, $this->options);
    }

    public function testStartPrintsOptionInfo(): void
    {
        $contents = $this->getStartOutput();
        $expected = sprintf("Processes:     %s\n", PROCESSES_FOR_TESTS);

        self::assertStringStartsWith($expected, $contents);
    }

    public function testStartPrintsRuntimeInfosWithoutCcDriver(): void
    {
        if ((new Runtime())->hasPCOV()) {
            self::markTestSkipped('PCOV loaded');
        }

        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv(['--verbose' => true]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString(sprintf("Runtime:       PHP %s\n", PHP_VERSION), $contents);
    }

    public function testStartPrintsRuntimeInfosWithCcDriver(): void
    {
        if (! (new Runtime())->hasPCOV()) {
            self::markTestSkipped('PCOV not loaded');
        }

        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--verbose' => true,
            '--coverage-text' => 'php://stdout',
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString(sprintf("Runtime:       PHP %s with PCOV %s\n", PHP_VERSION, phpversion('pcov')), $contents);
    }

    /** @param non-empty-string $driverClass */
    #[DataProvider('provideCustomCcDrivers')]
    public function testStartPrintsRuntimeInfosWithCustomCcDriver(string $driverClass, string $expectedRuntimeSuffix): void
    {
        $pathToConfig = $this->tmpDir . DIRECTORY_SEPARATOR . 'phpunit-custom-driver.xml';
        file_put_contents($pathToConfig, sprintf('<phpunit><coverage driver="%s"/></phpunit>', $driverClass));

        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--configuration' => $pathToConfig,
            '--verbose' => true,
            '--coverage-text' => 'php://stdout',
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString(sprintf("Runtime:       PHP %s%s\n", PHP_VERSION, $expectedRuntimeSuffix), $contents);
    }

    /** @return iterable<string, array{non-empty-string, string}> */
    public static function provideCustomCcDrivers(): iterable
    {
        yield 'without constructor arguments' => [CustomDriver::class, ' with CustomDriver 1.2.3'];
        yield 'with Filter constructor argument' => [CustomDriverWithFilter::class, ' with CustomDriverWithFilter 4.5.6'];
        yield 'abstract driver' => [NonInstantiableCustomDriver::class, ''];
        yield 'not a driver' => [stdClass::class, ''];
        yield 'non-existent class' => ['ParaTest\\NonExistentDriver', ''];
    }

    public function testStartPrintsOptionInfoAndConfigurationDetailsIfConfigFilePresent(): void
    {
        $pathToConfig = $this->tmpDir . DIRECTORY_SEPARATOR . 'phpunit-myconfig.xml';

        file_put_contents($pathToConfig, '<phpunit />');
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--configuration' => $pathToConfig,
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();
        $expected      = sprintf("Configuration: %s\n\n", $pathToConfig);
        self::assertStringEndsWith($expected, $contents);
    }

    public function testStartPrintsOptionInfoWithRandom(): void
    {
        $pathToConfig = $this->tmpDir . DIRECTORY_SEPARATOR . 'phpunit-myconfig.xml';

        file_put_contents($pathToConfig, '<phpunit />');
        $random_seed   = 1234;
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--configuration' => $pathToConfig,
            '--order-by' => 'random',
            '--random-seed' => (string) $random_seed,
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();
        $expected      = sprintf("Random Seed:   %s\n\n", $random_seed);

        self::assertStringEndsWith($expected, $contents);
    }

    public function testStartPrintsRandomSeedWhenGivenWithoutRandomOrder(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--random-seed' => '1234',
            '--verbose' => true,
        ]));

        self::assertStringEndsWith("Random Seed:   1234\n\n", $this->getStartOutput());
    }

    public function testStartDoesNotPrintRandomSeedWhenRandomNumberGeneratorsAreNotSeeded(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv(['--verbose' => true]));

        self::assertStringNotContainsString('Random Seed', $this->getStartOutput());
    }

    public function testStartPrintsOptionInfoWithSingularForOneProcess(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--processes' => '1',
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringStartsWith("Processes:     1\n", $contents);
    }

    public function testStartPrintsShardInfo(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--shard' => '3/5',
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString("Shard:         3/5\n", $contents);
        self::assertStringContainsString("Distribution:  sequential\n", $contents);
    }

    public function testStartPrintsShardInfoWithRoundRobin(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--shard' => '2/4',
            '--shard-test-distribution' => ShardDistribution::RoundRobin->value,
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString("Shard:         2/4\n", $contents);
        self::assertStringContainsString("Distribution:  round-robin\n", $contents);
    }

    public function testStartPrintsShardInfoWithRandomAndSeed(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--shard' => '1/3',
            '--shard-test-distribution' => ShardDistribution::Random->value,
            '--shard-test-distribution-seed' => '12345',
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString("Shard:         1/3\n", $contents);
        self::assertStringContainsString("Distribution:  random\n", $contents);
        self::assertStringContainsString("Seed:          12345\n", $contents);
    }

    public function testStartPrintsShardInfoWithRandomAndDefaultSeed(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv([
            '--shard' => '1/3',
            '--shard-test-distribution' => ShardDistribution::Random->value,
            '--verbose' => true,
        ]));
        $contents      = $this->getStartOutput();

        self::assertStringContainsString("Shard:         1/3\n", $contents);
        self::assertStringContainsString("Distribution:  random\n", $contents);
        self::assertStringContainsString("Seed:          0\n", $contents);
    }

    public function testStartDoesNotPrintShardInfoWhenNotConfigured(): void
    {
        $this->printer = new ResultPrinter($this->output, $this->createOptionsFromArgv(['--verbose' => true]));
        $contents      = $this->getStartOutput();

        self::assertStringNotContainsString('Shard:', $contents);
        self::assertStringNotContainsString('Distribution:', $contents);
    }

    public function testGetHeader(): void
    {
        $this->printer->printResults($this->getEmptyTestResult(), [], []);

        self::assertMatchesRegularExpression(
            "/\nTime: ([.:]?[0-9]{1,3})+ ?" .
            '(minute|minutes|second|seconds|ms|)?,' .
            " Memory:[\\s][0-9]+([.][0-9]{1,2})? ?M[Bb]\n\n/",
            $this->output->fetch(),
        );
    }

    public function testPrintFeedbackForMixed(): void
    {
        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'EWWFFFRRSSSS.......');
        touch($outputFile);
        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $contents = $this->output->fetch();
        self::assertSame('EWWFFFRRSSSS.......', $contents);

        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback2';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output2';
        file_put_contents($feedbackFile, 'E');
        touch($outputFile);
        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $contents = $this->output->fetch();
        self::assertSame("E 20 / 20 (100%)\n", $contents);
    }

    public function testColorsForFailing(): void
    {
        $this->options = $this->createOptionsFromArgv(['--colors' => Configuration::COLOR_ALWAYS]);
        $this->printer = new ResultPrinter($this->output, $this->options);
        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'E');
        touch($outputFile);
        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $contents = $this->output->fetch();
        self::assertStringContainsString('E', $contents);
        self::assertStringContainsString('31;1', $contents);
    }

    public function testTeamcityFeedbackOnFile(): void
    {
        $teamcitySource        = $this->tmpDir . DIRECTORY_SEPARATOR . 'source';
        $teamcitySourceContent = uniqid('##teamcity_');
        file_put_contents($teamcitySource, $teamcitySourceContent);
        $teamcityLog = $this->tmpDir . DIRECTORY_SEPARATOR . 'teamcity2.log';

        $this->options = $this->createOptionsFromArgv(['--log-teamcity' => $teamcityLog]);
        $this->printer = new ResultPrinter($this->output, $this->options);

        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'E');
        touch($outputFile);

        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), new SplFileInfo($teamcitySource));

        self::assertSame('E', $this->output->fetch());
        self::assertFileExists($teamcityLog);

        $logContent = file_get_contents($teamcityLog);

        self::assertNotFalse($logContent);
        self::assertSame($teamcitySourceContent, $logContent);
    }

    public function testTeamcityFeedbackOnStdout(): void
    {
        $teamcitySource        = $this->tmpDir . DIRECTORY_SEPARATOR . 'source';
        $teamcitySourceContent = uniqid('##teamcity_');
        file_put_contents($teamcitySource, $teamcitySourceContent);

        $this->options = $this->createOptionsFromArgv(['--teamcity' => true]);
        $this->printer = new ResultPrinter($this->output, $this->options);

        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'E');
        touch($outputFile);

        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), new SplFileInfo($teamcitySource));
        $this->printer->printResults($this->getEmptyTestResult(), [new SplFileInfo($teamcitySource)], []);

        self::assertSame($teamcitySourceContent, $this->output->fetch());
    }

    public function testTestdoxOutputWithProgress(): void
    {
        $testdoxResults = [
            stdClass::class => TestDoxTestResultCollection::fromArray([
                new TestDoxTestResult(
                    new TestMethod(stdClass::class, 'bar', 'foo.php', 42, new TestDox('Std Class', 'Bar', 'Bar'), MetadataCollection::fromArray([]), TestDataCollection::fromArray([])),
                    TestStatus::success(),
                    null,
                ),
            ]),
        ];

        $this->options = $this->createOptionsFromArgv(['--testdox' => true]);
        $this->printer = new ResultPrinter($this->output, $this->options);

        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'EEE');
        touch($outputFile);

        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $this->printer->printResults($this->getEmptyTestResult(), [], $testdoxResults);

        self::assertStringMatchesFormat(
            'EEE' . "\n" . 'Time: %a, Memory: %a' . "\n\nStd Class\n ✔ Bar\n\n" . 'No tests executed!',
            $this->output->fetch(),
        );
    }

    public function testTestdoxOutputWithoutProgress(): void
    {
        $testdoxResults = [
            stdClass::class => TestDoxTestResultCollection::fromArray([
                new TestDoxTestResult(
                    new TestMethod(stdClass::class, 'bar', 'foo.php', 42, new TestDox('Std Class', 'Bar', 'Bar'), MetadataCollection::fromArray([]), TestDataCollection::fromArray([])),
                    TestStatus::success(),
                    null,
                ),
            ]),
        ];

        $this->options = $this->createOptionsFromArgv(['--testdox' => true, '--no-progress' => true]);
        $this->printer = new ResultPrinter($this->output, $this->options);

        $this->printer->setTestCount(20);
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, 'EEE');
        touch($outputFile);

        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $this->printer->printResults($this->getEmptyTestResult(), [], $testdoxResults);

        self::assertStringMatchesFormat(
            "\n" . 'Time: %a, Memory: %a' . "\n\nStd Class\n ✔ Bar\n\n" . 'No tests executed!',
            $this->output->fetch(),
        );
    }

    public function testPrintFeedbackFromMultilineSource(): void
    {
        $expected = <<<'EOF'
        ...............................................................  63 / 300 ( 21%)
        ............................................................... 126 / 300 ( 42%)
        ............................................................... 189 / 300 ( 63%)
        ............................................................... 252 / 300 ( 84%)
        ................................................                300 / 300 (100%)
        
        EOF;

        $this->printer->setTestCount(300);
        $this->printer->start();
        $this->output->fetch();
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, str_repeat('.', 300));
        touch($outputFile);
        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $contents = $this->output->fetch();
        self::assertSame($expected, $contents);
    }

    public function testPrintFeedbackFromMultilineSource2(): void
    {
        $expected = <<<'EOF'
        .............................................................   61 / 2484 (  2%)
        .............................................................  122 / 2484 (  4%)
        .............................................................  183 / 2484 (  7%)
        .............................................................  244 / 2484 (  9%)
        .............................................................  305 / 2484 ( 12%)
        .............................................................  366 / 2484 ( 14%)
        .............................................................  427 / 2484 ( 17%)
        .............................................................  488 / 2484 ( 19%)
        .............................................................  549 / 2484 ( 22%)
        .............................................................  610 / 2484 ( 24%)
        .............................................................  671 / 2484 ( 27%)
        .............................................................  732 / 2484 ( 29%)
        .............................................................  793 / 2484 ( 31%)
        .............................................................  854 / 2484 ( 34%)
        .............................................................  915 / 2484 ( 36%)
        .............................................................  976 / 2484 ( 39%)
        ............................................................. 1037 / 2484 ( 41%)
        ............................................................. 1098 / 2484 ( 44%)
        ............................................................. 1159 / 2484 ( 46%)
        ............................................................. 1220 / 2484 ( 49%)
        ............................................................. 1281 / 2484 ( 51%)
        ............................................................. 1342 / 2484 ( 54%)
        ............................................................. 1403 / 2484 ( 56%)
        ............................................................. 1464 / 2484 ( 58%)
        ............................................................. 1525 / 2484 ( 61%)
        ............................................................. 1586 / 2484 ( 63%)
        ............................................................. 1647 / 2484 ( 66%)
        ............................................................. 1708 / 2484 ( 68%)
        ............................................................. 1769 / 2484 ( 71%)
        ............................................................. 1830 / 2484 ( 73%)
        ............................................................. 1891 / 2484 ( 76%)
        ............................................................. 1952 / 2484 ( 78%)
        ............................................................. 2013 / 2484 ( 81%)
        ............................................................. 2074 / 2484 ( 83%)
        ............................................................. 2135 / 2484 ( 85%)
        ............................................................. 2196 / 2484 ( 88%)
        ............................................................. 2257 / 2484 ( 90%)
        ............................................................. 2318 / 2484 ( 93%)
        ............................................................. 2379 / 2484 ( 95%)
        ............................................................. 2440 / 2484 ( 98%)
        ............................................                  2484 / 2484 (100%)
        
        EOF;

        $this->printer->setTestCount(2484);
        $this->printer->start();
        $this->output->fetch();
        $feedbackFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'feedback1';
        $outputFile   = $this->tmpDir . DIRECTORY_SEPARATOR . 'output1';
        file_put_contents($feedbackFile, str_repeat('.', 2484));
        touch($outputFile);
        $this->printer->printFeedback(new SplFileInfo($feedbackFile), new SplFileInfo($outputFile), null);
        $contents = $this->output->fetch();
        self::assertSame($expected, $contents);
    }

    private function getStartOutput(): string
    {
        $this->printer->start();

        return $this->output->fetch();
    }

    private function getEmptyTestResult(): TestResult
    {
        return new TestResult(
            0,
            0,
            0,
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            [],
            0,
            [
                'self'     => 0,
                'direct'   => 0,
                'indirect' => 0,
                'unknown'  => 0,
            ],
            [],
        );
    }
}
