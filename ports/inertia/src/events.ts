import type { OrbTransport } from './transport.ts';
import type { GiopMessage } from './wire.ts';

export interface OrbEvent<T = unknown> {
  eventId: string;
  topic: string;
  sourceOrbId: string;
  payload: T;
  headers: Record<string, unknown>;
  timestamp: number;
}

export type OrbEventListener<T = unknown> = (event: OrbEvent<T>) => void | Promise<void>;

export class EventChannel {
  private subscriptions = new Map<string, { pattern: string; listener: OrbEventListener }>();
  private wireSubscribed = new Set<string>();
  private buffer: OrbEvent[] = [];
  private seq = 0;
  readonly orbId: string;
  readonly transport: OrbTransport;
  readonly channelPrefix: string;
  readonly maxBufferSize: number;

  constructor(orbId: string, transport: OrbTransport, channelPrefix = 'orb.event', maxBufferSize = 200) {
    this.orbId = orbId;
    this.transport = transport;
    this.channelPrefix = channelPrefix;
    this.maxBufferSize = maxBufferSize;
  }

  wireChannel(topic: string): string {
    return topic.includes('*') ? `${this.channelPrefix}.*` : `${this.channelPrefix}.${topic}`;
  }

  async publish<T = unknown>(topic: string, payload: T, headers: Record<string, unknown> = {}): Promise<OrbEvent<T>> {
    const event: OrbEvent<T> = {
      eventId: `${this.orbId}-evt-${++this.seq}-${Math.random().toString(36).slice(2, 10)}`,
      topic,
      sourceOrbId: this.orbId,
      payload,
      headers,
      timestamp: Math.floor(Date.now() / 1000),
    };

    const giop: GiopMessage = {
      protocol: 'NS-GIOP/1.0',
      type: 'Request',
      request_id: event.eventId,
      source_orb_id: this.orbId,
      object_key: 'EventChannel',
      operation: 'push',
      oneway: true,
      payload: {
        arguments: [{
          event_id: event.eventId,
          topic: event.topic,
          source_orb_id: event.sourceOrbId,
          payload: event.payload,
          headers: event.headers,
          timestamp: event.timestamp,
        }],
      },
      service_contexts: { event_topic: topic },
    };

    const exact = `${this.channelPrefix}.${topic}`;
    const firehose = `${this.channelPrefix}.*`;
    await this.transport.publish(exact, giop);
    if (firehose !== exact) {
      await this.transport.publish(firehose, giop);
    }

    return event;
  }

  async subscribe<T = unknown>(topicPattern: string, listener: OrbEventListener<T>): Promise<string> {
    const id = `sub-${++this.seq}-${Math.random().toString(36).slice(2, 8)}`;
    this.subscriptions.set(id, { pattern: topicPattern, listener: listener as OrbEventListener });

    const wireCh = this.wireChannel(topicPattern);
    if (!this.wireSubscribed.has(wireCh)) {
      this.wireSubscribed.add(wireCh);
      await this.transport.subscribe(wireCh, async (msg) => {
        const arg = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments[0] : null;
        if (arg && typeof arg === 'object') {
          const raw = arg as Record<string, unknown>;
          await this.ingest({
            eventId: String(raw.event_id ?? ''),
            topic: String(raw.topic ?? ''),
            sourceOrbId: String(raw.source_orb_id ?? ''),
            payload: raw.payload ?? null,
            headers: (raw.headers as Record<string, unknown>) ?? {},
            timestamp: Number(raw.timestamp ?? Math.floor(Date.now() / 1000)),
          });
        }
      });
    }

    return id;
  }

  unsubscribe(subscriptionId: string): void {
    this.subscriptions.delete(subscriptionId);
  }

  pull(topicPattern = '*', limit = 50): OrbEvent[] {
    return this.buffer.filter((e) => this.matches(topicPattern, e.topic)).slice(-limit);
  }

  async ingest(event: OrbEvent): Promise<void> {
    if (this.buffer.some((e) => e.eventId === event.eventId)) return;
    this.buffer.push(event);
    if (this.buffer.length > this.maxBufferSize) this.buffer.shift();
    for (const sub of this.subscriptions.values()) {
      if (this.matches(sub.pattern, event.topic)) {
        await sub.listener(event);
      }
    }
  }

  matches(pattern: string, topic: string): boolean {
    if (pattern === '*' || pattern === topic) return true;
    const escaped = pattern.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.');
    return new RegExp(`^${escaped}$`).test(topic);
  }
}
