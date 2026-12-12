<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\ReverbTransport;

final class ReverbLiveLoopbackTest extends TestCase
{
    public function test_live_websocket_pusher_v7_giop_roundtrip(): void
    {
        $serverScript = <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';

use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use React\EventLoop\Loop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

$loop = Loop::get();
$socket = new SocketServer('127.0.0.1:0', [], $loop);
$port = parse_url($socket->getAddress(), PHP_URL_PORT);

$negotiator = new ServerNegotiator(new RequestVerifier(), new \GuzzleHttp\Psr7\HttpFactory());
$clients = new SplObjectStorage();
$channels = [];

$sendWs = static function (ConnectionInterface $conn, string $payload): void {
    $frame = new Frame($payload, true, Frame::OP_TEXT);
    $conn->write($frame->getContents());
};

$socket->on('connection', static function (ConnectionInterface $conn) use ($negotiator, $clients, &$channels, $sendWs): void {
    $upgraded = false;
    $buffer = '';
    $msgBuffer = null;

    $conn->on('data', static function (string $chunk) use ($conn, &$upgraded, &$buffer, &$msgBuffer, $negotiator, $clients, &$channels, $sendWs): void {
        if (!$upgraded) {
            $buffer .= $chunk;
            if (!str_contains($buffer, "\r\n\r\n")) {
                return;
            }
            $request = \GuzzleHttp\Psr7\Message::parseRequest($buffer);
            $response = $negotiator->handshake($request);
            $conn->write(\GuzzleHttp\Psr7\Message::toString($response));
            $upgraded = true;
            $clients->attach($conn);

            $msgBuffer = new MessageBuffer(
                new CloseFrameChecker(),
                static function ($msg) use ($conn, &$channels, $sendWs): void {
                    $frame = json_decode((string) $msg, true);
                    if (!is_array($frame)) {
                        return;
                    }
                    $event = $frame['event'] ?? '';
                    if ($event === 'pusher:subscribe') {
                        $ch = $frame['data']['channel'] ?? '';
                        if ($ch !== '') {
                            $channels[$ch][] = $conn;
                            $sendWs($conn, json_encode([
                                'event' => 'pusher_internal:subscription_succeeded',
                                'channel' => $ch,
                                'data' => '{}',
                            ]));
                        }
                        return;
                    }
                    if ($event === 'client-giop') {
                        $ch = $frame['channel'] ?? '';
                        $out = json_encode([
                            'event' => 'giop.message',
                            'channel' => $ch,
                            'data' => $frame['data'],
                        ]);
                        foreach ($channels[$ch] ?? [] as $sub) {
                            if ($sub !== $conn) {
                                $sendWs($sub, $out);
                            }
                        }
                    }
                },
                null,
                false
            );

            $sendWs($conn, json_encode([
                'event' => 'pusher:connection_established',
                'data' => json_encode(['socket_id' => '999.1', 'activity_timeout' => 30]),
            ]));
            return;
        }

        $msgBuffer->onData($chunk);
    });
});

$loop->futureTick(static function () use ($port): void {
    echo "READY:$port\n";
    flush();
});
$loop->addTimer(10.0, static fn () => $loop->stop());
$loop->run();
PHP;

        $tmpScript = __DIR__ . '/../../.tmp_reverb_loopback.php';
        file_put_contents($tmpScript, $serverScript);

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open(PHP_BINARY . ' ' . escapeshellarg($tmpScript), $descriptors, $pipes, realpath(__DIR__ . '/../..'));
        $this->assertIsResource($proc);

        try {
            $readyLine = '';
            $stdoutLines = [];
            while (($line = fgets($pipes[1])) !== false) {
                $trimmed = trim($line);
                $stdoutLines[] = $trimmed;
                if (str_starts_with($trimmed, 'READY:')) {
                    $readyLine = $trimmed;
                    break;
                }
            }
            $stderr = $readyLine === '' ? (stream_get_contents($pipes[2]) ?: '') : '';
            $this->assertNotSame('', $readyLine, "Loopback server did not emit READY. Stdout: " . implode(' | ', $stdoutLines) . " Stderr: {$stderr}");
            $port = (int) substr($readyLine, 6);

            $serverTransport = new ReverbTransport(
                scheme: 'http',
                host: '127.0.0.1',
                port: $port,
                dispatchMode: 'websocket',
            );
            $clientTransport = new ReverbTransport(
                scheme: 'http',
                host: '127.0.0.1',
                port: $port,
                dispatchMode: 'websocket',
            );

            $serverOrb = new Orb('ws-php-server', $serverTransport);
            $clientOrb = new Orb('ws-php-client', $clientTransport);

            $ior = $serverOrb->activateServant('Echo', new DynamicServant(
                interfaceId: 'IDL:Demo/Echo:1.0',
                operations: ['echo' => fn (string $s): string => "ws:{$s}"],
            ));

            $serverOrb->init();
            $clientOrb->init();

            // Run client request while server transport shares the same ReactPHP event loop
            $proxy = $clientOrb->stringToObject($ior->toString());
            $result = $proxy->invoke('echo', ['reverb-ok'], timeoutSeconds: 3.0);
            $this->assertSame('ws:reverb-ok', $result);

            $serverOrb->shutdown();
            $clientOrb->shutdown();
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            @unlink($tmpScript);
        }
    }
}
