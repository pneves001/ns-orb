<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Console;

use Illuminate\Console\Command;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Events\EventChannel;
use NevesSoftware\Orb\Events\EventChannelServant;
use NevesSoftware\Orb\Events\OrbEvent;

final class OrbEventsCommand extends Command
{
    protected $signature = 'orb:events
        {action=listen : Action: listen, publish, server, topics}
        {topic? : Event topic or wildcard pattern (defaults to *)}
        {--payload= : JSON payload for publish action}
        {--once : Initialize/publish and exit without entering the event loop}';

    protected $description = 'Publish, listen to, or serve CORBA-style ORB EventChannel messages over Laravel Reverb WebSockets';

    public function handle(Orb $orb, EventChannel $events): int
    {
        $action = (string) $this->argument('action');
        $topic = (string) ($this->argument('topic') ?: '*');

        return match ($action) {
            'publish' => $this->handlePublish($events, $topic),
            'topics' => $this->handleTopics($events),
            'listen' => $this->handleListen($orb, $events, $topic),
            'server' => $this->handleServer($orb, $events),
            default => $this->unknownAction($action),
        };
    }

    private function handlePublish(EventChannel $events, string $topic): int
    {
        $rawPayload = (string) ($this->option('payload') ?? '{}');
        $decoded = json_decode($rawPayload, true);
        $payload = json_last_error() === JSON_ERROR_NONE ? $decoded : $rawPayload;

        $event = $events->publish($topic, $payload);
        $this->info("Published ORB event [{$event->eventId}] to topic [{$event->topic}].");

        return self::SUCCESS;
    }

    private function handleTopics(EventChannel $events): int
    {
        $topics = $events->topics();
        if ($topics === []) {
            $this->info('No buffered ORB event topics.');

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($topics as $topic => $count) {
            $rows[] = [$topic, (string) $count];
        }
        $this->table(['Topic', 'Buffered Events'], $rows);

        return self::SUCCESS;
    }

    private function handleListen(Orb $orb, EventChannel $events, string $topic): int
    {
        $events->subscribe($topic, function (OrbEvent $event): void {
            $this->line(sprintf(
                '[%s] (%s) %s',
                $event->topic,
                $event->sourceOrbId,
                json_encode($event->payload, JSON_THROW_ON_ERROR)
            ));
        });

        $this->info("Listening for ORB events matching [{$topic}] on [{$events->wireChannel($topic)}].");

        if ((bool) $this->option('once')) {
            $orb->init();
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }

    private function handleServer(Orb $orb, EventChannel $events): int
    {
        $ior = $orb->activateServant('EventChannel', new EventChannelServant($events));
        $events->subscribe('*', static function (): void {
        });

        $this->info("EventChannel servant mounted -> {$ior->toCorbaloc()}");
        $this->line("  IOR: {$ior->toString()}");

        if ((bool) $this->option('once')) {
            $orb->init();
            $orb->shutdown();

            return self::SUCCESS;
        }

        $orb->run();

        return self::SUCCESS;
    }

    private function unknownAction(string $action): int
    {
        $this->error("Unknown orb:events action [{$action}]. Expected: listen, publish, server, topics.");

        return self::FAILURE;
    }
}
