import {
  InMemoryTransport,
  Orb,
  ReverbWebSocketTransport,
  defineServant,
} from '../../js/src/index.mjs';

export const OrbSymbol = Symbol('ns-orb');

export function createOrbFromConfig(config = {}) {
  const orbId = config.orbId ?? `vue-${Math.random().toString(36).slice(2, 8)}`;
  const transport = config.transport ?? (config.reverb
    ? new ReverbWebSocketTransport({
        scheme: config.reverb.scheme ?? 'http',
        host: config.reverb.host ?? '127.0.0.1',
        port: config.reverb.port ?? 8080,
        appId: config.reverb.appId ?? 'ns-orb',
        appKey: config.reverb.appKey,
        appSecret: config.reverb.appSecret,
        dispatchMode: config.reverb.dispatchMode ?? 'auto',
        authEndpoint: config.reverb.authEndpoint,
      })
    : new InMemoryTransport(config.busName ?? 'default'));

  return new Orb(orbId, transport, {
    channelPrefix: config.channelPrefix ?? 'orb',
    usePrivateChannels: Boolean(config.usePrivateChannels ?? false),
    namingCorbaloc: config.namingCorbaloc ?? null,
    reverbProfile: config.reverb
      ? {
          transport: 'reverb',
          scheme: config.reverb.scheme ?? 'http',
          host: config.reverb.host ?? '127.0.0.1',
          port: config.reverb.port ?? 8080,
          app_id: config.reverb.appId ?? 'ns-orb',
          app_key: config.reverb.appKey,
        }
      : null,
  });
}

/**
 * Factory building Vue 3 plugin + composables from Vue's reactivity/lifecycle API.
 */
export function createVueOrbBindings(vueApi) {
  const { ref, inject, onMounted, onUnmounted } = vueApi;

  function createOrbPlugin(options = {}) {
    const orb = options.orb ?? createOrbFromConfig(options);
    return {
      orb,
      install(app) {
        app.provide(OrbSymbol, orb);
        app.config.globalProperties.$orb = orb;
        if (options.autoConnect !== false) {
          void orb.init();
        }
      },
    };
  }

  function useOrb(options = null) {
    const injected = options ? null : inject(OrbSymbol, null);
    const orb = injected ?? createOrbFromConfig(options ?? {});
    const ownsLifecycle = injected === null;

    const connected = ref(Boolean(orb.transport?.isConnected));
    const connecting = ref(false);
    const error = ref(null);

    async function connect() {
      connecting.value = true;
      error.value = null;
      try {
        await orb.init();
        connected.value = true;
      } catch (err) {
        error.value = err instanceof Error ? err : new Error(String(err));
      } finally {
        connecting.value = false;
      }
    }

    async function disconnect() {
      await orb.shutdown();
      connected.value = false;
    }

    onMounted(() => (!connected.value ? connect() : undefined));

    onUnmounted(() => {
      if (ownsLifecycle) {
        void disconnect();
      }
    });

    return { orb, connected, connecting, error, connect, disconnect };
  }

  function useOrbProxy(reference, options = {}) {
    const orb = options.orb ?? inject(OrbSymbol, null);
    if (!orb) {
      throw new Error('useOrbProxy requires an Orb via options.orb or app.use(createOrbPlugin(...)).');
    }

    const proxy = ref(null);
    const loading = ref(false);
    const error = ref(null);

    async function resolve(targetRef = reference) {
      loading.value = true;
      error.value = null;
      try {
        const resolved = options.fromNaming
          ? await orb.naming().resolveProxy(targetRef)
          : await orb.proxyFor(targetRef);
        proxy.value = resolved;
        return resolved;
      } catch (err) {
        error.value = err instanceof Error ? err : new Error(String(err));
        return null;
      } finally {
        loading.value = false;
      }
    }

    if (options.immediate !== false) {
      onMounted(() => resolve());
    }

    return { proxy, loading, error, resolve };
  }

  function useOrbEvent(topic, listener = null, options = {}) {
    const orb = options.orb ?? inject(OrbSymbol, null);
    if (!orb) {
      throw new Error('useOrbEvent requires an Orb via options.orb or app.use(createOrbPlugin(...)).');
    }

    const lastEvent = ref(null);
    const events = ref([]);
    const maxHistory = options.maxHistory ?? 50;
    let subscriptionId = '';

    onMounted(async () => {
      subscriptionId = await orb.events().subscribe(topic, async (evt) => {
        lastEvent.value = evt;
        const next = [...events.value, evt];
        events.value = next.length > maxHistory ? next.slice(-maxHistory) : next;
        if (listener) {
          await listener(evt);
        }
      });
    });

    onUnmounted(() => {
      if (subscriptionId) {
        orb.events().unsubscribe(subscriptionId);
      }
    });

    return { lastEvent, events };
  }

  function useOrbServant(objectKey, interfaceId, implementation, options = {}) {
    const orb = options.orb ?? inject(OrbSymbol, null);
    if (!orb) {
      throw new Error('useOrbServant requires an Orb via options.orb or app.use(createOrbPlugin(...)).');
    }

    const ior = ref(null);

    onMounted(() => {
      const servant = typeof implementation?.dispatch === 'function' && implementation?.interfaceId
        ? implementation
        : defineServant(interfaceId, implementation);
      ior.value = orb.activateServant(objectKey, servant, interfaceId);
    });

    onUnmounted(() => {
      orb.poa.deactivateObject(objectKey);
    });

    return { ior };
  }

  function useOrbStream(options = {}) {
    const orb = options.orb ?? inject(OrbSymbol, null);
    if (!orb) {
      throw new Error('useOrbStream requires an Orb via options.orb or app.use(createOrbPlugin(...)).');
    }

    const binding = ref(null);
    const state = ref('CREATED');
    const frames = ref([]);
    const error = ref(null);
    const maxFrames = options.maxFrames ?? 120;
    const ctrl = orb.av().streamCtrl();

    async function bindDevices(sourceDeviceIor, sinkDeviceIor, qos) {
      error.value = null;
      try {
        const result = await ctrl.bindDevs(sourceDeviceIor, sinkDeviceIor, qos);
        binding.value = result;
        state.value = result.state;
        return result;
      } catch (err) {
        error.value = err instanceof Error ? err : new Error(String(err));
        return null;
      }
    }

    async function start() {
      if (!binding.value) return;
      await ctrl.start(binding.value.stream_id);
      state.value = 'STARTED';
    }

    async function pause() {
      if (!binding.value) return;
      await ctrl.pause(binding.value.stream_id);
      state.value = 'PAUSED';
    }

    async function resume() {
      if (!binding.value) return;
      await ctrl.resume(binding.value.stream_id);
      state.value = 'STARTED';
    }

    async function stop() {
      if (!binding.value) return;
      await ctrl.stop(binding.value.stream_id);
      state.value = 'STOPPED';
    }

    function attachSinkEndpoint(endpoint) {
      endpoint.onFrame((frame) => {
        const next = [...frames.value, frame];
        frames.value = next.length > maxFrames ? next.slice(-maxFrames) : next;
      });
    }

    onUnmounted(() => {
      if (binding.value && state.value !== 'DESTROYED') {
        void ctrl.destroy(binding.value.stream_id);
      }
    });

    return {
      ctrl,
      binding,
      state,
      frames,
      error,
      bindDevices,
      start,
      pause,
      resume,
      stop,
      attachSinkEndpoint,
    };
  }

  return {
    OrbSymbol,
    createOrbPlugin,
    useOrb,
    useOrbProxy,
    useOrbEvent,
    useOrbServant,
    useOrbStream,
  };
}
