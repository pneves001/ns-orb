<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\InterOrb;

use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Naming\NamingClient;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Transport\ReverbTransport;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\GiopMessageType;
use NevesSoftware\Orb\Wire\GiopReplyStatus;
use NevesSoftware\Orb\Wire\Ior;

/**
 * Inter-ORB GIOP Bridge & Federation Gateway.
 * Routes GIOP requests across distinct Reverb WebSocket ORB domains and federates CosNaming entries.
 */
final class InterOrbBridge
{
    /** @var array<string, TransportInterface> */
    private array $peerTransports = [];

    /** @var callable(array<string, mixed>): TransportInterface */
    private $transportFactory;

    public function __construct(
        private readonly Orb $localOrb,
        private readonly PeerRegistry $peers,
        private readonly string $bridgeChannel = 'orb.inter',
        ?callable $transportFactory = null,
    ) {
        $this->transportFactory = $transportFactory ?? static function (array $peer): TransportInterface {
            return new ReverbTransport(
                scheme: (string) $peer['scheme'],
                host: (string) $peer['host'],
                port: (int) $peer['port'],
                appId: (string) $peer['app_id'],
                appKey: (string) $peer['app_key'],
                appSecret: (string) $peer['app_secret'],
            );
        };
    }

    public function peers(): PeerRegistry
    {
        return $this->peers;
    }

    /**
     * Start listening on the local ORB's Inter-ORB bridge channel and register the BridgeControl servant.
     */
    public function start(): void
    {
        $this->localOrb->activateServant('InterOrbBridge', new DynamicServant(
            interfaceId: 'IDL:NevesSoftware/Orb/InterOrbBridge:1.0',
            operations: [
                'ping' => fn (): array => [
                    'orb_id' => $this->localOrb->orbId(),
                    'peers' => array_keys($this->peers->all()),
                    'timestamp' => time(),
                ],
                'peers' => fn (): array => $this->peers->all(),
            ],
        ));

        $this->localOrb->transport()->subscribe($this->bridgeChannel, function (GiopMessage $message): void {
            $this->handleBridgeMessage($message);
        });

        $this->localOrb->init();
    }

    /**
     * Ping a remote peer ORB over its Reverb Inter-ORB bridge or node channel.
     *
     * @return array<string, mixed>
     */
    public function pingPeer(string $peerAlias, float $timeoutSeconds = 5.0): array
    {
        $peer = $this->peers->get($peerAlias);
        $transport = $this->peerTransport($peerAlias);
        $targetChannel = "{$peer['channel_prefix']}.node.{$peer['orb_id']}";
        $replyChannel = $this->localOrb->replyChannel();

        $req = GiopMessage::request(
            requestId: $this->localOrb->nextRequestId(),
            sourceOrbId: $this->localOrb->orbId(),
            replyChannel: $replyChannel,
            objectKey: 'InterOrbBridge',
            operation: 'ping',
        );

        $reply = $transport->request($targetChannel, $replyChannel, $req, $timeoutSeconds);
        if ($reply->replyStatus === GiopReplyStatus::SYSTEM_EXCEPTION) {
            throw SystemException::fromArray((array) ($reply->payload['exception'] ?? []));
        }

        $result = $reply->payload['result'] ?? [];

        return is_array($result) ? $result : ['pong' => $result];
    }

    /**
     * Forward a GIOP request to a specific registered peer ORB.
     */
    public function forwardToPeer(string $peerAlias, GiopMessage $message, float $timeoutSeconds = 10.0): GiopMessage
    {
        $peer = $this->peers->get($peerAlias);
        $transport = $this->peerTransport($peerAlias);
        $targetChannel = "{$peer['channel_prefix']}.node.{$peer['orb_id']}";
        $replyChannel = $message->replyChannel !== '' ? $message->replyChannel : $this->localOrb->replyChannel();

        return $transport->request($targetChannel, $replyChannel, $message, $timeoutSeconds);
    }

    /**
     * Pull object bindings from a remote peer's CosNaming NameServer into the local NamingService
     * under the configured naming_prefix (federated naming).
     */
    public function syncNamingFromPeer(string $peerAlias, NamingService $localNaming): int
    {
        $peer = $this->peers->get($peerAlias);
        $transport = $this->peerTransport($peerAlias);
        $namingChannel = "{$peer['channel_prefix']}.naming";
        $remoteNamingIor = new Ior(
            typeId: 'IDL:omg.org/CosNaming/NamingContext:1.0',
            orbId: (string) $peer['orb_id'],
            objectKey: 'NameService',
            channel: $namingChannel,
            profiles: [[
                'transport' => 'reverb',
                'scheme' => $peer['scheme'],
                'host' => $peer['host'],
                'port' => $peer['port'],
                'app_id' => $peer['app_id'],
                'app_key' => $peer['app_key'],
            ]],
        );

        $replyChannel = $this->localOrb->replyChannel();
        $req = GiopMessage::request(
            requestId: $this->localOrb->nextRequestId(),
            sourceOrbId: $this->localOrb->orbId(),
            replyChannel: $replyChannel,
            objectKey: 'NameService',
            operation: 'list',
            arguments: [''],
        );

        $reply = $transport->request($namingChannel, $replyChannel, $req, $this->localOrb->defaultTimeout());
        if ($reply->replyStatus !== GiopReplyStatus::NO_EXCEPTION) {
            throw SystemException::fromArray((array) ($reply->payload['exception'] ?? []));
        }

        $bindings = $reply->payload['result'] ?? [];
        if (! is_array($bindings)) {
            return 0;
        }

        $prefix = trim((string) $peer['naming_prefix'], '/');
        $count = 0;

        foreach ($bindings as $namePath => $record) {
            if (! is_array($record) || ($record['type'] ?? '') !== 'object' || ! is_string($record['ior'] ?? null)) {
                continue;
            }
            $targetPath = $prefix !== '' ? "{$prefix}/{$namePath}" : (string) $namePath;
            $localNaming->rebind($targetPath, $record['ior'], (string) ($record['kind'] ?? 'object'));
            $count++;
        }

        return $count;
    }

    public function buildPeerCorbaloc(string $peerAlias, string $objectKey): string
    {
        $peer = $this->peers->get($peerAlias);
        $scheme = $peer['scheme'] === 'https' ? 'reverbs' : 'reverb';

        return "corbaloc:{$scheme}://{$peer['app_key']}@{$peer['host']}:{$peer['port']}/{$peer['orb_id']}/{$objectKey}";
    }

    private function handleBridgeMessage(GiopMessage $message): void
    {
        if ($message->type !== GiopMessageType::REQUEST) {
            return;
        }

        try {
            $this->localOrb->security()->verifyMessage($message);
            $this->localOrb->security()->assertValidReplyChannel($message->replyChannel);
        } catch (SystemException $e) {
            if (! $message->oneway && $message->replyChannel !== '') {
                $reply = GiopMessage::reply(
                    requestId: $message->requestId,
                    sourceOrbId: $this->localOrb->orbId(),
                    status: GiopReplyStatus::SYSTEM_EXCEPTION,
                    exception: $e->toArray(),
                );
                $this->localOrb->transport()->publish($message->replyChannel, $reply);
            }

            return;
        }

        $targetOrbId = (string) ($message->serviceContexts['target_orb_id'] ?? '');
        if ($targetOrbId !== '' && $targetOrbId !== $this->localOrb->orbId()) {
            $peer = $this->peers->findByOrbId($targetOrbId);
            if ($peer !== null) {
                $reply = $this->forwardToPeer((string) $peer['alias'], $message);
                if ($message->replyChannel !== '') {
                    $this->localOrb->transport()->publish(
                        $message->replyChannel,
                        $this->localOrb->security()->signMessage($reply),
                    );
                }

                return;
            }
        }

        $reply = $this->localOrb->poa()->handleGiopMessage($message);
        if ($reply !== null && $message->replyChannel !== '') {
            $this->localOrb->transport()->publish(
                $message->replyChannel,
                $this->localOrb->security()->signMessage($reply),
            );
        }
    }

    private function peerTransport(string $peerAlias): TransportInterface
    {
        if (! isset($this->peerTransports[$peerAlias])) {
            $peer = $this->peers->get($peerAlias);
            $transport = ($this->transportFactory)($peer);
            $transport->connect();
            $this->peerTransports[$peerAlias] = $transport;
        }

        return $this->peerTransports[$peerAlias];
    }
}
