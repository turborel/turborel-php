<?php

declare(strict_types=1);

namespace Turborel\Internal\Settings;

use Turborel\Internal\ConnectionFailure;
use Turborel\Session\Tls;
use Turborel\Session\Verification;
use Turborel\Settings\TlsFiles;
use Turborel\Settings\TlsMode;
use Turborel\Settings\TlsOffer;
use Turborel\TurborelException;

/**
 * The client's TLS for each mode, as turborel-client's `tls/modes.rs`
 * makes it [CLIENT TLS by mode]: `prefer` and `require` check no
 * certificate; `verify-ca` checks it against the authorities trusted, not
 * its name; `verify-full` both. Each presents the client's certificate if
 * one is named.
 *
 * @internal
 */
final class Modes
{
    /**
     * Why a mode that verifies cannot, trusting no authority, and what to do, as turborel-client's `tls/modes.rs` says it:
     * `verify-full` is the default, so a first connection meets this.
     */
    public static function untrusted(TlsMode $mode): string
    {
        return "no certificate authority is trusted, and tls_mode {$mode->value} verifies the server's certificate: name the PEM "
            . "file of the authority that signed it by tls_roots (the turborel command's --tls FILE), or trust the platform's by "
            . 'tls_system_roots (--tls-system-roots), or choose a weaker tls_mode knowingly (--tls-mode), as require, which '
            . 'encrypts without verifying, or disable, which is plain TCP';
    }

    /**
     * The TLS of `$mode`, trusting and presenting what `$files` name, of the least version `$offer` names; none of `disable`.
     *
     * @throws TurborelException SQLSTATE 08006 if a file cannot be read, a verifying mode trusts no authority, or a certificate has no key
     */
    public static function tls(TlsMode $mode, TlsFiles $files, TlsOffer $offer = new TlsOffer()): ?Tls
    {
        if ($mode->verifies() && $files->roots === null && !$files->systemRoots) {
            throw ConnectionFailure::because(self::untrusted($mode));
        }
        $tls = match ($mode) {
            TlsMode::Disable => null,
            TlsMode::Prefer, TlsMode::Require => Tls::unverified(),
            TlsMode::VerifyCa => Tls::roots($files->roots, $files->systemRoots)->verifying(Verification::Authority),
            TlsMode::VerifyFull => Tls::roots($files->roots, $files->systemRoots),
        };
        $tls = $tls?->leastVersion($offer->leastVersion);
        if ($tls === null || $files->certificate === null) {
            return $tls;
        }
        if ($files->key === null) {
            throw ConnectionFailure::because('a client certificate is presented with its key, and none is named');
        }

        return $tls->presentingAlso($files->certificate, $files->key);
    }
}
