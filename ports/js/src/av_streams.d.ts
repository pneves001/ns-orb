import type { Orb } from './orb.d.ts';
import type { Servant } from './poa.d.ts';

export type StreamStateType = 'CREATED' | 'BOUND' | 'STARTED' | 'PAUSED' | 'STOPPED' | 'DESTROYED';

export declare const StreamState: {
  readonly CREATED: 'CREATED';
  readonly BOUND: 'BOUND';
  readonly STARTED: 'STARTED';
  readonly PAUSED: 'PAUSED';
  readonly STOPPED: 'STOPPED';
  readonly DESTROYED: 'DESTROYED';
};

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
  params?: Record<string, string>;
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
  metadata?: Record<string, unknown>;
}

export interface StreamBindingInfo {
  stream_id: string;
  source_endpoint_ior: string;
  sink_endpoint_ior: string;
  source_vdev_ior: string;
  sink_vdev_ior: string;
  state: StreamStateType;
  qos: StreamQoSSpec;
}

export declare class VDev implements Servant {
  readonly interfaceId: string;
  readonly deviceName: string;
  constructor(deviceName: string, initialQoS: StreamQoSSpec, supportedCodecs?: string[]);
  setFormat(flowName: string, codec: string): boolean;
  getFormat(flowName: string): string;
  modifyQoS(qos: QoSSpec): boolean;
  getQoS(flowName: string): QoSSpec;
  dispatch(operation: string, args?: unknown[]): unknown;
}

export declare class StreamEndPoint implements Servant {
  readonly interfaceId: string;
  readonly orb: Orb;
  readonly streamId: string;
  readonly role: 'A' | 'B';
  readonly state: StreamStateType;
  qos: StreamQoSSpec;
  constructor(orb: Orb, streamId: string, role?: 'A' | 'B', qos?: StreamQoSSpec, maxFramesPerFlow?: number);
  flowChannel(flowName: string): string;
  connect(peerEndpointIor: string, qos: StreamQoSSpec): Promise<boolean>;
  disconnect(flowName?: string): void;
  changeQoS(qos: StreamQoSSpec): Promise<boolean>;
  start(): Promise<void>;
  pause(): void;
  resume(): void;
  stop(): void;
  destroy(): void;
  pushFrame(frame: MediaFrameData): Promise<void>;
  onFrame(listener: (frame: MediaFrameData) => void): void;
  pullFrames(flowName?: string, limit?: number): MediaFrameData[];
  ingestFrame(frame: MediaFrameData): void;
  dispatch(operation: string, args?: unknown[]): Promise<unknown>;
}

export declare class FlowConnection implements Servant {
  readonly interfaceId: string;
  readonly orb: Orb;
  readonly flowName: string;
  readonly state: StreamStateType;
  qos: QoSSpec;
  constructor(orb: Orb, flowName: string, qos?: QoSSpec);
  bindEndpoints(producerIor: string, consumerIor: string, qos: QoSSpec): boolean;
  startFlow(): void;
  stopFlow(): void;
  dropFlow(): Promise<void>;
  modifyQoS(qos: QoSSpec): boolean;
  dispatch(operation: string, args?: unknown[]): Promise<unknown>;
}

export declare class MMDevice implements Servant {
  readonly interfaceId: string;
  readonly orb: Orb;
  readonly deviceName: string;
  readonly direction: 'source' | 'sink';
  constructor(
    orb: Orb,
    deviceName: string,
    direction?: 'source' | 'sink',
    supportedQoS?: QoSSpec[],
    supportedCodecs?: string[],
  );
  endpoint(streamId: string): StreamEndPoint | null;
  vdev(streamId: string): VDev | null;
  createEndpoint(streamId: string, qos: StreamQoSSpec): string;
  createVDev(streamId: string, qos: StreamQoSSpec): string;
  supportedQoS(): QoSSpec[];
  dispatch(operation: string, args?: unknown[]): unknown;
}

export declare class StreamCtrl implements Servant {
  readonly interfaceId: string;
  readonly orb: Orb;
  constructor(orb: Orb);
  bindDevs(aDeviceIor: string, bDeviceIor: string, qos: StreamQoSSpec): Promise<StreamBindingInfo>;
  start(streamId: string): Promise<void>;
  pause(streamId: string): Promise<void>;
  resume(streamId: string): Promise<void>;
  stop(streamId: string): Promise<void>;
  destroy(streamId: string): Promise<void>;
  getState(streamId: string): StreamStateType;
  listStreams(): Record<string, StreamBindingInfo>;
  dispatch(operation: string, args?: unknown[]): Promise<unknown>;
}

export declare class AVStreamsManager {
  readonly orb: Orb;
  constructor(orb: Orb);
  createMMDevice(
    deviceName: string,
    direction?: 'source' | 'sink',
    supportedQoS?: QoSSpec[],
    supportedCodecs?: string[],
  ): MMDevice;
  deviceIor(deviceName: string): string;
  streamCtrl(): StreamCtrl;
}

export declare function attachBrowserMediaRecorder(
  endpoint: StreamEndPoint,
  mediaStream: MediaStream,
  options?: { flowName?: string; mediaType?: string; codec?: string; timesliceMs?: number; mimeType?: string },
): () => void;
