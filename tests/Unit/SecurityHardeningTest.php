<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\AVStreams\QoS;
use NevesSoftware\Orb\AVStreams\StreamQoS;
use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\OrbException;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Idl\Parser;
use NevesSoftware\Orb\Naming\JsonFileNamingStore;
use NevesSoftware\Orb\Security\SecurityPolicy;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\InMemoryTransport;
use NevesSoftware\Orb\Wire\GiopMessage;
use NevesSoftware\Orb\Wire\Ior;

final class SecurityHardeningTest extends TestCase
{
    public function test_security_policy_blocks_untrusted_ior_hosts_and_cleartext_when_tls_required(): void
    {
        $policy = new SecurityPolicy(
            requireTls: true,
            allowArbitraryIorHosts: false,
            allowedHosts: ['trusted.example.com:8443'],
        );

        $trusted = Ior::parse('corbaloc:reverbs://k@trusted.example.com:8443/orb-1/Svc');
        $policy->assertValidIorEndpoint($trusted, '127.0.0.1', 8080);

        $cleartext = Ior::parse('corbaloc:reverb://k@trusted.example.com:8080/orb-1/Svc');
        $this->expectException(SystemException::class);
        $policy->assertValidIorEndpoint($cleartext, '127.0.0.1', 8080);
    }

    public function test_security_policy_blocks_ssrf_to_unlisted_host(): void
    {
        $policy = new SecurityPolicy(
            requireTls: false,
            allowArbitraryIorHosts: false,
            allowedHosts: ['10.0.0.5:8080'],
        );

        $ssrfIor = Ior::parse('corbaloc:reverb://k@169.254.169.254:80/evil/Metadata');
        $this->expectException(SystemException::class);
        $this->expectExceptionMessage('allowlist');
        $policy->assertValidIorEndpoint($ssrfIor, '127.0.0.1', 8080);
    }

    public function test_security_policy_blocks_hijacked_reply_channels(): void
    {
        $policy = new SecurityPolicy();
        $policy->assertValidReplyChannel('orb.reply.client-1');
        $policy->assertValidReplyChannel('private-orb.reply.client-1');

        $this->expectException(SystemException::class);
        $policy->assertValidReplyChannel('orb.naming');
    }

    public function test_giop_hmac_auth_signing_and_tamper_detection(): void
    {
        InMemoryTransport::resetBus('sec-hmac');
        $policy = new SecurityPolicy(
            requireHmacAuth: true,
            hmacSecret: 'super-secret-hmac-key',
        );

        $serverOrb = new Orb('sec-server', new InMemoryTransport('sec-hmac'), security: $policy);
        $clientOrb = new Orb('sec-client', new InMemoryTransport('sec-hmac'), security: $policy);

        $ior = $serverOrb->activateServant('Echo', new DynamicServant(
            interfaceId: 'IDL:Demo/Echo:1.0',
            operations: ['ping' => fn (string $v): string => "ok:{$v}"],
        ));

        $serverOrb->init();
        $clientOrb->init();

        // Signed client succeeds
        $res = $clientOrb->stringToObject($ior->toString())->invoke('ping', ['hmac']);
        $this->assertSame('ok:hmac', $res);

        // Unsigned client is rejected
        $unsignedOrb = new Orb('unsigned-client', new InMemoryTransport('sec-hmac'), security: new SecurityPolicy());
        $unsignedOrb->init();

        $this->expectException(SystemException::class);
        $this->expectExceptionMessage('Missing GIOP authentication signature');
        $unsignedOrb->stringToObject($ior->toString())->invoke('ping', ['forged']);
    }

    public function test_dynamic_servant_blocks_magic_methods_and_enforces_allowlist(): void
    {
        $target = new class {
            public function allowed(): string
            {
                return 'yes';
            }

            public function secretInternal(): string
            {
                return 'no';
            }
        };

        $servant = new DynamicServant(
            interfaceId: 'IDL:Test/Target:1.0',
            target: $target,
            allowedOperations: ['allowed'],
        );

        $this->assertSame('yes', $servant->dispatch('allowed'));

        try {
            $servant->dispatch('__construct');
            $this->fail('Expected magic method rejection');
        } catch (SystemException $e) {
            $this->assertStringContainsString('Magic method', $e->getMessage());
        }

        $this->expectException(SystemException::class);
        $this->expectExceptionMessage('allowlist');
        $servant->dispatch('secretInternal');
    }

    public function test_idl_parser_rejects_forbidden_identifiers(): void
    {
        $this->expectException(OrbException::class);
        (new Parser())->parse('module Bad { interface X { void __construct(); }; };');
    }

    public function test_json_file_naming_store_enforces_capacity_limit(): void
    {
        $path = sys_get_temp_dir() . '/ns-orb-cap-' . uniqid('', true) . '.json';
        try {
            $store = new JsonFileNamingStore($path, maxEntries: 1);
            $store->put('a', ['ior' => 'NSIOR:1']);

            $this->expectException(SystemException::class);
            $this->expectExceptionMessage('capacity limit');
            $store->put('b', ['ior' => 'NSIOR:2']);
        } finally {
            @unlink($path);
        }
    }

    public function test_av_stream_destroy_cleans_up_poa_servants(): void
    {
        InMemoryTransport::resetBus('sec-av-clean');
        $orb = new Orb('av-clean', new InMemoryTransport('sec-av-clean'));
        $orb->av()->createMMDevice('cam', 'source');
        $orb->av()->createMMDevice('player', 'sink');
        $orb->init();

        $ctrl = $orb->av()->streamCtrl();
        $binding = $ctrl->bindDevs(
            $orb->av()->deviceIor('cam'),
            $orb->av()->deviceIor('player'),
            new StreamQoS('s1', [new QoS('audio', 'audio', 'opus')]),
        );

        $streamId = $binding['stream_id'];
        $this->assertNotNull($orb->poa()->findServant("AV_Flow_{$streamId}_audio"));

        $ctrl->destroy($streamId);
        $this->assertNull($orb->poa()->findServant("AV_Flow_{$streamId}_audio"));
        $this->assertNull($orb->poa()->findServant(Ior::parse($binding['source_endpoint_ior'])->objectKey));
        $this->assertNull($orb->poa()->findServant(Ior::parse($binding['sink_endpoint_ior'])->objectKey));
    }
}
