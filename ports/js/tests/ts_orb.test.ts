import test from 'node:test';
import assert from 'node:assert/strict';
import {
  InMemoryTransport,
  Orb,
  defineServant,
  type OrbProxy,
} from '../src/index.mjs';

interface GreeterContract {
  sayHello(name: string): string;
  ping(payload: string): string;
}

class TsGreeterServant implements GreeterContract {
  sayHello(name: string): string {
    return `Hello ${name} from TypeScript!`;
  }

  ping(payload: string): string {
    return `ts-pong:${payload}`;
  }
}

test('TypeScript typed OrbProxy & Servant roundtrip', async () => {
  InMemoryTransport.resetBus('ts-bus');

  const serverOrb = new Orb('ts-server', new InMemoryTransport('ts-bus'));
  const clientOrb = new Orb('ts-client', new InMemoryTransport('ts-bus'));

  const ior = serverOrb.activateServant(
    'Greeter',
    defineServant('IDL:Demo/Greeter:1.0', new TsGreeterServant()),
  );

  await serverOrb.init();
  await clientOrb.init();

  const greeter: OrbProxy<GreeterContract> = clientOrb.proxyFor<GreeterContract>(ior.encode());
  assert.equal(await greeter.sayHello('Philip'), 'Hello Philip from TypeScript!');
  assert.equal(await greeter.ping('reverb'), 'ts-pong:reverb');

  const events: string[] = [];
  await clientOrb.events().subscribe<{ ok: boolean }>('system.*', (evt) => {
    if (evt.payload.ok) events.push(evt.topic);
  });
  await serverOrb.events().publish('system.ready', { ok: true });
  assert.deepEqual(events, ['system.ready']);
});
