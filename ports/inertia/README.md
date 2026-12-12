# @nevessoftware/ns-orb-inertia (Inertia.js Port)

CORBA-inspired ORB over **Laravel Reverb WebSockets** for **Inertia.js** frontends (Vue 3, React, Svelte, TypeScript) backed by Laravel PHP, Laravel Rust, Laravel Go, or Daravel.

## Sharing ORB Props from Laravel

```php
// app/Http/Middleware/HandleInertiaRequests.php
public function share(Request $request): array
{
    return [
        ...parent::share($request),
        'orb' => fn () => app(\NevesSoftware\Orb\Core\Orb::class)->inertiaProps(),
    ];
}
```

## Using in Inertia React or Vue

```ts
import { usePage } from '@inertiajs/react';
import { useOrb } from '@nevessoftware/ns-orb-inertia/react';
import { GreeterStub } from '@/orb-generated/demo';

export function Dashboard() {
  const { orb: orbProps } = usePage().props;
  const { orb, connected } = useOrb(orbProps);
  // ...
}
```

And compile TypeScript stubs directly from your `.idl` files:

```bash
php artisan orb:idl compile idl/echo_greeter.idl --lang=inertia
```
