# ns-orb-go (Laravel Go Port)

CORBA-inspired ORB over Laravel Reverb WebSockets for **Laravel for Go** (`go.laravel.com` / `laravel/go-framework`).

```go
tx := nsorb.NewReverbTransport("http", "127.0.0.1", 8080, "ns-orb", "ns-orb-key", "ns-orb-secret")
orb := nsorb.NewOrb("go-billing", tx, nil)
_ = orb.Init(ctx)
```
