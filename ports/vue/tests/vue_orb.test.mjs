import test from 'node:test';
import assert from 'node:assert/strict';
import { InMemoryTransport, NamingServant, NamingService, Orb } from '../../js/src/index.mjs';
import { createVueOrbBindings } from '../src/bindings.mjs';

function createMockVue() {
  const provided = new Map();
  const mounted = [];
  const unmounted = [];

  return {
    ref(initial) {
      return { value: initial };
    },
    inject(key, fallback = null) {
      return provided.has(key) ? provided.get(key) : fallback;
    },
    onMounted(fn) {
      mounted.push(fn);
    },
    onUnmounted(fn) {
      unmounted.push(fn);
    },
    createApp() {
      return {
        config: { globalProperties: {} },
        provide(key, val) {
          provided.set(key, val);
        },
        use(plugin) {
          plugin.install(this);
          return this;
        },
      };
    },
    async flushMounted() {
      for (const fn of mounted) {
        await fn();
      }
    },
    async flushUnmounted() {
      for (const fn of unmounted) {
        await fn();
      }
    },
  };
}

test('Vue 3 plugin + useOrb + useOrbProxy + useOrbEvent + useOrbServant', async () => {
  InMemoryTransport.resetBus('vue-bus');
  const vue = createMockVue();
  const {
    createOrbPlugin,
    useOrb,
    useOrbProxy,
    useOrbEvent,
    useOrbServant,
    useOrbStream,
  } = createVueOrbBindings(vue);

  // Remote backend ORB + CosNaming
  const backendOrb = new Orb('php-backend', new InMemoryTransport('vue-bus'));
  const echoIor = backendOrb.activateServant('Echo', {
    interfaceId: 'IDL:Demo/Echo:1.0',
    dispatch(op, args) {
      if (op === 'ping') return `php-pong:${args[0]}`;
      throw new Error(`Unknown op ${op}`);
    },
  });

  const naming = new NamingService();
  naming.rebind('prod/Echo', echoIor.encode());
  const namingServant = new NamingServant(naming);
  await backendOrb.transport.subscribe(backendOrb.namingChannel, async (msg) => {
    const args = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments : [];
    const result = namingServant.dispatch(msg.operation, args);
    if (msg.reply_channel) {
      await backendOrb.transport.publish(msg.reply_channel, {
        protocol: 'NS-GIOP/1.0',
        type: 'Reply',
        request_id: msg.request_id,
        source_orb_id: backendOrb.orbId,
        reply_status: 'NO_EXCEPTION',
        payload: { result },
      });
    }
  });
  await backendOrb.init();

  // Vue App with OrbPlugin
  const app = vue.createApp();
  app.use(createOrbPlugin({
    orbId: 'vue-spa',
    busName: 'vue-bus',
  }));

  const { orb, connected } = useOrb();
  const { proxy: echoProxy } = useOrbProxy('prod/Echo', { fromNaming: true });
  const { lastEvent, events } = useOrbEvent('orders.*');
  const { ior: vueServantIor } = useOrbServant('VueWidget', 'IDL:Demo/Widget:1.0', {
    status: () => ({ healthy: true, framework: 'vue3' }),
  });

  await vue.flushMounted();

  assert.equal(connected.value, true);
  assert.ok(echoProxy.value);
  assert.equal(await echoProxy.value.ping('vuejs'), 'php-pong:vuejs');

  // Call the Vue component servant from the backend ORB!
  const vueReply = await backendOrb.proxyFor(vueServantIor.value.encode()).status();
  assert.deepEqual(vueReply, { healthy: true, framework: 'vue3' });

  // Publish an ORB event from backend and observe reactive Vue refs
  await backendOrb.events().publish('orders.created', { id: 88 });
  assert.equal(lastEvent.value.topic, 'orders.created');
  assert.equal(events.value.length, 1);

  // Unmount stops event subscription and deactivates servant
  await vue.flushUnmounted();
  await backendOrb.events().publish('orders.created', { id: 89 });
  assert.equal(events.value.length, 1);
  assert.equal(orb.poa.findServant('VueWidget'), null);
});

test('Vue 3 useOrbStream binds MMDevices and streams audio/video frames', async () => {
  InMemoryTransport.resetBus('vue-av-bus');
  const vue = createMockVue();
  const { createOrbPlugin, useOrbStream } = createVueOrbBindings(vue);

  const srcOrb = new Orb('vue-av-src', new InMemoryTransport('vue-av-bus'));
  const cam = srcOrb.av().createMMDevice('cam', 'source');
  await srcOrb.init();

  const app = vue.createApp();
  const plugin = createOrbPlugin({ orbId: 'vue-av-sink', busName: 'vue-av-bus' });
  app.use(plugin);
  await plugin.orb.init();

  const player = plugin.orb.av().createMMDevice('player', 'sink');
  const stream = useOrbStream();
  const binding = await stream.bindDevices(
    srcOrb.av().deviceIor('cam'),
    plugin.orb.av().deviceIor('player'),
    { stream_name: 'vue-stream', flows: [{ flow_name: 'video', media_type: 'video', codec: 'vp8' }] },
  );

  stream.attachSinkEndpoint(player.endpoint(binding.stream_id));
  await stream.start();
  assert.equal(stream.state.value, 'STARTED');

  await cam.endpoint(binding.stream_id).pushFrame({
    stream_id: binding.stream_id,
    flow_name: 'video',
    media_type: 'video',
    sequence: 1,
    timestamp_ms: Date.now(),
    codec: 'vp8',
    keyframe: true,
    data_base64: 'VlA4',
  });

  assert.equal(stream.frames.value.length, 1);
  assert.equal(stream.frames.value[0].keyframe, true);
});
