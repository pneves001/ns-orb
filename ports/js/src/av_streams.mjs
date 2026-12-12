import { GiopMessage, Ior, OrbSystemException, OrbUserException } from './wire.mjs';

export const StreamState = Object.freeze({
  CREATED: 'CREATED',
  BOUND: 'BOUND',
  STARTED: 'STARTED',
  PAUSED: 'PAUSED',
  STOPPED: 'STOPPED',
  DESTROYED: 'DESTROYED',
});

export class VDev {
  interfaceId = 'IDL:omg.org/AVStreams/VDev:1.0';
  #flows = new Map();

  constructor(deviceName, initialQoS, supportedCodecs = ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1']) {
    this.deviceName = deviceName;
    this.supportedCodecs = supportedCodecs.map((c) => c.toLowerCase());
    for (const q of initialQoS?.flows ?? []) {
      this.#flows.set(q.flow_name ?? q.flowName, q);
    }
  }

  setFormat(flowName, codec) {
    if (this.supportedCodecs.length > 0 && !this.supportedCodecs.includes(String(codec).toLowerCase())) {
      throw new OrbUserException(
        'IDL:omg.org/AVStreams/QoSNotSupported:1.0',
        `Codec [${codec}] is not supported by VDev [${this.deviceName}].`,
        { flow_name: flowName, reason: `Unsupported codec: ${codec}` },
      );
    }
    const cur = this.#flows.get(flowName) ?? { flow_name: flowName, media_type: 'audio' };
    this.#flows.set(flowName, { ...cur, flow_name: flowName, codec });
    return true;
  }

  getFormat(flowName) {
    return this.#flows.get(flowName)?.codec ?? 'opus';
  }

  modifyQoS(qos) {
    const codec = qos.codec ?? 'opus';
    if (this.supportedCodecs.length > 0 && !this.supportedCodecs.includes(String(codec).toLowerCase())) {
      throw new OrbUserException(
        'IDL:omg.org/AVStreams/QoSNotSupported:1.0',
        `QoS codec [${codec}] is not supported.`,
        { flow_name: qos.flow_name ?? qos.flowName, reason: `Unsupported codec: ${codec}` },
      );
    }
    this.#flows.set(qos.flow_name ?? qos.flowName ?? 'default', qos);
    return true;
  }

  getQoS(flowName) {
    return this.#flows.get(flowName) ?? { flow_name: flowName, media_type: 'audio', codec: 'opus' };
  }

  dispatch(operation, args = []) {
    switch (operation) {
      case 'setFormat':
        return this.setFormat(String(args[0] ?? 'default'), String(args[1] ?? 'opus'));
      case 'getFormat':
        return this.getFormat(String(args[0] ?? 'default'));
      case 'modifyQoS':
        return this.modifyQoS(args[0] ?? {});
      case 'getQoS':
        return this.getQoS(String(args[0] ?? 'default'));
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown VDev op: ${operation}`);
    }
  }
}

export class StreamEndPoint {
  #state = StreamState.CREATED;
  #peerEndpointIor = null;
  #buffers = new Map();
  #listeners = [];
  #subscribed = new Set();

  constructor(orb, streamId, role = 'A', qos = { stream_name: streamId, flows: [] }, maxFramesPerFlow = 250) {
    this.orb = orb;
    this.streamId = streamId;
    this.role = role;
    this.qos = qos;
    this.maxFramesPerFlow = maxFramesPerFlow;
    this.interfaceId = `IDL:omg.org/AVStreams/StreamEndPoint_${role}:1.0`;
  }

  get state() {
    return this.#state;
  }

  flowChannel(flowName) {
    return `orb.av.stream.${this.streamId}.${flowName}`;
  }

  async connect(peerEndpointIor, qos) {
    this.#peerEndpointIor = peerEndpointIor;
    this.qos = qos;
    this.#state = StreamState.BOUND;
    if (this.role === 'B') {
      for (const flow of qos.flows ?? []) {
        await this.#subscribeFlow(flow.flow_name ?? flow.flowName ?? 'audio');
      }
    }
    return true;
  }

  disconnect(flowName = '*') {
    if (flowName === '*') {
      this.#buffers.clear();
      this.#state = StreamState.STOPPED;
    } else {
      this.#buffers.delete(flowName);
    }
  }

  async changeQoS(qos) {
    this.qos = qos;
    if (this.role === 'B') {
      for (const flow of qos.flows ?? []) {
        await this.#subscribeFlow(flow.flow_name ?? flow.flowName ?? 'audio');
      }
    }
    return true;
  }

  async start() {
    if (this.role === 'B') {
      for (const flow of this.qos.flows ?? []) {
        await this.#subscribeFlow(flow.flow_name ?? flow.flowName ?? 'audio');
      }
    }
    this.#state = StreamState.STARTED;
  }

  pause() {
    this.#state = StreamState.PAUSED;
  }

  resume() {
    this.#state = StreamState.STARTED;
  }

  stop() {
    this.#state = StreamState.STOPPED;
  }

  destroy() {
    this.#buffers.clear();
    this.#listeners = [];
    this.#state = StreamState.DESTROYED;
  }

  async pushFrame(frame) {
    if (this.role === 'A') {
      const flowName = frame.flow_name ?? frame.flowName ?? 'audio';
      const channel = this.flowChannel(flowName);
      const giop = GiopMessage.request({
        requestId: `${this.streamId}-${flowName}-${frame.sequence ?? 0}`,
        sourceOrbId: this.orb.orbId,
        replyChannel: '',
        objectKey: `StreamEndPoint_${this.streamId}_B`,
        operation: 'pushFrame',
        arguments: [frame],
        oneway: true,
        serviceContexts: { av_stream_id: this.streamId, flow_name: flowName },
      });
      await this.orb.transport.publish(channel, giop);
      return;
    }
    this.ingestFrame(frame);
  }

  onFrame(listener) {
    this.#listeners.push(listener);
  }

  pullFrames(flowName = 'audio', limit = 50) {
    const list = this.#buffers.get(flowName) ?? [];
    return list.slice(-limit);
  }

  ingestFrame(frame) {
    if (this.#state === StreamState.PAUSED || this.#state === StreamState.DESTROYED) return;
    const flowName = frame.flow_name ?? frame.flowName ?? 'audio';
    const list = this.#buffers.get(flowName) ?? [];
    list.push(frame);
    if (list.length > this.maxFramesPerFlow) list.shift();
    this.#buffers.set(flowName, list);
    for (const l of this.#listeners) l(frame);
  }

  async dispatch(operation, args = []) {
    switch (operation) {
      case 'connect':
        return this.connect(String(args[0] ?? ''), args[1] ?? { stream_name: this.streamId, flows: [] });
      case 'disconnect':
        this.disconnect(String(args[0] ?? '*'));
        return null;
      case 'changeQoS':
        return this.changeQoS(args[0] ?? this.qos);
      case 'pushFrame':
        this.ingestFrame(args[0] ?? {});
        return true;
      case 'pullFrames':
        return this.pullFrames(String(args[0] ?? 'audio'), Number(args[1] ?? 50));
      case 'start':
        await this.start();
        return null;
      case 'pause':
        this.pause();
        return null;
      case 'resume':
        this.resume();
        return null;
      case 'stop':
        this.stop();
        return null;
      case 'destroy':
        this.destroy();
        return null;
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown StreamEndPoint op: ${operation}`);
    }
  }

  async #subscribeFlow(flowName) {
    const ch = this.flowChannel(flowName);
    if (this.#subscribed.has(ch)) return;
    this.#subscribed.add(ch);
    await this.orb.transport.subscribe(ch, (msg) => {
      const arg = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments[0] : null;
      if (arg && typeof arg === 'object') {
        this.ingestFrame(arg);
      }
    });
  }
}

export class FlowConnection {
  interfaceId = 'IDL:omg.org/AVStreams/FlowConnection:1.0';
  #producerIor = null;
  #consumerIor = null;
  #state = StreamState.CREATED;

  constructor(orb, flowName, qos = { flow_name: flowName, media_type: 'audio', codec: 'opus' }) {
    this.orb = orb;
    this.flowName = flowName;
    this.qos = qos;
  }

  get state() {
    return this.#state;
  }

  bindEndpoints(producerIor, consumerIor, qos) {
    this.#producerIor = producerIor;
    this.#consumerIor = consumerIor;
    this.qos = qos;
    this.#state = StreamState.BOUND;
    return true;
  }

  startFlow() {
    this.#state = StreamState.STARTED;
  }

  stopFlow() {
    this.#state = StreamState.STOPPED;
  }

  async dropFlow() {
    if (this.#producerIor) {
      await this.orb.stringToObject(this.#producerIor).invoke('disconnect', [this.flowName], true);
    }
    if (this.#consumerIor) {
      await this.orb.stringToObject(this.#consumerIor).invoke('disconnect', [this.flowName], true);
    }
    this.#state = StreamState.DESTROYED;
  }

  modifyQoS(qos) {
    this.qos = qos;
    return true;
  }

  async dispatch(operation, args = []) {
    switch (operation) {
      case 'bindEndpoints':
        return this.bindEndpoints(String(args[0] ?? ''), String(args[1] ?? ''), args[2] ?? this.qos);
      case 'startFlow':
        this.startFlow();
        return null;
      case 'stopFlow':
        this.stopFlow();
        return null;
      case 'dropFlow':
        await this.dropFlow();
        return null;
      case 'modifyQoS':
        return this.modifyQoS(args[0] ?? this.qos);
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown FlowConnection op: ${operation}`);
    }
  }
}

export class MMDevice {
  interfaceId = 'IDL:omg.org/AVStreams/MMDevice:1.0';
  #endpoints = new Map();
  #vdevs = new Map();

  constructor(
    orb,
    deviceName,
    direction = 'source',
    supportedQoS = [],
    supportedCodecs = ['opus', 'aac', 'pcm', 'vp8', 'vp9', 'h264', 'av1'],
  ) {
    this.orb = orb;
    this.deviceName = deviceName;
    this.direction = direction;
    this._supportedQoS = supportedQoS;
    this.supportedCodecs = supportedCodecs;
  }

  endpoint(streamId) {
    return this.#endpoints.get(streamId) ?? null;
  }

  vdev(streamId) {
    return this.#vdevs.get(streamId) ?? null;
  }

  createEndpoint(streamId, qos) {
    const role = this.direction === 'sink' ? 'B' : 'A';
    const ep = new StreamEndPoint(this.orb, streamId, role, qos);
    const ior = this.orb.activateServant(`AV_EndPoint_${this.deviceName}_${streamId}_${role}`, ep);
    this.#endpoints.set(streamId, ep);
    return ior.encode();
  }

  createVDev(streamId, qos) {
    const vd = new VDev(this.deviceName, qos, this.supportedCodecs);
    const ior = this.orb.activateServant(`AV_VDev_${this.deviceName}_${streamId}`, vd);
    this.#vdevs.set(streamId, vd);
    return ior.encode();
  }

  supportedQoS() {
    if (this._supportedQoS.length > 0) return this._supportedQoS;
    return [
      { flow_name: 'audio', media_type: 'audio', codec: 'opus', bitrate_kbps: 128, sample_rate: 48000, channels: 2 },
      { flow_name: 'video', media_type: 'video', codec: 'vp8', bitrate_kbps: 1500, width: 1280, height: 720, fps: 30 },
    ];
  }

  dispatch(operation, args = []) {
    switch (operation) {
      case '_get_deviceName':
      case 'deviceName':
        return this.deviceName;
      case '_get_direction':
      case 'direction':
        return this.direction;
      case 'supportedQoS':
        return this.supportedQoS();
      case 'createEndpoint':
      case 'create_A':
      case 'create_B':
        return this.createEndpoint(String(args[0] ?? ''), args[1] ?? { stream_name: 'av-stream', flows: [] });
      case 'createVDev':
        return this.createVDev(String(args[0] ?? ''), args[1] ?? { stream_name: 'av-stream', flows: [] });
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown MMDevice op: ${operation}`);
    }
  }
}

export class StreamCtrl {
  interfaceId = 'IDL:omg.org/AVStreams/BasicStreamCtrl:1.0';
  #streams = new Map();
  #seq = 0;

  constructor(orb) {
    this.orb = orb;
  }

  async bindDevs(aDeviceIor, bDeviceIor, qos) {
    const streamId = `${this.orb.orbId}-av-${++this.#seq}-${Math.random().toString(36).slice(2, 8)}`;
    const aDev = this.orb.stringToObject(aDeviceIor);
    const bDev = this.orb.stringToObject(bDeviceIor);

    const aVdevIor = String(await aDev.invoke('createVDev', [streamId, qos]));
    const bVdevIor = String(await bDev.invoke('createVDev', [streamId, qos]));

    const aVdev = this.orb.stringToObject(aVdevIor);
    const bVdev = this.orb.stringToObject(bVdevIor);
    for (const flow of qos.flows ?? []) {
      const fn = flow.flow_name ?? flow.flowName ?? 'audio';
      const codec = flow.codec ?? 'opus';
      await aVdev.invoke('setFormat', [fn, codec]);
      await bVdev.invoke('setFormat', [fn, codec]);
    }

    const aEpIor = String(await aDev.invoke('createEndpoint', [streamId, qos]));
    const bEpIor = String(await bDev.invoke('createEndpoint', [streamId, qos]));
    await this.orb.stringToObject(aEpIor).invoke('connect', [bEpIor, qos]);
    await this.orb.stringToObject(bEpIor).invoke('connect', [aEpIor, qos]);

    const flows = new Map();
    for (const flow of qos.flows ?? []) {
      const fn = flow.flow_name ?? flow.flowName ?? 'audio';
      const fc = new FlowConnection(this.orb, fn, flow);
      fc.bindEndpoints(aEpIor, bEpIor, flow);
      this.orb.activateServant(`AV_Flow_${streamId}_${fn}`, fc);
      flows.set(fn, fc);
    }

    const record = {
      stream_id: streamId,
      source_endpoint_ior: aEpIor,
      sink_endpoint_ior: bEpIor,
      source_vdev_ior: aVdevIor,
      sink_vdev_ior: bVdevIor,
      state: StreamState.BOUND,
      qos,
      flows,
    };
    this.#streams.set(streamId, record);

    return this.#format(record);
  }

  async start(streamId) {
    const s = this.#require(streamId);
    await this.orb.stringToObject(s.sink_endpoint_ior).invoke('start');
    await this.orb.stringToObject(s.source_endpoint_ior).invoke('start');
    for (const fc of s.flows.values()) fc.startFlow();
    s.state = StreamState.STARTED;
  }

  async pause(streamId) {
    const s = this.#require(streamId);
    await this.orb.stringToObject(s.source_endpoint_ior).invoke('pause');
    await this.orb.stringToObject(s.sink_endpoint_ior).invoke('pause');
    s.state = StreamState.PAUSED;
  }

  async resume(streamId) {
    const s = this.#require(streamId);
    await this.orb.stringToObject(s.sink_endpoint_ior).invoke('resume');
    await this.orb.stringToObject(s.source_endpoint_ior).invoke('resume');
    s.state = StreamState.STARTED;
  }

  async stop(streamId) {
    const s = this.#require(streamId);
    await this.orb.stringToObject(s.source_endpoint_ior).invoke('stop');
    await this.orb.stringToObject(s.sink_endpoint_ior).invoke('stop');
    for (const fc of s.flows.values()) fc.stopFlow();
    s.state = StreamState.STOPPED;
  }

  async destroy(streamId) {
    const s = this.#require(streamId);
    for (const [flowName, fc] of s.flows.entries()) {
      await fc.dropFlow();
      this.orb.poa.deactivateObject(`AV_Flow_${streamId}_${flowName}`);
    }
    await this.orb.stringToObject(s.source_endpoint_ior).invoke('destroy');
    await this.orb.stringToObject(s.sink_endpoint_ior).invoke('destroy');
    this.orb.poa.deactivateObject(Ior.parse(s.source_endpoint_ior).objectKey);
    this.orb.poa.deactivateObject(Ior.parse(s.sink_endpoint_ior).objectKey);
    this.orb.poa.deactivateObject(Ior.parse(s.source_vdev_ior).objectKey);
    this.orb.poa.deactivateObject(Ior.parse(s.sink_vdev_ior).objectKey);
    s.state = StreamState.DESTROYED;
  }

  getState(streamId) {
    return this.#require(streamId).state;
  }

  listStreams() {
    const out = {};
    for (const [id, rec] of this.#streams.entries()) out[id] = this.#format(rec);
    return out;
  }

  async dispatch(operation, args = []) {
    switch (operation) {
      case 'bindDevs':
      case 'bind_devs':
        return this.bindDevs(String(args[0] ?? ''), String(args[1] ?? ''), args[2] ?? { stream_name: 'av', flows: [] });
      case 'start':
        await this.start(String(args[0] ?? ''));
        return null;
      case 'pause':
        await this.pause(String(args[0] ?? ''));
        return null;
      case 'resume':
        await this.resume(String(args[0] ?? ''));
        return null;
      case 'stop':
        await this.stop(String(args[0] ?? ''));
        return null;
      case 'destroy':
        await this.destroy(String(args[0] ?? ''));
        return null;
      case 'getState':
        return this.getState(String(args[0] ?? ''));
      case 'listStreams':
        return this.listStreams();
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown StreamCtrl op: ${operation}`);
    }
  }

  #require(streamId) {
    const rec = this.#streams.get(streamId);
    if (!rec) {
      throw new OrbUserException('IDL:omg.org/AVStreams/StreamError:1.0', `Unknown stream [${streamId}].`, {
        code: 404,
        reason: `Unknown stream: ${streamId}`,
      });
    }
    return rec;
  }

  #format(rec) {
    return {
      stream_id: rec.stream_id,
      source_endpoint_ior: rec.source_endpoint_ior,
      sink_endpoint_ior: rec.sink_endpoint_ior,
      source_vdev_ior: rec.source_vdev_ior,
      sink_vdev_ior: rec.sink_vdev_ior,
      state: rec.state,
      qos: rec.qos,
    };
  }
}

export class AVStreamsManager {
  #devices = new Map();
  #streamCtrl = null;

  constructor(orb) {
    this.orb = orb;
  }

  createMMDevice(deviceName, direction = 'source', supportedQoS = [], supportedCodecs) {
    const dev = new MMDevice(this.orb, deviceName, direction, supportedQoS, supportedCodecs);
    this.orb.activateServant(`AV_MMDevice_${deviceName}`, dev);
    this.#devices.set(deviceName, dev);
    return dev;
  }

  deviceIor(deviceName) {
    return this.orb.objectToString(`AV_MMDevice_${deviceName}`);
  }

  streamCtrl() {
    if (!this.#streamCtrl) {
      this.#streamCtrl = new StreamCtrl(this.orb);
      this.orb.activateServant('AV_StreamCtrl', this.#streamCtrl);
    }
    return this.#streamCtrl;
  }
}

/**
 * Helper for Browser JS/TS/Vue/Inertia apps to stream a WebRTC/getUserMedia MediaStream
 * via MediaRecorder chunks directly into an AVStreams StreamEndPoint over Reverb WebSockets.
 */
export function attachBrowserMediaRecorder(endpoint, mediaStream, options = {}) {
  if (typeof MediaRecorder === 'undefined') {
    throw new OrbSystemException('IDL:omg.org/CORBA/INTERNAL:1.0', 'MediaRecorder API is unavailable in this runtime.');
  }
  const flowName = options.flowName ?? 'av';
  const mediaType = options.mediaType ?? 'av';
  const codec = options.codec ?? 'vp8';
  const timesliceMs = options.timesliceMs ?? 200;
  let seq = 0;

  const recorder = new MediaRecorder(mediaStream, options.mimeType ? { mimeType: options.mimeType } : undefined);
  recorder.ondataavailable = async (event) => {
    if (!event.data || event.data.size === 0) return;
    const buf = new Uint8Array(await event.data.arrayBuffer());
    let bin = '';
    for (const b of buf) bin += String.fromCharCode(b);
    await endpoint.pushFrame({
      stream_id: endpoint.streamId,
      flow_name: flowName,
      media_type: mediaType,
      sequence: ++seq,
      timestamp_ms: Date.now(),
      codec,
      keyframe: seq === 1,
      data_base64: btoa(bin),
      metadata: { mime_type: event.data.type },
    });
  };
  recorder.start(timesliceMs);
  return () => recorder.stop();
}
