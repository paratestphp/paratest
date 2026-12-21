<?php

declare(strict_types=1);

namespace ParaTest\Tests\Unit\WrapperRunner;

use ParaTest\Tests\TestBase;
use ParaTest\WrapperRunner\WrapperWorker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use Symfony\Component\Console\Output\BufferedOutput;

use function fclose;
use function filetype;
use function fopen;
use function fwrite;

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

    #[RequiresFunction('posix_mkfifo')]
    public function testReportsCompletedTestsThroughANamedPipe(): void
    {
        $options = $this->createOptionsFromArgv(['path' => __FILE__]);
        $worker  = new WrapperWorker(new BufferedOutput(), $options, ['phpunit-wrapper'], 1, $this->tmpDir);

        $statusFilepath = $worker->statusFile->getPathname();
        self::assertSame('fifo', filetype($statusFilepath));
        self::assertIsResource($worker->getStatusStream());
        self::assertTrue($worker->isFree());

        $worker->assign(['FirstTest.php', 'SecondTest.php']);
        self::assertFalse($worker->isFree());

        $statusFile = fopen($statusFilepath, 'wb');
        self::assertIsResource($statusFile);
        fwrite($statusFile, '0');
        self::assertFalse($worker->isFree());

        fwrite($statusFile, '1');
        self::assertTrue($worker->isFree());
        self::assertSame(1, $worker->getExitCode());
        fclose($statusFile);

        unset($worker);
        self::assertFileDoesNotExist($statusFilepath);
    }
}
