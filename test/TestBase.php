<?php

declare(strict_types=1);

namespace ParaTest\Tests;

use InvalidArgumentException;
use ParaTest\Options;
use ParaTest\RunnerInterface;
use ParaTest\WrapperRunner\WrapperRunner;
use PHPUnit\Event\Facade;
use PHPUnit\Framework\TestCase;
use PHPUnit\TestRunner\TestResult\Facade as TestResultFacade;
use PHPUnit\TextUI\Configuration\Registry;
use ReflectionProperty;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

use function file_exists;
use function getenv;
use function putenv;

use const DIRECTORY_SEPARATOR;

abstract class TestBase extends TestCase
{
    /** @var class-string<RunnerInterface> */
    protected string $runnerClass = WrapperRunner::class;
    /** @var array<non-empty-string, non-empty-string|list<non-empty-string>|bool|int|null> */
    protected array $bareOptions = [];
    /** @var non-empty-string */
    protected string $tmpDir;

    final protected function setUp(): void
    {
        $this->tmpDir = (new TmpDirCreator())->create();

        $this->setUpTest();
    }

    protected function setUpTest(): void
    {
    }

    /**
     * @param array<non-empty-string, non-empty-string|list<non-empty-string>|bool|int|null> $argv
     * @param non-empty-string|null                                                          $cwd
     */
    final protected function createOptionsFromArgv(array $argv, ?string $cwd = null): Options
    {
        // PHPUnit reports issues with the options, like deprecated ones, as events:
        // they must not end up in the PHPUnit run that runs this test
        return self::withIsolatedPhpunitEvents(fn (): Options => $this->buildOptions($argv, $cwd));
    }

    /**
     * @param array<non-empty-string, non-empty-string|list<non-empty-string>|bool|int|null> $argv
     * @param non-empty-string|null                                                          $cwd
     */
    private function buildOptions(array $argv, ?string $cwd = null): Options
    {
        $inputDefinition = new InputDefinition();
        Options::setInputDefinition($inputDefinition);

        if (! isset($argv['--configuration'])) {
            $argv['--no-configuration'] = true;
        }

        if (! isset($argv['--processes'])) {
            $argv['--processes'] = (string) PROCESSES_FOR_TESTS;
        }

        if (! isset($argv['--tmp-dir'])) {
            $argv['--tmp-dir'] = $this->tmpDir;
        }

        if (! isset($argv['--passthru-php'])) {
            $argv['--passthru-php'] = "'-d' 'zend.assertions=1'";
        }

        $input = new ArrayInput($argv, $inputDefinition);

        // Backup the global PHPUnit registry instance and restore after building the Options object,
        // or options set by tests will leak into all following tests.
        $configurationRegistry = new ReflectionProperty(Registry::class, 'instance');
        $registryBackup        = $configurationRegistry->getValue();

        try {
            return Options::fromConsoleInput($input, $cwd ?? __DIR__);
        } finally {
            $configurationRegistry->setValue(null, $registryBackup);
        }
    }

    final protected function runRunner(): RunnerResult
    {
        $output      = new BufferedOutput();
        $runnerClass = $this->runnerClass;

        // The Options are built with the same PHPUnit events as the run, like ParaTest does:
        // issues PHPUnit reports with the options are part of the result of the run
        $exitCode = self::withIsolatedPhpunitEvents(function () use ($runnerClass, $output): int {
            $options                              = $this->buildOptions($this->bareOptions);
            $shouldPutEnvForParatestTestingItSelf = $options->noTestTokens;
            $runner                               = new $runnerClass($options, $output);
            if ($shouldPutEnvForParatestTestingItSelf) {
                $prevToken       = getenv(Options::ENV_KEY_TOKEN);
                $prevUniqueToken = getenv(Options::ENV_KEY_UNIQUE_TOKEN);

                putenv(Options::ENV_KEY_TOKEN);
                putenv(Options::ENV_KEY_UNIQUE_TOKEN);
                unset($_SERVER[Options::ENV_KEY_TOKEN]);
                unset($_SERVER[Options::ENV_KEY_UNIQUE_TOKEN]);
            }

            $exitCode = $runner->run();

            if ($shouldPutEnvForParatestTestingItSelf) {
                putenv(Options::ENV_KEY_TOKEN . '=' . $prevToken);
                putenv(Options::ENV_KEY_UNIQUE_TOKEN . '=' . $prevUniqueToken);
                $_SERVER[Options::ENV_KEY_TOKEN]        = $prevToken;
                $_SERVER[Options::ENV_KEY_UNIQUE_TOKEN] = $prevUniqueToken;
            }

            return $exitCode;
        });

        return new RunnerResult($exitCode, $output->fetch());
    }

    /**
     * @param callable(): T $callback
     *
     * @return T
     *
     * @template T
     */
    private static function withIsolatedPhpunitEvents(callable $callback): mixed
    {
        $facade          = new ReflectionProperty(Facade::class, 'instance');
        $facadeBackup    = $facade->getValue();
        $collector       = new ReflectionProperty(TestResultFacade::class, 'collector');
        $collectorBackup = $collector->getValue();
        $facade->setValue(null, null);
        $collector->setValue(null, null);
        try {
            return $callback();
        } finally {
            $facade->setValue(null, $facadeBackup);
            $collector->setValue(null, $collectorBackup);
        }
    }

    /**
     * @param non-empty-string $fixture
     *
     * @return non-empty-string
     */
    final protected function fixture(string $fixture): string
    {
        $fixture = FIXTURES . DIRECTORY_SEPARATOR . $fixture;
        if (! file_exists($fixture)) {
            throw new InvalidArgumentException("Fixture {$fixture} not found");
        }

        return $fixture;
    }
}
