<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Settings\Sent;
use Turborel\Session\Capability;
use Turborel\Session\Offer;
use Turborel\Settings\Host;
use Turborel\Settings\Options;
use Turborel\Settings\Settings;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\Tests\Support\PlayedServer;
use Turborel\TurborelException;

/**
 * The range of a cluster a connection is for (Turborel's RULES.md D3610,
 * D3619): the capability `range` asked by every Hello, the setting
 * `range` sent as Hello's attribute, a refusal of 08T03 followed to the
 * node it names, and 08T05, no range or database named on a node of
 * several ranges, passed for the next host as any refusal.
 */
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Session')]
#[CoversNamespace('Turborel\Internal')]
#[CoversClass(TurborelException::class)]
final class RangeTest extends CodecTestCase
{
    /**
     * Verifies: [CLIENT Where settings come from] [PROTOCOL Capabilities] [CLIENT The connection URI]:
     * a connection asks for `range` whether or not a range is named; the
     * setting `range` and TURBOREL_RANGE name it, a whole number from 1, the
     * URI's over the environment's; 0, -1 or a word is refused (08001); an
     * address `host:port` or `[address]:port` names a host, one with no
     * port or no host none.
     *
     * @throws TurborelException never from the settings that are read
     */
    #[Test]
    public function rangeIsAskedAndASettingNamesOne(): void
    {
        self::assertContains(Capability::RANGE, (new Offer())->capabilities);
        $resolved = static fn(string $uri, ?string $range = null): Settings => Settings::resolveIn(Options::fromUri($uri), static fn(string $name): ?string => $name === 'TURBOREL_RANGE' ? $range : null);
        self::assertSame([null, 3, 7, 3], [$resolved('turborel://ann@h')->range, $resolved('turborel://ann@h/?range=3')->range,
            $resolved('turborel://ann@h', '7')->range, $resolved('turborel://ann@h/?range=3', '7')->range]);
        foreach (['0', '-1', 'x', ''] as $wrong) {
            self::assertFailure('08001', -919, static fn(): Settings => $resolved("turborel://ann@h/?range={$wrong}"));
        }
        self::assertEquals([Host::tcp('w1', 7422), Host::tcp('::1', 7500), null, null, null], [Sent::hostOf('w1:7422'), Sent::hostOf('[::1]:7500'),
            Sent::hostOf('w1'), Sent::hostOf(':7422'), Sent::hostOf('w1:port')]);
        self::assertNull(Sent::on(new TurborelException('elsewhere', '08T03', -919)), 'no detail');
    }

    /**
     * Verifies: [CLIENT Where settings come from] [PROTOCOL Hello 'H']: Hello
     * asks for `range` with no range named, and with `range=3` carries the
     * attribute `range` of 3, in place of any of that name. Skipped where PHP
     * has no pcntl.
     *
     * @throws TurborelException never from the connections kept
     */
    #[Test]
    public function helloCarriesTheRangeNamed(): void
    {
        self::played();
        $record = (string) tempnam(sys_get_temp_dir(), 'turborel-php-range');
        [$listener, $port] = PlayedServer::listener();
        PlayedServer::serve($listener, [PlayedServer::ready(), PlayedServer::ready()], $record);
        self::settings("127.0.0.1:{$port}")->connect()->wire()->stream->close();
        self::settings("127.0.0.1:{$port}", '3')->connect()->wire()->stream->close();
        fclose($listener);
        PlayedServer::reap();
        usleep(100_000);
        $sent = (string) file_get_contents($record);
        unlink($record);
        self::assertSame(3, substr_count($sent, "\x05\x00\x00\x00range"), 'the capability asked by both Hellos, the attribute by the second');
        self::assertStringContainsString("\x05\x00\x00\x00range\x01\x00\x00\x003", $sent);
    }

    /**
     * Verifies: [CLIENT Several servers] [PROTOCOL Errors and notices]: a
     * refusal of 08T03 whose detail is `host:port` is followed to that node
     * at once, up to three times in a row; an 08T03 with no detail or no
     * port, or a fourth, is a refusal like any other, the next host tried.
     * Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connections kept
     */
    #[Test]
    public function anEightT03IsFollowedThreeTimesAtMost(): void
    {
        self::played();
        $writer = self::serving([PlayedServer::ready([], 'WRITER')]);
        $first = self::serving([self::elsewhere("127.0.0.1:{$writer}")]);
        self::assertSame('WRITER', self::kept(self::settings("127.0.0.1:{$first}", '1')));
        $last = self::serving([PlayedServer::ready([], 'FIFTH')]);
        $hop = $last;
        foreach (range(1, 4) as $step) {
            $hop = self::serving([self::elsewhere("127.0.0.1:{$hop}")]);
        }
        $next = self::serving([PlayedServer::ready([], 'NEXT')]);
        self::assertSame('NEXT', self::kept(self::settings("127.0.0.1:{$hop},127.0.0.1:{$next}", '1')), 'a fourth 08T03 not followed');
        foreach ([self::elsewhere(null), self::elsewhere('w1'), self::elsewhere(':7422')] as $refusal) {
            $other = self::serving([PlayedServer::ready([], 'OTHER')]);
            self::assertSame('OTHER', self::kept(self::settings('127.0.0.1:' . self::serving([$refusal]) . ",127.0.0.1:{$other}", '1')));
        }
        PlayedServer::reap();
    }

    /**
     * Verifies: [CLIENT Several servers] [PROTOCOL Errors and notices]: 08T05,
     * a node of several ranges with no default range and a connection naming
     * none, is a refusal like any other: the next host is tried, and of the
     * last, the server's own message is given. 08T04 is no longer one the
     * driver knows, passed as any refusal (Turborel's RULES.md D3619).
     * Skipped where PHP has no pcntl.
     *
     * @throws TurborelException never from the connection kept
     */
    #[Test]
    public function anEightT05PassesToTheNextHost(): void
    {
        self::played();
        $several = PlayedServer::error('08T05', -919, 'this node serves ranges 1, 2 and has no default range: name one, or a database');
        self::assertSame('NEXT', self::kept(self::settings('127.0.0.1:' . self::serving([$several]) . ',127.0.0.1:' . self::serving([PlayedServer::ready([], 'NEXT')]))));
        try {
            self::settings('127.0.0.1:' . self::serving([$several]))->connect();
            self::fail('refused');
        } catch (TurborelException $refused) {
            self::assertSame(
                ['08T05', -919, 'this node serves ranges 1, 2 and has no default range: name one, or a database'],
                [$refused->getSqlState(), $refused->getSqlCode(), $refused->getMessage()],
            );
        }
        $old = PlayedServer::error('08T04', -919, 'an old refusal');
        self::assertSame('AGAIN', self::kept(self::settings('127.0.0.1:' . self::serving([$old, PlayedServer::ready([], 'AGAIN')]) . ',127.0.0.1:'
            . self::serving([PlayedServer::error('08T02', -919, 'the database is opening'), PlayedServer::error('08T02', -919, 'opening')]))), 'tried again in a later round as any refusal');
        PlayedServer::reap();
    }

    /** Skips the test where PHP has no pcntl to play a server. */
    private static function played(): void
    {
        if (!PlayedServer::possible()) {
            self::markTestSkipped('PHP has no pcntl here');
        }
    }

    /**
     * The settings of ANN at `$hosts`, in the clear, of the range `$range` if named.
     *
     * @throws TurborelException never, the settings being read
     */
    private static function settings(string $hosts, ?string $range = null): Settings
    {
        $options = (new Options())->set(Options::HOST, $hosts)->set(Options::USER, 'ann')->set(Options::TLS_MODE, 'disable')
            ->set(Options::PASSFILE, '/no/such/passfile')->set(Options::CONNECT_TIMEOUT, '5');
        if ($range !== null) {
            $options->set(Options::RANGE, $range);
        }

        return Settings::resolveIn($options, static fn(string $name): ?string => null);
    }

    /**
     * The authorization a connection of `$settings` is kept with, the connection closed.
     *
     * @throws TurborelException the connecting's failure
     */
    private static function kept(Settings $settings): string
    {
        $connection = $settings->connect();
        $connection->wire()->stream->close();

        return $connection->authorization();
    }

    /**
     * The port of a server a child process plays, answering each login in turn with its frames of `$answers`.
     *
     * @param list<string> $answers
     */
    private static function serving(array $answers): int
    {
        [$listener, $port] = PlayedServer::listener();
        PlayedServer::serve($listener, $answers);
        fclose($listener);

        return $port;
    }

    /**
     * A refusal of 08T03 naming `$address` in its detail, if any.
     *
     * @throws TurborelException never, the fields being in range
     */
    private static function elsewhere(?string $address): string
    {
        return PlayedServer::error('08T03', -919, 'another node writes this range', false, $address);
    }
}
