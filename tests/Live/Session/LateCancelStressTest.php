<?php

declare(strict_types=1);

namespace Turborel\Tests\Live\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Tests\Support\LiveTestCase;
use Turborel\TurborelException;

/**
 * Cancels sent at random while a connection runs one statement after
 * another: a cancel is confirmed before the program goes on, so none
 * meets a statement begun after it.
 */
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Statements')]
#[CoversNamespace('Turborel\Value')]
#[CoversNamespace('Turborel\Type')]
#[CoversClass(TurborelException::class)]
final class LateCancelStressTest extends LiveTestCase
{
    /** How long the cancels go on, in seconds. */
    private const int SECONDS = 5;

    /**
     * Verifies: [PROTOCOL Cancel 'Z'] [CLIENT Running statements]: another
     * process signals the program at random, every 1 to 3 ms, and its
     * handler cancels the statement the connection runs; over thousands of
     * statements, some cancelled, none that began after a cancel returned
     * fails with -920. Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never but of the statements cancelled
     */
    #[Test]
    public function noLateCancelMeetsAnInnocentStatement(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\function_exists('pcntl_async_signals')) {
            self::markTestSkipped('PHP has no pcntl or posix here');
        }
        $connection = self::owner();
        $connection->setAutocommit(true);
        $canceller = $connection->canceller() ?? throw new \LogicException('a connection by TCP has a canceller');
        /** @var array<int, true> $aimed the statements a cancel was sent as they ran */
        $aimed = [];
        [$current, $cancels] = [0, 0];
        pcntl_async_signals(true);
        pcntl_signal(\SIGUSR1, static function () use (&$current, &$aimed, &$cancels, $canceller): void {
            $aimed[$current] = true;
            $canceller->cancel();
            ++$cancels;
        });
        $parent = posix_getpid();
        $child = pcntl_fork();
        if ($child === 0) {
            $until = hrtime(true) + self::SECONDS * 1_000_000_000;
            while (hrtime(true) < $until) {
                usleep(random_int(1_000, 3_000));
                posix_kill($parent, \SIGUSR1);
            }
            posix_kill(posix_getpid(), \SIGKILL);
        }
        [$innocent, $ran] = [[], 0];
        while (pcntl_waitpid($child, $status, \WNOHANG) === 0) {
            $current = ++$ran;
            try {
                $connection->query($ran % 50 === 0 ? 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS' : 'VALUES 1');
            } catch (TurborelException $failure) {
                if ($failure->getSqlCode() !== -920 || !isset($aimed[$ran])) {
                    $innocent[] = "{$ran}: {$failure->getSqlState()} {$failure->getMessage()}";
                }
            }
        }
        // A signal still on its way is ignored, not taken by the default action, which ends the process.
        pcntl_signal(\SIGUSR1, \SIG_IGN);
        pcntl_signal_dispatch();
        self::assertSame([], $innocent, 'no statement a cancel did not aim at failed');
        self::assertGreaterThan(100, $cancels);
        self::assertGreaterThan(500, $ran);
        $connection->terminate();
    }
}
