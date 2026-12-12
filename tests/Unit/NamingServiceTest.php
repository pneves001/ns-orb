<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Unit;

use NevesSoftware\Orb\Exceptions\UserException;
use NevesSoftware\Orb\Naming\InMemoryNamingStore;
use NevesSoftware\Orb\Naming\JsonFileNamingStore;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Tests\TestCase;

final class NamingServiceTest extends TestCase
{
    public function test_hierarchical_bind_resolve_rebind_unbind(): void
    {
        $naming = new NamingService(new InMemoryNamingStore());
        $naming->bindNewContext('prod/billing');
        $naming->bind('prod/billing/InvoiceService', 'NSIOR:abc');

        $this->assertSame('NSIOR:abc', $naming->resolve('prod/billing/InvoiceService'));

        $naming->rebind('prod/billing/InvoiceService', 'NSIOR:xyz');
        $this->assertSame('NSIOR:xyz', $naming->resolve('prod/billing/InvoiceService'));

        $listed = $naming->list('prod/billing');
        $this->assertArrayHasKey('prod/billing/InvoiceService', $listed);

        $naming->unbind('prod/billing/InvoiceService');

        $this->expectException(UserException::class);
        $naming->resolve('prod/billing/InvoiceService');
    }

    public function test_duplicate_bind_throws_already_bound(): void
    {
        $naming = new NamingService(new InMemoryNamingStore());
        $naming->bind('Greeter', 'NSIOR:1');

        $this->expectException(UserException::class);
        $naming->bind('Greeter', 'NSIOR:2');
    }

    public function test_json_file_naming_store_persists(): void
    {
        $path = sys_get_temp_dir() . '/ns-orb-naming-' . uniqid('', true) . '.json';
        try {
            $namingA = new NamingService(new JsonFileNamingStore($path));
            $namingA->rebind('edge/Echo', 'NSIOR:persisted');

            $namingB = new NamingService(new JsonFileNamingStore($path));
            $this->assertSame('NSIOR:persisted', $namingB->resolve('edge/Echo'));
        } finally {
            @unlink($path);
        }
    }
}
