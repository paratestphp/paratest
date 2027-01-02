<?php

declare(strict_types=1);

namespace ParaTest\Tests\Unit\WrapperRunner;

use ParaTest\JUnit\TestSuite;
use ParaTest\RunnerInterface;
use ParaTest\Tests\TestBase;
use ParaTest\Tests\TmpDirCreator;
use ParaTest\WrapperRunner\MissingResultsException;
use ParaTest\WrapperRunner\ResultPrinter;
use ParaTest\WrapperRunner\WorkerCrashedException;
use ParaTest\WrapperRunner\WrapperRunner;
use ParaTest\WrapperRunner\WrapperWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use ReflectionProperty;
use RuntimeException;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use SebastianBergmann\CodeCoverage\Report\Facade as CoverageReportFacade;
use SebastianBergmann\CodeCoverage\Serialization\Unserializer;
use SebastianBergmann\CodeCoverage\StaticAnalysis\CachingSourceAnalyser;
use SebastianBergmann\CodeCoverage\StaticAnalysis\FileAnalyser;
use SebastianBergmann\CodeCoverage\StaticAnalysis\Registry as StaticAnalysisRegistry;
use SplFileInfo;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_keys;
use function array_merge;
use function array_reverse;
use function array_unique;
use function copy;
use function count;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function implode;
use function is_file;
use function min;
use function posix_mkfifo;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function scandir;
use function simplexml_load_string;
use function sort;
use function sprintf;
use function str_replace;
use function strlen;
use function substr;
use function substr_count;
use function ucfirst;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;
use const FIXTURES;
use const PHP_BINARY;
use const PHP_EOL;

/** @internal */
#[CoversClass(WrapperRunner::class)]
#[CoversClass(WrapperWorker::class)]
#[CoversClass(WorkerCrashedException::class)]
#[CoversClass(MissingResultsException::class)]
#[CoversClass(ResultPrinter::class)]
#[CoversClass(TestSuite::class)]
final class WrapperRunnerTest extends TestBase
{
    protected const int NUMBER_OF_CLASS_TESTS_FOR_BATCH_SIZE = 4;
    protected const array UNPROCESSABLE_FILENAMES            =  ['..', '.', '.gitignore'];

    public const string PASSTHRU_PHP_CUSTOM = 'PASSTHRU_PHP_CUSTOM';

    #[DataProvider('provideForWrapperRunnerHandlesBatchSize')]
    public function testWrapperRunnerHandlesBatchSize(int $processes, ?int $batchSize, int $expectedPidCount): void
    {
        $this->bareOptions['--no-configuration'] = true;
        $this->bareOptions['--processes']        = (string) $processes;
        $this->bareOptions['path']               = $this->fixture('wrapper_batchsize_suite');
        if ($batchSize !== null) {
            $this->bareOptions['--max-batch-size'] = (string) $batchSize;
        }

        $tmpDir        = FIXTURES . DIRECTORY_SEPARATOR . 'wrapper_batchsize_suite' . DIRECTORY_SEPARATOR . 'tmp';
        $pidFilesDir   = $tmpDir . DIRECTORY_SEPARATOR . 'pid';
        $tokenFilesDir = $tmpDir . DIRECTORY_SEPARATOR . 'token';

        $this->cleanContentFromDir($pidFilesDir);
        $this->cleanContentFromDir($tokenFilesDir);
        file_put_contents($tmpDir . DIRECTORY_SEPARATOR . 'processes', (string) $processes);

        $this->runRunner();

        self::assertCount($expectedPidCount, $this->extractContentFromDirFiles($pidFilesDir));
        self::assertCount(min([self::NUMBER_OF_CLASS_TESTS_FOR_BATCH_SIZE, $processes]), $this->extractContentFromDirFiles($tokenFilesDir));
    }

    /** @return iterable<array{int,?int,int}> */
    public static function provideForWrapperRunnerHandlesBatchSize(): iterable
    {
        yield 'One process with batchsize = null should have 1 pids and 1 token' =>  [1, null, 1];
        yield 'One process with batchsize = 0 should have 1 pids and 1 token' =>  [1, 0, 1];
        yield 'One process with batchsize = 1 should have 4 pids and 1 token' =>  [1, 1, 4];
        yield 'One process with batchsize = 2 should have 2 pids and 1 token' =>  [1, 2, 2];
        yield 'Two processes with batchsize = 2 should have 2 pids and 2 tokens' =>  [2, 2, 2];
    }

    private function cleanContentFromDir(string $path): void
    {
        $array = scandir($path);
        self::assertNotFalse($array);
        $cleanableFiles = array_diff($array, self::UNPROCESSABLE_FILENAMES);
        foreach ($cleanableFiles as $cleanableFile) {
            unlink($path . DIRECTORY_SEPARATOR . $cleanableFile);
        }
    }

    /** @return array<string> */
    private function extractContentFromDirFiles(string $path): array
    {
        $array = scandir($path);
        self::assertNotFalse($array);
        $processableFiles = array_diff($array, self::UNPROCESSABLE_FILENAMES);
        self::assertCount(self::NUMBER_OF_CLASS_TESTS_FOR_BATCH_SIZE, $processableFiles);
        $res = [];
        foreach ($processableFiles as $processableFile) {
            $contents = file_get_contents($path . DIRECTORY_SEPARATOR . $processableFile);
            self::assertNotFalse($contents);

            $res[] = $contents;
        }

        return array_unique($res);
    }

    #[Group('github')]
    public function testReadPhpunitConfigPhpSectionBeforeLoadingTheSuite(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH420' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $runnerResult                         = $this->runRunner();
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testRunnerSortTestEqualBySeed(): void
    {
        $this->bareOptions = [
            '--no-configuration' => true,
            'path' => $this->fixture('common_results'),
            '--order-by' => 'random',
            '--random-seed' => '123',
            '--verbose' => true,
        ];

        $runnerResultFirst  = $this->runRunner();
        $runnerResultSecond = $this->runRunner();

        $firstOutput  = $this->prepareOutputForTestOrderCheck($runnerResultFirst->output);
        $secondOutput = $this->prepareOutputForTestOrderCheck($runnerResultSecond->output);
        self::assertSame($firstOutput, $secondOutput);

        $this->bareOptions['--random-seed'] = '321';

        $runnerResultThird = $this->runRunner();

        $thirdOutput = $this->prepareOutputForTestOrderCheck($runnerResultThird->output);

        self::assertNotSame($thirdOutput, $firstOutput);
    }

    /** @return string[] */
    private function prepareOutputForTestOrderCheck(string $output): array
    {
        $matchesCount = preg_match_all('/executing: (?<filename>\S+\.php)/', $output, $matches);

        self::assertGreaterThan(0, $matchesCount);

        return $matches['filename'];
    }

    public function testRunnerSortNoSeedProvided(): void
    {
        $this->bareOptions = [
            '--no-configuration' => true,
            'path' => $this->fixture('common_results'),
            '--order-by' => 'random',
            '--verbose' => true,
        ];

        $runnerResult = $this->runRunner();

        self::assertStringContainsString('Random Seed:', $runnerResult->output);
    }

    #[Group('github')]
    public function testErrorsInDataProviderAreHandled(): void
    {
        self::markTestSkipped('Test is correct, but PHPUnit singletons mess things up');

        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH565' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $runnerResult                         = $this->runRunner();

        self::assertStringContainsString('The data provider specified for ParaTest\Tests\fixtures\github\GH565\IssueTest::testIncompleteByDataProvider is invalid', $runnerResult->output);
        self::assertStringContainsString('The data provider specified for ParaTest\Tests\fixtures\github\GH565\IssueTest::testSkippedByDataProvider is invalid', $runnerResult->output);
        self::assertStringContainsString('The data provider specified for ParaTest\Tests\fixtures\github\GH565\IssueTest::testErrorByDataProvider is invalid', $runnerResult->output);
        self::assertStringContainsString('Warnings: 1', $runnerResult->output);
        self::assertEquals(RunnerInterface::EXCEPTION_EXIT, $runnerResult->exitCode);
    }

    public function testParatestEnvironmentVariableWithWrapperRunnerWithoutTestTokens(): void
    {
        $this->bareOptions['path']             = $this->fixture('paratest_only_tests' . DIRECTORY_SEPARATOR . 'EnvironmentTest.php');
        $this->bareOptions['--no-test-tokens'] = true;

        $runnerResult = $this->runRunner();

        self::assertStringContainsString('Failures: 1', $runnerResult->output);
        self::assertSame(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);
    }

    public function testParatestEnvironmentVariable(): void
    {
        $this->bareOptions['path'] = $this->fixture('paratest_only_tests' . DIRECTORY_SEPARATOR . 'EnvironmentTest.php');

        self::assertSame(0, $this->runRunner()->exitCode);
    }

    public function testPassthrus(): void
    {
        $this->bareOptions['path'] = $this->fixture('passthru_tests' . DIRECTORY_SEPARATOR . 'PassthruTest.php');

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);

        $this->bareOptions['--passthru-php'] = sprintf("'-d' 'highlight.comment=%s'", self::PASSTHRU_PHP_CUSTOM);

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[Group('github')]
    public function testReadPhpunitConfigPhpSectionBeforeLoadingTheSuiteManualBootstrap(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH420bis' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--bootstrap']     = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH420bis' . DIRECTORY_SEPARATOR . 'bootstrap.php');

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testTeamcityOutput(): void
    {
        $this->bareOptions['path']       = $this->fixture('common_results');
        $this->bareOptions['--teamcity'] = true;

        $result = $this->runRunner();

        $format = file_get_contents(__DIR__ . '/fixtures/common_results_teamcity_output');
        self::assertNotFalse($format);

        $output = $result->output;
        $output = preg_replace("/^Processes:     \\d+\nRuntime:       PHP \\d+\\.\\d+\\.\\w+(-\w+)?\n\n/", '', $output, 1, $count);
        self::assertSame(1, $count);
        self::assertNotNull($output);

        self::assertStringMatchesFormat(
            self::sorted($format),
            self::sorted($output),
        );
    }

    public function testTestdoxOutput(): void
    {
        $this->bareOptions['path']      = $this->fixture('common_results');
        $this->bareOptions['--testdox'] = true;

        $result = $this->runRunner();

        $format = file_get_contents(__DIR__ . '/fixtures/common_results_testdox_output');
        self::assertNotFalse($format);

        $output = $result->output;
        // Strip EFIRS.W that is ordered randomly
        // The correctness of the test is still checked with the rest of the content
        $output = preg_replace("/^Processes:     \\d+\nRuntime:       PHP \\d+\\.\\d+\\.\\w+(-.+)?\n\n/", '', $output, 1, $count);
        self::assertSame(1, $count);
        self::assertNotNull($output);
        $output = substr($output, 7);

        self::assertStringMatchesFormat(
            $format,
            $output,
        );
    }

    public function testTestdoxOutputWithSummary(): void
    {
        $this->bareOptions['path']              = $this->fixture('common_results');
        $this->bareOptions['--testdox']         = true;
        $this->bareOptions['--testdox-summary'] = true;

        $result = $this->runRunner();

        $format = file_get_contents(__DIR__ . '/fixtures/common_results_testdox_with_summary_output');
        self::assertNotFalse($format);

        $output = $result->output;
        // Strip EFIRS.W that is ordered randomly
        // The correctness of the test is still checked with the rest of the content
        $output = preg_replace("/^Processes:     \\d+\nRuntime:       PHP \\d+\\.\\d+\\.\\w+(-.+)?\n\n/", '', $output, 1, $count);
        self::assertSame(1, $count);
        self::assertNotNull($output);
        $output = substr($output, 7);

        self::assertStringMatchesFormat(
            $format,
            $output,
        );
    }

    public function testTestdoxTextLog(): void
    {
        $outputPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'testdox-output.text';

        $this->bareOptions['path']           = $this->fixture('common_results');
        $this->bareOptions['--testdox-text'] = $outputPath;

        $this->runRunner();

        $expectedContent = file_get_contents(__DIR__ . '/fixtures/common_results_testdox_text_output');
        self::assertNotFalse($expectedContent);

        self::assertFileExists($outputPath);
        $content = file_get_contents($outputPath);
        self::assertNotFalse($content);

        self::assertEquals($expectedContent, $content);
    }

    public function testTestdoxHtmlLog(): void
    {
        $outputPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'testdox-output.html';

        $this->bareOptions['path']           = $this->fixture('common_results');
        $this->bareOptions['--testdox-html'] = $outputPath;

        $this->runRunner();

        $format = file_get_contents(__DIR__ . '/fixtures/common_results_testdox_html_output');
        self::assertNotFalse($format);

        self::assertFileExists($outputPath);
        $content = file_get_contents($outputPath);
        self::assertNotFalse($content);

        self::assertStringMatchesFormat($format, $content);
    }

    public function testJunitOutputWithoutTests(): void
    {
        $this->bareOptions['path']        = $this->fixture('no_tests');
        $this->bareOptions['--log-junit'] = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';
        $runnerResult                     = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testExitCodesPathWithoutTests(): void
    {
        $this->bareOptions['path'] = $this->fixture('no_tests');
        $runnerResult              = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[RequiresOperatingSystemFamily('Linux')]
    public function testTeamcityLogHandlesFifoFiles(): void
    {
        $outputPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.teamcity';

        posix_mkfifo($outputPath, 0600);
        $this->bareOptions['path']           = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--log-teamcity'] = $outputPath;

        $fifoReader = new Process(['cat', $outputPath]);
        $fifoReader->start();

        $this->runRunner();

        self::assertSame(0, $fifoReader->wait());
        self::assertSame(5, preg_match_all('/^##teamcity/m', $fifoReader->getOutput()));
    }

    public function testStopOnFailureEndsRunBeforeWholeTestSuite(): void
    {
        $regex = '/Tests: (?<tests>\d+),/';

        $this->bareOptions['--processes'] = '1';
        $this->bareOptions['path']        = $this->fixture('common_results');
        $output                           = $this->runRunner()->output;
        self::assertMatchesRegularExpression($regex, $output);
        self::assertSame(1, preg_match($regex, $output, $matches));
        $testsBefore = (int) $matches['tests'];
        self::assertGreaterThan(0, $testsBefore);

        $this->bareOptions['--stop-on-failure'] = true;
        $output                                 = $this->runRunner()->output;
        self::assertMatchesRegularExpression($regex, $output);
        self::assertSame(1, preg_match($regex, $output, $matches));
        $testsAfter = (int) $matches['tests'];
        self::assertGreaterThan(0, $testsAfter);

        self::assertLessThan($testsBefore, $testsAfter);
    }

    public function testStopOnSkippedReportsTheTestRunAsStopped(): void
    {
        $this->bareOptions['--processes']       = '1';
        $this->bareOptions['--stop-on-skipped'] = true;
        $this->bareOptions['--filter']          = 'SkippedTest|SuccessTest';
        $this->bareOptions['path']              = $this->fixture('common_results');

        $runnerResult = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringContainsString('STOPPED!', $runnerResult->output);
    }

    public function testRaiseExceptionWhenATestCallsExitWithoutCoverageSingleProcess(): void
    {
        $this->bareOptions['path']        = $this->fixture('exit_tests');
        $this->bareOptions['--processes'] = '1';

        $this->expectException(WorkerCrashedException::class);
        $this->expectExceptionMessageMatches('/UnitTestThatExits(Silently|Loudly)Test/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenATestCallsExitSilentlyWithCoverage(): void
    {
        $this->bareOptions['path']              = $this->fixture('exit_tests' . DIRECTORY_SEPARATOR . 'UnitTestThatExitsSilentlyTest.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('exit_tests');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $this->expectException(WorkerCrashedException::class);
        $this->expectExceptionMessageMatches('/UnitTestThatExitsSilentlyTest/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenATestCallsExitSilentlyWithoutCoverage(): void
    {
        $this->bareOptions['path'] = $this->fixture('exit_tests' . DIRECTORY_SEPARATOR . 'UnitTestThatExitsSilentlyTest.php');

        $this->expectException(WorkerCrashedException::class);
        $this->expectExceptionMessageMatches('/UnitTestThatExitsSilentlyTest/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenATestCallsExitLoudlyWithCoverage(): void
    {
        $this->bareOptions['path']              = $this->fixture('exit_tests' . DIRECTORY_SEPARATOR . 'UnitTestThatExitsLoudlyTest.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('exit_tests');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $this->expectException(WorkerCrashedException::class);
        $this->expectExceptionMessageMatches('/UnitTestThatExitsLoudlyTest/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenATestCallsExitLoudlyWithoutCoverage(): void
    {
        $this->bareOptions['path'] = $this->fixture('exit_tests' . DIRECTORY_SEPARATOR . 'UnitTestThatExitsLoudlyTest.php');

        $this->expectException(WorkerCrashedException::class);
        $this->expectExceptionMessageMatches('/UnitTestThatExitsLoudlyTest/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenResultFilesAreMissingAfterTestExecution(): void
    {
        $this->bareOptions['path'] = $this->fixture('missing_results_tests' . DIRECTORY_SEPARATOR . 'TestThatDeletesResultFilesInShutdown.php');

        $this->expectException(MissingResultsException::class);
        $this->expectExceptionMessageMatches('/test result files/');
        $this->expectExceptionMessageMatches('/unexpected process termination/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenResultAndCoverageFilesAreMissingAfterTestExecution(): void
    {
        $this->bareOptions['path']              = $this->fixture('missing_results_tests' . DIRECTORY_SEPARATOR . 'TestThatDeletesResultFilesInShutdown.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('missing_results_tests');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $this->expectException(MissingResultsException::class);
        $this->expectExceptionMessageMatches('/test result files/');
        $this->expectExceptionMessageMatches('/unexpected process termination/');

        $this->runRunner();
    }

    public function testRaiseExceptionWhenOnlyCoverageFileIsMissingAfterTestExecution(): void
    {
        $this->bareOptions['path']              = $this->fixture('missing_results_tests' . DIRECTORY_SEPARATOR . 'TestThatDeletesOnlyCoverageFile.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('missing_results_tests');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $this->expectException(MissingResultsException::class);
        $this->expectExceptionMessageMatches('/coverage files/');
        $this->expectExceptionMessageMatches('/unexpected process termination/');

        $this->runRunner();
    }

    public function testExitCodes(): void
    {
        $this->bareOptions['path'] = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'ErrorTest.php');
        $runnerResult              = $this->runRunner();

        self::assertStringContainsString('Errors: 1', $runnerResult->output);
        self::assertSame(RunnerInterface::EXCEPTION_EXIT, $runnerResult->exitCode);

        $this->bareOptions['path'] = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'FailureTest.php');
        $runnerResult              = $this->runRunner();

        self::assertStringContainsString('Failures: 1', $runnerResult->output);
        self::assertSame(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);

        $this->bareOptions['path'] = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $runnerResult              = $this->runRunner();

        self::assertStringContainsString('OK', $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);

        $this->bareOptions['path'] = $this->fixture('common_results');
        $runnerResult              = $this->runRunner();

        self::assertStringContainsString('Failures: 1', $runnerResult->output);
        self::assertStringContainsString('Errors: 1', $runnerResult->output);
        self::assertSame(RunnerInterface::EXCEPTION_EXIT, $runnerResult->exitCode);
    }

    public function testWritesLogWithEmptyNameWhenPathIsNotProvided(): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions = [
            '--configuration' => $this->fixture('phpunit-common_results.xml'),
            '--log-junit' => $outputFile,
        ];

        $this->runRunner();

        self::assertFileExists($outputFile);
        $xml = file_get_contents($outputFile);
        self::assertNotFalse($xml);
        $xml = str_replace(FIXTURES, './test/fixtures', $xml);
        $xml = preg_replace('/time="[^"]+"/', 'time="1.234567"', $xml);
        file_put_contents($outputFile, $xml);

        self::assertXmlFileEqualsXmlFile(FIXTURES . '/common_results/junit-combined.xml', $outputFile);
    }

    public function testRunnerReversed(): void
    {
        $this->bareOptions = [
            '--verbose' => true,
            'path' => $this->fixture('common_results'),
        ];

        $runnerResult = $this->runRunner();
        $defaultOrder = $this->prepareOutputForTestOrderCheck($runnerResult->output);

        $this->bareOptions['--order-by'] = 'reverse';

        $runnerResult = $this->runRunner();
        $reverseOrder = $this->prepareOutputForTestOrderCheck($runnerResult->output);

        $reverseOrderReversed = array_reverse($reverseOrder);

        self::assertSame($defaultOrder, $reverseOrderReversed);
    }

    #[Group('github')]
    public function testTokensAreAbsentWhenNoTestTokensIsSpecified(): void
    {
        $this->bareOptions['--no-test-tokens'] = true;
        $this->bareOptions['--processes']      = '1';
        $this->bareOptions['path']             = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH505');

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    /**
     * A change in '--random-seed' must be reflected too in:
     *
     * @see \ParaTest\Tests\fixtures\deterministic_random\MtRandTest::testMtRandIsDeterministic
     */
    public function testRandomnessIsDeterministic(): void
    {
        $this->bareOptions = [
            '--order-by' => 'random',
            '--random-seed' => '123',
            'path' => $this->fixture('deterministic_random'),
        ];

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testRandomnessIsDeterministicWithDeprecatedRandomOrderSeed(): void
    {
        $this->bareOptions = [
            '--order-by' => 'random',
            '--random-order-seed' => '123',
            'path' => $this->fixture('deterministic_random'),
        ];

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringContainsString('Tests: 1, Assertions: 1, PHPUnit Deprecations: 1.', $runnerResult->output);
    }

    public function testTeamcityLog(): void
    {
        $outputPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.teamcity';

        $this->bareOptions['path']           = $this->fixture('common_results');
        $this->bareOptions['--log-teamcity'] = $outputPath;

        $this->runRunner();

        $format = file_get_contents(__DIR__ . '/fixtures/common_results_teamcity_output');
        self::assertNotFalse($format);

        self::assertFileExists($outputPath);
        $content = file_get_contents($outputPath);
        self::assertNotFalse($content);

        self::assertStringMatchesFormat(
            self::sorted($format),
            self::sorted($content),
        );
    }

    public function testWorkerFilesAreInAPrivateDirectoryRemovedAtTheEnd(): void
    {
        $this->bareOptions['path'] = $this->fixture('private_tmp_dir');

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
        $glob = glob($this->tmpDir . '/*');
        self::assertNotFalse($glob);
        self::assertCount(0, $glob);
    }

    public function testErrorIsRaisedIfPrivateDirectoryCannotBeCreated(): void
    {
        $this->bareOptions['path']      = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--tmp-dir'] = $this->tmpDir . DIRECTORY_SEPARATOR . 'non_existent';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Unable to create private temporary directory/');

        $this->runRunner();
    }

    public function testRunningFewerTestsThanTheWorkersIsPossible(): void
    {
        $this->bareOptions['path']        = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--processes'] = '10';

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        $glob = glob($this->tmpDir . '/*');
        self::assertNotFalse($glob);
        self::assertCount(0, $glob);
    }

    public function testCustomCoverageDriverIsUsedByWorkers(): void
    {
        // Dedicated cache directory: the static analysis registry is process-wide and keyed by cache directory
        $this->bareOptions['--configuration']   = $this->fixture('custom_coverage_driver' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--cache-directory'] = $this->tmpDir . DIRECTORY_SEPARATOR . 'custom_coverage_driver';
        $this->bareOptions['--processes']       = '2';

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringContainsString('with CustomDriver 1.2.3', $runnerResult->output);

        $coveragePhp = include $this->bareOptions['--coverage-php'];
        self::assertIsArray($coveragePhp);
        self::assertArrayHasKey('basePath', $coveragePhp);
        self::assertSame($this->fixture('custom_coverage_driver'), $coveragePhp['basePath']);
        self::assertArrayHasKey('codeCoverage', $coveragePhp);
        $codeCoverage = $coveragePhp['codeCoverage'];
        self::assertInstanceOf(ProcessedCodeCoverageData::class, $codeCoverage);

        // Only the line reported by CustomDriver has hits from the two workers.
        $lineCoverage = $codeCoverage->lineCoverage();
        self::assertSame(['Covered.php'], array_keys($lineCoverage));
        $coveredLines = array_filter($lineCoverage['Covered.php'], static fn (?array $hits): bool => $hits !== null && $hits !== []);
        self::assertSame([11], array_keys($coveredLines));
        $testsCoveringLine = $lineCoverage['Covered.php'][11];
        self::assertNotNull($testsCoveringLine);
        self::assertCount(2, $testsCoveringLine);
    }

    public function testResultsAreCorrect(): void
    {
        $this->bareOptions['path']              = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--coverage-text']   = 'php://stdout';
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('common_results');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);

        $coveragePhp = include $this->bareOptions['--coverage-php'];
        self::assertIsArray($coveragePhp);
        self::assertArrayHasKey('codeCoverage', $coveragePhp);
        self::assertArrayHasKey('testResults', $coveragePhp);

        $expectedContains = <<<'EOF'
        Warming cache for static analysis ... [%s]

        7 files processed, 0 cache hits, 7 cache misses
        Processes:     %s
        Runtime:       PHP %s

        .                                                                   1 / 1 (100%)

        Time: %s, Memory: %s

        OK (1 test, 1 assertion)

        Generating code coverage report in PHP format ... done [%s]


        Code Coverage Report:
          %s

         Summary:
          Classes:   14.28% (1/7)
          Methods:   14.28% (1/7)
          Lines:     12.50% (1/8)

        ParaTest\Tests\fixtures\common_results\SuccessTest
          Methods: 100.00% ( 1/ 1)   Lines: 100.00% (  1/  1)
        EOF;
        self::assertStringMatchesFormat($expectedContains, $runnerResult->output);
    }

    public function testCoveragePhpReportContainsMergedCodeCoverageData(): void
    {
        $this->bareOptions['path']              = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('common_results');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);

        $coveragePhp     = (new Unserializer())->unserialize($this->bareOptions['--coverage-php']);
        $coverageSummary = CoverageReportFacade::fromSerializedData($coveragePhp)->summary();
        self::assertSame(8, $coverageSummary->numberOfExecutableLines());
        self::assertSame(1, $coverageSummary->numberOfExecutedLines());
    }

    public function testCoverageReportUsesStaticAnalysisCache(): void
    {
        $this->bareOptions['path']              = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'SuccessTest.php');
        $this->bareOptions['--coverage-php']    = $this->tmpDir . DIRECTORY_SEPARATOR . uniqid('result_');
        $this->bareOptions['--coverage-filter'] = $this->fixture('common_results');
        $this->bareOptions['--cache-directory'] = $this->tmpDir;

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);

        $fileAnalyser   = StaticAnalysisRegistry::analyser($this->tmpDir . DIRECTORY_SEPARATOR . 'code-coverage', true, false);
        $sourceAnalyser = (new ReflectionProperty(FileAnalyser::class, 'sourceAnalyser'))->getValue($fileAnalyser);
        self::assertInstanceOf(CachingSourceAnalyser::class, $sourceAnalyser);
        self::assertSame(7, $sourceAnalyser->cacheHits());
    }

    public function testHandleCollisionWithSymfonyOutput(): void
    {
        $this->bareOptions['path'] = $this->fixture('symfony_output_collision' . DIRECTORY_SEPARATOR . 'FailingSymfonyOutputCollisionTest.php');

        $runnerResult = $this->runRunner();
        self::assertStringContainsString('<bg=%s>', $runnerResult->output);
    }

    #[Group('github')]
    public function testIgnoreAttributes(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH756' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--processes']     = '1';
        $runnerResult                         = $this->runRunner();

        $expectedContains = <<<'EOF'
        ParaTest\Tests\fixtures\github\GH756\CoveredOneClass
          Methods: 100.00% ( 2/ 2)   Lines: 100.00% (  2/  2)
        ParaTest\Tests\fixtures\github\GH756\CoveredTwoClass
          Methods: 100.00% ( 2/ 2)   Lines: 100.00% (  2/  2)
        EOF;

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringContainsString($expectedContains, $runnerResult->output);
    }

    public function testHandleUnexpectedOutput(): void
    {
        $this->bareOptions['path'] = $this->fixture('unexpected_output' . DIRECTORY_SEPARATOR . 'UnexpectedOutputTest.php');

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

foobar.                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;

        $runnerResult = $this->runRunner();
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);

        $this->bareOptions['--disallow-test-output'] = true;

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

foobarR                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

There was 1 risky test:

1) ParaTest\Tests\fixtures\unexpected_output\UnexpectedOutputTest::testInvalidLogic
Test code or tested code printed unexpected output: foobar

%s/test/fixtures/unexpected_output/UnexpectedOutputTest.php:%d

OK, but there were issues!
%a
EOF;

        $runnerResult = $this->runRunner();
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
    }

    #[Group('github')]
    public function testGroupOptionWithDataProviderAndCodeCoverageEnabled(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH782' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--group']         = 'default';

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    /**
     * \PHPUnit\Runner\Filter\NameFilterIterator uses `preg_match`, and in
     * \ParaTest\Tests\fixtures\function_parallelization_tests\FunctionalParallelizationTest::dataProvider2
     * on the second data name we explicitly test a NULL-byte for our internal implementation, but
     * NULL-byte isn't supported in PHP < 8.2
     *
     * @see https://bugs.php.net/bug.php?id=77726
     * @see https://github.com/php/php-src/pull/8114
     */
    public function testFunctionalParallelization(): void
    {
        $this->bareOptions['path']         = $this->fixture('function_parallelization_tests');
        $this->bareOptions['--functional'] = true;

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

....................                                              20 / 20 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testSameBeginningOfName(): void
    {
        $this->bareOptions['path']         = $this->fixture('same_beginning_of_name');
        $this->bareOptions['--functional'] = true;

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

....                                                                4 / 4 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testSameEndOfName(): void
    {
        $this->bareOptions['path']         = $this->fixture('same_end_of_name');
        $this->bareOptions['--functional'] = true;

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

......                                                              6 / 6 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testFunctionalRunsRepeatedAndRetriedTestsAsOftenAsPhpunit(): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']         = $this->fixture('repeat_retry');
        $this->bareOptions['--functional'] = true;
        $this->bareOptions['--log-junit']  = $outputFile;

        $runnerResult = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertSame(11, TestSuite::fromFile(new SplFileInfo($outputFile))->tests);
    }

    #[DataProvider('provideFunctional')]
    public function testRetryMakesAFlakyTestPass(bool $functional): void
    {
        $this->bareOptions['path']         = $this->fixture('retry_repeat_cli' . DIRECTORY_SEPARATOR . 'FlakyTest.php');
        $this->bareOptions['--functional'] = $functional;

        $resultWithoutRetry = $this->runRunner();

        $this->bareOptions['--retry'] = '2';
        $resultWithRetry              = $this->runRunner();

        self::assertSame(RunnerInterface::FAILURE_EXIT, $resultWithoutRetry->exitCode);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $resultWithRetry->exitCode);
    }

    public function testRetryIsRecordedAsASinglePassingTestInJunit(): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']        = $this->fixture('retry_repeat_cli' . DIRECTORY_SEPARATOR . 'FlakyTest.php');
        $this->bareOptions['--retry']     = '2';
        $this->bareOptions['--log-junit'] = $outputFile;

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $this->runRunner()->exitCode);

        $junit = TestSuite::fromFile(new SplFileInfo($outputFile));
        self::assertSame(1, $junit->tests);
        self::assertSame(0, $junit->failures);
    }

    public function testRetryStillReportsATestThatAlwaysFails(): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']        = $this->fixture('common_results' . DIRECTORY_SEPARATOR . 'FailureTest.php');
        $this->bareOptions['--retry']     = '3';
        $this->bareOptions['--log-junit'] = $outputFile;

        self::assertSame(RunnerInterface::FAILURE_EXIT, $this->runRunner()->exitCode);

        $junit = TestSuite::fromFile(new SplFileInfo($outputFile));
        self::assertSame(1, $junit->tests);
        self::assertSame(1, $junit->failures);
    }

    public function testRepeatTakesPrecedenceOverRetry(): void
    {
        $process = $this->runParatestProcess('--repeat=2', '--retry=2');

        self::assertSame(RunnerInterface::FAILURE_EXIT, $process->getExitCode());
        self::assertStringContainsString('Options --repeat and --retry cannot be used together', $process->getOutput());
        // The main process and the worker trigger the same warning: it is reported once, as by PHPUnit
        self::assertStringContainsString('Tests: 2, Assertions: 1, Failures: 1, PHPUnit Warnings: 1, Skipped: 1.', $process->getOutput());
    }

    public function testInvalidRetryValueIsIgnored(): void
    {
        $process = $this->runParatestProcess('--retry=abc');

        self::assertSame(RunnerInterface::FAILURE_EXIT, $process->getExitCode());
        self::assertStringContainsString('Option "--retry abc" ignored because "abc" is not a positive integer', $process->getOutput());
        self::assertStringContainsString('Tests: 1, Assertions: 1, Failures: 1, PHPUnit Warnings: 1.', $process->getOutput());
    }

    /**
     * Invalid or conflicting --retry/--repeat values trigger PHPUnit warnings: run ParaTest in its own
     * process on the flaky fixture so that those warnings do not leak into this test run
     *
     * @param non-empty-string ...$options
     */
    private function runParatestProcess(string ...$options): Process
    {
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'paratest',
            '--no-configuration',
            ...$options,
            $this->fixture('retry_repeat_cli' . DIRECTORY_SEPARATOR . 'FlakyTest.php'),
        ]);
        $process->run();

        return $process;
    }

    /** @return iterable<string, array{non-empty-string, bool, int}> */
    public static function provideRepeat(): iterable
    {
        yield 'test file' => ['retry_repeat_cli' . DIRECTORY_SEPARATOR . 'PlainTest.php', false, 6];
        yield 'test file, functional' => ['retry_repeat_cli' . DIRECTORY_SEPARATOR . 'PlainTest.php', true, 6];
        yield 'phpt file' => ['phpt', false, 3];
        yield 'data providers, functional' => ['function_parallelization_tests', true, 60];
    }

    /** @param non-empty-string $path */
    #[DataProvider('provideRepeat')]
    public function testRepeatRunsEachTestNTimes(string $path, bool $functional, int $expectedTests): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']         = $this->fixture($path);
        $this->bareOptions['--functional'] = $functional;
        $this->bareOptions['--repeat']     = '3';
        $this->bareOptions['--log-junit']  = $outputFile;

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $this->runRunner()->exitCode);
        self::assertSame($expectedTests, TestSuite::fromFile(new SplFileInfo($outputFile))->tests);
    }

    /** @return iterable<string, array{bool}> */
    public static function provideFunctional(): iterable
    {
        yield 'per file' => [false];
        yield 'functional' => [true];
    }

    #[DataProvider('provideFunctional')]
    public function testRepeatWithShardsRunsEachTestNTimesAcrossShards(bool $functional): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']         = $this->fixture('multi_method_tests');
        $this->bareOptions['--functional'] = $functional;
        $this->bareOptions['--repeat']     = '2';
        $this->bareOptions['--log-junit']  = $outputFile;

        $tests = 0;
        foreach (['1/2', '2/2'] as $shard) {
            $this->bareOptions['--shard'] = $shard;
            self::assertSame(RunnerInterface::SUCCESS_EXIT, $this->runRunner()->exitCode);
            $tests += TestSuite::fromFile(new SplFileInfo($outputFile))->tests;
        }

        self::assertSame(28, $tests);
    }

    public function testLineFeedInDataSetName(): void
    {
        $this->bareOptions['path']         = $this->fixture('line_feed_in_data_set_name');
        $this->bareOptions['--functional'] = true;

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     2
Runtime:       PHP %s

...                                                                 3 / 3 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testFunctionalParallelizationWithJunitLogging(): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']             = $this->fixture('function_parallelization_tests');
        $this->bareOptions['--processes']      = '1';
        $this->bareOptions['--functional']     = true;
        $this->bareOptions['--max-batch-size'] = 1;
        $this->bareOptions['--log-junit']      = $outputFile;

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     1
Runtime:       PHP %s

....................                                              20 / 20 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[Group('github')]
    public function testLongDataProviderShouldNotFillUnexpectedOutputFile(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH853' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $runnerResult                         = $this->runRunner();

        self::assertStringNotContainsString('101 / 1000 ( 10%)  202 / 1000 ( 20%)', $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[Group('github')]
    public function testCliOptionsThatCouldBeUsedMultipleTimes(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH857' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--group']         = [
            'one',
            'two',
        ];

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     %s
Runtime:       PHP %s
Configuration: %s

..                                                                  2 / 2 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[Group('github')]
    public function testBaselineIsRespected(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH869' . DIRECTORY_SEPARATOR . 'phpunit.xml');

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     %s
Runtime:       PHP %s
Configuration: %s

..                                                                  2 / 2 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    #[Group('github')]
    public function testDeprecationsShouldNotRaiseException(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH915' . DIRECTORY_SEPARATOR . 'phpunit.xml');

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     %s
Runtime:       PHP %s
Configuration: %s

.                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testExtensionMustRunBeforeDataProvider(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('extension_run_before_data_provider' . DIRECTORY_SEPARATOR . 'phpunit.xml');

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<EOF
Processes:     %s
Runtime:       PHP %s
Configuration: {$this->bareOptions['--configuration']}

.                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

OK%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testControlGarbageCollector(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('garbage_collection' . DIRECTORY_SEPARATOR . 'phpunit.xml');

        $runnerResult = $this->runRunner();

        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    /** @param non-empty-string $processes */
    #[DataProvider('provideProcessesAndFunctional')]
    public function testDependenciesWithinAClassAreResolved(string $processes, bool $functional): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('depends_intra_class' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--processes']     = $processes;
        if ($functional) {
            $this->bareOptions['--functional'] = true;
        }

        $runnerResult = $this->runRunner();

        self::assertMatchesRegularExpression('/^\.{4} +4 \/ 4 \(100%\)$/m', $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    public function testDependenciesWithinAClassAreNotResolvedWhenDisabled(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('depends_intra_class' . DIRECTORY_SEPARATOR . 'phpunit-ignore-dependencies.xml');
        $this->bareOptions['--processes']     = '1';

        $runnerResult = $this->runRunner();

        self::assertMatchesRegularExpression('/^S\.S\. +4 \/ 4 \(100%\)$/m', $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    /** @return iterable<string, array{non-empty-string, bool}> */
    public static function provideProcessesAndFunctional(): iterable
    {
        yield 'one process' => ['1', false];
        yield 'two processes' => ['2', false];
        yield 'functional, one process' => ['1', true];
        yield 'functional, a process per test' => ['4', true];
    }

    /**
     * The fixture has 12 files and 15 tests: a process per work item spreads them all over different workers
     *
     * @param non-empty-string      $processes
     * @param non-empty-string|null $maxBatchSize
     */
    #[DataProvider('provideDependenciesAcrossWorkItems')]
    public function testDependenciesAcrossWorkItemsAreResolved(string $processes, bool $functional, ?string $maxBatchSize): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('depends_across_items' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--processes']     = $processes;
        if ($maxBatchSize !== null) {
            $this->bareOptions['--max-batch-size'] = $maxBatchSize;
        }

        if ($functional) {
            $this->bareOptions['--functional'] = true;
        }

        $runnerResult = $this->runRunner();

        self::assertMatchesRegularExpression('/^\.{15} +15 \/ 15 \(100%\)$/m', $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    /** @return iterable<string, array{non-empty-string, bool, non-empty-string|null}> */
    public static function provideDependenciesAcrossWorkItems(): iterable
    {
        yield 'a process per file' => ['12', false, null];
        yield 'a process per test' => ['15', true, null];
        yield 'a process per file, max batch size 1' => ['12', false, '1'];
        yield 'a process per test, max batch size 1' => ['15', true, '1'];
        yield 'one process, max batch size 1' => ['1', false, '1'];
        yield 'functional, one process, max batch size 1' => ['1', true, '1'];
    }

    /**
     * As in a single PHPUnit process, a dependency running earlier in the natural order passes: only
     * the 5 tests declared before their dependencies are skipped
     *
     * @param non-empty-string $processes
     */
    #[DataProvider('provideDependenciesAcrossWorkItemsWhenNotResolved')]
    public function testDependenciesAcrossWorkItemsShareAWorkerWhenNotResolved(string $processes, bool $functional): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('depends_across_items' . DIRECTORY_SEPARATOR . 'phpunit-ignore-dependencies.xml');
        $this->bareOptions['--processes']     = $processes;
        if ($functional) {
            $this->bareOptions['--functional'] = true;
        }

        $runnerResult = $this->runRunner();

        self::assertSame(1, preg_match('/^([.S]{15}) +15 \/ 15 \(100%\)$/m', $runnerResult->output, $matches), $runnerResult->output);
        self::assertSame(5, substr_count($matches[1], 'S'), $runnerResult->output);
        self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    /** @return iterable<string, array{non-empty-string, bool}> */
    public static function provideDependenciesAcrossWorkItemsWhenNotResolved(): iterable
    {
        yield 'a process per file' => ['12', false];
        yield 'a process per test' => ['15', true];
    }

    /** @param non-empty-string $distribution */
    #[DataProvider('provideShardsWithDependencies')]
    public function testDependenciesAcrossWorkItemsAreResolvedInEachShard(string $distribution, int $totalShards, bool $functional): void
    {
        $this->bareOptions['--configuration']           = $this->fixture('depends_across_items' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--processes']               = '15';
        $this->bareOptions['--shard-test-distribution'] = $distribution;
        if ($functional) {
            $this->bareOptions['--functional'] = true;
        }

        $executedTests = 0;
        for ($shard = 1; $shard <= $totalShards; ++$shard) {
            $this->bareOptions['--shard'] = $shard . '/' . $totalShards;

            $runnerResult = $this->runRunner();

            self::assertSame(1, preg_match('/^(\.*) +(\d+) \/ \2 \(100%\)$/m', $runnerResult->output, $matches), $runnerResult->output);
            self::assertSame((int) $matches[2], strlen($matches[1]), $runnerResult->output);
            self::assertEquals(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);

            $executedTests += (int) $matches[2];
        }

        self::assertSame(15, $executedTests);
    }

    /**
     * As on CI: a full run records the history, then every shard starts from that same history
     */
    #[DataProvider('provideFunctional')]
    public function testDurationShardsRunEveryTestOnce(bool $functional): void
    {
        $cacheDirectory = $this->tmpDir . DIRECTORY_SEPARATOR . 'cache';
        $historyFile    = $cacheDirectory . DIRECTORY_SEPARATOR . 'test-run-history';
        $historyBackup  = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-run-history.backup';

        $this->bareOptions['--configuration']   = $this->fixture('depends_across_items' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--cache-directory'] = $cacheDirectory;
        $this->bareOptions['--functional']      = $functional;

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $this->runRunner()->exitCode);
        self::assertTrue(copy($historyFile, $historyBackup));

        $this->bareOptions['--shard-test-distribution'] = 'duration';

        $executedTests = 0;
        foreach (['1/3', '2/3', '3/3'] as $shard) {
            self::assertTrue(copy($historyBackup, $historyFile));
            $this->bareOptions['--shard'] = $shard;

            $runnerResult = $this->runRunner();

            self::assertSame(1, preg_match('/^(\.*) +(\d+) \/ \2 \(100%\)$/m', $runnerResult->output, $matches), $runnerResult->output);
            self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);

            $executedTests += (int) $matches[2];
        }

        self::assertSame(15, $executedTests);
    }

    /** @return iterable<string, array{non-empty-string, int, bool}> */
    public static function provideShardsWithDependencies(): iterable
    {
        foreach (['sequential', 'round-robin', 'random'] as $distribution) {
            foreach ([2, 3] as $totalShards) {
                yield "$distribution, $totalShards shards" => [$distribution, $totalShards, false];
                yield "functional, $distribution, $totalShards shards" => [$distribution, $totalShards, true];
            }
        }
    }

    public function testOrderByCache(): void
    {
        $resultCacheFile = $this->fixture('order_by') . DIRECTORY_SEPARATOR . '.phpunit.result.cache';
        if (is_file($resultCacheFile)) {
            unlink($resultCacheFile);
        }

        $this->bareOptions['--configuration'] = $this->fixture('order_by' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--processes']     = '1';
        $this->bareOptions['--order-by']      = 'defects';

        $expectedOutput = static function (string $order): string {
            return 'Processes:     %s
Runtime:       PHP %s
Configuration: %s

' . $order . '                                                                  2 / 2 (100%)

Time: %s, Memory: %s MB

There was 1 failure:

1) ParaTest\Tests\fixtures\order_by\BFailingTest::testFailure
Failed asserting that false is true.

%s/test/fixtures/order_by/BFailingTest.php:14

FAILURES!
%s
';
        };

        $runnerResult = $this->runRunner();

        self::assertStringMatchesFormat($expectedOutput('.F'), $runnerResult->output);
        self::assertEquals(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);

        self::assertFileExists($resultCacheFile);

        $runnerResult = $this->runRunner();

        self::assertStringMatchesFormat($expectedOutput('F.'), $runnerResult->output);
        self::assertEquals(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);
    }

    public function testTimeLimit(): void
    {
        $this->bareOptions['path']                 = $this->fixture('time_limit' . DIRECTORY_SEPARATOR . 'SleepTest.php');
        $this->bareOptions['--enforce-time-limit'] = true;
        $this->bareOptions['--default-time-limit'] = 1;

        $expectedOutput = <<<'EOF'
Processes:     %s
Runtime:       PHP %s

R                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

There was 1 risky test:

1) ParaTest\Tests\fixtures\time_limit\SleepTest::testsleep
* This test was aborted after 1 second

* This test did not perform any assertions%a
EOF;

        $runnerResult = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
    }

    public function testOpenCloverCodeCoverage(): void
    {
        $tmpDir         = (new TmpDirCreator())->create();
        $opencloverFile = $tmpDir . DIRECTORY_SEPARATOR . 'openclover.xml';

        $this->bareOptions = [
            '--configuration' => $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH976' . DIRECTORY_SEPARATOR . 'phpunit.xml'),
            '--coverage-openclover' => $opencloverFile,
        ];

        $runnerResult = $this->runRunner();

        self::assertStringContainsString('Generating code coverage report in OpenClover XML format ... done', $runnerResult->output);

        $expectedXml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<coverage clover="%s" generated="%d">
  <project timestamp="%d" name="OpenClover Coverage">
    <metrics files="2" loc="30" ncloc="28" classes="2" complexity="2" elements="4" coveredelements="4" conditionals="0" coveredconditionals="0" statements="2" coveredstatements="2" methods="2" coveredmethods="2"/>
    <package name="ParaTest\Tests\fixtures\github\GH976">
      <metrics complexity="2" elements="4" coveredelements="4" conditionals="0" coveredconditionals="0" statements="2" coveredstatements="2" methods="2" coveredmethods="2"/>
      <file name="SomethingOne.php" path="%s/test/fixtures/github/GH976/SomethingOne.php">
        <metrics loc="15" ncloc="14" classes="1" complexity="1" elements="2" coveredelements="2" conditionals="0" coveredconditionals="0" statements="1" coveredstatements="1" methods="1" coveredmethods="1"/>
        <class name="SomethingOne">
          <metrics complexity="1" elements="2" coveredelements="2" conditionals="0" coveredconditionals="0" statements="1" coveredstatements="1" methods="1" coveredmethods="1"/>
        </class>
        <line num="10" type="method" complexity="1" count="1" signature="easy(): bool" visibility="public"/>
        <line num="12" type="stmt" count="1"/>
      </file>
      <file name="SomethingTwo.php" path="%s/test/fixtures/github/GH976/SomethingTwo.php">
        <metrics loc="15" ncloc="14" classes="1" complexity="1" elements="2" coveredelements="2" conditionals="0" coveredconditionals="0" statements="1" coveredstatements="1" methods="1" coveredmethods="1"/>
        <class name="SomethingTwo">
          <metrics complexity="1" elements="2" coveredelements="2" conditionals="0" coveredconditionals="0" statements="1" coveredstatements="1" methods="1" coveredmethods="1"/>
        </class>
        <line num="10" type="method" complexity="1" count="1" signature="easy(): bool" visibility="public"/>
        <line num="12" type="stmt" count="1"/>
      </file>
    </package>
  </project>
</coverage>
XML;

        self::assertFileMatchesFormat($expectedXml, $opencloverFile);
    }

    public function testShardsWithExtendedAssertions(): void
    {
        $junitOutputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'junit-shards.xml';

        $this->bareOptions['--configuration'] = $this->fixture('phpunit-common_results.xml');
        $this->bareOptions['--shard']         = '1/2';
        $this->bareOptions['--processes']     = '2';
        $this->bareOptions['--log-junit']     = $junitOutputFile;
        $this->bareOptions['--verbose']       = true;

        $runnerResult = $this->runRunner();

        // Extended output assertions
        // Note: common_results fixture contains intentional errors/failures, so exit code will be 2
        self::assertSame(RunnerInterface::EXCEPTION_EXIT, $runnerResult->exitCode);

        // Check that shard info is displayed in verbose output
        self::assertStringContainsString('Shard:         1/2', $runnerResult->output);
        self::assertStringContainsString('Processes:     2', $runnerResult->output);

        // Verify that some tests were run (shard 1/2 should run approximately half the tests)
        self::assertStringContainsString('4 / 4 (100%)', $runnerResult->output);
        self::assertStringContainsString('ERRORS!', $runnerResult->output); // Expected due to fixture content

        // Verify final summary shows successful execution
        self::assertStringContainsString('Time:', $runnerResult->output);
        self::assertStringContainsString('Memory:', $runnerResult->output);

        // Extended jUnit log assertions
        self::assertFileExists($junitOutputFile);
        $junitContent = file_get_contents($junitOutputFile);
        self::assertNotFalse($junitContent, 'JUnit file should be readable');

        // Parse XML and verify structure
        $xml = simplexml_load_string($junitContent);
        self::assertNotFalse($xml, 'JUnit XML should be valid');

        // Access the actual testsuite element (not testsuites)
        $testsuite = $xml->testsuite[0];

        // Verify testsuite attributes
        self::assertGreaterThan(0, (int) $testsuite['tests'], 'Should have executed some tests in shard 1/2');
        self::assertLessThan(7, (int) $testsuite['tests'], 'Should not have executed all 7 tests (only shard 1/2)');
        // Note: common_results fixture has intentional failures and errors, so we expect some
        self::assertGreaterThanOrEqual(0, (int) $testsuite['failures'], 'May have failures due to fixture content');
        self::assertGreaterThanOrEqual(0, (int) $testsuite['errors'], 'May have errors due to fixture content');

        // Verify testcase elements exist (they're nested within testsuite elements)
        $allTestcases = [];
        foreach ($testsuite->testsuite as $subTestsuite) {
            foreach ($subTestsuite->testcase as $testcase) {
                $allTestcases[] = $testcase;
            }
        }

        self::assertGreaterThan(0, count($allTestcases), 'Should have testcase elements in XML');

        // Verify each testcase has required attributes
        foreach ($allTestcases as $testcase) {
            self::assertNotEmpty((string) $testcase['name'], 'Each testcase should have a name');
            self::assertNotEmpty((string) $testcase['class'], 'Each testcase should have a class');
            self::assertGreaterThanOrEqual(0, (float) $testcase['time'], 'Each testcase should have a valid time');
        }

        // Now test shard 2/2 to ensure complementary behavior
        $junitOutputFile2 = $this->tmpDir . DIRECTORY_SEPARATOR . 'junit-shards2.xml';

        $this->bareOptions['--shard']     = '2/2';
        $this->bareOptions['--log-junit'] = $junitOutputFile2;

        $runnerResult2 = $this->runRunner();

        // Extended assertions for shard 2/2
        // Note: shard 2/2 gets the success/warning/skipped tests, so exit code is 0
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult2->exitCode);
        self::assertStringContainsString('Shard:         2/2', $runnerResult2->output);

        // Extended jUnit log assertions for shard 2/2
        self::assertFileExists($junitOutputFile2);
        $junitContent2 = file_get_contents($junitOutputFile2);
        self::assertNotFalse($junitContent2, 'Second JUnit file should be readable');

        $xml2 = simplexml_load_string($junitContent2);
        self::assertNotFalse($xml2, 'Second JUnit XML should be valid');

        // Access the testsuite element for shard 2/2
        $testsuite2 = $xml2->testsuite[0];

        // Verify that both shards together cover all tests
        $totalTestsFromShards = (int) $testsuite['tests'] + (int) $testsuite2['tests'];
        self::assertSame(7, $totalTestsFromShards, 'Both shards together should run all 7 tests');

        // Verify no overlap - collect test names from both shards
        $shard1Tests = [];
        $shard2Tests = [];

        foreach ($testsuite->testsuite as $subTestsuite) {
            foreach ($subTestsuite->testcase as $testcase) {
                $testId        = (string) $testcase['class'] . '::' . (string) $testcase['name'];
                $shard1Tests[] = $testId;
            }
        }

        foreach ($testsuite2->testsuite as $subTestsuite) {
            foreach ($subTestsuite->testcase as $testcase) {
                $testId        = (string) $testcase['class'] . '::' . (string) $testcase['name'];
                $shard2Tests[] = $testId;
            }
        }

        $intersection = array_intersect($shard1Tests, $shard2Tests);
        self::assertEmpty($intersection, 'Shards should not have overlapping tests');

        // Verify all tests are covered between both shards
        $allTests = array_merge($shard1Tests, $shard2Tests);
        self::assertSame(7, count($allTests), 'All 7 tests should be distributed between the 2 shards');
    }

    #[Group('github')]
    public function testShardOnDataProviderShouldReturnCorrectSum(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH1120' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        $this->bareOptions['--shard']         = '2/2';
        $this->bareOptions['--processes']     = '2';

        $expectedOutput = <<<'EOF'
Processes:     %s
Shard:         2/2
Distribution:  sequential
Runtime:       PHP %s
Configuration: %s/test/fixtures/github/GH1120/phpunit.xml

....                                                                4 / 4 (100%)

Time: %s, Memory: %s MB%a
EOF;

        $runnerResult = $this->runRunner();

        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
    }

    #[Group('github')]
    public function testDeprecationTriggerSpecsAreRespected(): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('github' . DIRECTORY_SEPARATOR . 'GH1081' . DIRECTORY_SEPARATOR . 'phpunit.xml');

        $runnerResult = $this->runRunner();

        $expectedOutput = <<<'EOF'
Processes:     %s
Runtime:       PHP %s
Configuration: %s

D                                                                   1 / 1 (100%)

Time: %s, Memory: %s MB

1 test triggered 1 deprecation:

1) %s/test/fixtures/github/GH1081/ClassWithDeprecation.php:14
bar

Triggered by:

* ParaTest\Tests\fixtures\github\GH1081\TestCaseWithDeprecationTest::testWithDeprecation
  %s/test/fixtures/github/GH1081/TestCaseWithDeprecationTest.php:12

OK, but there were issues!%a
EOF;
        self::assertStringMatchesFormat($expectedOutput, $runnerResult->output);
        self::assertEquals(RunnerInterface::FAILURE_EXIT, $runnerResult->exitCode);
    }

    public function testSameIssueTriggeredInMultipleProcessesIsReportedOnce(): void
    {
        $this->bareOptions['path']                   = $this->fixture('same_issue_in_multiple_processes');
        $this->bareOptions['--display-deprecations'] = true;
        $this->bareOptions['--display-notices']      = true;
        $this->bareOptions['--display-warnings']     = true;

        $runnerResult = $this->runRunner();

        self::assertStringContainsString('2 tests triggered 1 deprecation:', $runnerResult->output);
        self::assertStringContainsString('2 tests triggered 1 notice:', $runnerResult->output);
        self::assertStringContainsString('2 tests triggered 1 warning:', $runnerResult->output);
        self::assertStringContainsString('SecondTest::testIssues (2 times)', $runnerResult->output);
        self::assertStringContainsString('Warnings: 1, Deprecations: 1, Notices: 1', $runnerResult->output);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    public function testProcessIsolation(): void
    {
        $this->bareOptions['path']                = $this->fixture('process_isolation' . DIRECTORY_SEPARATOR . 'FooTest.php');
        $this->bareOptions['--process-isolation'] = true;

        $runnerResult = $this->runRunner();
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode);
    }

    /** @return iterable<string, array{list<non-empty-string>, ?non-empty-string, int}> */
    public static function provideFailOnDeprecationByTrigger(): iterable
    {
        $triggers = ['self', 'direct', 'indirect'];

        foreach ($triggers as $failOn) {
            foreach ($triggers as $test) {
                $exitCode = $failOn === $test ? RunnerInterface::FAILURE_EXIT : RunnerInterface::SUCCESS_EXIT;

                yield "fail on $failOn, $test deprecation" => [["--fail-on-$failOn-deprecation"], $test, $exitCode];
            }

            // All the tests run, each kind of deprecation in a different process
            yield "fail on $failOn, all deprecations" => [["--fail-on-$failOn-deprecation"], null, RunnerInterface::FAILURE_EXIT];
        }

        foreach ($triggers as $doNotFailOn) {
            foreach ($triggers as $test) {
                $exitCode = $doNotFailOn === $test ? RunnerInterface::SUCCESS_EXIT : RunnerInterface::FAILURE_EXIT;

                yield "do not fail on $doNotFailOn, $test deprecation" => [['--fail-on-deprecation', "--do-not-fail-on-$doNotFailOn-deprecation"], $test, $exitCode];
            }
        }

        yield 'no option, all deprecations' => [[], null, RunnerInterface::SUCCESS_EXIT];
        yield 'do not fail on any, all deprecations' => [
            ['--fail-on-deprecation', '--do-not-fail-on-self-deprecation', '--do-not-fail-on-direct-deprecation', '--do-not-fail-on-indirect-deprecation'],
            null,
            RunnerInterface::SUCCESS_EXIT,
        ];
    }

    /**
     * @param list<non-empty-string> $options
     * @param ?non-empty-string      $test
     */
    #[DataProvider('provideFailOnDeprecationByTrigger')]
    public function testFailOnDeprecationByTrigger(array $options, ?string $test, int $expectedExitCode): void
    {
        $this->bareOptions['--configuration'] = $this->fixture('deprecation_triggers' . DIRECTORY_SEPARATOR . 'phpunit.xml');
        if ($test !== null) {
            $this->bareOptions['path'] = $this->fixture('deprecation_triggers' . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . ucfirst($test) . 'DeprecationTest.php');
        }

        foreach ($options as $option) {
            $this->bareOptions[$option] = true;
        }

        $runnerResult = $this->runRunner();

        self::assertSame($expectedExitCode, $runnerResult->exitCode, $runnerResult->output);
    }

    /** @return iterable<string, array{bool, ?non-empty-string, non-empty-string, int}> */
    public static function provideExcludeFilter(): iterable
    {
        foreach (['per file' => false, 'functional' => true] as $mode => $functional) {
            // testTwo, testThree, testTen, testTwelve and testThirteen are excluded
            yield "$mode, exclude filter only" => [$functional, null, 'testT', 9];
            yield "$mode, with filter" => [$functional, 'AlphaTest', 'testTwo', 2];
            yield "$mode, excluding whole classes" => [$functional, null, 'AlphaTest|BravoTest', 9];
        }
    }

    /**
     * @param ?non-empty-string $filter
     * @param non-empty-string  $excludeFilter
     */
    #[DataProvider('provideExcludeFilter')]
    public function testExcludeFilter(bool $functional, ?string $filter, string $excludeFilter, int $expectedTests): void
    {
        $outputFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'test-output.xml';

        $this->bareOptions['path']             = $this->fixture('multi_method_tests');
        $this->bareOptions['--functional']     = $functional;
        $this->bareOptions['--exclude-filter'] = $excludeFilter;
        $this->bareOptions['--log-junit']      = $outputFile;
        if ($filter !== null) {
            $this->bareOptions['--filter'] = $filter;
        }

        $runnerResult = $this->runRunner();

        self::assertStringContainsString(sprintf('%1$s / %1$s (100%%)', $expectedTests), $runnerResult->output);
        // The workers must exclude the same tests the progress counts, or they run more of them
        self::assertSame($expectedTests, TestSuite::fromFile(new SplFileInfo($outputFile))->tests);
        self::assertSame(RunnerInterface::SUCCESS_EXIT, $runnerResult->exitCode, $runnerResult->output);
    }

    private static function sorted(string $from): string
    {
        $from = explode(PHP_EOL, $from);
        sort($from);

        return implode(PHP_EOL, $from);
    }
}
