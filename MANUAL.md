# `ns-orb` Complete Multi-Port Developer Manual

`nevessoftware/ns-orb` is a CORBA-inspired Object Request Broker (ORB) built on **Laravel Reverb** WebSockets (`NS-GIOP/1.0`) with first-class support for:

| Port / Target | Package / Module | Runtime / Framework |
| --- | --- | --- |
| **PHP** | `nevessoftware/ns-orb` ([composer.json](composer.json)) | `laravel/framework` (^12/^13) + `laravel/reverb` |
| **Rust** | `ns-orb-rust` ([ports/rust](ports/rust/Cargo.toml)) | `laravel/rust-framework` (Tokio + Axum + Tungstenite) |
| **Go** | `github.com/nevessoftware/ns-orb-go` ([ports/go](ports/go/go.mod)) | `go.laravel.com` (`net/http` + Gorilla WebSocket) |
| **Dart** | `ns_orb_dart` ([ports/dart](ports/dart/pubspec.yaml)) | `daravel` + `daravel_reverb` (`dart:io` WebSocket) |
| **TypeScript / JavaScript** | `@nevessoftware/ns-orb-js` ([ports/js](ports/js/package.json)) | Node.js 22+, Browser, Bun, Deno (zero-build ESM + `.d.ts`) |
| **Vue.js 3** | `@nevessoftware/ns-orb-vue` ([ports/vue](ports/vue/package.json)) | Standalone Vue 3 Plugin & Composables (`vue ^3.4`) |
| **Inertia.js** | `@nevessoftware/ns-orb-inertia` ([ports/inertia](ports/inertia/package.json)) | Vue 3, React, Svelte, TypeScript |

---

## 1. Architecture & Wire Protocol (`NS-GIOP/1.0`)

All seven ports communicate on the exact same JSON-over-WebSocket wire protocol running on **Laravel Reverb** (Pusher Protocol v7):

- **Reverb Channel Layout**:
  - `orb.node.{orbId}` — Inbound GIOP `Request` & `LocateRequest` channel for an ORB node's POA.
  - `orb.reply.{orbId}` — Correlated GIOP `Reply` & `LocateReply` channel (matched by `request_id`).
  - `orb.naming` — CosNaming `NameService` channel.
  - `orb.inter` — Inter-ORB GIOP bridge channel.
  - `orb.event.{topic}` & `orb.event.*` — CosEvent pub/sub channels (exact topic + wildcard firehose).
  - Prefixing with `private-` enables HMAC-SHA256 channel authorization using `REVERB_APP_KEY` and `REVERB_APP_SECRET`.
- **Dispatch Modes**:
  - `websocket`: Sends `client-giop` frames directly over the persistent WebSocket connection (requires client events enabled in Reverb, or private channels).
  - `http_trigger`: Triggers `giop.message` via Reverb's signed HTTP REST endpoint (`POST /apps/{app_id}/events`) and listens for replies over WebSocket.
  - `auto` (default): Uses WebSocket `client-giop` for `private-*` channels when connected, and signed HTTP trigger otherwise.
- **Object Reference Formats**:
  - `NSIOR:<base64url-json>` — Self-contained Interoperable Object Reference containing `type_id`, `orb_id`, `object_key`, `channel`, and Reverb connection `profiles`.
  - `corbaloc:reverb://[appKey@]host:port/{orbId}/{objectKey}` (or `corbaloc:reverbs://` for TLS).
  - `corbaname:reverb://[appKey@]host:port/{orbId}/NameService#Module/Service` (PHP `Orb::stringToObject` resolves via CosNaming).

---

## 2. IDL Reference & Compiler (`php artisan orb:idl`)

### 2.1 Defining IDL Contracts & Data Structures

Create `.idl` files in `idl/` (or scaffold one with `php artisan orb:idl make <Name>`). Supported constructs:

- `module Name { ... };` (supports nested modules)
- `enum Name { CASE_A, CASE_B };`
- `struct Name { <type> <field>; ... };`
- `exception Name { <type> <field>; ... };`
- `typedef <type> Alias;`
- `const <type> NAME = value;`
- `interface Name [: BaseInterface] { ... };`
  - `readonly attribute <type> prop;` / `attribute <type> prop;`
  - `[oneway] <returnType> opName([in|out|inout] <type> param, ...) [raises (Ex1, Ex2)];`
- Generic containers: `sequence<T>`, `map<K, V>`

#### Example IDL (`idl/billing.idl`)

```idl
module Billing {
    enum Currency {
        USD,
        CAD,
        EUR
    };

    struct Money {
        long long cents;
        Currency currency;
    };

    struct ChargeRequest {
        string accountId;
        Money amount;
        sequence<string> tags;
        map<string, string> metadata;
    };

    struct ChargeReceipt {
        string transactionId;
        boolean approved;
    };

    exception PaymentDeclined {
        long code;
        string reason;
    };

    interface PaymentGateway {
        readonly attribute string providerName;
        ChargeReceipt charge(in ChargeRequest request) raises (PaymentDeclined);
        oneway void recordAudit(in string message);
    };
};
```

### 2.2 IDL Primitive Type Mapping Table

| IDL Type | PHP | Rust | Go | Dart (Daravel) | TS / Inertia | JS |
| --- | --- | --- | --- | --- | --- | --- |
| `void` | `void` | `()` | `any` | `void` | `void` | `void` |
| `boolean` | `bool` | `bool` | `bool` | `bool` | `boolean` | `boolean` |
| `short` / `long` | `int` | `i16` / `i32` | `int16` / `int32` | `int` | `number` | `number` |
| `long long` | `int` | `i64` | `int64` | `int` | `number` | `number` |
| `unsigned short` / `long` | `int` | `u16` / `u32` | `uint16` / `uint32` | `int` | `number` | `number` |
| `unsigned long long` / `octet` | `int` | `u64` / `u8` | `uint64` / `byte` | `int` | `number` | `number` |
| `float` / `double` | `float` | `f32` / `f64` | `float32` / `float64` | `double` | `number` | `number` |
| `string` | `string` | `String` | `string` | `String` | `string` | `string` |
| `any` | `mixed` | `serde_json::Value` | `any` | `dynamic` | `unknown` | `any` |
| `sequence<T>` | `array` | `Vec<T>` | `[]T` | `List<T>` | `T[]` | `Array` |
| `map<K, V>` | `array` | `HashMap<K, V>` | `map[K]V` | `Map<K, V>` | `Record<K, V>` | `Object` |

### 2.3 Running the IDL Artisan Tool

```bash
# 1. Scaffold a starter IDL file in config('orb.idl.source_dir') (default: base_path('idl'))
php artisan orb:idl make Billing

# 2. Validate IDL syntax
php artisan orb:idl validate idl/billing.idl

# 3. Inspect modules, interfaces, and operations in a table
php artisan orb:idl inspect idl/billing.idl

# 4. Compile to ALL targets (php, rust, go, dart, inertia, typescript, javascript)
php artisan orb:idl compile idl/billing.idl --lang=all

# 5. Compile to a specific target and custom output directory
php artisan orb:idl compile idl/billing.idl --lang=php --out=generated --namespace="App\\Orb\\Generated"
php artisan orb:idl compile idl/billing.idl --lang=rust --out=generated
php artisan orb:idl compile idl/billing.idl --lang=go --out=generated --go-package=billingorb
php artisan orb:idl compile idl/billing.idl --lang=dart --out=generated
php artisan orb:idl compile idl/billing.idl --lang=inertia --out=generated
php artisan orb:idl compile idl/billing.idl --lang=ts --out=generated
php artisan orb:idl compile idl/billing.idl --lang=js --out=generated
php artisan orb:idl compile idl/billing.idl --lang=vue --out=generated
```

---

## 3. PHP / Laravel Port (`nevessoftware/ns-orb`)

### 3.1 Installation & Reverb Setup

```bash
composer require nevessoftware/ns-orb
php artisan orb:install --with-reverb
```

Configure `.env`:

```env
BROADCAST_CONNECTION=reverb
ORB_ID=php-core
ORB_TRANSPORT=reverb
ORB_REVERB_SCHEME=http
ORB_REVERB_HOST=127.0.0.1
ORB_REVERB_PORT=8080
ORB_REVERB_APP_ID=ns-orb
ORB_REVERB_APP_KEY=ns-orb-key
ORB_REVERB_APP_SECRET=ns-orb-secret
ORB_REVERB_DISPATCH_MODE=auto
```

Start Laravel Reverb in a terminal:

```bash
php artisan reverb:start
```

### 3.2 Defining Structures & Implementing a Generated Skeleton

After running `php artisan orb:idl compile idl/billing.idl --lang=php`, you receive `Currency` (enum), `Money` / `ChargeRequest` / `ChargeReceipt` (readonly DTOs with `fromArray` / `toArray`), `PaymentDeclined` (`UserException`), `PaymentGatewayInterface`, `PaymentGatewayStub`, and `PaymentGatewaySkeleton`:

```php
namespace App\Orb\Servants;

use App\Orb\Generated\Billing\ChargeReceipt;
use App\Orb\Generated\Billing\ChargeRequest;
use App\Orb\Generated\Billing\PaymentDeclined;
use App\Orb\Generated\Billing\PaymentGatewayInterface;

final class PaymentGatewayServant implements PaymentGatewayInterface
{
    public function getProviderName(): string
    {
        return 'ns-pay-php';
    }

    public function charge(ChargeRequest $request): ChargeReceipt
    {
        if ($request->amount->cents <= 0) {
            throw new PaymentDeclined(422, 'Amount must be positive');
        }

        return new ChargeReceipt('tx_' . bin2hex(random_bytes(4)), true);
    }

    public function recordAudit(string $message): void
    {
        logger()->info('[ORB Audit] ' . $message);
    }
}
```

### 3.3 Using the POA (`PortableObjectAdapter`)

The POA manages servant activation, `NSIOR:` / `corbaloc:` creation, request dispatching, and `LOCATION_FORWARD` redirects:

```php
use App\Orb\Generated\Billing\PaymentGatewaySkeleton;
use App\Orb\Servants\PaymentGatewayServant;
use NevesSoftware\Orb\Core\DynamicServant;
use NevesSoftware\Orb\Core\Orb;

$orb = app(Orb::class);

// Option A: Activate a typed IDL Skeleton
$skeleton = new PaymentGatewaySkeleton(new PaymentGatewayServant());
$ior = $orb->activateServant('PaymentGateway', $skeleton);

// Option B: Activate a quick DynamicServant without generating a skeleton
$echoIor = $orb->activateServant('Echo', new DynamicServant(
    interfaceId: 'IDL:Demo/Echo:1.0',
    operations: [
        'ping' => fn (string $msg): string => "pong:{$msg}",
    ],
));

// Option C: Register a LOCATION_FORWARD redirect for migrated objects
$orb->poa()->registerForward('LegacyGateway', $ior->toString());

// Inspect IOR or corbaloc
echo $ior->toString();   // NSIOR:...
echo $ior->toCorbaloc(); // corbaloc:reverb://ns-orb-key@127.0.0.1:8080/php-core/PaymentGateway
```

### 3.4 Setting Up a Server

**Option A — Via `config/orb.php` + Artisan:**

```php
// config/orb.php
'servants' => [
    'PaymentGateway' => \App\Orb\Servants\PaymentGatewayServant::class,
],
```

```bash
php artisan orb:server --with-naming --register-naming
```

**Option B — Programmatic Server:**

```php
$orb = app(Orb::class);
$ior = $orb->activateServant('PaymentGateway', new PaymentGatewaySkeleton(new PaymentGatewayServant()));
$orb->naming()->rebind('prod/billing/PaymentGateway', $ior->toString());
$orb->run(); // Connects to Reverb and enters ReactPHP event loop
```

### 3.5 Setting Up a Client

```php
use App\Orb\Generated\Billing\PaymentGatewayStub;
use NevesSoftware\Orb\Core\Orb;

$orb = app(Orb::class);
$orb->init();

// 1. Connect via NSIOR, corbaloc, corbaname, or CosNaming
$proxy = $orb->stringToObject('corbaloc:reverb://ns-orb-key@127.0.0.1:8080/php-core/PaymentGateway');
// Or via CosNaming:
$proxy = $orb->naming()->resolve('prod/billing/PaymentGateway');
// Or via corbaname:
$proxy = $orb->stringToObject('corbaname:reverb://ns-orb-key@127.0.0.1:8080/php-core/NameService#prod/billing/PaymentGateway');

// 2. Dynamic Invocation Interface (DII)
$pong = $proxy->invoke('ping', ['hello']);
$proxy->invoke('recordAudit', ['user-logged-in'], oneway: true);

// 3. Or wrap in a generated typed Stub
$gateway = new PaymentGatewayStub($proxy);
$receipt = $gateway->charge($chargeRequest);
```

### 3.6 Name Server (`CosNaming`)

```bash
# Start standalone CosNaming Name Server over Reverb
php artisan orb:naming-server

# Pre-bind, list, resolve, and unbind via CLI
php artisan orb:naming-server --bind="prod/billing/Gateway=NSIOR:..." --once
php artisan orb:naming-server --list
php artisan orb:naming-server --resolve="prod/billing/Gateway"
php artisan orb:naming-server --unbind="prod/billing/Gateway"
```

Programmatic Name Server usage:

```php
$naming = $orb->naming();
$naming->bindNewContext('prod/billing');
$naming->rebind('prod/billing/Gateway', $ior->toString());
$remoteProxy = $naming->resolve('prod/billing/Gateway');
$allBindings = $naming->list('prod/billing');
```

### 3.7 Inter-ORB Communications

Configure remote ORB peers (on other Reverb servers or languages) in `config/orb.php`:

```php
'inter_orb' => [
    'bridge_channel' => env('ORB_INTER_CHANNEL', 'orb.inter'),
    'peers' => [
        'rust-billing' => [
            'orb_id' => 'billing-rust',
            'scheme' => 'http',
            'host' => '127.0.0.1',
            'port' => 8081,
            'app_id' => 'billing',
            'app_key' => 'billing-key',
            'app_secret' => 'billing-secret',
            'naming_prefix' => 'rust',
        ],
    ],
],
```

Run and manage Inter-ORB bridges:

```bash
php artisan orb:inter-orb peers
php artisan orb:inter-orb ping --peer=rust-billing
php artisan orb:inter-orb sync-naming --peer=rust-billing
php artisan orb:inter-orb corbaloc --peer=rust-billing --object=InvoiceService
php artisan orb:inter-orb bridge
```

Programmatic Inter-ORB bridging:

```php
use NevesSoftware\Orb\InterOrb\InterOrbBridge;
use NevesSoftware\Orb\Naming\NamingService;

$bridge = app(InterOrbBridge::class);
$bridge->start();
$pong = $bridge->pingPeer('rust-billing');
$syncedCount = $bridge->syncNamingFromPeer('rust-billing', app(NamingService::class));
```

### 3.8 Event System (`EventChannel` & `orb:events`)

```bash
# Mount EventChannel POA servant
php artisan orb:events server

# Listen to events (exact or wildcard)
php artisan orb:events listen "orders.*"

# Publish an event from CLI
php artisan orb:events publish orders.created --payload='{"id":42,"total":1999}'

# Show buffered topic counts
php artisan orb:events topics
```

Programmatic Pub/Sub & Pull:

```php
use NevesSoftware\Orb\Core\Orb;
use NevesSoftware\Orb\Events\OrbEvent;
use NevesSoftware\Orb\Events\ShouldBroadcastToOrb;

$events = app(Orb::class)->events();

$subId = $events->subscribe('orders.*', function (OrbEvent $event): void {
    logger()->info("Received {$event->topic}", ['payload' => $event->payload]);
});

$events->publish('orders.created', ['id' => 42]);
$buffered = $events->pull('orders.*', limit: 25);
$events->unsubscribe($subId);

// Auto-bridge any Laravel Event implementing ShouldBroadcastToOrb:
final class OrderShipped implements ShouldBroadcastToOrb
{
    public function __construct(public readonly int $orderId) {}
    public function orbTopic(): string { return 'orders.shipped'; }
    public function orbPayload(): array { return ['order_id' => $this->orderId]; }
}
```

---

## 4. Rust Port (`laravel/rust-framework` — `ns-orb-rust`)

Crate location: [ports/rust](ports/rust/Cargo.toml).

### 4.1 Setup & Dependencies

Add to your `laravel-rust` `Cargo.toml`:

```toml
[dependencies]
ns-orb-rust = { path = "packages/ns-orb/ports/rust" }
```

Start Reverb via `laravel reverb:start` (from `laravel/rust-framework`) or `php artisan reverb:start`.

### 4.2 Defining Structures & IDL Output

Compile IDL for Rust:

```bash
php artisan orb:idl compile idl/billing.idl --lang=rust --out=src/orb_generated
```

This produces `mod.rs` and `billing.rs` with `#[derive(Serialize, Deserialize)]` structs (`Money`, `ChargeRequest`, `ChargeReceipt`), `Currency` enum, `PaymentDeclined`, `#[async_trait] pub trait PaymentGateway`, `PaymentGatewayStub`, and `PaymentGatewaySkeleton`.

### 4.3 POA & Server Setup

```rust
use async_trait::async_trait;
use ns_orb_rust::{Orb, OrbError, ReverbTransport, Servant};
use serde_json::{json, Value};
use std::sync::Arc;

struct EchoServant;

#[async_trait]
impl Servant for EchoServant {
    fn interface_id(&self) -> &'static str {
        "IDL:Demo/Echo:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "ping" => Ok(json!(format!("rust-pong:{}", args[0].as_str().unwrap_or("")))),
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, "unknown operation")),
        }
    }
}

#[tokio::main]
async fn main() -> Result<(), OrbError> {
    let tx = Arc::new(ReverbTransport::new(
        "http", "127.0.0.1", 8080, "ns-orb", "ns-orb-key", "ns-orb-secret",
    ));
    let orb = Orb::new("rust-billing", tx, Some(json!({
        "transport": "reverb", "scheme": "http", "host": "127.0.0.1", "port": 8080, "app_key": "ns-orb-key"
    })));

    // Use generated PaymentGatewaySkeleton::new(Arc::new(impl)) or EchoServant
    let ior = orb.activate_servant("Echo", Arc::new(EchoServant)).await;
    orb.init().await?;
    println!("Serving at {}", ior.to_corbaloc());

    tokio::signal::ctrl_c().await.ok();
    Ok(())
}
```

### 4.4 Client Setup

```rust
let proxy = orb.string_to_object("corbaloc:reverb://ns-orb-key@127.0.0.1:8080/php-core/PaymentGateway")?;
let result = proxy.invoke("ping", vec![json!("hello")]).await?;
proxy.invoke_oneway("recordAudit", vec![json!("rust-client")]).await?;

// Or using a generated Stub:
let gateway = PaymentGatewayStub::new(proxy);
let receipt = gateway.charge(charge_req).await?;
```

### 4.5 Name Service, Inter-ORB & Event System

```rust
use ns_orb_rust::{InterOrbBridge, NamingServant, NamingService, OrbPeer};

// Name Service (Server & Client)
let naming_svc = Arc::new(NamingService::new());
naming_svc.rebind("prod/Echo", &ior.encode()?).await;
orb.activate_servant("NameService", Arc::new(NamingServant { service: naming_svc })).await;
let remote_echo = orb.naming().resolve("prod/Echo").await?;

// Inter-ORB Bridge
let bridge = InterOrbBridge::new(orb.clone(), "orb.inter");
bridge.register_peer(OrbPeer {
    alias: "php-core".into(),
    orb_id: "php-core".into(),
    channel_prefix: "orb".into(),
    transport: peer_transport,
}).await;
bridge.start().await?;
let pong = bridge.ping_peer("php-core").await?;

// Event System
let events = orb.events();
events.subscribe("orders.*", Arc::new(|evt| {
    println!("Rust received {} => {}", evt.topic, evt.payload);
})).await?;
events.publish("orders.paid", json!({ "id": 42 })).await?;
```

---

## 5. Go Port (`go.laravel.com` — `ns-orb-go`)

Module location: [ports/go](ports/go/go.mod).

### 5.1 Setup & IDL Generation

```bash
php artisan orb:idl compile idl/billing.idl --lang=go --out=orbgen --go-package=orbgen
```

Produces `billing.go` with structs (`Money`, `ChargeRequest`, `ChargeReceipt`), enum constants (`CurrencyUSD`, etc.), `PaymentDeclined` error struct, `PaymentGateway` interface, `PaymentGatewayStub`, and `PaymentGatewaySkeleton`.

### 5.2 POA, Server & Client Setup

```go
package main

import (
	"context"
	"fmt"
	nsorb "github.com/nevessoftware/ns-orb-go"
)

type echoServant struct{}

func (e *echoServant) InterfaceID() string { return "IDL:Demo/Echo:1.0" }
func (e *echoServant) Dispatch(ctx context.Context, op string, args []any) (any, error) {
	if op == "ping" && len(args) > 0 {
		return fmt.Sprintf("go-pong:%v", args[0]), nil
	}
	return nil, nsorb.NewSystemException(nsorb.ErrBadOperation, op)
}

func main() {
	ctx := context.Background()
	tx := nsorb.NewReverbTransport("http", "127.0.0.1", 8080, "ns-orb", "ns-orb-key", "ns-orb-secret")
	orb := nsorb.NewOrb("go-orders", tx, map[string]any{
		"transport": "reverb", "scheme": "http", "host": "127.0.0.1", "port": 8080, "app_key": "ns-orb-key",
	})

	ior := orb.ActivateServant("Echo", &echoServant{})
	if err := orb.Init(ctx); err != nil {
		panic(err)
	}
	fmt.Println("Serving:", ior.ToCorbaloc())

	// Client call
	encoded, _ := ior.Encode()
	proxy, _ := orb.StringToObject(encoded)
	res, _ := proxy.Invoke(ctx, "ping", []any{"go-laravel"})
	fmt.Println("Reply:", res)
}
```

### 5.3 Name Service, Inter-ORB & Event System

```go
// Name Service
namingSvc := nsorb.NewNamingService()
namingSvc.Rebind("prod/Echo", encoded)
orb.ActivateServant("NameService", &nsorb.NamingServant{Service: namingSvc})

// Inter-ORB Bridge
bridge := nsorb.NewInterOrbBridge(orb, "orb.inter")
bridge.RegisterPeer(nsorb.OrbPeer{
	Alias: "php-core", OrbID: "php-core", ChannelPrefix: "orb", Transport: peerTx,
})
_ = bridge.Start(ctx)
pong, _ := bridge.PingPeer(ctx, "php-core")

// Event System
events := orb.Events()
_, _ = events.Subscribe("orders.*", func(evt nsorb.OrbEvent) {
	fmt.Printf("Go Event [%s]: %+v\n", evt.Topic, evt.Payload)
})
_, _ = events.Publish(ctx, "orders.created", map[string]any{"id": 42}, nil)
buffered := events.Pull("orders.*", 50)
```

---

## 6. Dart / Daravel Port (`daravel` + `daravel_reverb` — `ns_orb_dart`)

Package location: [ports/dart](ports/dart/pubspec.yaml).

### 6.1 Setup & IDL Generation

Add `ns_orb_dart` to your Daravel `pubspec.yaml` and compile IDL for Dart:

```bash
php artisan orb:idl compile idl/billing.idl --lang=dart --out=lib/orb_generated
```

Start your Daravel Reverb server with `dartisan reverb:start` (or Laravel's `php artisan reverb:start`).

### 6.2 Defining Structures & Implementing a Generated Skeleton

Generated `billing.dart` gives you Dart 3 `final class` DTOs with `toJson()`/`fromJson()`, `enum Currency`, `PaymentDeclined extends OrbUserException`, `abstract interface class PaymentGateway`, `PaymentGatewayStub`, and `PaymentGatewaySkeleton`:

```dart
import 'package:ns_orb_dart/ns_orb.dart';
import 'orb_generated/billing.dart';

final class DaravelPaymentGateway implements PaymentGateway {
  @override
  Future<ChargeReceipt> charge(ChargeRequest request) async {
    return ChargeReceipt(transactionId: 'tx_daravel_01', approved: true);
  }

  @override
  Future<void> recordAudit(String message) async {
    print('[Daravel Audit] $message');
  }
}
```

### 6.3 POA, Server, Client & Name Service (`DaravelOrbServiceProvider`)

```dart
import 'package:ns_orb_dart/ns_orb.dart';

Future<void> main() async {
  const provider = DaravelOrbServiceProvider(
    orbId: 'daravel-edge',
    host: '127.0.0.1',
    port: 8080,
    appId: 'ns-orb',
    appKey: 'ns-orb-key',
    appSecret: 'ns-orb-secret',
  );

  final orb = provider.createOrb();

  // Mount CosNaming Name Server
  final naming = await provider.mountNamingServer(orb);

  // Activate a servant on POA
  final ior = orb.activateServant(
    'Echo',
    DynamicServant('IDL:Demo/Echo:1.0', {
      'ping': (args) => 'daravel-pong:${args[0]}',
    }),
  );
  naming.rebind('prod/Echo', ior.encode());

  await orb.init();

  // Client invocation via CosNaming
  final proxy = await orb.naming().resolve('prod/Echo');
  print(await proxy.invoke('ping', ['hello']));
}
```

### 6.4 Inter-ORB & Event System in Dart

```dart
// Inter-ORB Bridge
final bridge = InterOrbBridge(orb);
bridge.registerPeer(OrbPeer(alias: 'php-core', orbId: 'php-core', transport: peerTx));
await bridge.start();
final pong = await bridge.pingPeer('php-core');

// Event System
await orb.events().subscribe('orders.*', (evt) {
  print('Daravel received ${evt.topic}: ${evt.payload}');
});
await orb.events().publish('orders.created', {'id': 42});
final history = orb.events().pull('orders.*');
```

---

## 7. TypeScript & JavaScript Port (`@nevessoftware/ns-orb-js`)

Package location: [ports/js](ports/js/package.json).

### 7.1 Generating TypeScript & JavaScript Objects from IDL

```bash
# TypeScript: generates .ts interfaces, enums, errors, Stub, AND Skeleton
php artisan orb:idl compile idl/billing.idl --lang=typescript --out=src/orb

# JavaScript: generates runnable ESM .js + matching .d.ts type declarations
php artisan orb:idl compile idl/billing.idl --lang=javascript --out=src/orb
```

### 7.2 Creating JS/TS Servants & Calling Remote Objects (Dynamic Proxy & Generated Stub)

**Plain JavaScript (Zero-build ES Module):**

```js
import { Orb, ReverbWebSocketTransport, defineServant } from '@nevessoftware/ns-orb-js';

const tx = new ReverbWebSocketTransport({
  host: '127.0.0.1',
  port: 8080,
  appId: 'ns-orb',
  appKey: 'ns-orb-key',
  appSecret: 'ns-orb-secret',
});

const orb = new Orb('node-js-orb', tx);

// Expose ANY plain JavaScript object as a CORBA Servant via POA:
const ior = orb.activateServant('Greeter', defineServant('IDL:Demo/Greeter:1.0', {
  sayHello(req) {
    return { message: `Hello ${req.name} from JS!`, timestamp: Date.now() };
  },
  ping(val) {
    return `js-pong:${val}`;
  },
}));

await orb.init();

// Call any remote ORB object (PHP, Rust, Go, Daravel, TS, JS) like a native JS object:
const greeter = orb.proxyFor(ior.encode());
const reply = await greeter.sayHello({ name: 'Philip', priority: 'HIGH' });
await greeter.$oneway('logAudit', 'called-from-js');
```

**TypeScript (Typed `OrbProxy<T>` or Generated `Stub` / `Skeleton`):**

```ts
import { InMemoryTransport, Orb, defineServant, type OrbProxy } from '@nevessoftware/ns-orb-js';
import { PaymentGatewaySkeleton, PaymentGatewayStub, type PaymentGateway } from './orb/typescript/billing.ts';

const orb = new Orb('ts-node', new InMemoryTransport('demo'));
const ior = orb.activateServant('PaymentGateway', new PaymentGatewaySkeleton(myImpl));
await orb.init();

// Option 1: Generated typed Stub
const stub = new PaymentGatewayStub(orb.stringToObject(ior.encode()));

// Option 2: Dynamic typed Proxy
const proxy: OrbProxy<PaymentGateway> = orb.proxyFor<PaymentGateway>(ior.encode());
```

### 7.3 Name Service, Inter-ORB & Event System in JS/TS

```js
import { InterOrbBridge, NamingServant, NamingService } from '@nevessoftware/ns-orb-js';

// CosNaming
const naming = new NamingService();
naming.rebind('prod/Greeter', ior.encode());
orb.activateServant('NameService', new NamingServant(naming));

// Inter-ORB
const bridge = new InterOrbBridge(orb);
bridge.registerPeer({ alias: 'php-core', orbId: 'php-core', transport: peerTx });
await bridge.start();

// Event System
await orb.events().subscribe('orders.*', (evt) => {
  console.log('JS Event:', evt.topic, evt.payload);
});
await orb.events().publish('orders.created', { id: 42 });
```

---

## 8. Inertia.js Port (`@nevessoftware/ns-orb-inertia`)

Package location: [ports/inertia](ports/inertia/package.json).

### 8.1 Share Reverb ORB Props from Laravel

In `app/Http/Middleware/HandleInertiaRequests.php`:

```php
use NevesSoftware\Orb\Core\Orb;

public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'orb' => fn () => app(Orb::class)->inertiaProps(),
    ];
}
```

Compile TypeScript client stubs for Inertia:

```bash
php artisan orb:idl compile idl/echo_greeter.idl --lang=inertia
```

### 8.2 Inertia React (`useOrb` + `useOrbEvent`)

```tsx
import { usePage } from '@inertiajs/react';
import { useOrb, useOrbEvent } from '@nevessoftware/ns-orb-inertia/react';
import { GreeterStub } from '@/orb-generated/demo';

export default function Dashboard() {
  const { orb: orbProps } = usePage<{ orb: any }>().props;
  const { orb, connected } = useOrb(orbProps);

  useOrbEvent(orb, 'orders.*', (evt) => {
    console.log('Live ORB event in React:', evt.topic, evt.payload);
  });

  async function greet() {
    const proxy = await orb.naming().resolve('prod/Greeter');
    const greeter = new GreeterStub(proxy);
    console.log(await greeter.sayHello({ name: 'Philip', priority: 'HIGH' }));
  }

  return <button disabled={!connected} onClick={greet}>Call ORB</button>;
}
```

### 8.3 Inertia Vue 3 (`useOrb` + `useOrbEvent`)

```vue
<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { useOrb, useOrbEvent } from '@nevessoftware/ns-orb-inertia/vue';
import { GreeterStub } from '@/orb-generated/demo';

const page = usePage();
const { orb, connected } = useOrb(page.props.orb as any);
const lastOrderEvent = useOrbEvent(orb, 'orders.*');

async function greet() {
  const proxy = await orb.naming().resolve('prod/Greeter');
  const greeter = new GreeterStub(proxy);
  console.log(await greeter.sayHello({ name: 'Philip', priority: 'HIGH' }));
}
</script>
```

---

## 9. Standalone Vue.js 3 Port (`@nevessoftware/ns-orb-vue`)

Package location: [ports/vue](ports/vue/package.json).

### 9.1 Plugin Setup (`main.ts`)

```ts
import { createApp } from 'vue';
import { createOrbPlugin } from '@nevessoftware/ns-orb-vue';
import App from './App.vue';

const app = createApp(App);
app.use(createOrbPlugin({
  orbId: 'vue-spa',
  reverb: {
    scheme: 'http',
    host: '127.0.0.1',
    port: 8080,
    appKey: 'ns-orb-key',
  },
}));
app.mount('#app');
```

### 9.2 Generating Vue Composables from IDL

```bash
php artisan orb:idl compile idl/billing.idl --lang=vue --out=src/orb
```

Generates `billing.vue.ts` exporting `usePaymentGateway(reference, options)` with reactive `proxy`, `loading`, `calling`, `resolveError`, `callError`, and typed operation methods.

### 9.3 Using Composables (`useOrb`, `useOrbProxy`, `useOrbEvent`, `useOrbServant`)

```vue
<script setup lang="ts">
import { useOrb, useOrbProxy, useOrbEvent, useOrbServant } from '@nevessoftware/ns-orb-vue';
import { usePaymentGateway } from './orb/vue/billing.vue';

const { connected, error } = useOrb();
const { proxy: echo } = useOrbProxy('prod/Echo', { fromNaming: true });
const { lastEvent, events } = useOrbEvent('orders.*');
const { charge, calling } = usePaymentGateway('prod/billing/PaymentGateway', { fromNaming: true });

// Expose a Vue component service onto the ORB POA:
useOrbServant('VueDashboard', 'IDL:Demo/Dashboard:1.0', {
  ping: (v: string) => `vue-pong:${v}`,
});
</script>
```

---

## 10. CORBA Audio/Video Streams (`AVStreams`) Specification

`ns-orb` implements the **OMG CORBA Audio/Video Streams (`AVStreams`)** specification ([idl/av_streams.idl](idl/av_streams.idl)) across PHP, Rust, Go, Dart/Daravel, JavaScript, TypeScript, Vue.js 3, and Inertia.js over Laravel Reverb WebSockets (`orb.av.stream.{streamId}.{flowName}`):

- **`MMDevice`**: Multimedia device factory (`source` or `sink`) that creates `VDev` and `StreamEndPoint` servants on the ORB POA.
- **`VDev`**: Virtual device negotiating media codecs (`opus`, `aac`, `pcm`, `vp8`, `vp9`, `h264`, `av1`) and `QoS`.
- **`StreamEndPoint` (`_A` / `_B`)**: Transport endpoint pushing/receiving `MediaFrame` chunks over Reverb WebSocket flow channels (`pushFrame`, `pullFrames`, `onFrame`).
- **`FlowConnection`**: Per-flow controller (`audio`, `video`) managing `bindEndpoints`, `startFlow`, `stopFlow`, `dropFlow`.
- **`StreamCtrl` / `BasicStreamCtrl`**: High-level orchestrator (`bindDevs`, `start`, `pause`, `resume`, `stop`, `destroy`, `modifyQoS`, `getState`).

### 10.1 Artisan CLI (`orb:av`)

```bash
php artisan orb:av server --register-naming
php artisan orb:av bind "<sourceMMDeviceIor>" "<sinkMMDeviceIor>" --flows="audio:opus,video:vp8"
php artisan orb:av control start <streamId>
php artisan orb:av control pause <streamId>
php artisan orb:av control stop <streamId>
php artisan orb:av streams
```

### 10.2 PHP Usage (`$orb->av()`)

```php
use NevesSoftware\Orb\AVStreams\MediaFrame;
use NevesSoftware\Orb\AVStreams\QoS;
use NevesSoftware\Orb\AVStreams\StreamQoS;
use NevesSoftware\Orb\Core\Orb;

$orb = app(Orb::class);
$cam = $orb->av()->createMMDevice('studio-cam', 'source');
$player = $orb->av()->createMMDevice('web-player', 'sink');
$orb->init();

$ctrl = $orb->av()->streamCtrl();
$binding = $ctrl->bindDevs(
    $orb->av()->deviceIor('studio-cam'),
    $orb->av()->deviceIor('web-player'),
    new StreamQoS('live-room', [
        new QoS('audio', 'audio', 'opus', bitrateKbps: 128, sampleRate: 48000, channels: 2),
        new QoS('video', 'video', 'vp8', bitrateKbps: 1500, width: 1280, height: 720, fps: 30),
    ]),
);

$streamId = $binding['stream_id'];
$player->endpoint($streamId)->onFrame(fn (MediaFrame $f) => /* process $f->rawBytes() */ null);
$ctrl->start($streamId);
$cam->endpoint($streamId)->pushFrame(
    MediaFrame::fromRawBytes($streamId, 'video', 'video', 1, 'vp8', $vp8Bytes, keyframe: true)
);
```

### 10.3 Browser & Vue.js 3 Streaming (`@nevessoftware/ns-orb-js` & `@nevessoftware/ns-orb-vue`)

```ts
import { attachBrowserMediaRecorder } from '@nevessoftware/ns-orb-js';
import { useOrbStream } from '@nevessoftware/ns-orb-vue';

const { bindDevices, start, frames, attachSinkEndpoint } = useOrbStream();
// Capture mic/camera MediaStream chunks directly onto a StreamEndPoint_A:
const stopCapture = attachBrowserMediaRecorder(sourceEndpoint, userMediaStream, { flowName: 'video', codec: 'vp8' });
```

### 10.4 Compiling `av_streams.idl` to All Languages

```bash
php artisan orb:idl compile idl/av_streams.idl --lang=all
```

---

## 11. Cross-Language Interoperability Playbook

Because every port shares the exact same `NS-GIOP/1.0` envelope, `NSIOR:` / `corbaloc:reverb://` addressing, `CosNaming` contract, and `orb.event.*` topic format over **Laravel Reverb**:

1. **Start one Laravel Reverb WebSocket server**: `php artisan reverb:start --host=0.0.0.0 --port=8080`.
2. **Start the CosNaming Name Server** (on PHP `php artisan orb:naming-server`, or Rust/Go/Dart).
3. **Compile shared `.idl` contracts**: `php artisan orb:idl compile idl/billing.idl --lang=all`.
4. **Activate servants anywhere**: e.g., Rust `PaymentGatewaySkeleton` on `rust-billing`, Daravel `Inventory` servant on `daravel-edge`, PHP `OrderService` on `php-core`.
5. **Resolve & invoke from anywhere**: Inertia React/Vue, Node.js/TypeScript, Go, Rust, Daravel, or PHP can resolve `corbaloc:` or `NameService` entries and invoke methods or subscribe to `orb.events()` across all nodes seamlessly.

---

## 12. Artisan Command Reference

| Command | Description | Key Options / Arguments |
| --- | --- | --- |
| `php artisan orb:install` | Publish `config/orb.php` and sample IDL | `--with-reverb`, `--force` |
| `php artisan orb:server` | Start ORB daemon & activate POA servants | `--orb-id=`, `--host=`, `--port=`, `--with-naming`, `--register-naming`, `--once` |
| `php artisan orb:naming-server` | Start or manage CosNaming Name Server | `--bind=*`, `--unbind=`, `--resolve=`, `--list`, `--once` |
| `php artisan orb:inter-orb` | Run Inter-ORB bridge & peer management | `action` (`bridge`, `ping`, `sync-naming`, `corbaloc`, `peers`), `--peer=`, `--object=`, `--once` |
| `php artisan orb:idl` | IDL scaffold, validator, inspector, compiler | `action` (`compile`, `validate`, `make`, `inspect`), `--lang=all|php|rust|go|dart|inertia|ts|js|vue`, `--out=`, `--namespace=`, `--go-package=` |
| `php artisan orb:events` | Pub/sub EventChannel CLI & server | `action` (`listen`, `publish`, `server`, `topics`), `topic`, `--payload=`, `--once` |
| `php artisan orb:av` | OMG CORBA A/V Streams CLI & StreamCtrl | `action` (`server`, `bind`, `control`, `devices`, `streams`), `--flows=`, `--register-naming`, `--once` |
| `php artisan orb:status` | Display current ORB, Reverb, Naming & Peer status | — |
