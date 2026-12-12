<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Wire\Ior;

final class IorTest extends TestCase
{
    public function test_nsior_encode_and_parse_roundtrip(): void
    {
        $ior = new Ior(
            typeId: 'IDL:Demo/Greeter:1.0',
            orbId: 'php-core',
            objectKey: 'Greeter',
            channel: 'orb.node.php-core',
            profiles: [[
                'transport' => 'reverb',
                'scheme' => 'http',
                'host' => '127.0.0.1',
                'port' => 8080,
                'app_key' => 'ns-orb-key',
            ]],
        );

        $encoded = $ior->toString();
        $this->assertStringStartsWith('NSIOR:', $encoded);

        $decoded = Ior::parse($encoded);
        $this->assertSame('IDL:Demo/Greeter:1.0', $decoded->typeId);
        $this->assertSame('php-core', $decoded->orbId);
        $this->assertSame('Greeter', $decoded->objectKey);
        $this->assertSame('orb.node.php-core', $decoded->channel);
        $this->assertSame('corbaloc:reverb://ns-orb-key@127.0.0.1:8080/php-core/Greeter', $decoded->toCorbaloc());
    }

    public function test_corbaloc_reverb_and_reverbs_parsing(): void
    {
        $ior = Ior::parse('corbaloc:reverbs://my-key@ws.example.com:8443/rust-orb/InvoiceService');
        $this->assertSame('rust-orb', $ior->orbId);
        $this->assertSame('InvoiceService', $ior->objectKey);
        $this->assertSame('orb.node.rust-orb', $ior->channel);
        $this->assertSame('https', $ior->primaryProfile()['scheme']);
        $this->assertSame(8443, $ior->primaryProfile()['port']);
        $this->assertSame('my-key', $ior->primaryProfile()['app_key']);
    }

    public function test_invalid_reference_throws_inv_objref(): void
    {
        $this->expectException(SystemException::class);
        Ior::parse('http://not-an-ior');
    }
}
