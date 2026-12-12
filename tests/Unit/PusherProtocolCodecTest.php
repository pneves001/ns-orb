<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\PusherProtocolCodec;
use NevesSoftware\Orb\Wire\GiopMessage;

final class PusherProtocolCodecTest extends TestCase
{
    public function test_websocket_url_and_private_channel_auth(): void
    {
        $codec = new PusherProtocolCodec('app-1', 'key-1', 'secret-1');

        $this->assertSame(
            'ws://127.0.0.1:8080/app/key-1?protocol=7&client=ns-orb&version=1.0',
            $codec->websocketUrl('http', '127.0.0.1', 8080)
        );

        $subJson = $codec->encodeSubscribe('private-orb.node.alpha', '123.456');
        $sub = json_decode($subJson, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('pusher:subscribe', $sub['event']);
        $this->assertSame('private-orb.node.alpha', $sub['data']['channel']);
        $expectedSig = 'key-1:' . hash_hmac('sha256', '123.456:private-orb.node.alpha', 'secret-1');
        $this->assertSame($expectedSig, $sub['data']['auth']);
    }

    public function test_http_trigger_request_is_signed_for_reverb(): void
    {
        $codec = new PusherProtocolCodec('app-1', 'key-1', 'secret-1');
        $msg = GiopMessage::request('r1', 'orb-a', 'orb.reply.orb-a', 'Greeter', 'ping', ['hi']);

        $req = $codec->buildHttpTriggerRequest('http', '127.0.0.1', 8080, 'orb.node.orb-b', $msg);
        $this->assertStringContainsString('/apps/app-1/events?', $req['url']);
        $this->assertStringContainsString('auth_signature=', $req['url']);
        $this->assertStringContainsString('giop.message', $req['body']);
    }
}
