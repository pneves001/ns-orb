import { GiopMessage } from './wire.mjs';

export class OrbEvent {
  constructor({ eventId, topic, sourceOrbId, payload = null, headers = {}, timestamp = Math.floor(Date.now() / 1000) }) {
    this.eventId = eventId;
    this.topic = topic;
    this.sourceOrbId = sourceOrbId;
    this.payload = payload;
    this.headers = headers;
    this.timestamp = timestamp;
  }

  toWire() {
    return {
      event_id: this.eventId,
      topic: this.topic,
      source_orb_id: this.sourceOrbId,
      payload: this.payload,
      headers: this.headers,
      timestamp: this.timestamp,
    };
  }

  static fromWire(data = {}) {
    return new OrbEvent({
      eventId: String(data.event_id ?? ''),
      topic: String(data.topic ?? ''),
      sourceOrbId: String(data.source_orb_id ?? ''),
      payload: data.payload ?? null,
      headers: data.headers && typeof data.headers === 'object' ? data.headers : {},
      timestamp: Number(data.timestamp ?? Math.floor(Date.now() / 1000)),
    });
  }
}

export class EventChannel {
  #subscriptions = new Map();
  #wireSubscribed = new Set();
  #buffer = [];
  #seq = 0;

  constructor(orbId, transport, channelPrefix = 'orb.event', maxBufferSize = 200) {
    this.orbId = orbId;
    this.transport = transport;
    this.channelPrefix = channelPrefix;
    this.maxBufferSize = maxBufferSize;
  }

  wireChannel(topic) {
    return topic.includes('*') ? `${this.channelPrefix}.*` : `${this.channelPrefix}.${topic}`;
  }

  async publish(topic, payload = null, headers = {}) {
    const event = new OrbEvent({
      eventId: `${this.orbId}-evt-${++this.#seq}-${Math.random().toString(36).slice(2, 10)}`,
      topic,
      sourceOrbId: this.orbId,
      payload,
      headers,
    });

    const giop = GiopMessage.request({
      requestId: event.eventId,
      sourceOrbId: this.orbId,
      replyChannel: '',
      objectKey: 'EventChannel',
      operation: 'push',
      arguments: [event.toWire()],
      oneway: true,
      serviceContexts: { event_topic: topic },
    });

    const exact = `${this.channelPrefix}.${topic}`;
    const firehose = `${this.channelPrefix}.*`;
    await this.transport.publish(exact, giop);
    if (firehose !== exact) {
      await this.transport.publish(firehose, giop);
    }

    return event;
  }

  async subscribe(topicPattern, listener) {
    const id = `sub-${++this.#seq}-${Math.random().toString(36).slice(2, 8)}`;
    this.#subscriptions.set(id, { pattern: topicPattern, listener });

    const wireCh = this.wireChannel(topicPattern);
    if (!this.#wireSubscribed.has(wireCh)) {
      this.#wireSubscribed.add(wireCh);
      await this.transport.subscribe(wireCh, async (msg) => {
        const arg = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments[0] : null;
        if (arg && typeof arg === 'object') {
          await this.ingest(OrbEvent.fromWire(arg));
        }
      });
    }

    return id;
  }

  unsubscribe(subscriptionId) {
    this.#subscriptions.delete(subscriptionId);
  }

  pull(topicPattern = '*', limit = 50) {
    return this.#buffer
      .filter((e) => this.matches(topicPattern, e.topic))
      .slice(-limit);
  }

  async ingest(event) {
    if (this.#buffer.some((e) => e.eventId === event.eventId)) return;
    this.#buffer.push(event);
    if (this.#buffer.length > this.maxBufferSize) {
      this.#buffer.shift();
    }
    for (const sub of this.#subscriptions.values()) {
      if (this.matches(sub.pattern, event.topic)) {
        await sub.listener(event);
      }
    }
  }

  matches(pattern, topic) {
    if (pattern === '*' || pattern === topic) return true;
    const escaped = pattern.replace(/[.+^${}()|[\]\\]/g, '\\$&').replace(/\*/g, '.*').replace(/\?/g, '.');
    return new RegExp(`^${escaped}$`).test(topic);
  }
}
