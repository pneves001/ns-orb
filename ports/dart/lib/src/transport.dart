import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'exceptions.dart';
import 'giop.dart';
import 'hmac_sha256.dart';

typedef GiopHandler = FutureOr<void> Function(GiopMessage message);

abstract interface class OrbTransport {
  bool get isConnected;
  Future<void> connect();
  Future<void> disconnect();
  Future<void> subscribe(String channel, GiopHandler handler);
  Future<void> publish(String channel, GiopMessage message);
  Future<GiopMessage> request(
    String targetChannel,
    String replyChannel,
    GiopMessage request, {
    Duration timeout = const Duration(seconds: 10),
  });
}

/// Deterministic in-memory transport for Daravel/Dart tests and single-process ORB.
final class InMemoryOrbTransport implements OrbTransport {
  static final Map<String, Map<String, List<GiopHandler>>> _buses = {};
  final String busName;
  bool _connected = false;

  InMemoryOrbTransport([this.busName = 'default']);

  static void resetBus([String busName = 'default']) => _buses.remove(busName);

  @override
  bool get isConnected => _connected;

  @override
  Future<void> connect() async {
    _connected = true;
  }

  @override
  Future<void> disconnect() async {
    _connected = false;
  }

  @override
  Future<void> subscribe(String channel, GiopHandler handler) async {
    final bus = _buses.putIfAbsent(busName, () => {});
    bus.putIfAbsent(channel, () => []).add(handler);
  }

  @override
  Future<void> publish(String channel, GiopMessage message) async {
    if (!_connected) await connect();
    final handlers = List<GiopHandler>.from(_buses[busName]?[channel] ?? const []);
    for (final h in handlers) {
      await h(message);
    }
  }

  @override
  Future<GiopMessage> request(
    String targetChannel,
    String replyChannel,
    GiopMessage request, {
    Duration timeout = const Duration(seconds: 10),
  }) async {
    final completer = Completer<GiopMessage>();
    final bus = _buses.putIfAbsent(busName, () => {});
    final list = bus.putIfAbsent(replyChannel, () => []);
    late final GiopHandler collector;
    collector = (msg) {
      if ((msg.type == GiopMessageType.reply ||
              msg.type == GiopMessageType.locateReply) &&
          msg.requestId == request.requestId &&
          !completer.isCompleted) {
        list.remove(collector);
        completer.complete(msg);
      }
    };
    list.add(collector);
    try {
      await publish(targetChannel, request);
      return await completer.future.timeout(
        timeout,
        onTimeout: () => throw OrbSystemException(
          OrbSystemException.timeout,
          'GIOP request [${request.requestId}] timed out.',
        ),
      );
    } finally {
      list.remove(collector);
    }
  }
}

/// Native Dart/Daravel Reverb WebSocket & Pusher HTTP trigger transport.
final class ReverbWebSocketTransport implements OrbTransport {
  final String scheme;
  final String host;
  final int port;
  final String appId;
  final String appKey;
  final String appSecret;
  final String dispatchMode;

  WebSocket? _ws;
  String? _socketId;
  bool _connected = false;
  final Map<String, List<GiopHandler>> _subscriptions = {};
  final Map<String, Completer<GiopMessage>> _pending = {};
  final HttpClient _http = HttpClient();

  ReverbWebSocketTransport({
    this.scheme = 'http',
    this.host = '127.0.0.1',
    this.port = 8080,
    this.appId = 'ns-orb',
    this.appKey = 'ns-orb-key',
    this.appSecret = 'ns-orb-secret',
    this.dispatchMode = 'auto',
  });

  @override
  bool get isConnected => _connected;

  @override
  Future<void> connect() async {
    if (_connected && _ws != null) return;
    final wsScheme = scheme == 'https' ? 'wss' : 'ws';
    final url = '$wsScheme://$host:$port/app/$appKey?protocol=7&client=ns-orb-dart&version=1.0';
    _ws = await WebSocket.connect(url);
    _connected = true;

    final ready = Completer<void>();
    _ws!.listen(
      (raw) {
        if (raw is! String) return;
        final frame = jsonDecode(raw) as Map<String, dynamic>;
        final event = (frame['event'] as String?) ?? '';
        dynamic data = frame['data'];
        if (data is String && data.isNotEmpty) {
          try {
            data = jsonDecode(data);
          } catch (_) {}
        }

        if (event == 'pusher:connection_established') {
          if (data is Map) {
            _socketId = data['socket_id'] as String?;
          }
          for (final ch in _subscriptions.keys) {
            _sendSubscribe(ch);
          }
          if (!ready.isCompleted) ready.complete();
          return;
        }

        if (event == 'pusher:ping') {
          _ws?.add(jsonEncode({'event': 'pusher:pong', 'data': {}}));
          return;
        }

        if (event == 'giop.message' || event == 'client-giop') {
          if (data is Map) {
            final msg = GiopMessage.fromJson(data.cast<String, dynamic>());
            if (msg.type == GiopMessageType.reply ||
                msg.type == GiopMessageType.locateReply) {
              final pending = _pending.remove(msg.requestId);
              if (pending != null && !pending.isCompleted) {
                pending.complete(msg);
                return;
              }
            }
            final ch = frame['channel'] as String?;
            if (ch != null) {
              for (final h in _subscriptions[ch] ?? const <GiopHandler>[]) {
                h(msg);
              }
            }
          }
        }
      },
      onDone: () {
        _connected = false;
        _ws = null;
      },
      onError: (Object err) {
        if (!ready.isCompleted) ready.completeError(err);
      },
    );

    await ready.future.timeout(const Duration(seconds: 5));
  }

  @override
  Future<void> disconnect() async {
    await _ws?.close();
    _ws = null;
    _connected = false;
    _http.close();
  }

  @override
  Future<void> subscribe(String channel, GiopHandler handler) async {
    final exists = _subscriptions.containsKey(channel);
    _subscriptions.putIfAbsent(channel, () => []).add(handler);
    if (!exists && _connected && _ws != null) {
      _sendSubscribe(channel);
    }
  }

  @override
  Future<void> publish(String channel, GiopMessage message) async {
    final useWs = dispatchMode == 'websocket' ||
        (dispatchMode == 'auto' && _connected && channel.startsWith('private-'));
    if (useWs) {
      if (_ws == null) {
        throw const OrbSystemException(OrbSystemException.commFailure, 'WebSocket not connected.');
      }
      _ws!.add(jsonEncode({
        'event': 'client-giop',
        'channel': channel,
        'data': message.toJson(),
      }));
      return;
    }

    final body = jsonEncode({
      'name': 'giop.message',
      'channels': [channel],
      'data': message.toJsonString(),
    });
    final path = '/apps/$appId/events';
    final timestamp = (DateTime.now().millisecondsSinceEpoch ~/ 1000).toString();
    final bodyMd5 = ReverbCrypto.md5Hex(body);
    final query =
        'auth_key=$appKey&auth_timestamp=$timestamp&auth_version=1.0&body_md5=$bodyMd5';
    final sig = ReverbCrypto.hmacSha256Hex(appSecret, 'POST\n$path\n$query');
    final uri = Uri.parse('$scheme://$host:$port$path?$query&auth_signature=$sig');

    final req = await _http.postUrl(uri);
    req.headers.contentType = ContentType.json;
    req.write(body);
    final resp = await req.close();
    await resp.drain<void>();
    if (resp.statusCode >= 400) {
      throw OrbSystemException(
        OrbSystemException.commFailure,
        'Reverb HTTP trigger returned status ${resp.statusCode} on [$channel].',
      );
    }
  }

  @override
  Future<GiopMessage> request(
    String targetChannel,
    String replyChannel,
    GiopMessage request, {
    Duration timeout = const Duration(seconds: 10),
  }) async {
    if (!_connected) await connect();
    await subscribe(replyChannel, (_) {});
    final completer = Completer<GiopMessage>();
    _pending[request.requestId] = completer;
    await publish(targetChannel, request);
    return completer.future.timeout(
      timeout,
      onTimeout: () {
        _pending.remove(request.requestId);
        throw OrbSystemException(
          OrbSystemException.timeout,
          'GIOP request [${request.requestId}] timed out.',
        );
      },
    );
  }

  void _sendSubscribe(String channel) {
    final data = <String, dynamic>{'channel': channel};
    if (channel.startsWith('private-') || channel.startsWith('presence-')) {
      final sid = _socketId ?? '';
      final sig = ReverbCrypto.hmacSha256Hex(appSecret, '$sid:$channel');
      data['auth'] = '$appKey:$sig';
    }
    _ws?.add(jsonEncode({'event': 'pusher:subscribe', 'data': data}));
  }
}
