import test from 'node:test';
import assert from 'node:assert/strict';
import { InMemoryTransport, Ior, Orb } from '../src/index.ts';

test('Inertia ORB + IOR + InMemoryTransport roundtrip', async () => {
  InMemoryTransport.resetBus('inertia-bus');

  const serverOrb = new Orb('inertia-server', new InMemoryTransport('inertia-bus'));
  const clientOrb = new Orb('inertia-client', new InMemoryTransport('inertia-bus'));

  const ior = serverOrb.activateServant('Greeter', {
    interfaceId: 'IDL:Demo/Greeter:1.0',
    dispatch(op, args) {
      if (op === 'sayHello') return { message: `Hello ${String(args[0])} from Inertia ORB!` };
      throw new Error(`Unknown op ${op}`);
    },
  });

  await serverOrb.init();
  await clientOrb.init();

  const encoded = ior.encode();
  assert.ok(encoded.startsWith('NSIOR:'));
  const parsed = Ior.parse(encoded);
  assert.equal(parsed.objectKey, 'Greeter');

  const proxy = clientOrb.stringToObject(encoded);
  const res = await proxy.invoke<{ message: string }>('sayHello', ['Philip']);
  assert.equal(res.message, 'Hello Philip from Inertia ORB!');

  const received: string[] = [];
  await clientOrb.events().subscribe<{ status: string }>('jobs.*', (evt) => {
    received.push(`${evt.topic}:${evt.payload.status}`);
  });
  await serverOrb.events().publish('jobs.completed', { status: 'done' });
  assert.deepEqual(received, ['jobs.completed:done']);
});
