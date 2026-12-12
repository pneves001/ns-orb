<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\AVStreams\MediaFrame;
use NevesSoftware\Orb\AVStreams\QoS;
use NevesSoftware\Orb\AVStreams\StreamQoS;
use NevesSoftware\Orb\AVStreams\StreamState;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\UserException;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\InMemoryTransport;

final class AVStreamsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        InMemoryTransport::resetBus('av-bus');
    }

    public function test_mmdevice_vdev_stream_ctrl_and_audio_video_frame_streaming(): void
    {
        $sourceOrb = new Orb('av-source-orb', new InMemoryTransport('av-bus'));
        $sinkOrb = new Orb('av-sink-orb', new InMemoryTransport('av-bus'));
        $ctrlOrb = new Orb('av-ctrl-orb', new InMemoryTransport('av-bus'));

        $micCam = $sourceOrb->av()->createMMDevice('cam-mic', 'source');
        $player = $sinkOrb->av()->createMMDevice('player', 'sink');

        $sourceOrb->init();
        $sinkOrb->init();
        $ctrlOrb->init();

        $qos = new StreamQoS('meeting-room-1', [
            new QoS('audio', 'audio', 'opus', bitrateKbps: 128, sampleRate: 48000, channels: 2),
            new QoS('video', 'video', 'vp8', bitrateKbps: 1500, width: 1280, height: 720, fps: 30),
        ]);

        $ctrl = $ctrlOrb->av()->streamCtrl();
        $binding = $ctrl->bindDevs(
            $sourceOrb->av()->deviceIor('cam-mic'),
            $sinkOrb->av()->deviceIor('player'),
            $qos
        );

        $streamId = $binding['stream_id'];
        $this->assertSame(StreamState::BOUND->value, $binding['state']);

        $sourceEp = $micCam->endpoint($streamId);
        $sinkEp = $player->endpoint($streamId);
        $this->assertNotNull($sourceEp);
        $this->assertNotNull($sinkEp);

        $received = [];
        $sinkEp->onFrame(static function (MediaFrame $frame) use (&$received): void {
            $received[] = $frame;
        });

        $ctrl->start($streamId);
        $this->assertSame(StreamState::STARTED, $ctrl->getState($streamId));

        // Stream audio + video frames
        $audioFrame = MediaFrame::fromRawBytes($streamId, 'audio', 'audio', 1, 'opus', 'OPUS_BYTES_1');
        $videoFrame = MediaFrame::fromRawBytes($streamId, 'video', 'video', 1, 'vp8', 'VP8_KEYFRAME_1', keyframe: true);

        $sourceEp->pushFrame($audioFrame);
        $sourceEp->pushFrame($videoFrame);

        $this->assertCount(2, $received);
        $this->assertSame('OPUS_BYTES_1', $received[0]->rawBytes());
        $this->assertSame('VP8_KEYFRAME_1', $received[1]->rawBytes());
        $this->assertTrue($received[1]->keyframe);

        // Pause drops frames while paused
        $ctrl->pause($streamId);
        $this->assertSame(StreamState::PAUSED, $ctrl->getState($streamId));
        $sourceEp->pushFrame(MediaFrame::fromRawBytes($streamId, 'audio', 'audio', 2, 'opus', 'DROPPED'));
        $this->assertCount(2, $received);

        // Resume restores frame delivery
        $ctrl->resume($streamId);
        $this->assertSame(StreamState::STARTED, $ctrl->getState($streamId));
        $sourceEp->pushFrame(MediaFrame::fromRawBytes($streamId, 'audio', 'audio', 3, 'opus', 'RESUMED'));
        $this->assertCount(3, $received);
        $this->assertCount(2, $sinkEp->pullFrames('audio'));

        // Stop & destroy
        $ctrl->stop($streamId);
        $this->assertSame(StreamState::STOPPED, $ctrl->getState($streamId));
        $ctrl->destroy($streamId);
        $this->assertSame(StreamState::DESTROYED, $ctrl->getState($streamId));
    }

    public function test_vdev_rejects_unsupported_codec(): void
    {
        $sourceOrb = new Orb('av-codec-orb', new InMemoryTransport('av-bus'));
        $sinkOrb = new Orb('av-codec-sink', new InMemoryTransport('av-bus'));

        $sourceOrb->av()->createMMDevice('restricted-cam', 'source', supportedCodecs: ['vp8']);
        $sinkOrb->av()->createMMDevice('player', 'sink');

        $sourceOrb->init();
        $sinkOrb->init();

        $this->expectException(UserException::class);
        $sourceOrb->av()->streamCtrl()->bindDevs(
            $sourceOrb->av()->deviceIor('restricted-cam'),
            $sinkOrb->av()->deviceIor('player'),
            new StreamQoS('test', [new QoS('video', 'video', 'prores')]),
        );
    }
}
