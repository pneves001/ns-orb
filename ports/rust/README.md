# ns-orb-rust (Laravel Rust Port)

CORBA-inspired ORB over Laravel Reverb WebSockets for **Laravel for Rust** (`laravel/rust-framework` / Tokio + Axum).

```rust
use ns_orb_rust::{Orb, ReverbTransport};
use std::sync::Arc;

// Connect to Laravel Reverb running via `laravel reverb:start` or `php artisan reverb:start`:
let transport = Arc::new(ReverbTransport::new(
    "http", "127.0.0.1", 8080, "ns-orb", "ns-orb-key", "ns-orb-secret"
));
let orb = Orb::new("rust-billing", transport, None);
orb.init().await?;
```
