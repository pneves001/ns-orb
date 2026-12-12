import { AVStreamsManager } from './av_streams.ts';
import { EventChannel } from './events.ts';
import type { OrbTransport } from './transport.ts';
import type { GiopMessage } from './wire.ts';
import { Ior, OrbSystemException, OrbUserException } from './wire.ts';

export interface Servant {
  readonly interfaceId: string;
  dispatch(operation: string, args: unknown[], context: Record<string, unknown>): Promise<unknown> | unknown;
}

export interface InertiaOrbSharedProps {
  orbId?: string;
  channelPrefix?: string;
  namingCorbaloc?: string | null;
  reverb: {
    scheme?: 'http' | 'https';
    host?: string;
    port?: number;
    appKey: string;
  };
}

export class ObjectProxy {
  private readonly orb: Orb;
  ior: Ior;

  constructor(orb: Orb, ior: Ior) {
    this.orb = orb;
    this.ior = ior;
  }

  async invoke<T = unknown>(operation: string, args: unknown[] = [], oneway = false): Promise<T> {
    let forwards = 3;
    while (true) {
      const targetChannel = this.ior.channel || this.orb.nodeChannelFor(this.ior.orbId);
      const req: GiopMessage = {
        protocol: 'NS-GIOP/1.0',
        type: 'Request',
        request_id: this.orb.nextRequestId(),
        source_orb_id: this.orb.orbId,
        reply_channel: this.orb.replyChannel,
        object_key: this.ior.objectKey,
        operation,
        oneway,
        payload: { arguments: args },
      };

      if (oneway) {
        await this.orb.transport.publish(targetChannel, req);
        return undefined as T;
      }

      const reply = await this.orb.transport.request(targetChannel, this.orb.replyChannel, req);
      if (reply.reply_status === 'LOCATION_FORWARD') {
        if (forwards-- <= 0) {
          throw new OrbSystemException('IDL:omg.org/CORBA/TRANSIENT:1.0', 'Exceeded LOCATION_FORWARD limit');
        }
        this.ior = Ior.parse(String(reply.payload.forward_ior ?? ''));
        continue;
      }

      if (reply.reply_status === 'USER_EXCEPTION') {
        const ex = (reply.payload.exception ?? {}) as Record<string, unknown>;
        throw new OrbUserException(
          String(ex.exception_id ?? 'IDL:Orb/UserException:1.0'),
          String(ex.message ?? ''),
          (ex.fields as Record<string, unknown>) ?? {},
        );
      }

      if (reply.reply_status === 'SYSTEM_EXCEPTION') {
        const ex = (reply.payload.exception ?? {}) as Record<string, unknown>;
        throw new OrbSystemException(
          String(ex.exception_id ?? 'IDL:omg.org/CORBA/INTERNAL:1.0'),
          String(ex.message ?? ''),
        );
      }

      return reply.payload.result as T;
    }
  }
}

export class NamingClient {
  private readonly orb: Orb;
  private readonly proxy: ObjectProxy;

  constructor(orb: Orb, proxy: ObjectProxy) {
    this.orb = orb;
    this.proxy = proxy;
  }

  async bind(name: string, ior: string, kind = 'object'): Promise<void> {
    await this.proxy.invoke('bind', [name, ior, kind]);
  }

  async rebind(name: string, ior: string, kind = 'object'): Promise<void> {
    await this.proxy.invoke('rebind', [name, ior, kind]);
  }

  async resolveIor(name: string): Promise<string> {
    return this.proxy.invoke<string>('resolve', [name]);
  }

  async resolve(name: string): Promise<ObjectProxy> {
    return this.orb.stringToObject(await this.resolveIor(name));
  }
}

export class Orb {
  private servants = new Map<string, Servant>();
  private seq = 0;
  private initialized = false;
  private eventChannel: EventChannel | null = null;
  private avManager: AVStreamsManager | null = null;
  readonly orbId: string;
  readonly transport: OrbTransport;
  readonly channelPrefix: string;
  readonly namingCorbaloc: string | null;

  constructor(
    orbId: string,
    transport: OrbTransport,
    channelPrefix = 'orb',
    namingCorbaloc: string | null = null,
  ) {
    this.orbId = orbId;
    this.transport = transport;
    this.channelPrefix = channelPrefix;
    this.namingCorbaloc = namingCorbaloc;
  }

  get nodeChannel(): string {
    return this.nodeChannelFor(this.orbId);
  }

  get replyChannel(): string {
    return `${this.channelPrefix}.reply.${this.orbId}`;
  }

  get namingChannel(): string {
    return `${this.channelPrefix}.naming`;
  }

  nodeChannelFor(id: string): string {
    return `${this.channelPrefix}.node.${id}`;
  }

  async init(): Promise<this> {
    if (this.initialized) return this;
    await this.transport.subscribe(this.nodeChannel, async (msg) => {
      if (msg.type !== 'Request') return;
      const servant = this.servants.get(msg.object_key ?? '');
      if (!servant) {
        if (!msg.oneway && msg.reply_channel) {
          await this.transport.publish(msg.reply_channel, {
            protocol: 'NS-GIOP/1.0',
            type: 'Reply',
            request_id: msg.request_id,
            source_orb_id: this.orbId,
            reply_status: 'SYSTEM_EXCEPTION',
            payload: {
              exception: {
                kind: 'system',
                exception_id: 'IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0',
                message: `Object [${msg.object_key}] not activated on [${this.orbId}]`,
              },
            },
          });
        }
        return;
      }

      try {
        const args = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments : [];
        const result = await servant.dispatch(msg.operation ?? '', args, msg.service_contexts ?? {});
        if (!msg.oneway && msg.reply_channel) {
          await this.transport.publish(msg.reply_channel, {
            protocol: 'NS-GIOP/1.0',
            type: 'Reply',
            request_id: msg.request_id,
            source_orb_id: this.orbId,
            reply_status: 'NO_EXCEPTION',
            payload: { result },
          });
        }
      } catch (err) {
        if (!msg.oneway && msg.reply_channel) {
          const isUser = err instanceof OrbUserException;
          await this.transport.publish(msg.reply_channel, {
            protocol: 'NS-GIOP/1.0',
            type: 'Reply',
            request_id: msg.request_id,
            source_orb_id: this.orbId,
            reply_status: isUser ? 'USER_EXCEPTION' : 'SYSTEM_EXCEPTION',
            payload: {
              exception: isUser
                ? { kind: 'user', exception_id: err.exceptionId, message: err.message, fields: err.fields }
                : { kind: 'system', exception_id: 'IDL:omg.org/CORBA/INTERNAL:1.0', message: String(err) },
            },
          });
        }
      }
    });

    await this.transport.subscribe(this.replyChannel, () => {});
    await this.transport.connect();
    this.initialized = true;
    return this;
  }

  async shutdown(): Promise<void> {
    await this.transport.disconnect();
    this.initialized = false;
  }

  activateServant(objectKey: string, servant: Servant): Ior {
    this.servants.set(objectKey, servant);
    return new Ior(servant.interfaceId, this.orbId, objectKey, this.nodeChannel);
  }

  stringToObject(reference: string): ObjectProxy {
    return new ObjectProxy(this, Ior.parse(reference));
  }

  naming(): NamingClient {
    if (this.namingCorbaloc) {
      return new NamingClient(this, this.stringToObject(this.namingCorbaloc));
    }
    const ior = new Ior(
      'IDL:omg.org/CosNaming/NamingContext:1.0',
      this.orbId,
      'NameService',
      this.namingChannel,
    );
    return new NamingClient(this, new ObjectProxy(this, ior));
  }

  events(): EventChannel {
    if (!this.eventChannel) {
      this.eventChannel = new EventChannel(this.orbId, this.transport, `${this.channelPrefix}.event`);
    }
    return this.eventChannel;
  }

  av(): AVStreamsManager {
    if (!this.avManager) {
      this.avManager = new AVStreamsManager(this);
    }
    return this.avManager;
  }

  nextRequestId(): string {
    return `${this.orbId}-${++this.seq}-${Math.random().toString(36).slice(2, 10)}`;
  }
}
