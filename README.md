# ns-orb — CORBA-Inspired ORB for Laravel Reverb & Multi-Language Laravel Ports. I built this package to create a way to create distributed web apps in Laravel. The ORB implements a CORBA like interface, an IDL, and InterOrb communications using laravel. 

`nevessoftware/ns-orb` is a Packagist-ready Laravel package providing a CORBA-inspired Object Request Broker (ORB) built on **Laravel Reverb** (`laravel/reverb`) WebSockets (`NS-GIOP/1.0`).

> **Full Developer Manual**: See [MANUAL.md](MANUAL.md) for complete setup, IDL, POA, CosNaming, Inter-ORB, and Event System instructions across PHP, Rust, Go, Dart/Daravel, TypeScript, JavaScript, and Inertia.js.

Features included:

- **Laravel Reverb WebSocket Primary Transport** (Pusher v7 WebSocket duplex client + signed Pusher HTTP Event Trigger API + private-channel HMAC-SHA256 auth)
- **Portable Object Adapter (POA)** & **Dynamic Invocation Interface (DII)** (`ObjectProxy`, `DynamicServant`, `LOCATION_FORWARD`, `UserException`, `SystemException`)
- **Interoperable Object References**: `NSIOR:` and `corbaloc:reverb://` / `corbaname:reverb://`
- **CosNaming Name Server** (`orb:naming-server`) with hierarchical contexts and JSON/in-memory stores
- **Inter-ORB GIOP Bridging** (`orb:inter-orb`) across multiple Reverb WebSocket clusters & federated naming
- **OMG-style IDL Compiler (`orb:idl`)** generating typed DTOs, exceptions, client stubs, and server skeletons for **all Laravel & frontend targets**:
  - **PHP** (`laravel/framework` + `laravel/reverb`)
  - **Rust** (`laravel/rust-framework` / `ports/rust`)
  - **Go** (`go.laravel.com` / `ports/go`)
  - **Dart** (`daravel` + `daravel_reverb` / `ports/dart`)
  - **Inertia.js** (Vue / React / Svelte / TypeScript / `ports/inertia`)
  - **Vue.js 3** (Standalone SPA Plugin & Composables / `ports/vue`)
  - **TypeScript & JavaScript** (Browser, Node.js, Bun, Deno / `ports/js`)

---

## Installation (PHP / Laravel)

```bash
composer require nevessoftware/ns-orb
php artisan orb:install --with-reverb
```

### Dependencies Included
- `laravel/reverb` (`^1.0`) — Primary WebSocket communications server
- `laravel/boost` (`^1.8|^2.0`) — AI-assisted Laravel guidelines & MCP context
- `ratchet/pawl` (`^0.4.1`) — Async WebSocket client on ReactPHP

---

## Artisan Commands

| Command | Purpose |
| --- | --- |
| `php artisan orb:install` | Publish `config/orb.php`, sample `idl/echo_greeter.idl`, and Reverb defaults |
| `php artisan orb:server` | Start the ORB Server daemon over Laravel Reverb and activate POA servants |
| `php artisan orb:naming-server` | Start or manage the CosNaming Name Server (`--bind`, `--resolve`, `--list`, `--unbind`) |
| `php artisan orb:inter-orb` | Run Inter-ORB GIOP bridges, ping peers, or sync federated CosNaming bindings |
| `php artisan orb:idl` | `make`, `validate`, `inspect`, and `compile` `.idl` files to PHP, Rust, Go, and Dart |
| `php artisan orb:events` | Publish, listen to, or serve CORBA-style EventChannel pub/sub topics over Reverb |
| `php artisan orb:av` | Manage OMG CORBA Audio/Video Streams (`MMDevice`, `StreamCtrl`, `VDev`, `StreamEndPoint`) |
| `php artisan orb:status` | Show ORB ID, Reverb endpoint, servants, bindings, and Inter-ORB peers |

### IDL Tool Examples

```bash
# Scaffold a new IDL contract
php artisan orb:idl make Billing

# Validate & inspect interfaces
php artisan orb:idl validate idl/echo_greeter.idl
php artisan orb:idl inspect idl/echo_greeter.idl

# Compile stubs & skeletons for PHP, Rust, Go, and Dart (Daravel)
php artisan orb:idl compile idl/echo_greeter.idl --lang=all
```

---

## Companion Laravel Port Packages

Inside `ports/`, each official/community Laravel port has its own standalone package speaking the exact same `NS-GIOP/1.0` over Reverb WebSocket wire protocol:

- **Rust (`laravel/rust-framework`)**: [`ports/rust/`](ports/rust/README.md) (`ns-orb-rust`)
- **Go (`go.laravel.com`)**: [`ports/go/`](ports/go/README.md) (`github.com/nevessoftware/ns-orb-go`)
- **Dart (`daravel` / `daravel_reverb`)**: [`ports/dart/`](ports/dart/README.md) (`ns_orb_dart`)
- **Inertia.js (`@nevessoftware/ns-orb-inertia`)**: [`ports/inertia/`](ports/inertia/README.md) (Vue, React, Svelte, TypeScript)
- **Vue.js 3 (`@nevessoftware/ns-orb-vue`)**: [`ports/vue/`](ports/vue/README.md) (`createOrbPlugin`, `useOrb`, `useOrbProxy`, `useOrbEvent`, `useOrbServant`)
- **TypeScript & JavaScript (`@nevessoftware/ns-orb-js`)**: [`ports/js/`](ports/js/README.md) (Browser, Node.js, Bun, Deno stubs + skeletons + Proxy objects)

---

## Running Tests

```bash
# PHP Package & Live Reverb Loopback Tests
composer install
vendor/bin/phpunit

# Dart / Daravel Port Tests
cd ports/dart && dart pub get && dart test
```
