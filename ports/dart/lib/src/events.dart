import 'dart:async';
import 'giop.dart';
import 'poa.dart';
import 'transport.dart';

typedef OrbEventListener = FutureOr<void> Function(OrbEvent event);

final class OrbEvent {
  final String eventId;
  final String topic;
  final String sourceOrbId;
  final dynamic payload;
  final Map<String, dynamic> headers;
  final int timestamp;

  const OrbEvent({
    required this.eventId,
    required this.topic,
    required this.sourceOrbId,
    this.payload,
    this.headers = const {},
    required this.timestamp,
  });

  Map<String, dynamic> toJson() => {
        'event_id': eventId,
        'topic': topic,
        'source_orb_id': sourceOrbId,
        'payload': payload,
        'headers': headers,
        'timestamp': timestamp,
      };

  factory OrbEvent.fromJson(Map<String, dynamic> json) => OrbEvent(
        eventId: (json['event_id'] as String?) ?? '',
        topic: (json['topic'] as String?) ?? '',
        sourceOrbId: (json['source_orb_id'] as String?) ?? '',
        payload: json['payload'],
        headers:
            (json['headers'] as Map?)?.cast<String, dynamic>() ?? const {},
        timestamp: (json['timestamp'] as num?)?.toInt() ??
            (DateTime.now().millisecondsSinceEpoch ~/ 1000),
      );
}

final class EventChannel {
  final String orbId;
  final OrbTransport transport;
  final String channelPrefix;
  final int maxBufferSize;

  final Map<String, ({String pattern, OrbEventListener listener})>
      _subscriptions = {};
  final Set<String> _wireSubscribed = {};
  final List<OrbEvent> _buffer = [];
  int _seq = 0;

  EventChannel({
    required this.orbId,
    required this.transport,
    this.channelPrefix = 'orb.event',
    this.maxBufferSize = 200,
  });

  String wireChannel(String topic) =>
      topic.contains('*') ? '$channelPrefix.*' : '$channelPrefix.$topic';

  Future<OrbEvent> publish(
    String topic, [
    dynamic payload,
    Map<String, dynamic> headers = const {},
  ]) async {
    final event = OrbEvent(
      eventId: '$orbId-evt-${++_seq}-${DateTime.now().microsecondsSinceEpoch}',
      topic: topic,
      sourceOrbId: orbId,
      payload: payload,
      headers: headers,
      timestamp: DateTime.now().millisecondsSinceEpoch ~/ 1000,
    );

    final giop = GiopMessage.request(
      requestId: event.eventId,
      sourceOrbId: orbId,
      replyChannel: '',
      objectKey: 'EventChannel',
      operation: 'push',
      arguments: [event.toJson()],
      oneway: true,
      serviceContexts: {'event_topic': topic},
    );

    final exact = '$channelPrefix.$topic';
    final firehose = '$channelPrefix.*';
    await transport.publish(exact, giop);
    if (firehose != exact) {
      await transport.publish(firehose, giop);
    }

    return event;
  }

  Future<String> subscribe(String topicPattern, OrbEventListener listener) async {
    final id = 'sub-${++_seq}';
    _subscriptions[id] = (pattern: topicPattern, listener: listener);
    final wireCh = wireChannel(topicPattern);
    if (_wireSubscribed.add(wireCh)) {
      await transport.subscribe(wireCh, (msg) async {
        final args = msg.payload['arguments'];
        if (args is List && args.isNotEmpty && args.first is Map) {
          await ingest(OrbEvent.fromJson((args.first as Map).cast<String, dynamic>()));
        }
      });
    }
    return id;
  }

  void unsubscribe(String subscriptionId) => _subscriptions.remove(subscriptionId);

  List<OrbEvent> pull([String topicPattern = '*', int limit = 50]) {
    final matched =
        _buffer.where((e) => matches(topicPattern, e.topic)).toList();
    if (matched.length <= limit) return matched;
    return matched.sublist(matched.length - limit);
  }

  Future<void> ingest(OrbEvent event) async {
    if (_buffer.any((e) => e.eventId == event.eventId)) return;
    _buffer.add(event);
    if (_buffer.length > maxBufferSize) _buffer.removeAt(0);
    for (final sub in _subscriptions.values.toList()) {
      if (matches(sub.pattern, event.topic)) {
        await sub.listener(event);
      }
    }
  }

  bool matches(String pattern, String topic) {
    if (pattern == '*' || pattern == topic) return true;
    final regex = RegExp(
      '^${RegExp.escape(pattern).replaceAll(r'\*', '.*').replaceAll(r'\?', '.')}\$',
    );
    return regex.hasMatch(topic);
  }
}

final class EventChannelServant implements Servant {
  final EventChannel channel;
  const EventChannelServant(this.channel);

  @override
  String get interfaceId => 'IDL:omg.org/CosEventChannelAdmin/EventChannel:1.0';

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'push':
        if (args.isNotEmpty && args.first is Map) {
          await channel.ingest(OrbEvent.fromJson((args.first as Map).cast<String, dynamic>()));
          return true;
        }
        await channel.publish(args[0] as String, args.length > 1 ? args[1] : null);
        return true;
      case 'pull':
        return channel
            .pull(args.isNotEmpty ? args[0] as String : '*')
            .map((e) => e.toJson())
            .toList();
      default:
        return null;
    }
  }
}
