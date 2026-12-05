<?php

declare(strict_types=1);

namespace ParaTest\Tests\fixtures\deterministic_random;

use PHPUnit\Framework\TestCase;

use function mt_rand;

/** @internal */
final class MtRandTest extends TestCase
{
    /**
     * Hardcoded on purpose, the seed is hardcoded too in:
     *
     * @see \ParaTest\Tests\Unit\WrapperRunner\WrapperRunnerTest::testRandomnessIsDeterministic
     */
    public function testMtRandIsDeterministic(): void
    {
        self::assertSame(2082953538, mt_rand());
    }
}
