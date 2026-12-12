import { GiopMessage, Ior, OrbSystemException, OrbUserException } from './wire.mjs';
import { PortableObjectAdapter } from './poa.mjs';
import { NamingClient } from './naming.mjs';
import { EventChannel } from './events.mjs';
import { AVStreamsManager } from './av_streams.mjs';

export class ObjectProxy {
  constructor(orb, ior, maxForwards = 3) {
    this.orb = orb;
    this.ior = ior;
    this.maxForwards = maxForwards;
  }

  async invoke(operation, args = [], oneway = false, timeoutMs = 10000, serviceContexts = {}) {
    let forwards = this.maxForwards;
    while (true) {
      const targetChannel = this.ior.channel || this.orb.nodeChannelFor(this.ior.orbId);
      const req = GiopMessage.request({
        requestId: this.orb.nextRequestId(),
        sourceOrbId: this.orb.orbId,
        replyChannel: this.orb.replyChannel,
        objectKey: this.ior.objectKey,
        operation,
        arguments: args,
        oneway,
        serviceContexts,
      });

      if (oneway) {
        await this.orb.transport.publish(targetChannel, req);
        return undefined;
      }

      const reply = await this.orb.transport.request(targetChannel, this.orb.replyChannel, req, timeoutMs);

      if (reply.reply_status === 'LOCATION_FORWARD') {
        if (forwards-- <= 0) {
          throw new OrbSystemException('IDL:omg.org/CORBA/TRANSIENT:1.0', 'Exceeded LOCATION_FORWARD limit');
        }
        this.ior = Ior.parse(String(reply.payload?.forward_ior ?? ''));
        continue;
      }

      if (reply.reply_status === 'USER_EXCEPTION') {
        throw OrbUserException.fromWire(reply.payload?.exception);
      }

      if (reply.reply_status === 'SYSTEM_EXCEPTION') {
        throw OrbSystemException.fromWire(reply.payload?.exception);
      }

      return reply.payload?.result;
    }
  }

  async locate(timeoutMs = 10000) {
    const targetChannel = this.ior.channel || this.orb.nodeChannelFor(this.ior.orbId);
    const req = GiopMessage.locateRequest({
      requestId: this.orb.nextRequestId(),
      sourceOrbId: this.orb.orbId,
      replyChannel: this.orb.replyChannel,
      objectKey: this.ior.objectKey,
    });
    const reply = await this.orb.transport.request(targetChannel, this.orb.replyChannel, req, timeoutMs);
    if (reply.locate_status === 'OBJECT_FORWARD' && reply.payload?.forward_ior) {
      this.ior = Ior.parse(String(reply.payload.forward_ior));
    }
    return reply.locate_status ?? 'UNKNOWN_OBJECT';
  }
}

/**
 * Wrap an ObjectProxy in an ergonomic JS/TS Proxy so operations can be called directly:
 *   await greeter.sayHello({ name: 'Philip' })
 */
export function createOrbProxy(objectProxy) {
  return new Proxy(objectProxy, {
    get(target, prop) {
      if (prop === 'then') return undefined; // Prevent treating Proxy as a Thenable
      if (prop === '$proxy') return target;
      if (prop === '$ior') return target.ior;
      if (prop === '$invoke') return target.invoke.bind(target);
      if (prop === '$locate') return target.locate.bind(target);
      if (prop === '$oneway') {
        return (op, ...args) => target.invoke(op, args, true);
      }
      if (typeof prop === 'string') {
        return (...args) => target.invoke(prop, args);
      }
      return Reflect.get(target, prop);
    },
  });
}

export class Orb {
  #seq = 0;
  #initialized = false;
  #eventChannel = null;
  #avManager = null;

  constructor(orbId, transport, options = {}) {
    this.orbId = orbId;
    this.transport = transport;
    this.channelPrefix = options.channelPrefix ?? 'orb';
    this.usePrivateChannels = Boolean(options.usePrivateChannels ?? false);
    this.namingCorbaloc = options.namingCorbaloc ?? null;
    this.reverbProfile = options.reverbProfile ?? null;
    this.poa = new PortableObjectAdapter(this.orbId, this.nodeChannel, this.reverbProfile);
  }

  get #effectivePrefix() {
    return this.usePrivateChannels ? `private-${this.channelPrefix}` : this.channelPrefix;
  }

  get nodeChannel() {
    return this.nodeChannelFor(this.orbId);
  }

  nodeChannelFor(orbId) {
    return `${this.#effectivePrefix}.node.${orbId}`;
  }

  get replyChannel() {
    return `${this.#effectivePrefix}.reply.${this.orbId}`;
  }

  get namingChannel() {
    return `${this.#effectivePrefix}.naming`;
  }

  async init() {
    if (this.#initialized) return this;
    await this.transport.subscribe(this.nodeChannel, async (msg) => {
      const reply = await this.poa.handleGiopMessage(msg);
      if (reply && msg.reply_channel) {
        await this.transport.publish(msg.reply_channel, reply);
      }
    });
    await this.transport.subscribe(this.replyChannel, () => {});
    await this.transport.connect();
    this.#initialized = true;
    return this;
  }

  async shutdown() {
    await this.transport.disconnect();
    this.#initialized = false;
  }

  activateServant(objectKey, servantOrObject, interfaceId) {
    return this.poa.activateObject(objectKey, servantOrObject, interfaceId);
  }

  objectToString(objectKey) {
    const servant = this.poa.findServant(objectKey);
    if (!servant) {
      throw new OrbSystemException(
        'IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0',
        `Cannot export IOR for unactivated object [${objectKey}].`,
      );
    }
    return this.poa.createIor(objectKey, servant.interfaceId).encode();
  }

  stringToObject(reference) {
    if (reference.startsWith('corbaname:')) {
      return this.#resolveCorbaname(reference);
    }
    return new ObjectProxy(this, Ior.parse(reference));
  }

  proxyFor(reference) {
    const proxy = this.stringToObject(reference);
    if (proxy instanceof Promise) {
      return proxy.then((p) => createOrbProxy(p));
    }
    return createOrbProxy(proxy);
  }

  resolveInitialReferences(identifier) {
    if (identifier === 'NameService') {
      if (this.namingCorbaloc) {
        return this.stringToObject(this.namingCorbaloc);
      }
      return new ObjectProxy(
        this,
        new Ior(
          'IDL:omg.org/CosNaming/NamingContext:1.0',
          this.orbId,
          'NameService',
          this.namingChannel,
          this.reverbProfile ? [this.reverbProfile] : [],
        ),
      );
    }
    throw new OrbSystemException('IDL:omg.org/CORBA/INV_OBJREF:1.0', `Unknown initial reference [${identifier}].`);
  }

  naming() {
    return new NamingClient(this, this.resolveInitialReferences('NameService'));
  }

  events() {
    if (!this.#eventChannel) {
      this.#eventChannel = new EventChannel(this.orbId, this.transport, `${this.#effectivePrefix}.event`);
    }
    return this.#eventChannel;
  }

  av() {
    if (!this.#avManager) {
      this.#avManager = new AVStreamsManager(this);
    }
    return this.#avManager;
  }

  nextRequestId() {
    return `${this.orbId}-${++this.#seq}-${Math.random().toString(36).slice(2, 10)}`;
  }

  async #resolveCorbaname(uri) {
    const hash = uri.indexOf('#');
    if (hash < 0) {
      throw new OrbSystemException('IDL:omg.org/CORBA/INV_OBJREF:1.0', `corbaname URI missing '#path': ${uri}`);
    }
    const base = uri.slice(0, hash).replace(/^corbaname:/, 'corbaloc:');
    const path = uri.slice(hash + 1);
    const namingProxy = new ObjectProxy(this, Ior.parse(base));
    return new NamingClient(this, namingProxy).resolve(path);
  }
}
