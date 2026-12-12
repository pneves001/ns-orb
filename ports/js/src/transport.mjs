import { OrbSystemException } from './wire.mjs';

export class InMemoryTransport {
  static #buses = new Map();
  #connected = false;
  #busName;

  constructor(busName = 'default') {
    this.#busName = busName;
  }

  static resetBus(busName = 'default') {
    InMemoryTransport.#buses.delete(busName);
  }

  get isConnected() {
    return this.#connected;
  }

  async connect() {
    this.#connected = true;
  }

  async disconnect() {
    this.#connected = false;
  }

  async subscribe(channel, handler) {
    let bus = InMemoryTransport.#buses.get(this.#busName);
    if (!bus) {
      bus = new Map();
      InMemoryTransport.#buses.set(this.#busName, bus);
    }
    const list = bus.get(channel) ?? [];
    list.push(handler);
    bus.set(channel, list);
  }

  async publish(channel, message) {
    if (!this.#connected) await this.connect();
    const handlers = InMemoryTransport.#buses.get(this.#busName)?.get(channel) ?? [];
    for (const h of [...handlers]) {
      await h(message);
    }
  }

  async request(targetChannel, replyChannel, req, timeoutMs = 10000) {
    let bus = InMemoryTransport.#buses.get(this.#busName);
    if (!bus) {
      bus = new Map();
      InMemoryTransport.#buses.set(this.#busName, bus);
    }
    const list = bus.get(replyChannel) ?? [];
    let collector;

    return new Promise(async (resolve, reject) => {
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
      bus.set(replyChannel, list);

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

export class ReverbWebSocketTransport {
  #options;
  #ws = null;
  #socketId = null;
  #connected = false;
  #subscriptions = new Map();
  #pending = new Map();

  constructor(options) {
    this.#options = {
      scheme: 'http',
      host: '127.0.0.1',
      port: 8080,
      dispatchMode: 'auto',
      ...options,
    };
  }

  get isConnected() {
    return this.#connected;
  }

  async connect() {
    if (this.#connected && this.#ws) return;

    const WS = this.#options.WebSocketImpl ?? globalThis.WebSocket;
    if (!WS) {
      throw new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', 'No WebSocket implementation available.');
    }

    const scheme = this.#options.scheme === 'https' ? 'wss' : 'ws';
    const url = `${scheme}://${this.#options.host}:${this.#options.port}/app/${this.#options.appKey}?protocol=7&client=ns-orb-js&version=1.0`;

    await new Promise((resolve, reject) => {
      const socket = new WS(url);
      this.#ws = socket;

      socket.addEventListener('error', () => {
        if (!this.#connected) {
          reject(new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', `Failed to connect to Reverb at ${url}`));
        }
      });

      socket.addEventListener('close', () => {
        this.#connected = false;
        this.#ws = null;
        this.#socketId = null;
      });

      socket.addEventListener('message', async (ev) => {
        let frame;
        try {
          frame = JSON.parse(String(ev.data));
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
          this.#connected = true;
          this.#socketId = data?.socket_id ?? null;
          for (const ch of this.#subscriptions.keys()) {
            await this.#sendSubscribe(ch);
          }
          resolve();
          return;
        }

        if (event === 'pusher:ping') {
          socket.send(JSON.stringify({ event: 'pusher:pong', data: {} }));
          return;
        }

        if ((event === 'giop.message' || event === 'client-giop') && data && typeof data === 'object') {
          if (data.type === 'Reply' || data.type === 'LocateReply') {
            const req = this.#pending.get(data.request_id);
            if (req) {
              this.#pending.delete(data.request_id);
              clearTimeout(req.timer);
              req.resolve(data);
              return;
            }
          }
          if (frame.channel) {
            const handlers = this.#subscriptions.get(frame.channel) ?? [];
            for (const h of handlers) await h(data);
          }
        }
      });
    });
  }

  async disconnect() {
    this.#ws?.close();
    this.#ws = null;
    this.#connected = false;
  }

  async subscribe(channel, handler) {
    const exists = this.#subscriptions.has(channel);
    const list = this.#subscriptions.get(channel) ?? [];
    list.push(handler);
    this.#subscriptions.set(channel, list);

    if (!exists && this.#connected && this.#ws) {
      await this.#sendSubscribe(channel);
    }
  }

  async publish(channel, message) {
    const useWs = this.#options.dispatchMode === 'websocket' ||
      (this.#options.dispatchMode === 'auto' && this.#connected && (channel.startsWith('private-') || !this.#options.appSecret));

    if (useWs) {
      if (!this.#ws || !this.#connected) {
        throw new OrbSystemException('IDL:omg.org/CORBA/COMM_FAILURE:1.0', 'Reverb WebSocket is not connected.');
      }
      this.#ws.send(JSON.stringify({
        event: 'client-giop',
        channel,
        data: message,
      }));
      return;
    }

    const body = JSON.stringify({
      name: 'giop.message',
      channels: [channel],
      data: JSON.stringify(message),
    });
    const path = `/apps/${this.#options.appId ?? 'ns-orb'}/events`;
    const ts = Math.floor(Date.now() / 1000);
    const bodyMd5 = await md5Hex(body);
    const query = `auth_key=${this.#options.appKey}&auth_timestamp=${ts}&auth_version=1.0&body_md5=${bodyMd5}`;
    const sig = await hmacSha256Hex(this.#options.appSecret, `POST\n${path}\n${query}`);
    const url = `${this.#options.scheme}://${this.#options.host}:${this.#options.port}${path}?${query}&auth_signature=${sig}`;

    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body,
    });
    if (!res.ok) {
      throw new OrbSystemException(
        'IDL:omg.org/CORBA/COMM_FAILURE:1.0',
        `Reverb HTTP trigger failed with status ${res.status} on [${channel}].`,
      );
    }
  }

  async request(targetChannel, replyChannel, req, timeoutMs = 10000) {
    if (!this.#connected) await this.connect();
    await this.subscribe(replyChannel, () => {});

    return new Promise(async (resolve, reject) => {
      const timer = setTimeout(() => {
        this.#pending.delete(req.request_id);
        reject(new OrbSystemException('IDL:omg.org/CORBA/TIMEOUT:1.0', `GIOP request [${req.request_id}] timed out`));
      }, timeoutMs);

      this.#pending.set(req.request_id, { resolve, reject, timer });
      try {
        await this.publish(targetChannel, req);
      } catch (err) {
        this.#pending.delete(req.request_id);
        clearTimeout(timer);
        reject(err);
      }
    });
  }

  async #sendSubscribe(channel) {
    if (!this.#ws) return;
    const data = { channel };
    if (channel.startsWith('private-') || channel.startsWith('presence-')) {
      if (this.#options.authEndpoint && this.#socketId) {
        const res = await fetch(this.#options.authEndpoint, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ socket_id: this.#socketId, channel_name: channel }),
        });
        if (res.ok) {
          const body = await res.json();
          if (body.auth) data.auth = body.auth;
        }
      } else if (this.#options.appSecret && this.#socketId) {
        const sig = await hmacSha256Hex(this.#options.appSecret, `${this.#socketId}:${channel}`);
        data.auth = `${this.#options.appKey}:${sig}`;
      }
    }
    this.#ws.send(JSON.stringify({ event: 'pusher:subscribe', data }));
  }
}

async function hmacSha256Hex(secret, message) {
  const enc = new TextEncoder();
  const key = await crypto.subtle.importKey(
    'raw',
    enc.encode(secret),
    { name: 'HMAC', hash: 'SHA-256' },
    false,
    ['sign'],
  );
  const sig = await crypto.subtle.sign('HMAC', key, enc.encode(message));
  return [...new Uint8Array(sig)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

async function md5Hex(input) {
  if (typeof process !== 'undefined' && process.versions?.node) {
    const { createHash } = await import('node:crypto');
    return createHash('md5').update(input).digest('hex');
  }
  throw new OrbSystemException('IDL:omg.org/CORBA/INTERNAL:1.0', 'Pusher HTTP trigger in browser requires dispatchMode: "websocket".');
}
