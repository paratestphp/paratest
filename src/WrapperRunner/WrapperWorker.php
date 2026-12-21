<?php

declare(strict_types=1);

namespace ParaTest\WrapperRunner;

use ParaTest\Options;
use SplFileInfo;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

use function array_map;
use function assert;
use function clearstatcache;
use function count;
use function fclose;
use function file_get_contents;
use function filesize;
use function fopen;
use function fread;
use function function_exists;
use function implode;
use function is_array;
use function is_resource;
use function is_string;
use function posix_mkfifo;
use function serialize;
use function sprintf;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function strlen;
use function touch;
use function uniqid;
use function unlink;

use const DIRECTORY_SEPARATOR;

/** @internal */
final class WrapperWorker
{
    public const string COMMAND_EXIT = "EXIT\n";

    public readonly SplFileInfo $statusFile;
    public readonly SplFileInfo $progressFile;
    public readonly SplFileInfo $unexpectedOutputFile;
    public readonly SplFileInfo $testResultFile;
    public readonly SplFileInfo $resultCacheFile;
    public readonly SplFileInfo $junitFile;
    public readonly SplFileInfo $coverageFile;
    public readonly SplFileInfo $teamcityFile;
    public readonly SplFileInfo $testdoxFile;

    /** @var list<non-empty-string> */
    private array $currentlyExecuting = [];
    private Process $process;
    private int $inExecution = 0;
    private InputStream $input;
    private int $exitCode = -1;
    /** @var resource|null */
    private $statusStream      = null;
    private int $statusLength  = 0;
    private string $lastStatus = '';

    /**
     * @param non-empty-string[] $parameters
     * @param non-empty-string   $tmpDir     Private directory, owned by the current run, holding worker files
     */
    public function __construct(
        private readonly OutputInterface $output,
        private readonly Options $options,
        array $parameters,
        private readonly int $token,
        string $tmpDir,
    ) {
        $commonTmpFilePath = sprintf(
            '%s%sworker_%02s_stdout_%s_',
            $tmpDir,
            DIRECTORY_SEPARATOR,
            $token,
            uniqid(),
        );
        $this->statusFile  = new SplFileInfo($commonTmpFilePath . 'status');
        $this->createStatusFile($this->statusFile->getPathname());
        $this->progressFile = new SplFileInfo($commonTmpFilePath . 'progress');
        touch($this->progressFile->getPathname());
        $this->unexpectedOutputFile = new SplFileInfo($commonTmpFilePath . 'unexpected_output');
        touch($this->unexpectedOutputFile->getPathname());
        $this->testResultFile = new SplFileInfo($commonTmpFilePath . 'test_result');

        if ($this->options->configuration->recordTestRunHistory()) {
            $this->resultCacheFile = new SplFileInfo($commonTmpFilePath . 'result_cache');
        }

        if ($options->configuration->hasLogfileJunit()) {
            $this->junitFile = new SplFileInfo($commonTmpFilePath . 'junit');
        }

        if ($options->configuration->hasCoverageReport()) {
            $this->coverageFile = new SplFileInfo($commonTmpFilePath . 'coverage');
        }

        if ($options->needsTeamcity) {
            $this->teamcityFile = new SplFileInfo($commonTmpFilePath . 'teamcity');
        }

        if ($options->needsTestdox) {
            $this->testdoxFile = new SplFileInfo($commonTmpFilePath . 'testdox');
        }

        $parameters[] = '--status-file';
        $parameters[] = $this->statusFile->getPathname();
        $parameters[] = '--progress-file';
        $parameters[] = $this->progressFile->getPathname();
        $parameters[] = '--unexpected-output-file';
        $parameters[] = $this->unexpectedOutputFile->getPathname();
        $parameters[] = '--test-result-file';
        $parameters[] = $this->testResultFile->getPathname();

        if (isset($this->resultCacheFile)) {
            $parameters[] = '--result-cache-file';
            $parameters[] = $this->resultCacheFile->getPathname();
        }

        if (isset($this->teamcityFile)) {
            $parameters[] = '--teamcity-file';
            $parameters[] = $this->teamcityFile->getPathname();
        }

        if (isset($this->testdoxFile)) {
            $parameters[] = '--testdox-file';
            $parameters[] = $this->testdoxFile->getPathname();
        }

        $phpunitArguments = [$options->phpunit];
        foreach ($options->phpunitOptions as $key => $value) {
            if ($options->functional && $key === 'filter') {
                continue;
            }

            if ($value === true) {
                $phpunitArguments[] = "--{$key}";
                continue;
            }

            if (! is_array($value)) {
                $value = [$value];
            }

            foreach ($value as $innerValue) {
                $phpunitArguments[] = "--{$key}";
                $phpunitArguments[] = (string) $innerValue;
            }
        }

        $phpunitArguments[] = '--do-not-record-test-run-history';
        $phpunitArguments[] = '--no-logging';
        $phpunitArguments[] = '--no-coverage';
        $phpunitArguments[] = '--no-output';
        if (isset($this->junitFile)) {
            $phpunitArguments[] = '--log-junit';
            $phpunitArguments[] = $this->junitFile->getPathname();
        }

        if (isset($this->coverageFile)) {
            $phpunitArguments[] = '--coverage-php';
            $phpunitArguments[] = $this->coverageFile->getPathname();
        }

        $parameters[] = '--phpunit-argv';
        $parameters[] = serialize($phpunitArguments);

        if ($options->verbose) {
            $output->write(sprintf(
                "Starting process {$this->token}: %s\n",
                implode(' ', array_map('\\escapeshellarg', $parameters)),
            ));
        }

        $this->input   = new InputStream();
        $this->process = new Process(
            $parameters,
            $options->cwd,
            $options->fillEnvWithTokens($token),
            $this->input,
            null,
        );
    }

    public function __destruct()
    {
        if ($this->statusStream === null) {
            return;
        }

        fclose($this->statusStream);
        unlink($this->statusFile->getPathname());
    }

    /**
     * Where supported, the status file is a named pipe, so that the runner can sleep until a test file completes
     * instead of polling the status file size
     */
    private function createStatusFile(string $statusFilepath): void
    {
        if (! function_exists('posix_mkfifo') || ! @posix_mkfifo($statusFilepath, 0600)) {
            touch($statusFilepath);

            return;
        }

        // Opened read-write, so that it neither blocks until the worker opens it nor reports EOF when the worker exits
        $statusStream = fopen($statusFilepath, 'r+b');
        assert(is_resource($statusStream));
        stream_set_blocking($statusStream, false);
        stream_set_read_buffer($statusStream, 0);
        $this->statusStream = $statusStream;
    }

    /** @return resource|null Readable as soon as the worker completes a test file, if the status file is a named pipe */
    public function getStatusStream()
    {
        return $this->statusStream;
    }

    public function start(): void
    {
        $this->process->start();
    }

    public function getWorkerCrashedException(?Throwable $previousException = null): WorkerCrashedException
    {
        return WorkerCrashedException::fromProcess(
            $this->process,
            $this->currentlyExecuting !== [] ? implode(', ', $this->currentlyExecuting) : 'N.A.',
            $previousException,
        );
    }

    /** @param non-empty-list<non-empty-string> $tests Run in this order, by this same process */
    public function assign(array $tests): void
    {
        assert($this->currentlyExecuting === []);

        foreach ($tests as $test) {
            if ($this->options->verbose) {
                $this->output->write("Process {$this->token} executing: {$test}\n");
            }

            $this->input->write($test . "\n");
        }

        $this->currentlyExecuting = $tests;
        $this->inExecution       += count($tests);
        $this->writeInput();
    }

    public function reset(): void
    {
        $this->currentlyExecuting = [];
    }

    public function stop(): void
    {
        $this->input->write(self::COMMAND_EXIT);
        $this->writeInput();
    }

    /** The process writes the input to the worker on status checks: do it now, not when the runner next polls */
    private function writeInput(): void
    {
        $this->process->isRunning();
    }

    public function isFree(): bool
    {
        if ($this->statusStream !== null) {
            while (($status = fread($this->statusStream, 8192)) !== false && $status !== '') {
                $this->statusLength += strlen($status);
                $this->lastStatus    = $status[-1];
            }

            $isFree = $this->inExecution === $this->statusLength;

            if ($isFree && $this->inExecution > 0) {
                $this->exitCode = (int) $this->lastStatus;
            }

            return $isFree;
        }

        $statusFilepath = $this->statusFile->getPathname();
        clearstatcache(true, $statusFilepath);

        $isFree = $this->inExecution === filesize($statusFilepath);

        if ($isFree && $this->inExecution > 0) {
            $exitCodes = file_get_contents($statusFilepath);
            assert(is_string($exitCodes) && $exitCodes !== '');
            $this->exitCode = (int) $exitCodes[-1];
        }

        return $isFree;
    }

    public function getExitCode(): int
    {
        return $this->exitCode;
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function hasExecutedTests(): bool
    {
        return $this->inExecution > 0;
    }
}
