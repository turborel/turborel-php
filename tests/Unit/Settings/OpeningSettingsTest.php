<?php

declare(strict_types=1);

namespace Turborel\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNamespace;
use PHPUnit\Framework\Attributes\Test;
use Turborel\Internal\Settings\Invalid;
use Turborel\Internal\Settings\Modes;
use Turborel\Internal\Tls\Context;
use Turborel\Internal\Tls\Offer;
use Turborel\Internal\Transport\Opener;
use Turborel\Session\ChannelBinding;
use Turborel\Session\Tls;
use Turborel\Settings\Options;
use Turborel\Settings\Settings;
use Turborel\Settings\TlsFiles;
use Turborel\Settings\TlsMode;
use Turborel\Settings\TlsOffer;
use Turborel\Tests\Support\CodecTestCase;
use Turborel\TurborelException;

/**
 * The settings a connection opens with: its database, its role, and the
 * TLS versions and key exchange groups it offers.
 */
#[CoversNamespace('Turborel\Settings')]
#[CoversNamespace('Turborel\Internal\Settings')]
#[CoversNamespace('Turborel\Internal\Tls')]
#[CoversNamespace('Turborel\Internal')]
#[CoversNamespace('Turborel\Session')]
#[CoversClass(TurborelException::class)]
final class OpeningSettingsTest extends CodecTestCase
{
    /**
     * Verifies: [CLIENT The connection URI] [CLIENT Where settings come from]:
     * a URI's path names the database, percent-decoded, as the setting
     * `database` and TURBOREL_DATABASE do, the program's over the
     * environment's; a path empty or `/` alone names none. The setting
     * `role` and TURBOREL_ROLE name the role, the URI's first. An
     * `application_name` past 1024 bytes, the longest attribute's value, is
     * refused before any host is tried (SQLSTATE 08001).
     *
     * @throws TurborelException never from the URIs read
     */
    #[Test]
    public function aUriPathNamesTheDatabaseAndASettingTheRole(): void
    {
        self::assertSame('sales', self::resolved('turborel://ann@h/sales')->database);
        self::assertSame('"Hr Db"', self::resolved('turborel://ann@h/%22Hr%20Db%22?tls_mode=disable')->database);
        self::assertNull(self::resolved('turborel://ann@h/')->database);
        self::assertNull(self::resolved('turborel://ann@h')->database);
        self::assertSame('hr', self::resolved('turborel://ann@h/', ['TURBOREL_DATABASE' => 'hr'])->database);
        self::assertSame('sales', self::resolved('turborel://ann@h/sales', ['TURBOREL_DATABASE' => 'hr'])->database, "the URI's first");
        self::assertSame('hr', self::resolved('turborel://ann@h/?database=hr')->database);
        self::assertSame('clerk', self::resolved('turborel://ann@h/?role=clerk')->role);
        self::assertSame('"Mixed Case"', self::resolved('turborel://ann@h/sales?role=%22Mixed%20Case%22')->role);
        self::assertSame('auditor', self::resolved('turborel://ann@h', ['TURBOREL_ROLE' => 'auditor'])->role);
        self::assertSame('clerk', self::resolved('turborel://ann@h?role=clerk', ['TURBOREL_ROLE' => 'auditor'])->role, "the URI's first");
        self::assertNull(self::resolved('turborel://ann@h')->role);
        self::assertSame(1024, \strlen(self::resolved('turborel://ann@h/?application_name=' . str_repeat('a', 1024))->applicationName ?? ''));
        self::assertFailure('08001', -919, static fn(): Settings => self::resolved('turborel://ann@h/?application_name=' . str_repeat('a', 1025)));
        $shown = self::resolved('turborel://ann@h/sales?role=clerk')->__debugInfo();
        self::assertSame(['sales', 'clerk'], [$shown['database'] ?? null, $shown['role'] ?? null]);
    }

    /**
     * Verifies: [CLIENT Versions and key exchange] [CLIENT Connecting] [CLIENT Where settings come from]:
     * a connection takes TLS 1.3 alone unless `tls_least_version` is 1.2;
     * `tls_key_exchange` names groups by commas, in any case; a version of
     * neither, a list of no group, an unknown one or one twice is refused
     * (SQLSTATE 08001), saying why, and so are groups other than the
     * default ones, which PHP's openssl cannot offer in their place.
     *
     * @throws TurborelException never from the settings that are read
     */
    #[Test]
    public function theTlsOfferedIsASetting(): void
    {
        $default = self::resolved('turborel://ann@db/?tls_mode=require');
        self::assertSame(['1.3', Offer::DEFAULT_GROUPS], [$default->tlsOffer->leastVersion, $default->tlsOffer->keyExchange]);
        self::assertSame('1.3', Modes::tls(TlsMode::Require, $default->tls, $default->tlsOffer)?->leastVersion);
        $named = self::resolved('turborel://ann@db/?tls_least_version=1.2&tls_key_exchange=x25519mlkem768,%20X25519,secp256r1,SECP384R1');
        self::assertSame(['1.2', Offer::DEFAULT_GROUPS], [$named->tlsOffer->leastVersion, $named->tlsOffer->keyExchange]);
        self::assertSame('1.2', Modes::tls(TlsMode::Prefer, $named->tls, $named->tlsOffer)?->leastVersion);
        self::assertSame(\STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, (new Context(Tls::unverified(), 'db'))->methods());
        self::assertSame(\STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | \STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT, (new Context(Tls::unverified()->leastVersion('1.2'), 'db'))->methods());
        try {
            self::resolved('turborel://ann@db/?tls_least_version=1.1');
            self::fail('TLS 1.1');
        } catch (TurborelException $refused) {
            self::assertSame(['08001', 'tls_least_version is 1.1, not one of 1.2, 1.3'], [$refused->getSqlState(), $refused->getMessage()]);
        }
        foreach (['tls_key_exchange=', 'tls_key_exchange=X448', 'tls_key_exchange=X25519,x25519', 'tls_key_exchange=MLKEM1024,SECP384R1'] as $wrong) {
            self::assertFailure(Invalid::SQLSTATE, Invalid::SQLCODE, static fn(): Settings => self::resolved("turborel://ann@db/?{$wrong}"));
        }
        self::assertFailure(Invalid::SQLSTATE, Invalid::SQLCODE, static fn(): Tls => Tls::unverified()->leastVersion('1.0'));
        self::assertSame([Offer::DEFAULT_GROUPS, '1.3'], [(new TlsOffer())->keyExchange, Modes::tls(TlsMode::Require, new TlsFiles())?->leastVersion]);
    }

    /**
     * Verifies: [CLIENT Where settings come from] [CLIENT TLS by mode]:
     * settings that name no `tls_mode` take `verify-full`, a weaker mode
     * named taken from any layer, and TURBOREL_TLS_ROOTS names the
     * authorities trusted, the URI's over it. With no `channel_binding`
     * named, SCRAM over TLS the mode verifies requires one, and anything
     * else prefers one; each condition flipped alone from all three true
     * gives `prefer`; one named is taken whatever they are.
     *
     * @throws TurborelException never from the settings read
     */
    #[Test]
    public function tlsModeIsVerifyFullAndBindingRequiredOverVerifiedTls(): void
    {
        self::assertSame(TlsMode::VerifyFull, self::resolved('turborel://ann@h')->tlsMode, 'none named');
        foreach (['disable', 'prefer', 'require', 'verify-ca'] as $word) {
            self::assertSame($word, self::resolved("turborel://ann@h/?tls_mode={$word}")->tlsMode->value);
            self::assertSame($word, self::resolved('turborel://ann@h', ['TURBOREL_TLS_MODE' => $word])->tlsMode->value);
        }
        self::assertSame('/etc/turborel/ca.pem', self::resolved('turborel://ann@h', ['TURBOREL_TLS_ROOTS' => '/etc/turborel/ca.pem'])->tls->roots);
        self::assertSame('mine.pem', self::resolved('turborel://ann@h/?tls_roots=mine.pem', ['TURBOREL_TLS_ROOTS' => '/etc/turborel/ca.pem'])->tls->roots);
        $verified = self::resolved('turborel://ann@h/?tls_mode=verify-full');
        self::assertSame([ChannelBinding::Require, ChannelBinding::Prefer, ChannelBinding::Prefer], [$verified->bindingFor(true, true), $verified->bindingFor(false, true), $verified->bindingFor(true, false)]);
        self::assertSame(ChannelBinding::Prefer, self::resolved('turborel://ann@h/?tls_mode=require')->bindingFor(true, true), 'TLS unverified');
        self::assertSame(ChannelBinding::Require, self::resolved('turborel://ann@h/?tls_mode=verify-ca')->bindingFor(true, true));
        foreach (ChannelBinding::cases() as $binding) {
            self::assertSame($binding, self::resolved("turborel://ann@h/?tls_mode=require&channel_binding={$binding->value}")->bindingFor(false, false));
        }
    }

    /**
     * Verifies: [CLIENT TLS by mode] [CLIENT Connecting]: a connection the
     * default `verify-full` refuses says why and what to do: with no
     * authority trusted, to trust one by `tls_roots` or choose a weaker mode
     * knowingly; a certificate that does not verify, to trust its authority
     * or choose a weaker mode; a server offering no TLS, to offer it or
     * connect over plain TCP knowingly; another failure has no advice.
     *
     * @throws TurborelException never from the advice
     */
    #[Test]
    public function aRefusalOfTheDefaultSaysWhatToDo(): void
    {
        try {
            Modes::tls(TlsMode::VerifyFull, new TlsFiles());
            self::fail('no authority trusted');
        } catch (TurborelException $refused) {
            self::assertSame(['08006', Modes::untrusted(TlsMode::VerifyFull)], [$refused->getSqlState(), $refused->getMessage()]);
            self::assertStringContainsString('tls_mode verify-full verifies the server\'s certificate: name the PEM file of the authority that signed it by tls_roots', $refused->getMessage());
        }
        self::assertStringStartsWith("; the server's certificate does not verify: trust the authority", Opener::advice('error:0A000086:SSL routines::certificate verify failed'));
        self::assertStringStartsWith("; the server's certificate does not verify", Opener::advice("Peer certificate CN=`localhost' did not match expected CN=`db'"));
        self::assertStringStartsWith('; the server offers no TLS here: offer it by the server\'s SERVER.TLS', Opener::advice('error:0A00010B:SSL routines::wrong version number'));
        self::assertSame('', Opener::advice('no shared group'));
    }

    /**
     * The settings of `$uri`, the environment's variables `$variables`.
     *
     * @param array<string, string> $variables
     *
     * @throws TurborelException SQLSTATE 08001 as `Settings::resolveIn` does
     */
    private static function resolved(string $uri, array $variables = []): Settings
    {
        return Settings::resolveIn(Options::fromUri($uri), static fn(string $name): ?string => $variables[$name] ?? null);
    }
}
