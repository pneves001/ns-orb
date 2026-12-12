# @nevessoftware/ns-orb-js (TypeScript & JavaScript ORB Port)

CORBA-inspired ORB over **Laravel Reverb WebSockets** for **TypeScript** and **JavaScript** (Browser, Node.js, Deno, Bun) — supports both **creating ORB Servant objects** and **calling remote PHP / Rust / Go / Daravel / JS / TS ORB objects** as natural async JS/TS objects.

## Plain JavaScript Example

```js
import { Orb, ReverbWebSocketTransport, defineServant } from '@nevessoftware/ns-orb-js';

const tx = new ReverbWebSocketTransport({
  host: '127.0.0.1',
  port: 8080,
  appId: 'ns-orb',
  appKey: 'ns-orb-key',
  appSecret: 'ns-orb-secret',
});

const orb = new Orb('node-edge', tx);
const ior = orb.activateServant('Greeter', defineServant('IDL:Demo/Greeter:1.0', {
  sayHello(req) {
    return { message: `Hello ${req.name} from JS!`, timestamp: Date.now() };
  },
}));

await orb.init();

// Call any remote ORB object directly like a native JS object:
const greeter = orb.proxyFor(ior.encode());
const reply = await greeter.sayHello({ name: 'Philip', priority: 'HIGH' });
```

## TypeScript + IDL Example

Compile your `.idl` files into typed TypeScript or JavaScript stubs & skeletons:

```bash
php artisan orb:idl compile idl/echo_greeter.idl --lang=typescript
php artisan orb:idl compile idl/echo_greeter.idl --lang=javascript
```
