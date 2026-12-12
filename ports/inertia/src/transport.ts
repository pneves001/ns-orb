import type { GiopMessage } from './wire.ts';
import { OrbSystemException } from './wire.ts';

export type GiopHandler = (msg: GiopMessage) => void | Promise<void>;

export interface OrbTransport {
  readonly isConnected: boolean;
  connect(): Promise<void>;
  disconnect(): Promise<void>;
  subscribe(channel: string, handler: GiopHandler): Promise<void>;
  publish(channel: string, message: GiopMessage): Promise<void>;
  request(targetChannel: string, replyChannel: string, req: GiopMessage, timeoutMs?: number): Promise<GiopMessage>;
}

export class InMemoryTransport implements OrbTransport {
  private static buses = new Map<string, Map<string, GiopHandler[]>>();
  private connected = false;
  private readonly busName: string;

  constructor(busName = 'default') {
    this.busName = busName;
  }

  static resetBus(busName = 'default'): void {
    InMemoryTransport.buses.delete(busName);
  }

  get isConnected(): boolean {
    return this.connected;
  }

  async connect(): Promise<void> {
    this.connected = true;
  }

  async disconnect(): Promise<void> {
    this.connected = false;
  }

  async subscribe(channel: string, handler: GiopHandler): Promise<void> {
    let bus = InMemoryTransport.buses.get(this.busName);
    if (!bus) {
      bus = new Map();
      InMemoryTransport.buses.set(this.busName, bus);
    }
    const list = bus.get(channel) ?? [];
    list.push(handler);
    bus.set(channel, list);
  }

  async publish(channel: string, message: GiopMessage): Promise<void> {
    if (!this.connected) await this.connect();
    const handlers = InMemoryTransport.buses.get(this.busName)?.get(channel) ?? [];
    for (const h of [...handlers]) {
      await h(message);
    }
  }

  async request(
    targetChannel: string,
    replyChannel: string,
    req: GiopMessage,
    timeoutMs = 10000,
  ): Promise<GiopMessage> {
    let bus = InMemoryTransport.buses.get(this.busName);
    if (!bus) {
      bus = new Map();
      InMemoryTransport.buses.set(this.busName, bus);
    }
    const list = bus.get(replyChannel) ?? [];
    let collector: GiopHandler;

    return new Promise<GiopMessage>(async (resolve, reject) => {
      const cleanup = () => {
        const idx = list.indexOf(collector);
        if (idx >= 0) list.splice(idx, 1);
      };

      const timer = setTimeout(() => {
        cleanup();
        reject(new OrbSystemException('IDL:omg.org/CORBA/TIMEOUT:1.0', `GIOP request [${req.request_id}] timed out`));
      }, timeoutMs);

      collector = (msg) => {
        if ((msg.type === 'Reply' || msg.type === 'LocateReply') && msg.request_id === req.request_id) {
          clearTimeout(timer);
          cleanup();
          resolve(msg);
        }
      };
      list.push(collector);
      bus!.set(replyChannel, list);

      try {
        await this.publish(targetChannel, req);
      } catch (err) {
        clearTimeout(timer);
        cleanup();
        reject(err);
      }
    });
  }
}

export interface ReverbTransportOptions {
  scheme?: 'http' | 'https';
  host?: string;
  port?: number;
  appKey: string;
  /** Optional Inertia/Laravel endpoint for authorizing private-orb.* channels */
  authEndpoint?: string;
  /** Optional WebSocket constructor (defaults to globalThis.WebSocket in browsers / Node 22+) */
  WebSocketImpl?: typeof WebSocket;
}

/**
 * Browser / Inertia.js WebSocket transport speaking Laravel Reverb's Pusher v7 wire protocol.
 */
export class ReverbWebSocketTransport implements OrbTransport {
  private ws: WebSocket | null = null;
  private socketId: string | null = null;
  private connected = false;
  private subscriptions = new Map<string, GiopHandler[]>();
  private pending = new Map<string, { resolve: (m: GiopMessage) => void; reject: (e: Error) => void; timer: ReturnType<typeof setTimeout> }>();

  private readonly options: ReverbTransportOptions;

  constructor(options: ReverbTransportOptions) {
    this.options = options;
  }

  get isConnected(): boolean {
    return this.connected;
  }

  async connect(): Promise<void> {
    if (this.connected && this.ws) return;

    const WS = this.options.WebSocketImpl ?? globalThis.WebSocket;
    if (!WS) {
      throw new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', 'No WebSocket implementation available.');
    }

    const scheme = this.options.scheme === 'https' ? 'wss' : 'ws';
    const host = this.options.host ?? '127.0.0.1';
    const port = this.options.port ?? 8080;
    const url = `${scheme}://${host}:${port}/app/${this.options.appKey}?protocol=7&client=ns-orb-inertia&version=1.0`;

    await new Promise<void>((resolve, reject) => {
      const socket = new WS(url);
      this.ws = socket;

      socket.addEventListener('error', () => {
        if (!this.connected) {
          reject(new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', `Failed to connect to Reverb at ${url}`));
        }
      });

      socket.addEventListener('close', () => {
        this.connected = false;
        this.ws = null;
        this.socketId = null;
      });

      socket.addEventListener('message', async (ev: MessageEvent) => {
        let frame: { event?: string; channel?: string; data?: unknown };
        try {
          frame = JSON.parse(String(ev.data)) as { event?: string; channel?: string; data?: unknown };
        } catch {
          return;
        }
        const event = frame.event ?? '';
        let data = frame.data;
        if (typeof data === 'string' && data.length > 0) {
          try {
            data = JSON.parse(data);
          } catch {
            // keep string
          }
        }

        if (event === 'pusher:connection_established') {
          this.connected = true;
          this.socketId = (data as { socket_id?: string })?.socket_id ?? null;
          for (const ch of this.subscriptions.keys()) {
            await this.sendSubscribe(ch);
          }
          resolve();
          return;
        }

        if (event === 'pusher:ping') {
          socket.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
          return;
        }

        if ((event === 'giop.message' || event === 'client-giop') && data && typeof data === 'object') {
          const giop = data as GiopMessage;
          if (giop.type === 'Reply' || giop.type === 'LocateReply') {
            const req = this.pending.get(giop.request_id);
            if (req) {
              this.pending.delete(giop.request_id);
              clearTimeout(req.timer);
              req.resolve(giop);
              return;
            }
          }
          if (frame.channel) {
            const handlers = this.subscriptions.get(frame.channel) ?? [];
            for (const h of handlers) await h(giop);
          }
        }
      });
    });
  }

  async disconnect(): Promise<void> {
    this.ws?.close();
    this.ws = null;
    this.connected = false;
  }

  async subscribe(channel: string, handler: GiopHandler): Promise<void> {
    const exists = this.subscriptions.has(channel);
    const list = this.subscriptions.get(channel) ?? [];
    list.push(handler);
    this.subscriptions.set(channel, list);

    if (!exists && this.connected && this.ws) {
      await this.sendSubscribe(channel);
    }
  }

  async publish(channel: string, message: GiopMessage): Promise<void> {
    if (!this.ws || !this.connected) {
      throw new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', 'Reverb WebSocket is not connected.');
    }
    this.ws.send(JSON.stringify({
      event: 'client-giop',
      channel,
      data: message,
    }));
  }

  async request(
    targetChannel: string,
    replyChannel: string,
    req: GiopMessage,
    timeoutMs = 10000,
  ): Promise<GiopMessage> {
    if (!this.connected) await this.connect();
    await this.subscribe(replyChannel, () => {});

    return new Promise<GiopMessage>(async (resolve, reject) => {
      const timer = setTimeout(() => {
        this.pending.delete(req.request_id);
        reject(new OrbSystemException('IDL:omg.org/CORBA/TIMEOUT:1.0', `GIOP request [${req.request_id}] timed out`));
      }, timeoutMs);

      this.pending.set(req.request_id, { resolve, reject, timer });
      try {
        await this.publish(targetChannel, req);
      } catch (err) {
        this.pending.delete(req.request_id);
        clearTimeout(timer);
        reject(err);
      }
    });
  }

  private async sendSubscribe(channel: string): Promise<void> {
    if (!this.ws) return;
    const data: Record<string, unknown> = { channel };
    if ((channel.startsWith('private-') || channel.startsWith('presence-')) && this.options.authEndpoint && this.socketId) {
      const res = await fetch(this.options.authEndpoint, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ socket_id: this.socketId, channel_name: channel }),
      });
      if (res.ok) {
        const body = (await res.json()) as { auth?: string };
        if (body.auth) data.auth = body.auth;
      }
    }
    this.ws.send(JSON.stringify({ event: 'pusher:subscribe', data }));
  }
}
