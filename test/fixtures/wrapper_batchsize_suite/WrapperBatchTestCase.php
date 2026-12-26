<?php

declare(strict_types=1);

namespace ParaTest\Tests\fixtures\wrapper_batchsize_suite;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

use function count;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function getmypid;
use function glob;
use function microtime;
use function str_replace;
use function usleep;

use const DIRECTORY_SEPARATOR;

abstract class WrapperBatchTestCase extends TestCase
{
    private const string TMP_DIR_PATH = __DIR__ . DIRECTORY_SEPARATOR . 'tmp';
    private const int MAX_WAIT        = 30; // seconds

    private static int $classesStartedByThisWorker = 0;

    public function testToken(): void
    {
        $tokenFile = self::TMP_DIR_PATH . DIRECTORY_SEPARATOR . 'token' . DIRECTORY_SEPARATOR . $this->getFileSuffix();
        $token     = getenv('TEST_TOKEN');
        self::assertIsString($token);
        file_put_contents($tokenFile, $token);
        self::assertStringEqualsFile($tokenFile, $token);

        $this->waitForTheOtherWorkers();
    }

    public function testPid(): void
    {
        $pidFile =  self::TMP_DIR_PATH . DIRECTORY_SEPARATOR . 'pid' . DIRECTORY_SEPARATOR . $this->getFileSuffix();
        $pid     = (string) getmypid();
        file_put_contents($pidFile, $pid);

        self::assertStringEqualsFile($pidFile, $pid);
    }

    /**
     * The runner gives a class to the first free worker: without this wait, a worker may run
     * its whole batch, and be restarted, before another one has finished its first class
     */
    private function waitForTheOtherWorkers(): void
    {
        $processes       = (int) file_get_contents(self::TMP_DIR_PATH . DIRECTORY_SEPARATOR . 'processes');
        $expectedClasses = ++self::$classesStartedByThisWorker * $processes;
        $tokenFiles      = self::TMP_DIR_PATH . DIRECTORY_SEPARATOR . 'token' . DIRECTORY_SEPARATOR . '*';
        $deadline        = microtime(true) + self::MAX_WAIT;

        while (count(glob($tokenFiles) ?: []) < $expectedClasses) {
            if (microtime(true) > $deadline) {
                self::fail('The other workers did not start as many classes as this one');
            }

            usleep(1000);
        }
    }

    private function getFileSuffix(): string
    {
        $refClass = new ReflectionClass(static::class);

        return str_replace(['\\', '/'], '_', $refClass->getName());
    }
}
