import type { Orb } from './orb.ts';
import type { Servant } from './orb.ts';
import type { GiopMessage } from './wire.ts';

export type StreamState = 'CREATED' | 'BOUND' | 'STARTED' | 'PAUSED' | 'STOPPED' | 'DESTROYED';

export interface QoSSpec {
  flow_name: string;
  media_type: 'audio' | 'video' | 'av' | 'data';
  codec: string;
  bitrate_kbps?: number;
  sample_rate?: number;
  channels?: number;
  width?: number;
  height?: number;
  fps?: number;
}

export interface StreamQoSSpec {
  stream_name: string;
  flows: QoSSpec[];
}

export interface MediaFrameData {
  stream_id: string;
  flow_name: string;
  media_type: string;
  sequence: number;
  timestamp_ms: number;
  codec: string;
  keyframe?: boolean;
  data_base64: string;
}

export class StreamEndPoint implements Servant {
  readonly interfaceId: string;
  readonly orb: Orb;
  readonly streamId: string;
  readonly role: 'A' | 'B';
  qos: StreamQoSSpec;
  state: StreamState = 'CREATED';
  private buffers = new Map<string, MediaFrameData[]>();
  private listeners: Array<(f: MediaFrameData) => void> = [];
  private subscribed = new Set<string>();

  constructor(orb: Orb, streamId: string, role: 'A' | 'B' = 'A', qos: StreamQoSSpec = { stream_name: streamId, flows: [] }) {
    this.orb = orb;
    this.streamId = streamId;
    this.role = role;
    this.qos = qos;
    this.interfaceId = `IDL:omg.org/AVStreams/StreamEndPoint_${role}:1.0`;
  }

  flowChannel(flowName: string): string {
    return `orb.av.stream.${this.streamId}.${flowName}`;
  }

  onFrame(listener: (frame: MediaFrameData) => void): void {
    this.listeners.push(listener);
  }

  async pushFrame(frame: MediaFrameData): Promise<void> {
    if (this.role === 'A') {
      const giop: GiopMessage = {
        protocol: 'NS-GIOP/1.0',
        type: 'Request',
        request_id: `${this.streamId}-${frame.flow_name}-${frame.sequence}`,
        source_orb_id: this.orb.orbId,
        object_key: `StreamEndPoint_${this.streamId}_B`,
        operation: 'pushFrame',
        oneway: true,
        payload: { arguments: [frame] },
      };
      await this.orb.transport.publish(this.flowChannel(frame.flow_name), giop);
      return;
    }
    this.ingestFrame(frame);
  }

  pullFrames(flowName = 'audio', limit = 50): MediaFrameData[] {
    return (this.buffers.get(flowName) ?? []).slice(-limit);
  }

  ingestFrame(frame: MediaFrameData): void {
    if (this.state === 'PAUSED' || this.state === 'DESTROYED') return;
    const list = this.buffers.get(frame.flow_name) ?? [];
    list.push(frame);
    if (list.length > 250) list.shift();
    this.buffers.set(frame.flow_name, list);
    for (const l of this.listeners) l(frame);
  }

  async dispatch(operation: string, args: unknown[] = []): Promise<unknown> {
    if (operation === 'connect') {
      this.qos = (args[1] as StreamQoSSpec) ?? this.qos;
      if (this.role === 'B') {
        for (const flow of this.qos.flows) {
          const ch = this.flowChannel(flow.flow_name);
          if (!this.subscribed.has(ch)) {
            this.subscribed.add(ch);
            await this.orb.transport.subscribe(ch, (msg) => {
              const arg = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments[0] : null;
              if (arg && typeof arg === 'object') this.ingestFrame(arg as MediaFrameData);
            });
          }
        }
      }
      this.state = 'BOUND';
      return true;
    }
    if (operation === 'start' || operation === 'resume') {
      this.state = 'STARTED';
      return null;
    }
    if (operation === 'pause') {
      this.state = 'PAUSED';
      return null;
    }
    if (operation === 'stop') {
      this.state = 'STOPPED';
      return null;
    }
    if (operation === 'pushFrame') {
      this.ingestFrame(args[0] as MediaFrameData);
      return true;
    }
    if (operation === 'pullFrames') {
      return this.pullFrames(String(args[0] ?? 'audio'), Number(args[1] ?? 50));
    }
    return null;
  }
}

export class MMDevice implements Servant {
  readonly interfaceId = 'IDL:omg.org/AVStreams/MMDevice:1.0';
  readonly orb: Orb;
  readonly deviceName: string;
  readonly direction: 'source' | 'sink';
  private endpoints = new Map<string, StreamEndPoint>();

  constructor(orb: Orb, deviceName: string, direction: 'source' | 'sink' = 'source') {
    this.orb = orb;
    this.deviceName = deviceName;
    this.direction = direction;
  }

  endpoint(streamId: string): StreamEndPoint | null {
    return this.endpoints.get(streamId) ?? null;
  }

  dispatch(operation: string, args: unknown[] = []): unknown {
    const streamId = String(args[0] ?? '');
    const qos = (args[1] as StreamQoSSpec) ?? { stream_name: streamId, flows: [] };
    if (operation === 'createVDev') {
      const ior = this.orb.activateServant(`AV_VDev_${this.deviceName}_${streamId}`, {
        interfaceId: 'IDL:omg.org/AVStreams/VDev:1.0',
        dispatch: () => true,
      });
      return ior.encode();
    }
    if (operation === 'createEndpoint' || operation === 'create_A' || operation === 'create_B') {
      const role = this.direction === 'sink' ? 'B' : 'A';
      const ep = new StreamEndPoint(this.orb, streamId, role, qos);
      this.endpoints.set(streamId, ep);
      return this.orb.activateServant(`AV_EndPoint_${this.deviceName}_${streamId}_${role}`, ep).encode();
    }
    return null;
  }
}

export class AVStreamsManager {
  readonly orb: Orb;

  constructor(orb: Orb) {
    this.orb = orb;
  }

  createMMDevice(deviceName: string, direction: 'source' | 'sink' = 'source'): MMDevice {
    const dev = new MMDevice(this.orb, deviceName, direction);
    this.orb.activateServant(`AV_MMDevice_${deviceName}`, dev);
    return dev;
  }

  deviceIor(deviceName: string): string {
    return this.orb.activateServant(`AV_MMDevice_${deviceName}`, new MMDevice(this.orb, deviceName)).encode();
  }
}
