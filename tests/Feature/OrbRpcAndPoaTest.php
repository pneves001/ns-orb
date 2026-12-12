<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Tests\Feature;

use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Exceptions\SystemException;
use NevesSoftware\Orb\Exceptions\UserException;
use NevesSoftware\Orb\Naming\InMemoryNamingStore;
use NevesSoftware\Orb\Naming\NamingServant;
use NevesSoftware\Orb\Naming\NamingService;
use NevesSoftware\Orb\Tests\TestCase;
use NevesSoftware\Orb\Transport\InMemoryTransport;
use NevesSoftware\Orb\Wire\GiopLocateStatus;

final class OrbRpcAndPoaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        InMemoryTransport::resetBus('rpc-bus');
    }

    public function test_orb_poa_naming_and_dii_rpc_roundtrip(): void
    {
        $serverOrb = new Orb('php-server', new InMemoryTransport('rpc-bus'));
        $clientOrb = new Orb('php-client', new InMemoryTransport('rpc-bus'));

        $auditLog = [];

        $greeterIor = $serverOrb->activateServant('Greeter', new DynamicServant(
            interfaceId: 'IDL:Demo/Greeter:1.0',
            operations: [
                'sayHello' => function (string $name): array {
                    if ($name === 'banned') {
                        throw new UserException('IDL:Demo/GreetingRejected:1.0', 'Name is rejected', ['code' => 403]);
                    }

                    return ['message' => "Hello, {$name}!"];
                },
                'logAudit' => function (string $event) use (&$auditLog): void {
                    $auditLog[] = $event;
                },
            ],
        ));

        $namingService = new NamingService(new InMemoryNamingStore());
        $namingServant = new NamingServant($namingService);
        $serverOrb->transport()->subscribe($serverOrb->namingChannel(), static function ($msg) use ($serverOrb, $namingServant): void {
            $reply = (new \NevesSoftware\Orb\Core\PortableObjectAdapter($serverOrb->orbId(), $serverOrb->namingChannel()))
                ->activateObject('NameService', $namingServant);
            // Dispatch through temporary POA with NameService active
            $poa = new \NevesSoftware\Orb\Core\PortableObjectAdapter($serverOrb->orbId(), $serverOrb->namingChannel());
            $poa->activateObject('NameService', $namingServant);
            $rep = $poa->handleGiopMessage($msg);
            if ($rep !== null && $msg->replyChannel !== '') {
                $serverOrb->transport()->publish($msg->replyChannel, $rep);
            }
        });

        $serverOrb->init();
        $clientOrb->init();

        // Bind via NamingClient over GIOP
        $clientOrb->naming()->rebind('prod/Greeter', $greeterIor->toString());

        // Resolve via CosNaming and invoke
        $proxy = $clientOrb->naming()->resolve('prod/Greeter');
        $this->assertSame(GiopLocateStatus::OBJECT_HERE, $proxy->locate());
        $result = $proxy->invoke('sayHello', ['Philip']);
        $this->assertSame(['message' => 'Hello, Philip!'], $result);

        // Oneway call
        $proxy->invoke('logAudit', ['greeted:Philip'], oneway: true);
        $this->assertSame(['greeted:Philip'], $auditLog);

        // UserException propagation
        $this->expectException(UserException::class);
        $proxy->invoke('sayHello', ['banned']);
    }

    public function test_location_forward_redirects_proxy_transparently(): void
    {
        $orbA = new Orb('orb-a', new InMemoryTransport('rpc-bus'));
        $orbB = new Orb('orb-b', new InMemoryTransport('rpc-bus'));

        $realIor = $orbB->activateServant('GreeterV2', new DynamicServant(
            interfaceId: 'IDL:Demo/Greeter:2.0',
            operations: ['ping' => fn (string $v): string => "v2:{$v}"],
        ));

        $oldIor = $orbA->poa()->createIor('GreeterV1');
        $orbA->poa()->registerForward('GreeterV1', $realIor->toString());

        $orbA->init();
        $orbB->init();

        $proxy = $orbB->stringToObject($oldIor->toString());
        $this->assertSame('v2:ok', $proxy->invoke('ping', ['ok']));
        $this->assertSame('GreeterV2', $proxy->ior()->objectKey);
    }

    public function test_unknown_object_throws_object_not_exist(): void
    {
        $orbA = new Orb('orb-a', new InMemoryTransport('rpc-bus'));
        $orbB = new Orb('orb-b', new InMemoryTransport('rpc-bus'));
        $orbA->init();
        $orbB->init();

        $missing = $orbA->poa()->createIor('DoesNotExist');

        $this->expectException(SystemException::class);
        $this->expectExceptionMessage('not activated');
        $orbB->stringToObject($missing->toString())->invoke('ping');
    }
}
