<?php

declare(strict_types=1);

namespace Turborel\Internal\Settings;

use Turborel\Internal\ConnectionFailure;
use Turborel\Internal\Session\Connecting;
use Turborel\Internal\Transport\Opener;
use Turborel\Session\Certificate;
use Turborel\Session\ChannelBinding;
use Turborel\Session\Connection;
use Turborel\Session\Mechanism;
use Turborel\Session\Offer;
use Turborel\Session\Scram;
use Turborel\Session\Target;
use Turborel\Session\Tls;
use Turborel\Session\Trust;
use Turborel\Settings\Host;
use Turborel\Settings\LoadBalance;
use Turborel\Settings\Role;
use Turborel\Settings\Settings;
use Turborel\Settings\TargetRole;
use Turborel\Settings\TlsMode;
use Turborel\TurborelException;

/**
 * Connecting as settings say, to one of several servers, as
 * turborel-client's `failover.rs` connects [CLIENT Several servers]: each
 * host tried in the order given, or in an order drawn at random for each
 * connection, and each address a host's name resolves to in turn, every
 * step within the connect timeout. A server reached, logged in to and of
 * the role asked is kept; another is left and the next tried. No server
 * kept, the failure says why each was not.
 *
 * @internal
 */
final readonly class Failover
{
    /** The SQLSTATE of a refusal not to be retried, while the database is held REFUSED [PROTOCOL A refusal not to be retried]. */
    private const string NOT_RETRIED = '08T01';

    /** @var \ArrayObject<string, TurborelException> the 08T04 refusal of each target that gave one, not made again in a later round */
    private \ArrayObject $unbounded;

    /** The connection attribute of the program's name. */
    private const string APPLICATION = 'application';

    /** The connection attribute of the range named. */
    private const string RANGE = 'range';

    /** The connections `$settings` make. */
    public function __construct(private Settings $settings)
    {
        /** @var \ArrayObject<string, TurborelException> $unbounded */
        $unbounded = new \ArrayObject();
        $this->unbounded = $unbounded;
    }

    /**
     * A connection to the first server kept.
     *
     * @throws TurborelException as Settings::connect says
     */
    public function connect(): Connection
    {
        $began = hrtime(true);
        $wait = 0.0;
        while (true) {
            $round = hrtime(true);
            $tried = $this->round();
            if ($tried instanceof Connection) {
                return $tried;
            }
            $wait = Again::pause($wait, (hrtime(true) - $round) / 1e9);
            if (!Again::again($tried, (hrtime(true) - $began) / 1e9, $wait, $this->settings->connectTimeout)) {
                throw self::noneKept($tried);
            }
            usleep((int) ($wait * 1e6));
        }
    }

    /**
     * One round of the hosts, in the order the settings say: a connection kept, or each failure in turn.
     *
     * @return Connection|list<array{string, TurborelException}>
     *
     * @throws TurborelException a refusal not to be retried, SQLSTATE 08T01; a failure of the settings' TLS
     */
    private function round(): Connection|array
    {
        $hosts = $this->settings->hosts;
        if ($this->settings->loadBalance === LoadBalance::Random) {
            $hosts = (new \Random\Randomizer())->shuffleArray($hosts);
        }
        // A local socket uses no TLS, so settings of local hosts alone need no authority trusted, whatever the mode; a range
        // named may send the connection on to a node over TCP.
        $tcp = $this->settings->range !== null || array_filter($hosts, static fn(Host $host): bool => !$host->isLocal()) !== [];
        $tls = $tcp ? Modes::tls($this->settings->tlsMode, $this->settings->tls, $this->settings->tlsOffer) : null;
        $tried = [];
        foreach ($hosts as $host) {
            foreach (Addresses::targets($host, $this->settings->tls->serverName, $tls) as [$at, $target]) {
                $gone = $this->settings->fences->of($at);
                if ($gone !== null) {
                    // A server found serving nothing more is gone to these settings, and is never connected to again on their own.
                    $tried[] = [$at, new TurborelException("it serves nothing more (SQLSTATE {$gone}), so these settings pass it", $gone, Fences::SQLCODE)];

                    continue;
                }
                if (isset($this->unbounded[$at])) {
                    // A refusal of 08T04 is not made again in a later round.
                    $tried[] = [$at, $this->unbounded[$at]];

                    continue;
                }
                $reached = $this->reach($host, [$at, $target], $tls);
                if ($reached instanceof Connection) {
                    return $reached;
                }
                $tried[] = [$at, $reached];
            }
        }

        return $tried;
    }

    /**
     * A connection to `$host` at its target `$at`, or one a refusal of 08T03 sends it on to; else why none was kept.
     *
     * @param array{string, Target|TurborelException} $at
     *
     * @throws TurborelException a refusal not to be retried, SQLSTATE 08T01
     */
    private function reach(Host $host, array $at, ?Tls $tls): Connection|TurborelException
    {
        [$named, $target] = $at;
        try {
            if ($target instanceof TurborelException) {
                throw $target;
            }

            return $this->watched($named, $this->attempt($host, $target));
        } catch (TurborelException $refused) {
            $failure = $this->sent($refused, $tls);
            if ($failure instanceof Connection) {
                return $failure;
            }
        }
        if ($failure->getSqlState() === self::NOT_RETRIED) {
            // A refusal not to be retried ends the connecting, as the server told it [CLIENT Several servers].
            throw $failure;
        }
        if (Fences::says($failure)) {
            $this->settings->fences->fence($named, $failure->getSqlState());
        }
        if ($failure->getSqlState() === Sent::UNBOUNDED) {
            $this->unbounded[$named] = $failure;
        }

        return $failure;
    }

    /**
     * A connection to the node `$failure` sends it on to, a refusal of 08T03 naming one, sent on again at most HOPS times;
     * else the last failure (Turborel's RULES.md D3610) [CLIENT Several servers].
     *
     * @throws TurborelException never, each failure given back
     */
    private function sent(TurborelException $failure, ?Tls $tls): Connection|TurborelException
    {
        for ($hop = 0; $hop < Sent::HOPS; ++$hop) {
            $address = Sent::on($failure);
            $host = $address === null ? null : Sent::hostOf($address);
            if ($host === null) {
                return $failure;
            }
            foreach (Addresses::targets($host, $this->settings->tls->serverName, $tls) as [, $target]) {
                try {
                    return $target instanceof TurborelException ? throw $target : $this->attempt($host, $target);
                } catch (TurborelException $next) {
                    $failure = $next;
                }
            }
        }

        return $failure;
    }

    /** `$connection`, made to `$at`, whose server these settings take for gone once it says it serves nothing more. */
    private function watched(string $at, Connection $connection): Connection
    {
        $fences = $this->settings->fences;
        $connection->wire()->onFenced = static fn(string $sqlstate) => $fences->fence($at, $sqlstate);

        return $connection;
    }

    /**
     * The failure of a connection none of `$tried` gave: the one failure, if one server was tried; else SQLSTATE 08001 naming
     * each and why, or 28000 where the last refused the user.
     *
     * @param list<array{string, TurborelException}> $tried
     */
    public static function noneKept(array $tried): TurborelException
    {
        if (\count($tried) === 1) {
            return $tried[0][1];
        }
        $last = end($tried);
        $refused = $last !== false && str_starts_with($last[1]->getSqlState(), '28');
        $reasons = array_map(static fn(array $one): string => "{$one[0]}: {$one[1]->getMessage()}", $tried);
        $message = $reasons === [] ? 'no server is named' : 'no server was kept: ' . implode('; ', $reasons);

        return $refused ? ConnectionFailure::refused($message) : Invalid::because($message);
    }

    /**
     * A connection to `$host` over `$target`, logged in and of the role asked; under `prefer`, over plain TCP if TLS cannot be begun.
     *
     * @throws TurborelException why it was not kept
     */
    private function attempt(Host $host, Target $target): Connection
    {
        $timeouts = $this->settings->timeouts();
        $opened = $this->settings->tlsMode === TlsMode::Prefer ? Opener::preferring($target, $timeouts->connect) : [...Opener::open($target, $timeouts->connect), $target];
        try {
            $mechanism = $this->proof($host, $opened[2]);
        } catch (TurborelException $refused) {
            $opened[0]->close();

            throw $refused;
        }
        $connection = Connecting::over($opened, $this->settings->user, $mechanism, $timeouts, $this->offer());
        $this->ofRole($connection);

        return $connection;
    }

    /**
     * What proves the user at `$host` over `$target`: a password by SCRAM-SHA-256; with none, the certificate named, else trust.
     *
     * @throws TurborelException SQLSTATE 28000 if channel binding is required and cannot be had
     */
    private function proof(Host $host, Target $target): Mechanism
    {
        $password = $this->settings->passwordFor($host);
        $overTls = $target->tls !== null && !$target->isLocal();
        $binding = $this->settings->bindingFor($password !== null, $overTls);
        $proof = match (true) {
            $password !== null => (new Scram($password))->channelBinding($binding)->withCache($this->settings->keyCache),
            $this->settings->tls->certificate !== null => new Certificate(),
            default => new Trust(),
        };
        if ($binding === ChannelBinding::Require && !($proof instanceof Scram && $overTls)) {
            throw ConnectionFailure::refused('channel binding is required: SCRAM over TLS alone binds one');
        }

        return $proof;
    }

    /** What a connection of the settings asks for: every capability but compression, the database and role named, and the program's name, if given. */
    private function offer(): Offer
    {
        $name = $this->settings->applicationName;
        $offer = (new Offer())->database($this->settings->database)->role($this->settings->role);
        $offer = $name === null ? $offer : $offer->attribute(self::APPLICATION, $name);

        // A range named goes as the attribute `range`, which a node that does not write it refuses with 08T03 (D3610).
        return $this->settings->range === null ? $offer : $offer->withoutAttribute(self::RANGE)->attribute(self::RANGE, (string) $this->settings->range);
    }

    /**
     * Refuses `$connection`, closed, if its server is not of the role the settings ask (SQLSTATE 08001).
     *
     * @throws TurborelException SQLSTATE 08001 if it is not, or the role cannot be read
     */
    private function ofRole(Connection $connection): void
    {
        $wanted = match ($this->settings->target) {
            TargetRole::Any => null,
            TargetRole::ReadWrite => Role::ReadWrite,
            TargetRole::ReadOnly => Role::ReadOnly,
        };
        if ($wanted === null) {
            return;
        }
        try {
            $found = Role::of($connection);
        } catch (TurborelException $failure) {
            $connection->wire()->stream->close();

            throw $failure;
        }
        if ($found !== $wanted) {
            $connection->wire()->stream->close();

            throw Invalid::because("the server is {$found->describe()}, and {$wanted->describe()} is asked");
        }
    }
}
