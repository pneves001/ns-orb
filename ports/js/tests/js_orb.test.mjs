import test from 'node:test';
import assert from 'node:assert/strict';
import {
  InMemoryTransport,
  InterOrbBridge,
  Ior,
  NamingServant,
  NamingService,
  Orb,
  OrbUserException,
  defineServant,
} from '../src/index.mjs';

test('Plain JavaScript objects can serve and invoke ORB methods via Proxy & CosNaming', async () => {
  InMemoryTransport.resetBus('js-bus');

  const serverOrb = new Orb('js-server', new InMemoryTransport('js-bus'));
  const clientOrb = new Orb('js-client', new InMemoryTransport('js-bus'));

  // Plain JavaScript object exposed directly as an ORB Servant
  const greeterImpl = {
    sayHello(req) {
      if (req.name === 'blocked') {
        throw new OrbUserException('IDL:Demo/GreetingRejected:1.0', 'Blocked', { code: 403 });
      }
      return { message: `Hello ${req.name} (${req.priority}) from JS!`, timestamp: 12345 };
    },
    ping(value) {
      return `js-pong:${value}`;
    },
  };

  const greeterIor = serverOrb.activateServant(
    'Greeter',
    defineServant('IDL:Demo/Greeter:1.0', greeterImpl),
  );

  // Mount CosNaming NameService on serverOrb
  const namingService = new NamingService();
  const namingServant = new NamingServant(namingService);
  await serverOrb.transport.subscribe(serverOrb.namingChannel, async (msg) => {
    const args = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments : [];
    const res = namingServant.dispatch(msg.operation, args);
    if (msg.reply_channel) {
      await serverOrb.transport.publish(msg.reply_channel, {
        protocol: 'NS-GIOP/1.0',
        type: 'Reply',
        request_id: msg.request_id,
        source_orb_id: serverOrb.orbId,
        reply_status: 'NO_EXCEPTION',
        payload: { result: res },
      });
    }
  });

  await serverOrb.init();
  await clientOrb.init();

  await clientOrb.naming().rebind('prod/Greeter', greeterIor.encode());

  const greeter = await clientOrb.naming().resolveProxy('prod/Greeter');
  const reply = await greeter.sayHello({ name: 'Philip', priority: 'HIGH' });
  assert.equal(reply.message, 'Hello Philip (HIGH) from JS!');
  assert.equal(await greeter.ping('ok'), 'js-pong:ok');

  await assert.rejects(() => greeter.sayHello({ name: 'blocked', priority: 'LOW' }), (err) => {
    assert.ok(err instanceof OrbUserException);
    assert.equal(err.exceptionId, 'IDL:Demo/GreetingRejected:1.0');
    return true;
  });
});

test('JavaScript InterOrbBridge peers and IOR corbaloc roundtrip', async () => {
  InMemoryTransport.resetBus('js-peer-a');
  InMemoryTransport.resetBus('js-peer-b');

  const orbA = new Orb('js-a', new InMemoryTransport('js-peer-a'));
  const orbB = new Orb('js-b', new InMemoryTransport('js-peer-b'));

  const bridgeB = new InterOrbBridge(orbB);
  await bridgeB.start();

  const bridgeA = new InterOrbBridge(orbA);
  bridgeA.registerPeer({
    alias: 'peer-b',
    orbId: 'js-b',
    transport: new InMemoryTransport('js-peer-b'),
  });
  await bridgeA.start();

  const pong = await bridgeA.pingPeer('peer-b');
  assert.equal(pong.orb_id, 'js-b');

  const parsed = Ior.parse('corbaloc:reverb://k@127.0.0.1:8080/js-b/Greeter');
  assert.equal(parsed.toCorbaloc(), 'corbaloc:reverb://k@127.0.0.1:8080/js-b/Greeter');
});

test('JavaScript EventChannel pub/sub with wildcards and pull buffer', async () => {
  InMemoryTransport.resetBus('js-evt-bus');
  const pubOrb = new Orb('js-pub', new InMemoryTransport('js-evt-bus'));
  const subOrb = new Orb('js-sub', new InMemoryTransport('js-evt-bus'));

  const seen = [];
  await subOrb.events().subscribe('orders.*', (evt) => {
    seen.push(evt);
  });

  await pubOrb.events().publish('orders.created', { id: 77 });
  assert.equal(seen.length, 1);
  assert.equal(seen[0].topic, 'orders.created');
  assert.equal(seen[0].payload.id, 77);
  assert.equal(subOrb.events().pull('orders.*').length, 1);
});

test('JavaScript AVStreams MMDevice + StreamCtrl + MediaFrame streaming', async () => {
  InMemoryTransport.resetBus('js-av-bus');
  const srcOrb = new Orb('js-av-src', new InMemoryTransport('js-av-bus'));
  const sinkOrb = new Orb('js-av-sink', new InMemoryTransport('js-av-bus'));
  const ctrlOrb = new Orb('js-av-ctrl', new InMemoryTransport('js-av-bus'));

  const cam = srcOrb.av().createMMDevice('cam', 'source');
  const player = sinkOrb.av().createMMDevice('player', 'sink');

  await srcOrb.init();
  await sinkOrb.init();
  await ctrlOrb.init();

  const ctrl = ctrlOrb.av().streamCtrl();
  const binding = await ctrl.bindDevs(srcOrb.av().deviceIor('cam'), sinkOrb.av().deviceIor('player'), {
    stream_name: 'js-call',
    flows: [{ flow_name: 'audio', media_type: 'audio', codec: 'opus' }],
  });

  const frames = [];
  player.endpoint(binding.stream_id).onFrame((f) => frames.push(f));
  await ctrl.start(binding.stream_id);

  await cam.endpoint(binding.stream_id).pushFrame({
    stream_id: binding.stream_id,
    flow_name: 'audio',
    media_type: 'audio',
    sequence: 1,
    timestamp_ms: Date.now(),
    codec: 'opus',
    data_base64: 'T1BVUw==',
  });

  assert.equal(frames.length, 1);
  assert.equal(frames[0].codec, 'opus');
});

test('JS defineServant blocks prototype/constructor calls and allowlists operations', async () => {
  const servant = defineServant('IDL:Demo/Test:1.0', {
    safeMethod: () => 'ok',
    hiddenMethod: () => 'secret',
  }, ['safeMethod']);

  assert.equal(await servant.dispatch('safeMethod'), 'ok');
  await assert.rejects(() => servant.dispatch('constructor'));
  await assert.rejects(() => servant.dispatch('toString'));
  await assert.rejects(() => servant.dispatch('hiddenMethod'));
});
