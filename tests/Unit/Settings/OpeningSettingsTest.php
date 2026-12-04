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
     * `role` and TURBOREL_ROLE name the role, the URI's first.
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
