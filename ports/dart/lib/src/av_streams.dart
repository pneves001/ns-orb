import 'dart:async';
import 'dart:convert';
import 'giop.dart';
import 'orb.dart';
import 'poa.dart';

enum StreamState {
  created('CREATED'),
  bound('BOUND'),
  started('STARTED'),
  paused('PAUSED'),
  stopped('STOPPED'),
  destroyed('DESTROYED');

  final String wireValue;
  const StreamState(this.wireValue);
}

final class QoS {
  final String flowName;
  final String mediaType;
  final String codec;
  final int bitrateKbps;
  final int sampleRate;
  final int channels;
  final int width;
  final int height;
  final int fps;
  final Map<String, String> params;

  const QoS({
    required this.flowName,
    this.mediaType = 'audio',
    this.codec = 'opus',
    this.bitrateKbps = 128,
    this.sampleRate = 48000,
    this.channels = 2,
    this.width = 0,
    this.height = 0,
    this.fps = 0,
    this.params = const {},
  });

  Map<String, dynamic> toJson() => {
        'flow_name': flowName,
        'media_type': mediaType,
        'codec': codec,
        'bitrate_kbps': bitrateKbps,
        'sample_rate': sampleRate,
        'channels': channels,
        'width': width,
        'height': height,
        'fps': fps,
        'params': params,
      };

  factory QoS.fromJson(Map<String, dynamic> json) => QoS(
        flowName: (json['flow_name'] as String?) ?? 'audio',
        mediaType: (json['media_type'] as String?) ?? 'audio',
        codec: (json['codec'] as String?) ?? 'opus',
        bitrateKbps: (json['bitrate_kbps'] as num?)?.toInt() ?? 128,
        sampleRate: (json['sample_rate'] as num?)?.toInt() ?? 48000,
        channels: (json['channels'] as num?)?.toInt() ?? 2,
        width: (json['width'] as num?)?.toInt() ?? 0,
        height: (json['height'] as num?)?.toInt() ?? 0,
        fps: (json['fps'] as num?)?.toInt() ?? 0,
      );
}

final class StreamQoS {
  final String streamName;
  final List<QoS> flows;

  const StreamQoS({required this.streamName, this.flows = const []});

  Map<String, dynamic> toJson() => {
        'stream_name': streamName,
        'flows': flows.map((f) => f.toJson()).toList(),
      };

  factory StreamQoS.fromJson(Map<String, dynamic> json) => StreamQoS(
        streamName: (json['stream_name'] as String?) ?? 'av-stream',
        flows: ((json['flows'] as List?) ?? const [])
            .map((e) => QoS.fromJson((e as Map).cast<String, dynamic>()))
            .toList(),
      );
}

final class MediaFrame {
  final String streamId;
  final String flowName;
  final String mediaType;
  final int sequence;
  final int timestampMs;
  final String codec;
  final bool keyframe;
  final String dataBase64;
  final Map<String, dynamic> metadata;

  const MediaFrame({
    required this.streamId,
    required this.flowName,
    required this.mediaType,
    required this.sequence,
    required this.timestampMs,
    required this.codec,
    required this.dataBase64,
    this.keyframe = false,
    this.metadata = const {},
  });

  factory MediaFrame.fromBytes({
    required String streamId,
    required String flowName,
    required String mediaType,
    required int sequence,
    required String codec,
    required List<int> bytes,
    bool keyframe = false,
  }) =>
      MediaFrame(
        streamId: streamId,
        flowName: flowName,
        mediaType: mediaType,
        sequence: sequence,
        timestampMs: DateTime.now().millisecondsSinceEpoch,
        codec: codec,
        keyframe: keyframe,
        dataBase64: base64Encode(bytes),
      );

  List<int> toBytes() => base64Decode(dataBase64);

  Map<String, dynamic> toJson() => {
        'stream_id': streamId,
        'flow_name': flowName,
        'media_type': mediaType,
        'sequence': sequence,
        'timestamp_ms': timestampMs,
        'codec': codec,
        'keyframe': keyframe,
        'data_base64': dataBase64,
        'metadata': metadata,
      };

  factory MediaFrame.fromJson(Map<String, dynamic> json) => MediaFrame(
        streamId: (json['stream_id'] as String?) ?? '',
        flowName: (json['flow_name'] as String?) ?? '',
        mediaType: (json['media_type'] as String?) ?? 'audio',
        sequence: (json['sequence'] as num?)?.toInt() ?? 0,
        timestampMs: (json['timestamp_ms'] as num?)?.toInt() ?? 0,
        codec: (json['codec'] as String?) ?? '',
        keyframe: (json['keyframe'] as bool?) ?? false,
        dataBase64: (json['data_base64'] as String?) ?? '',
        metadata:
            (json['metadata'] as Map?)?.cast<String, dynamic>() ?? const {},
      );
}

final class VDev implements Servant {
  final String deviceName;
  final Map<String, QoS> _flows = {};

  VDev(this.deviceName, StreamQoS initialQoS) {
    for (final q in initialQoS.flows) {
      _flows[q.flowName] = q;
    }
  }

  @override
  String get interfaceId => 'IDL:omg.org/AVStreams/VDev:1.0';

  bool setFormat(String flowName, String codec) {
    final cur = _flows[flowName] ?? QoS(flowName: flowName);
    _flows[flowName] = QoS(
      flowName: cur.flowName,
      mediaType: cur.mediaType,
      codec: codec,
      bitrateKbps: cur.bitrateKbps,
      sampleRate: cur.sampleRate,
      channels: cur.channels,
      width: cur.width,
      height: cur.height,
      fps: cur.fps,
    );
    return true;
  }

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'setFormat':
        return setFormat(args[0] as String, args[1] as String);
      case 'getFormat':
        return (_flows[args[0] as String]?.codec) ?? 'opus';
      case 'modifyQoS':
        final q = QoS.fromJson((args[0] as Map).cast<String, dynamic>());
        _flows[q.flowName] = q;
        return true;
      case 'getQoS':
        return (_flows[args[0] as String] ?? QoS(flowName: args[0] as String)).toJson();
      default:
        return null;
    }
  }
}

final class StreamEndPoint implements Servant {
  final Orb orb;
  final String streamId;
  final String role;
  StreamQoS qos;
  StreamState _state = StreamState.created;
  final Map<String, List<MediaFrame>> _buffers = {};
  final List<void Function(MediaFrame)> _listeners = [];
  final Set<String> _subscribed = {};

  StreamEndPoint({
    required this.orb,
    required this.streamId,
    this.role = 'A',
    StreamQoS? qos,
  }) : qos = qos ?? StreamQoS(streamName: streamId);

  @override
  String get interfaceId => 'IDL:omg.org/AVStreams/StreamEndPoint_$role:1.0';

  StreamState get state => _state;
  String flowChannel(String flowName) => 'orb.av.stream.$streamId.$flowName';

  Future<bool> connect(String peerEndpointIor, StreamQoS newQoS) async {
    qos = newQoS;
    _state = StreamState.bound;
    if (role == 'B') {
      for (final f in qos.flows) {
        await _subscribeFlow(f.flowName);
      }
    }
    return true;
  }

  Future<void> start() async {
    if (role == 'B') {
      for (final f in qos.flows) {
        await _subscribeFlow(f.flowName);
      }
    }
    _state = StreamState.started;
  }

  void pause() => _state = StreamState.paused;
  void resume() => _state = StreamState.started;
  void stop() => _state = StreamState.stopped;

  void onFrame(void Function(MediaFrame) listener) => _listeners.add(listener);

  Future<void> pushFrame(MediaFrame frame) async {
    if (role == 'A') {
      final giop = GiopMessage.request(
        requestId: '$streamId-${frame.flowName}-${frame.sequence}',
        sourceOrbId: orb.orbId,
        replyChannel: '',
        objectKey: 'StreamEndPoint_${streamId}_B',
        operation: 'pushFrame',
        arguments: [frame.toJson()],
        oneway: true,
      );
      await orb.transport.publish(flowChannel(frame.flowName), giop);
      return;
    }
    ingestFrame(frame);
  }

  List<MediaFrame> pullFrames(String flowName, [int limit = 50]) {
    final list = _buffers[flowName] ?? const [];
    return list.length <= limit ? list : list.sublist(list.length - limit);
  }

  void ingestFrame(MediaFrame frame) {
    if (_state == StreamState.paused || _state == StreamState.destroyed) return;
    final list = _buffers.putIfAbsent(frame.flowName, () => []);
    list.add(frame);
    if (list.length > 250) list.removeAt(0);
    for (final l in _listeners) {
      l(frame);
    }
  }

  Future<void> _subscribeFlow(String flowName) async {
    final ch = flowChannel(flowName);
    if (!_subscribed.add(ch)) return;
    await orb.transport.subscribe(ch, (msg) {
      final args = msg.payload['arguments'];
      if (args is List && args.isNotEmpty && args.first is Map) {
        ingestFrame(MediaFrame.fromJson((args.first as Map).cast<String, dynamic>()));
      }
    });
  }

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'connect':
        return connect(
          args[0] as String,
          StreamQoS.fromJson((args[1] as Map).cast<String, dynamic>()),
        );
      case 'start':
        await start();
        return null;
      case 'pause':
        pause();
        return null;
      case 'resume':
        resume();
        return null;
      case 'stop':
        stop();
        return null;
      case 'pushFrame':
        ingestFrame(MediaFrame.fromJson((args[0] as Map).cast<String, dynamic>()));
        return true;
      case 'pullFrames':
        return pullFrames(args[0] as String, args.length > 1 ? (args[1] as num).toInt() : 50)
            .map((f) => f.toJson())
            .toList();
      default:
        return null;
    }
  }
}

final class MMDevice implements Servant {
  final Orb orb;
  final String deviceName;
  final String direction;
  final Map<String, StreamEndPoint> _endpoints = {};
  final Map<String, VDev> _vdevs = {};

  MMDevice(this.orb, this.deviceName, [this.direction = 'source']);

  @override
  String get interfaceId => 'IDL:omg.org/AVStreams/MMDevice:1.0';

  StreamEndPoint? endpoint(String streamId) => _endpoints[streamId];
  VDev? vdev(String streamId) => _vdevs[streamId];

  String createEndpoint(String streamId, StreamQoS qos) {
    final role = direction == 'sink' ? 'B' : 'A';
    final ep = StreamEndPoint(orb: orb, streamId: streamId, role: role, qos: qos);
    final ior = orb.activateServant('AV_EndPoint_${deviceName}_${streamId}_$role', ep);
    _endpoints[streamId] = ep;
    return ior.encode();
  }

  String createVDev(String streamId, StreamQoS qos) {
    final vd = VDev(deviceName, qos);
    final ior = orb.activateServant('AV_VDev_${deviceName}_$streamId', vd);
    _vdevs[streamId] = vd;
    return ior.encode();
  }

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'createEndpoint':
      case 'create_A':
      case 'create_B':
        return createEndpoint(
          args[0] as String,
          StreamQoS.fromJson((args[1] as Map).cast<String, dynamic>()),
        );
      case 'createVDev':
        return createVDev(
          args[0] as String,
          StreamQoS.fromJson((args[1] as Map).cast<String, dynamic>()),
        );
      default:
        return null;
    }
  }
}

final class StreamCtrl implements Servant {
  final Orb orb;
  final Map<String, Map<String, dynamic>> _streams = {};
  int _seq = 0;

  StreamCtrl(this.orb);

  @override
  String get interfaceId => 'IDL:omg.org/AVStreams/BasicStreamCtrl:1.0';

  Future<Map<String, dynamic>> bindDevs(
    String aDeviceIor,
    String bDeviceIor,
    StreamQoS qos,
  ) async {
    final streamId = '${orb.orbId}-av-${++_seq}';
    final aDev = orb.stringToObject(aDeviceIor);
    final bDev = orb.stringToObject(bDeviceIor);

    final aVdevIor = (await aDev.invoke('createVDev', [streamId, qos.toJson()])) as String;
    final bVdevIor = (await bDev.invoke('createVDev', [streamId, qos.toJson()])) as String;
    final aVdev = orb.stringToObject(aVdevIor);
    final bVdev = orb.stringToObject(bVdevIor);

    for (final flow in qos.flows) {
      await aVdev.invoke('setFormat', [flow.flowName, flow.codec]);
      await bVdev.invoke('setFormat', [flow.flowName, flow.codec]);
    }

    final aEpIor = (await aDev.invoke('createEndpoint', [streamId, qos.toJson()])) as String;
    final bEpIor = (await bDev.invoke('createEndpoint', [streamId, qos.toJson()])) as String;
    await orb.stringToObject(aEpIor).invoke('connect', [bEpIor, qos.toJson()]);
    await orb.stringToObject(bEpIor).invoke('connect', [aEpIor, qos.toJson()]);

    final rec = {
      'stream_id': streamId,
      'source_endpoint_ior': aEpIor,
      'sink_endpoint_ior': bEpIor,
      'source_vdev_ior': aVdevIor,
      'sink_vdev_ior': bVdevIor,
      'state': StreamState.bound.wireValue,
      'qos': qos.toJson(),
    };
    _streams[streamId] = rec;
    return rec;
  }

  Future<void> start(String streamId) async {
    final s = _streams[streamId]!;
    await orb.stringToObject(s['sink_endpoint_ior'] as String).invoke('start');
    await orb.stringToObject(s['source_endpoint_ior'] as String).invoke('start');
    s['state'] = StreamState.started.wireValue;
  }

  Future<void> stop(String streamId) async {
    final s = _streams[streamId]!;
    await orb.stringToObject(s['source_endpoint_ior'] as String).invoke('stop');
    await orb.stringToObject(s['sink_endpoint_ior'] as String).invoke('stop');
    s['state'] = StreamState.stopped.wireValue;
  }

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'bindDevs':
        return bindDevs(
          args[0] as String,
          args[1] as String,
          StreamQoS.fromJson((args[2] as Map).cast<String, dynamic>()),
        );
      case 'start':
        await start(args[0] as String);
        return null;
      case 'stop':
        await stop(args[0] as String);
        return null;
      default:
        return null;
    }
  }
}

final class AVStreamsManager {
  final Orb orb;
  StreamCtrl? _ctrl;

  AVStreamsManager(this.orb);

  MMDevice createMMDevice(String deviceName, [String direction = 'source']) {
    final dev = MMDevice(orb, deviceName, direction);
    orb.activateServant('AV_MMDevice_$deviceName', dev);
    return dev;
  }

  String deviceIor(String deviceName) =>
      orb.poa.createIor('AV_MMDevice_$deviceName', 'IDL:omg.org/AVStreams/MMDevice:1.0').encode();

  StreamCtrl streamCtrl() {
    if (_ctrl == null) {
      _ctrl = StreamCtrl(orb);
      orb.activateServant('AV_StreamCtrl', _ctrl!);
    }
    return _ctrl!;
  }
}
