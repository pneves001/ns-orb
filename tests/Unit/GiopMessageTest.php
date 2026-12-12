<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Wire\GiopLocateStatus;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\GiopMessageType;
use NevesSoftware\Orb\Wire\GiopReplyStatus;

final class GiopMessageTest extends TestCase
{
    public function test_request_and_reply_json_roundtrip(): void
    {
        $req = GiopMessage::request(
            requestId: 'req-1',
            sourceOrbId: 'orb-a',
            replyChannel: 'orb.reply.orb-a',
            objectKey: 'Greeter',
            operation: 'sayHello',
            arguments: [['name' => 'Philip', 'priority' => 'HIGH']],
        );

        $decoded = GiopMessage::fromJson($req->toJson());
        $this->assertSame(GiopMessageType::REQUEST, $decoded->type);
        $this->assertSame('req-1', $decoded->requestId);
        $this->assertSame('Greeter', $decoded->objectKey);
        $this->assertSame('sayHello', $decoded->operation);
        $this->assertSame('Philip', $decoded->payload['arguments'][0]['name']);

        $reply = GiopMessage::reply('req-1', 'orb-b', GiopReplyStatus::NO_EXCEPTION, ['ok' => true]);
        $decodedReply = GiopMessage::fromJson($reply->toJson());
        $this->assertSame(GiopMessageType::REPLY, $decodedReply->type);
        $this->assertSame(GiopReplyStatus::NO_EXCEPTION, $decodedReply->replyStatus);
        $this->assertTrue($decodedReply->payload['result']['ok']);
    }

    public function test_locate_request_and_reply(): void
    {
        $loc = GiopMessage::locateRequest('loc-1', 'orb-a', 'orb.reply.orb-a', 'Billing');
        $decoded = GiopMessage::fromJson($loc->toJson());
        $this->assertSame(GiopMessageType::LOCATE_REQUEST, $decoded->type);

        $rep = GiopMessage::locateReply('loc-1', 'orb-b', GiopLocateStatus::OBJECT_HERE);
        $decodedRep = GiopMessage::fromJson($rep->toJson());
        $this->assertSame(GiopLocateStatus::OBJECT_HERE, $decodedRep->locateStatus);
    }
}
