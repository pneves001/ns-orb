<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Core;

use NevesSoftware\Orb\AVStreams\AVStreamsManager;
use NevesSoftware\Orb\Contracts\ServantInterface;
use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Events\EventChannel;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Naming\NamingClient;
use NevesSoftware\Orb\Security\SecurityPolicy;
use NevesSoftware\Orb\Transport\ReverbTransport;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\Ior;

final class Orb
{
    private readonly PortableObjectAdapter $poa;
    private readonly SecurityPolicy $security;
    private ?EventChannel $eventChannel = null;
    private ?AVStreamsManager $avStreams = null;
    private int $sequence = 0;
    private bool $initialized = false;

    /** @var array<string, TransportInterface> */
    private array $remoteTransports = [];

    /**
     * @param  array<string, mixed>  $reverbConfig
     */
    public function __construct(
        private readonly string $orbId,
        private readonly TransportInterface $transport,
        private readonly array $reverbConfig = [],
        private readonly string $channelPrefix = 'orb',
        private readonly float $requestTimeout = 10.0,
        private readonly ?string $namingCorbaloc = null,
        private readonly string $namingObjectKey = 'NameService',
        ?SecurityPolicy $security = null,
    ) {
        $this->security = $security ?? new SecurityPolicy(
            allowArbitraryIorHosts: true,
        );
        $this->poa = new PortableObjectAdapter(
            orbId: $this->orbId,
            nodeChannel: $this->nodeChannel(),
            reverbProfile: $this->buildProfile(),
        );
    }

    public function security(): SecurityPolicy
    {
        return $this->security;
    }

    public function orbId(): string
    {
        return $this->orbId;
    }

    public function poa(): PortableObjectAdapter
    {
        return $this->poa;
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    public function defaultTimeout(): float
    {
        return $this->requestTimeout;
    }

    public function nodeChannel(): string
    {
        return $this->nodeChannelFor($this->orbId);
    }

    public function nodeChannelFor(string $orbId): string
    {
        $prefix = ($this->reverbConfig['use_private_channels'] ?? false)
            ? "private-{$this->channelPrefix}"
            : $this->channelPrefix;

        return "{$prefix}.node.{$orbId}";
    }

    public function replyChannel(): string
    {
        $prefix = ($this->reverbConfig['use_private_channels'] ?? false)
            ? "private-{$this->channelPrefix}"
            : $this->channelPrefix;

        return "{$prefix}.reply.{$this->orbId}";
    }

    public function namingChannel(): string
    {
        $prefix = ($this->reverbConfig['use_private_channels'] ?? false)
            ? "private-{$this->channelPrefix}"
            : $this->channelPrefix;

        return "{$prefix}.naming";
    }

    public function init(): self
    {
        if ($this->initialized) {
            return $this;
        }

        $this->transport->subscribe($this->nodeChannel(), function (GiopMessage $message): void {
            try {
                $this->security->verifyMessage($message);
                $this->security->assertValidReplyChannel($message->replyChannel);
                $reply = $this->poa->handleGiopMessage($message);
            } catch (SystemException $e) {
                $reply = $message->oneway ? null : GiopMessage::reply(
                    requestId: $message->requestId,
                    sourceOrbId: $this->orbId,
                    status: \NevesSoftware\Orb\Wire\GiopReplyStatus::SYSTEM_EXCEPTION,
                    exception: $e->toArray(),
                );
            }

            if ($reply !== null && $message->replyChannel !== '') {
                $this->transport->publish($message->replyChannel, $this->security->signMessage($reply));
            }
        });

        $this->transport->subscribe($this->replyChannel(), static function (): void {
            // Replies are routed to pendingRequests or temporary listeners
        });

        $this->transport->connect();
        $this->initialized = true;

        return $this;
    }

    public function shutdown(): void
    {
        foreach ($this->remoteTransports as $remote) {
            $remote->disconnect();
        }
        $this->remoteTransports = [];
        $this->transport->disconnect();
        $this->initialized = false;
    }

    public function activateServant(string $objectKey, ServantInterface $servant): Ior
    {
        return $this->poa->activateObject($objectKey, $servant);
    }

    public function objectToString(string $objectKey): string
    {
        $servant = $this->poa->findServant($objectKey);
        if ($servant === null) {
            throw new SystemException(
                SystemException::OBJECT_NOT_EXIST,
                "Cannot export IOR for unactivated object [{$objectKey}]."
            );
        }

        return $this->poa->createIor($objectKey, $servant->interfaceId())->toString();
    }

    public function stringToObject(string $reference): ObjectProxy
    {
        if (str_starts_with($reference, 'corbaname:')) {
            return $this->resolveCorbaname($reference);
        }

        return new ObjectProxy($this, Ior::parse($reference));
    }

    public function resolveInitialReferences(string $identifier): ObjectProxy
    {
        if ($identifier === 'NameService') {
            if ($this->namingCorbaloc !== null && $this->namingCorbaloc !== '') {
                return $this->stringToObject($this->namingCorbaloc);
            }

            $ior = new Ior(
                typeId: 'IDL:omg.org/CosNaming/NamingContext:1.0',
                orbId: $this->orbId,
                objectKey: $this->namingObjectKey,
                channel: $this->namingChannel(),
                profiles: $this->buildProfile() !== [] ? [$this->buildProfile()] : [],
            );

            return new ObjectProxy($this, $ior);
        }

        throw new SystemException(SystemException::INV_OBJREF, "Unknown initial reference [{$identifier}].");
    }

    public function naming(): NamingClient
    {
        return new NamingClient($this, $this->resolveInitialReferences('NameService'));
    }

    public function events(): EventChannel
    {
        if ($this->eventChannel === null) {
            $prefix = ($this->reverbConfig['use_private_channels'] ?? false)
                ? "private-{$this->channelPrefix}.event"
                : "{$this->channelPrefix}.event";
            $this->eventChannel = new EventChannel($this->orbId, $this->transport, $prefix);
        }

        return $this->eventChannel;
    }

    public function av(): AVStreamsManager
    {
        return $this->avStreams ??= new AVStreamsManager($this);
    }

    public function transportForIor(Ior $ior): TransportInterface
    {
        $profile = $ior->primaryProfile();
        if ($profile === null || ! $this->isDifferentReverbEndpoint($profile)) {
            return $this->transport;
        }

        if (! ($this->transport instanceof ReverbTransport)) {
            // In-memory or custom single-bus transport
            return $this->transport;
        }

        $localHost = (string) ($this->reverbConfig['host'] ?? '127.0.0.1');
        $localPort = (int) ($this->reverbConfig['port'] ?? 8080);
        $this->security->assertValidIorEndpoint($ior, $localHost, $localPort);

        $scheme = (string) ($profile['scheme'] ?? 'http');
        $host = (string) ($profile['host'] ?? '127.0.0.1');
        $port = (int) ($profile['port'] ?? 8080);
        $appKey = (string) ($profile['app_key'] ?? ($this->reverbConfig['app_key'] ?? ''));
        $endpointKey = "{$scheme}://{$host}:{$port}/{$appKey}";

        if (! isset($this->remoteTransports[$endpointKey])) {
            // Evict oldest transport to cap outbound socket usage
            if (count($this->remoteTransports) >= 32) {
                $oldestKey = (string) array_key_first($this->remoteTransports);
                $this->remoteTransports[$oldestKey]->disconnect();
                unset($this->remoteTransports[$oldestKey]);
            }

            $remote = new ReverbTransport(
                scheme: $scheme,
                host: $host,
                port: $port,
                appId: (string) ($profile['app_id'] ?? ($this->reverbConfig['app_id'] ?? '')),
                appKey: $appKey,
                // Never forward local app_secret to untrusted/external IOR hosts
                appSecret: (string) ($profile['app_secret'] ?? ''),
                dispatchMode: (string) ($this->reverbConfig['dispatch_mode'] ?? 'auto'),
            );
            $remote->connect();
            $this->remoteTransports[$endpointKey] = $remote;
        }

        return $this->remoteTransports[$endpointKey];
    }

    public function nextRequestId(): string
    {
        $this->sequence++;

        return sprintf('%s-%d-%s', $this->orbId, $this->sequence, bin2hex(random_bytes(4)));
    }

    public function run(?callable $onTick = null, float $tickInterval = 1.0): void
    {
        $this->init();
        $this->transport->runLoop($onTick, $tickInterval);
    }

    /**
     * Build sanitized shared page props for Inertia.js frontends (`@nevessoftware/ns-orb-inertia`).
     *
     * @return array<string, mixed>
     */
    public function inertiaProps(?string $clientOrbId = null): array
    {
        return [
            'orbId' => $clientOrbId,
            'channelPrefix' => $this->channelPrefix,
            'namingCorbaloc' => $this->namingCorbaloc,
            'reverb' => [
                'scheme' => (string) ($this->reverbConfig['scheme'] ?? 'http'),
                'host' => (string) ($this->reverbConfig['host'] ?? '127.0.0.1'),
                'port' => (int) ($this->reverbConfig['port'] ?? 8080),
                'appKey' => (string) ($this->reverbConfig['app_key'] ?? 'ns-orb-key'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildProfile(): array
    {
        if ($this->reverbConfig === []) {
            return [];
        }

        return [
            'transport' => 'reverb',
            'scheme' => (string) ($this->reverbConfig['scheme'] ?? 'http'),
            'host' => (string) ($this->reverbConfig['host'] ?? '127.0.0.1'),
            'port' => (int) ($this->reverbConfig['port'] ?? 8080),
            'app_id' => (string) ($this->reverbConfig['app_id'] ?? 'ns-orb'),
            'app_key' => (string) ($this->reverbConfig['app_key'] ?? 'ns-orb-key'),
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function isDifferentReverbEndpoint(array $profile): bool
    {
        $localHost = (string) ($this->reverbConfig['host'] ?? '127.0.0.1');
        $localPort = (int) ($this->reverbConfig['port'] ?? 8080);

        $remoteHost = (string) ($profile['host'] ?? $localHost);
        $remotePort = (int) ($profile['port'] ?? $localPort);

        return $remoteHost !== $localHost || $remotePort !== $localPort;
    }

    private function resolveCorbaname(string $uri): ObjectProxy
    {
        // Format: corbaname:reverb://host:port/NameService#Module/Service
        [$base, $namePath] = array_pad(explode('#', $uri, 2), 2, '');
        if ($namePath === '') {
            throw new SystemException(SystemException::INV_OBJREF, "corbaname URI missing '#name_path': {$uri}");
        }

        $corbaloc = str_replace('corbaname:', 'corbaloc:', $base);
        $namingProxy = new ObjectProxy($this, Ior::parse($corbaloc));
        $client = new NamingClient($this, $namingProxy);

        return $client->resolve($namePath);
    }
}
