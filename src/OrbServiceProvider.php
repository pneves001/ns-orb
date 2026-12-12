<?php

declare(strict_types=1);

namespace NevesSoftware\Orb;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use NevesSoftware\Orb\AVStreams\StreamCtrl;
use NevesSoftware\Orb\Console\OrbAvCommand;
use NevesSoftware\Orb\Console\OrbEventsCommand;
use NevesSoftware\Orb\Console\OrbIdlCommand;
use NevesSoftware\Orb\Console\OrbInstallCommand;
use NevesSoftware\Orb\Console\OrbInterOrbCommand;
use NevesSoftware\Orb\Console\OrbNamingServerCommand;
use NevesSoftware\Orb\Console\OrbServerCommand;
use NevesSoftware\Orb\Console\OrbStatusCommand;
use NevesSoftware\Orb\Contracts\NamingStoreInterface;
use NevesSoftware\Orb\Contracts\TransportInterface;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Events\EventChannel;
use NevesSoftware\Orb\Events\ShouldBroadcastToOrb;
use NevesSoftware\Orb\Idl\IdlCompiler;
use NevesSoftware\Orb\InterOrb\InterOrbBridge;
use NevesSoftware\Orb\InterOrb\PeerRegistry;
use NevesSoftware\Orb\Naming\InMemoryNamingStore;
use NevesSoftware\Orb\Naming\JsonFileNamingStore;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Security\SecurityPolicy;
use NevesSoftware\Orb\Transport\InMemoryTransport;
use NevesSoftware\Orb\Transport\ReverbTransport;

final class OrbServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/orb.php', 'orb');

        $this->app->singleton(TransportInterface::class, function (): TransportInterface {
            $driver = (string) config('orb.transport', 'reverb');
            if ($driver === 'memory') {
                return new InMemoryTransport((string) config('orb.orb_id', 'laravel-orb'));
            }

            $reverb = (array) config('orb.reverb', []);

            return new ReverbTransport(
                scheme: (string) ($reverb['scheme'] ?? 'http'),
                host: (string) ($reverb['host'] ?? '127.0.0.1'),
                port: (int) ($reverb['port'] ?? 8080),
                appId: (string) ($reverb['app_id'] ?? 'ns-orb'),
                appKey: (string) ($reverb['app_key'] ?? 'ns-orb-key'),
                appSecret: (string) ($reverb['app_secret'] ?? 'ns-orb-secret'),
                dispatchMode: (string) ($reverb['dispatch_mode'] ?? 'auto'),
            );
        });

        $this->app->singleton(NamingStoreInterface::class, function (): NamingStoreInterface {
            $driver = (string) config('orb.naming.store', 'json');
            if ($driver === 'memory') {
                return new InMemoryNamingStore();
            }

            $path = (string) config('orb.naming.store_path', storage_path('orb/naming.json'));

            return new JsonFileNamingStore($path);
        });

        $this->app->singleton(NamingService::class, function (Application $app): NamingService {
            return new NamingService($app->make(NamingStoreInterface::class));
        });

        $this->app->singleton(SecurityPolicy::class, static function (): SecurityPolicy {
            $sec = (array) config('orb.security', []);
            $allowed = array_values(array_map('strval', (array) ($sec['allowed_hosts'] ?? [])));
            foreach ((array) config('orb.inter_orb.peers', []) as $peer) {
                if (is_array($peer) && isset($peer['host'])) {
                    $host = (string) $peer['host'];
                    $port = (int) ($peer['port'] ?? 8080);
                    $allowed[] = "{$host}:{$port}";
                }
            }

            return new SecurityPolicy(
                requireTls: (bool) ($sec['require_tls'] ?? false),
                allowArbitraryIorHosts: (bool) ($sec['allow_arbitrary_ior_hosts'] ?? false),
                allowedHosts: array_values(array_unique(array_filter($allowed))),
                requireHmacAuth: (bool) ($sec['require_hmac_auth'] ?? false),
                hmacSecret: (string) ($sec['hmac_secret'] ?? ''),
                replayWindowSeconds: (int) ($sec['replay_window_seconds'] ?? 300),
            );
        });

        $this->app->singleton(Orb::class, function (Application $app): Orb {
            $reverb = (array) config('orb.reverb', []);

            return new Orb(
                orbId: (string) config('orb.orb_id', 'laravel-orb'),
                transport: $app->make(TransportInterface::class),
                reverbConfig: $reverb,
                channelPrefix: (string) ($reverb['channel_prefix'] ?? 'orb'),
                requestTimeout: (float) ($reverb['request_timeout'] ?? 10.0),
                namingCorbaloc: config('orb.naming.corbaloc') ? (string) config('orb.naming.corbaloc') : null,
                namingObjectKey: (string) config('orb.naming.object_key', 'NameService'),
                security: $app->make(SecurityPolicy::class),
            );
        });

        $this->app->singleton(PeerRegistry::class, function (): PeerRegistry {
            return new PeerRegistry((array) config('orb.inter_orb.peers', []));
        });

        $this->app->singleton(InterOrbBridge::class, function (Application $app): InterOrbBridge {
            return new InterOrbBridge(
                localOrb: $app->make(Orb::class),
                peers: $app->make(PeerRegistry::class),
                bridgeChannel: (string) config('orb.inter_orb.bridge_channel', 'orb.inter'),
            );
        });

        $this->app->singleton(IdlCompiler::class, static fn (): IdlCompiler => new IdlCompiler());

        $this->app->singleton(EventChannel::class, function (Application $app): EventChannel {
            return new EventChannel(
                orbId: (string) config('orb.orb_id', 'laravel-orb'),
                transport: $app->make(TransportInterface::class),
                channelPrefix: (string) config('orb.events.channel_prefix', 'orb.event'),
                maxBufferSize: (int) config('orb.events.buffer_size', 200),
                laravelEvents: $app->bound(Dispatcher::class) ? $app->make(Dispatcher::class) : null,
            );
        });

        $this->app->singleton(StreamCtrl::class, static function (Application $app): StreamCtrl {
            return $app->make(Orb::class)->av()->streamCtrl();
        });
    }

    public function boot(): void
    {
        if ((bool) config('orb.events.bridge_laravel_events', true) && $this->app->bound(Dispatcher::class)) {
            $events = $this->app->make(Dispatcher::class);
            $events->listen('*', function (string $eventName, array $data): void {
                $eventObj = $data[0] ?? null;
                if ($eventObj instanceof ShouldBroadcastToOrb) {
                    $this->app->make(EventChannel::class)->publish(
                        $eventObj->orbTopic(),
                        $eventObj->orbPayload(),
                    );
                }
            });
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/orb.php' => config_path('orb.php'),
            ], 'orb-config');

            $this->publishes([
                __DIR__ . '/../idl' => base_path('idl'),
            ], 'orb-idl');

            $this->commands([
                OrbInstallCommand::class,
                OrbServerCommand::class,
                OrbNamingServerCommand::class,
                OrbInterOrbCommand::class,
                OrbIdlCommand::class,
                OrbStatusCommand::class,
                OrbEventsCommand::class,
                OrbAvCommand::class,
            ]);
        }
    }
}
