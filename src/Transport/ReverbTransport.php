<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Transport;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Wire\GiopMessage;
use Ratchet\Client\Connector;
use Ratchet\Client\WebSocket;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use Throwable;

/**
 * Laravel Reverb WebSocket & Pusher HTTP Trigger transport for NS-GIOP/1.0.
 */
final class ReverbTransport implements TransportInterface
{
    private readonly PusherProtocolCodec $codec;
    private readonly LoopInterface $loop;
    private readonly ClientInterface $http;

    private ?WebSocket $socket = null;
    private ?string $socketId = null;
    private bool $connected = false;
    private bool $loopRunning = false;

    /** @var array<string, list<callable(GiopMessage): void>> */
    private array $subscriptions = [];

    /** @var array<string, callable(GiopMessage): void> */
    private array $pendingRequests = [];

    public function __construct(
        private readonly string $scheme = 'http',
        private readonly string $host = '127.0.0.1',
        private readonly int $port = 8080,
        private readonly string $appId = 'ns-orb',
        private readonly string $appKey = 'ns-orb-key',
        private readonly string $appSecret = 'ns-orb-secret',
        private readonly string $dispatchMode = 'auto',
        ?LoopInterface $loop = null,
        ?ClientInterface $http = null,
    ) {
        $this->codec = new PusherProtocolCodec($this->appId, $this->appKey, $this->appSecret);
        $this->loop = $loop ?? Loop::get();
        $this->http = $http ?? new Client(['timeout' => 5.0]);
    }

    public function codec(): PusherProtocolCodec
    {
        return $this->codec;
    }

    public function connect(): void
    {
        if ($this->connected && $this->socket !== null) {
            return;
        }

        $url = $this->codec->websocketUrl($this->scheme, $this->host, $this->port);
        $connector = new Connector($this->loop);
        $connectionError = null;
        $established = false;

        $timeoutTimer = $this->loop->addTimer(5.0, function () use (&$connectionError): void {
            $connectionError = new SystemException(
                SystemException::COMM_FAILURE,
                "Timed out connecting to Laravel Reverb at {$this->host}:{$this->port}."
            );
            $this->loop->stop();
        });

        $connector($url)->then(
            function (WebSocket $conn) use ($timeoutTimer, &$established): void {
                $this->socket = $conn;
                $this->connected = true;

                $conn->on('message', function ($msg) use ($timeoutTimer, &$established): void {
                    $frame = $this->codec->decodeFrame((string) $msg);
                    $event = $frame['event'];

                    if ($event === 'pusher:connection_established') {
                        $data = is_array($frame['data']) ? $frame['data'] : [];
                        $this->socketId = isset($data['socket_id']) ? (string) $data['socket_id'] : null;
                        $established = true;
                        $this->loop->cancelTimer($timeoutTimer);
                        $this->resubscribeAll();

                        if (! $this->loopRunning) {
                            $this->loop->stop();
                        }

                        return;
                    }

                    if ($event === 'pusher:ping') {
                        $conn->send($this->codec->encodePong());

                        return;
                    }

                    $this->handleIncomingFrame($frame);
                });

                $conn->on('close', function (): void {
                    $this->connected = false;
                    $this->socket = null;
                    $this->socketId = null;
                });
            },
            function (Throwable $err) use ($timeoutTimer, &$connectionError): void {
                $this->loop->cancelTimer($timeoutTimer);
                $connectionError = new SystemException(
                    SystemException::COMM_FAILURE,
                    "Failed to connect to Laravel Reverb WebSocket ({$this->host}:{$this->port}): {$err->getMessage()}"
                );
                $this->loop->stop();
            }
        );

        $this->loop->run();

        if ($connectionError !== null) {
            throw $connectionError;
        }

        if (! $established) {
            throw new SystemException(
                SystemException::COMM_FAILURE,
                'Reverb WebSocket closed before pusher:connection_established was received.'
            );
        }
    }

    public function disconnect(): void
    {
        $this->loopRunning = false;
        if ($this->socket !== null) {
            $this->socket->close();
            $this->socket = null;
        }
        $this->connected = false;
        $this->socketId = null;
        $this->loop->stop();
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function subscribe(string $channel, callable $handler): void
    {
        $alreadySubscribed = isset($this->subscriptions[$channel]);
        $this->subscriptions[$channel][] = $handler;

        if (! $alreadySubscribed && $this->connected && $this->socket !== null) {
            $this->socket->send($this->codec->encodeSubscribe($channel, $this->socketId));
        }
    }

    public function publish(string $channel, GiopMessage $message): void
    {
        $useWebSocket = match ($this->dispatchMode) {
            'websocket' => true,
            'http_trigger' => false,
            default => $this->connected && $this->socket !== null && str_starts_with($channel, 'private-'),
        };

        if ($useWebSocket) {
            if (! $this->connected || $this->socket === null) {
                throw new SystemException(SystemException::COMM_FAILURE, 'WebSocket is not connected to Reverb.');
            }
            $this->socket->send($this->codec->encodeClientGiop($channel, $message));

            return;
        }

        $req = $this->codec->buildHttpTriggerRequest($this->scheme, $this->host, $this->port, $channel, $message);

        try {
            $response = $this->http->request('POST', $req['url'], [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => $req['body'],
            ]);
            if ($response->getStatusCode() >= 400) {
                throw new SystemException(
                    SystemException::COMM_FAILURE,
                    "Reverb HTTP trigger returned status {$response->getStatusCode()} on [{$channel}]."
                );
            }
        } catch (SystemException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new SystemException(
                SystemException::COMM_FAILURE,
                "Failed to trigger Reverb event on [{$channel}]: {$e->getMessage()}"
            );
        }
    }

    public function request(string $targetChannel, string $replyChannel, GiopMessage $request, float $timeoutSeconds = 10.0): GiopMessage
    {
        if (! $this->connected) {
            $this->connect();
        }

        /** @var GiopMessage|null $reply */
        $reply = null;
        $timedOut = false;
        $wasLoopRunning = $this->loopRunning;

        if (! isset($this->subscriptions[$replyChannel])) {
            $this->subscribe($replyChannel, static function (): void {
            });
        }

        /** @var TimerInterface|null $timer */
        $timer = null;

        $this->pendingRequests[$request->requestId] = function (GiopMessage $msg) use (&$reply, &$timer, $wasLoopRunning): void {
            $reply = $msg;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
            }
            if (! $wasLoopRunning) {
                $this->loop->stop();
            }
        };

        $timer = $this->loop->addTimer($timeoutSeconds, function () use ($request, &$timedOut, $wasLoopRunning): void {
            unset($this->pendingRequests[$request->requestId]);
            $timedOut = true;
            if (! $wasLoopRunning) {
                $this->loop->stop();
            }
        });

        $this->publish($targetChannel, $request);

        if (! $wasLoopRunning && $reply === null && ! $timedOut) {
            $this->loop->run();
        }

        if ($timedOut || $reply === null) {
            throw new SystemException(
                SystemException::TIMEOUT,
                "GIOP request [{$request->requestId}] to [{$targetChannel}] timed out after {$timeoutSeconds}s."
            );
        }

        return $reply;
    }

    public function runLoop(?callable $onTick = null, float $tickInterval = 1.0): void
    {
        if (! $this->connected) {
            $this->connect();
        }

        $this->loopRunning = true;
        $tickTimer = null;

        if ($onTick !== null) {
            $tickTimer = $this->loop->addPeriodicTimer($tickInterval, static function () use ($onTick): void {
                $onTick();
            });
        }

        try {
            $this->loop->run();
        } finally {
            if ($tickTimer !== null) {
                $this->loop->cancelTimer($tickTimer);
            }
            $this->loopRunning = false;
        }
    }

    public function stopLoop(): void
    {
        $this->loopRunning = false;
        $this->loop->stop();
    }

    private function resubscribeAll(): void
    {
        if ($this->socket === null) {
            return;
        }

        foreach (array_keys($this->subscriptions) as $channel) {
            $this->socket->send($this->codec->encodeSubscribe($channel, $this->socketId));
        }
    }

    /**
     * @param  array{event: string, channel: ?string, data: mixed}  $frame
     */
    private function handleIncomingFrame(array $frame): void
    {
        $event = $frame['event'];
        if ($event !== PusherProtocolCodec::EVENT_GIOP && $event !== PusherProtocolCodec::CLIENT_EVENT_GIOP) {
            return;
        }

        if (! is_array($frame['data'])) {
            return;
        }

        try {
            $giop = GiopMessage::fromArray($frame['data']);
        } catch (Throwable) {
            return;
        }

        if (
            in_array($giop->type->value, ['Reply', 'LocateReply'], true) &&
            isset($this->pendingRequests[$giop->requestId])
        ) {
            $callback = $this->pendingRequests[$giop->requestId];
            unset($this->pendingRequests[$giop->requestId]);
            $callback($giop);

            return;
        }

        $channel = $frame['channel'];
        if ($channel !== null && isset($this->subscriptions[$channel])) {
            foreach ($this->subscriptions[$channel] as $handler) {
                $handler($giop);
            }
        }
    }
}
