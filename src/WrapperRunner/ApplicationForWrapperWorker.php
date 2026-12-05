<?php

declare(strict_types=1);

namespace ParaTest\WrapperRunner;

use ParaTest\RunnerInterface;
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Event\TestSuite\TestSuiteBuilder;
use PHPUnit\Framework\TestSuite;
use PHPUnit\Logging\JUnit\JunitXmlLogger;
use PHPUnit\Logging\TeamCity\TeamCityLogger;
use PHPUnit\Logging\TestDox\TestResultCollector;
use PHPUnit\Runner\Baseline\CannotLoadBaselineException;
use PHPUnit\Runner\Baseline\Reader;
use PHPUnit\Runner\CodeCoverage;
use PHPUnit\Runner\DeprecationCollector\Facade as DeprecationCollector;
use PHPUnit\Runner\ErrorHandler;
use PHPUnit\Runner\ExecutionOrder\ReorderPipeline;
use PHPUnit\Runner\ExecutionOrder\Stage\ResolveDependencies;
use PHPUnit\Runner\Extension\ExtensionBootstrapper;
use PHPUnit\Runner\Extension\ExtensionFacade;
use PHPUnit\Runner\Extension\PharLoader;
use PHPUnit\Runner\Filter\Factory;
use PHPUnit\Runner\GarbageCollection\GarbageCollectionHandler;
use PHPUnit\Runner\RandomNumberGeneratorSeeder;
use PHPUnit\Runner\Receipt\OutcomeBuilder;
use PHPUnit\Runner\TestRunHistory\DefaultTestRunHistory;
use PHPUnit\Runner\TestRunHistory\TestRunHistoryHandler;
use PHPUnit\Runner\TestSuiteLoader;
use PHPUnit\Runner\TestSuiteSorter;
use PHPUnit\TestRunner\IssueFilter;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use PHPUnit\TextUI\Configuration\Builder;
use PHPUnit\TextUI\Configuration\CodeCoverageFilterRegistry;
use PHPUnit\TextUI\Configuration\Configuration;
use PHPUnit\TextUI\Configuration\PhpHandler;
use PHPUnit\TextUI\Output\Default\ProgressPrinter\ProgressPrinter;
use PHPUnit\TextUI\Output\Default\UnexpectedOutputPrinter;
use PHPUnit\TextUI\Output\DefaultPrinter;
use PHPUnit\TextUI\Output\NullPrinter;
use PHPUnit\TextUI\ShellExitCodeCalculator;
use PHPUnit\TextUI\TestSuiteFilterProcessor;
use PHPUnit\Util\ExcludeList;
use SebastianBergmann\Timer\Timer;

use function assert;
use function class_exists;
use function explode;
use function file_put_contents;
use function function_exists;
use function is_file;
use function method_exists;
use function serialize;
use function str_contains;
use function str_ends_with;
use function strpos;
use function substr;

/**
 * @internal
 *
 * @codeCoverageIgnore
 */
final class ApplicationForWrapperWorker
{
    private bool $hasBeenBootstrapped = false;
    private Configuration $configuration;
    private TestResultCollector $testdoxResultCollector;
    private Timer $timer;

    /** @param list<string> $argv */
    public function __construct(
        private readonly array $argv,
        private readonly string $progressFile,
        private readonly string $unexpectedOutputFile,
        private readonly string $testResultFile,
        private readonly ?string $resultCacheFile,
        private readonly ?string $teamcityFile,
        private readonly ?string $testdoxFile,
    ) {
    }

    public function runTest(string $testPath): int
    {
        $null   = strpos($testPath, "\0");
        $filter = null;
        if ($null !== false) {
            $filter = new Factory();
            $name   = substr($testPath, $null + 1);
            assert($name !== '');
            $filter->addIncludeNameFilter($name);

            $testPath = substr($testPath, 0, $null);
        }

        $this->bootstrap();
        $emitter = EventFacade::emitter();

        $numberOfRuns = $this->configuration->repeat();
        // the --repeat CLI option takes precedence over the --retry CLI option
        $maxAttempts = $numberOfRuns > 1 ? 1 : $this->configuration->retry();

        if (is_file($testPath) && str_ends_with($testPath, '.phpt')) {
            $testSuite = TestSuite::empty($testPath, $emitter);
            $testSuite->addTestFile($testPath, [], $numberOfRuns, $maxAttempts);
        } else {
            $testSuiteRefl = (new TestSuiteLoader())->load($testPath);
            $testSuite     = TestSuite::fromClassReflector($testSuiteRefl, $emitter, [], $numberOfRuns, $maxAttempts);
        }

        $emitter->testSuiteLoaded(
            TestSuiteBuilder::from($testSuite),
        );

        $emitter->testRunnerStarted();

        (new RandomNumberGeneratorSeeder($this->configuration))->seed();

        // The tests of a class must run after the ones they depend on, as PHPUnit does:
        // the order across classes is already decided by the SuiteLoader
        if ($this->configuration->resolveDependencies()) {
            (new TestSuiteSorter())->apply($testSuite, new ReorderPipeline([new ResolveDependencies()]));
        }

        (new TestSuiteFilterProcessor($emitter))->process($this->configuration, $testSuite);

        if ($filter !== null) {
            $testSuite->injectFilter($filter);

            $emitter->testSuiteFiltered(
                TestSuiteBuilder::from($testSuite),
            );
        }

        $emitter->testRunnerExecutionStarted(
            TestSuiteBuilder::from($testSuite),
        );

        $testSuite->run();

        return TestResultFacade::result()->wasSuccessful()
            ? RunnerInterface::SUCCESS_EXIT
            : RunnerInterface::FAILURE_EXIT;
    }

    private function bootstrap(): void
    {
        if ($this->hasBeenBootstrapped) {
            return;
        }

        ExcludeList::addDirectory(__DIR__);
        $emitter = EventFacade::emitter();
        $emitter->applicationStarted();
        $this->timer = new Timer();
        $this->timer->start();

        $this->configuration = (new Builder())->build($this->argv);

        (new PhpHandler($emitter))->handle($this->configuration->php());

        if ($this->configuration->hasBootstrap()) {
            $bootstrapFilename = $this->configuration->bootstrap();
            include_once $bootstrapFilename;
            $emitter->testRunnerBootstrapFinished($bootstrapFilename);
        }

        $extensionRequiresCodeCoverageCollection = false;
        if (! $this->configuration->noExtensions()) {
            // @phpstan-ignore method.deprecated (can be removed when dropping support for PHPUnit 13)
            if ($this->configuration->hasPharExtensionDirectory()) {
                (new PharLoader($emitter))->loadPharExtensionsInDirectory(
                    // @phpstan-ignore method.deprecated (can be removed when dropping support for PHPUnit 13)
                    $this->configuration->pharExtensionDirectory(),
                );
            }

            $extensionFacade       = new ExtensionFacade();
            $extensionBootstrapper = new ExtensionBootstrapper(
                $this->configuration,
                $extensionFacade,
                $emitter,
            );

            foreach ($this->configuration->extensionBootstrappers() as $bootstrapper) {
                $extensionBootstrapper->bootstrap(
                    $bootstrapper['className'],
                    $bootstrapper['parameters'],
                );
            }

            $extensionRequiresCodeCoverageCollection = $extensionFacade->requiresCodeCoverageCollection();
        }

        if ($this->configuration->hasLogfileJunit()) {
            new JunitXmlLogger(
                DefaultPrinter::from($this->configuration->logfileJunit()),
                EventFacade::instance(),
            );
        }

        $printer = new ProgressPrinterOutput(
            DefaultPrinter::from($this->progressFile),
            DefaultPrinter::from($this->unexpectedOutputFile),
        );

        new UnexpectedOutputPrinter($printer, EventFacade::instance());
        new ProgressPrinter(
            $printer,
            EventFacade::instance(),
            false,
            99999,
            $this->configuration->source(),
        );

        if (isset($this->teamcityFile)) {
            new TeamCityLogger(
                DefaultPrinter::from($this->teamcityFile),
                EventFacade::instance(),
            );
        }

        if (isset($this->testdoxFile)) {
            $this->testdoxResultCollector = new TestResultCollector(
                EventFacade::instance(),
                new IssueFilter($this->configuration->source()),
            );
        }

        TestResultFacade::init();
        DeprecationCollector::init();

        if (isset($this->resultCacheFile)) {
            new TestRunHistoryHandler(
                new DefaultTestRunHistory($this->resultCacheFile),
                EventFacade::instance(),
                $emitter,
                false,
            );
        }

        if ($this->configuration->controlGarbageCollector()) {
            new GarbageCollectionHandler(
                EventFacade::instance(),
                $this->configuration->numberOfTestsBeforeGarbageCollection(),
            );
        }

        if ($this->configuration->source()->useBaseline()) {
            $baselineFile = $this->configuration->source()->baseline();
            $baseline     = null;

            try {
                $baseline = (new Reader())->read($baselineFile);
            } catch (CannotLoadBaselineException $e) {
                $emitter->testRunnerTriggeredPhpunitWarning($e->getMessage());
            }

            if ($baseline !== null) {
                ErrorHandler::instance()->useBaseline($baseline);
            }
        }

        EventFacade::instance()->seal();

        CodeCoverage::instance()->init(
            $this->configuration,
            CodeCoverageFilterRegistry::instance(),
            $extensionRequiresCodeCoverageCollection,
        );

        $this->configureDeprecationTriggers($this->configuration);

        $this->hasBeenBootstrapped = true;
    }

    public function end(): void
    {
        if (! $this->hasBeenBootstrapped) {
            return;
        }

        EventFacade::emitter()->testRunnerExecutionFinished();
        EventFacade::emitter()->testRunnerFinished();

        $duration = $this->timer->stop()->asSeconds();
        CodeCoverage::instance()->generateReports(new NullPrinter(), $this->configuration);

        $result = TestResultFacade::result();
        if (isset($this->testdoxResultCollector)) {
            assert(isset($this->testdoxFile));

            file_put_contents($this->testdoxFile, serialize($this->testdoxResultCollector->testMethodsGroupedByClass()));
        }

        file_put_contents($this->testResultFile, serialize($result));

        $started     = true;
        $interrupted = TestResultFacade::wasInterrupted();
        $exitCode    = (new ShellExitCodeCalculator())->calculate($this->configuration, $result, $interrupted);
        $outcome     = (new OutcomeBuilder())->build(
            $result,
            $exitCode,
            $started,
            $interrupted,
            TestResultFacade::stopCondition(),
            $duration,
        );
        EventFacade::emitter()->applicationFinished($outcome);
    }

    private function configureDeprecationTriggers(Configuration $configuration): void
    {
        $deprecationTriggers = [
            'functions' => [],
            'methods'   => [],
        ];

        foreach ($configuration->source()->deprecationTriggers()['functions'] as $function) {
            assert(function_exists($function));
            $deprecationTriggers['functions'][] = $function;
        }

        foreach ($configuration->source()->deprecationTriggers()['methods'] as $method) {
            assert(str_contains($method, '::'));
            [$className, $methodName] = explode('::', $method);

            assert(class_exists($className));
            assert($methodName !== '');
            assert(method_exists($className, $methodName));
            $deprecationTriggers['methods'][] = [
                'className'  => $className,
                'methodName' => $methodName,
            ];
        }

        if ($deprecationTriggers === ['functions' => [], 'methods' => []]) {
            return;
        }

        ErrorHandler::instance()->useDeprecationTriggers($deprecationTriggers);
    }
}
