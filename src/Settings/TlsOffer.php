<?php

declare(strict_types=1);

namespace Turborel\Settings;

/**
 * The TLS versions and key exchange groups a connection offers, as
 * settings name them [CLIENT Versions and key exchange].
 */
final readonly class TlsOffer
{
    /**
     * The offer of its parts; by default TLS 1.3 alone, by the default groups.
     *
     * @param list<string> $keyExchange
     */
    public function __construct(
        /** The least version of TLS taken: `1.3` alone, or `1.2` too. */
        public string $leastVersion = '1.3',
        /** @var list<string> $keyExchange the key exchange groups offered, in order, by their names */
        public array $keyExchange = ['X25519MLKEM768', 'X25519', 'SECP256R1', 'SECP384R1'],
    ) {}
}
