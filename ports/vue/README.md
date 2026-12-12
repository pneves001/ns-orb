# @nevessoftware/ns-orb-vue (Vue.js 3 Port)

Vue 3 plugin and Composition API composables for **ns-orb** over **Laravel Reverb WebSockets** (for standalone Vue 3 SPAs, Vite, Nuxt, or Pinia apps).

*(For Inertia.js + Vue 3 shared props integration, you can also use `@nevessoftware/ns-orb-inertia/vue`.)*

## Plugin Setup (`main.ts`)

```ts
import { createApp } from 'vue';
import { createOrbPlugin } from '@nevessoftware/ns-orb-vue';
import App from './App.vue';

const app = createApp(App);

app.use(createOrbPlugin({
  orbId: 'vue-frontend',
  reverb: {
    scheme: 'http',
    host: '127.0.0.1',
    port: 8080,
    appKey: 'ns-orb-key',
  },
}));

app.mount('#app');
```

## Using Composables in a Vue Component

```vue
<script setup lang="ts">
import { useOrb, useOrbProxy, useOrbEvent, useOrbServant } from '@nevessoftware/ns-orb-vue';
import type { Greeter } from './orb-generated/vue/demo';

const { connected, error } = useOrb();
const { proxy: greeter } = useOrbProxy<Greeter>('prod/Greeter', { fromNaming: true });
const { lastEvent, events } = useOrbEvent('orders.*');

// Expose a Vue component service back onto the ORB POA:
useOrbServant('VueTelemetry', 'IDL:Demo/Telemetry:1.0', {
  ping: (v: string) => `vue-pong:${v}`,
});

async function greet() {
  if (!greeter.value) return;
  const reply = await greeter.value.sayHello({ name: 'Philip', priority: 'HIGH' });
  console.log(reply);
}
</script>
```

## Generating Vue Composables from IDL

```bash
php artisan orb:idl compile idl/echo_greeter.idl --lang=vue
```
