import type { GiopEnvelope } from './wire.d.ts';

export type GiopHandler = (msg: GiopEnvelope) => void | Promise<void>;

export interface OrbTransport {
  readonly isConnected: boolean;
  connect(): Promise<void>;
  disconnect(): Promise<void>;
  subscribe(channel: string, handler: GiopHandler): Promise<void>;
  publish(channel: string, message: GiopEnvelope): Promise<void>;
  request(
    targetChannel: string,
    replyChannel: string,
    req: GiopEnvelope,
    timeoutMs?: number,
  ): Promise<GiopEnvelope>;
}

export declare class InMemoryTransport implements OrbTransport {
  readonly isConnected: boolean;
  constructor(busName?: string);
  static resetBus(busName?: string): void;
  connect(): Promise<void>;
  disconnect(): Promise<void>;
  subscribe(channel: string, handler: GiopHandler): Promise<void>;
  publish(channel: string, message: GiopEnvelope): Promise<void>;
  request(targetChannel: string, replyChannel: string, req: GiopEnvelope, timeoutMs?: number): Promise<GiopEnvelope>;
}

export interface ReverbTransportOptions {
  scheme?: 'http' | 'https';
  host?: string;
  port?: number;
  appId?: string;
  appKey: string;
  appSecret?: string;
  dispatchMode?: 'auto' | 'websocket' | 'http_trigger';
  authEndpoint?: string;
  WebSocketImpl?: typeof WebSocket;
}

export declare class ReverbWebSocketTransport implements OrbTransport {
  readonly isConnected: boolean;
  constructor(options: ReverbTransportOptions);
  connect(): Promise<void>;
  disconnect(): Promise<void>;
  subscribe(channel: string, handler: GiopHandler): Promise<void>;
  publish(channel: string, message: GiopEnvelope): Promise<void>;
  request(targetChannel: string, replyChannel: string, req: GiopEnvelope, timeoutMs?: number): Promise<GiopEnvelope>;
}
