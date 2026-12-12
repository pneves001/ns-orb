import type { OrbTransport } from './transport.d.ts';

export interface OrbEventWire {
  event_id: string;
  topic: string;
  source_orb_id: string;
  payload: unknown;
  headers: Record<string, unknown>;
  timestamp: number;
}

export declare class OrbEvent<T = unknown> {
  readonly eventId: string;
  readonly topic: string;
  readonly sourceOrbId: string;
  readonly payload: T;
  readonly headers: Record<string, unknown>;
  readonly timestamp: number;
  constructor(params: {
    eventId: string;
    topic: string;
    sourceOrbId: string;
    payload?: T;
    headers?: Record<string, unknown>;
    timestamp?: number;
  });
  toWire(): OrbEventWire;
  static fromWire(data?: Record<string, unknown>): OrbEvent;
}

export type OrbEventListener<T = unknown> = (event: OrbEvent<T>) => void | Promise<void>;

export declare class EventChannel {
  readonly orbId: string;
  readonly transport: OrbTransport;
  readonly channelPrefix: string;
  readonly maxBufferSize: number;
  constructor(orbId: string, transport: OrbTransport, channelPrefix?: string, maxBufferSize?: number);
  wireChannel(topic: string): string;
  publish<T = unknown>(topic: string, payload?: T, headers?: Record<string, unknown>): Promise<OrbEvent<T>>;
  subscribe<T = unknown>(topicPattern: string, listener: OrbEventListener<T>): Promise<string>;
  unsubscribe(subscriptionId: string): void;
  pull(topicPattern?: string, limit?: number): OrbEvent[];
  ingest(event: OrbEvent): Promise<void>;
  matches(pattern: string, topic: string): boolean;
}
