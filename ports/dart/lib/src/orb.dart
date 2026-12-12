import 'av_streams.dart';
import 'events.dart';
import 'exceptions.dart';
import 'giop.dart';
import 'ior.dart';
import 'naming.dart';
import 'poa.dart';
import 'transport.dart';

final class ObjectProxy {
  final Orb orb;
  Ior ior;

  ObjectProxy(this.orb, this.ior);

  Future<dynamic> invoke(
    String operation, [
    List<dynamic> arguments = const [],
    bool oneway = false,
  ]) async {
    var forwards = 3;
    while (true) {
      final targetChannel =
          ior.channel.isNotEmpty ? ior.channel : orb.nodeChannelFor(ior.orbId);
      final req = GiopMessage.request(
        requestId: orb.nextRequestId(),
        sourceOrbId: orb.orbId,
        replyChannel: orb.replyChannel,
        objectKey: ior.objectKey,
        operation: operation,
        arguments: arguments,
        oneway: oneway,
      );

      if (oneway) {
        await orb.transport.publish(targetChannel, req);
        return null;
      }

      final reply = await orb.transport.request(targetChannel, orb.replyChannel, req);
      switch (reply.replyStatus) {
        case GiopReplyStatus.locationForward:
          if (forwards-- <= 0) {
            throw const OrbSystemException(OrbSystemException.transient, 'Too many forwards.');
          }
          ior = Ior.parse((reply.payload['forward_ior'] as String?) ?? '');
          continue;
        case GiopReplyStatus.userException:
          throw OrbUserException.fromJson(
            (reply.payload['exception'] as Map?)?.cast<String, dynamic>() ?? const {},
          );
        case GiopReplyStatus.systemException:
          throw OrbSystemException.fromJson(
            (reply.payload['exception'] as Map?)?.cast<String, dynamic>() ?? const {},
          );
        case GiopReplyStatus.noException || null:
          return reply.payload['result'];
      }
    }
  }
}

final class Orb {
  final String orbId;
  final OrbTransport transport;
  final Map<String, dynamic> reverbConfig;
  final String channelPrefix;
  late final PortableObjectAdapter poa;
  EventChannel? _eventChannel;
  AVStreamsManager? _avManager;
  int _seq = 0;
  bool _initialized = false;

  Orb({
    required this.orbId,
    required this.transport,
    this.reverbConfig = const {},
    this.channelPrefix = 'orb',
  }) {
    poa = PortableObjectAdapter(
      orbId: orbId,
      nodeChannel: nodeChannel,
      reverbProfile: reverbConfig,
    );
  }

  String get nodeChannel => nodeChannelFor(orbId);
  String nodeChannelFor(String id) => '$channelPrefix.node.$id';
  String get replyChannel => '$channelPrefix.reply.$orbId';
  String get namingChannel => '$channelPrefix.naming';

  Future<void> init() async {
    if (_initialized) return;
    await transport.subscribe(nodeChannel, (msg) async {
      final reply = await poa.handleGiopMessage(msg);
      if (reply != null && msg.replyChannel.isNotEmpty) {
        await transport.publish(msg.replyChannel, reply);
      }
    });
    await transport.subscribe(replyChannel, (_) {});
    await transport.connect();
    _initialized = true;
  }

  Future<void> shutdown() async {
    await transport.disconnect();
    _initialized = false;
  }

  Ior activateServant(String objectKey, Servant servant) =>
      poa.activateObject(objectKey, servant);

  ObjectProxy stringToObject(String ref) => ObjectProxy(this, Ior.parse(ref));

  ObjectProxy resolveNameService() => ObjectProxy(
        this,
        Ior(
          typeId: 'IDL:omg.org/CosNaming/NamingContext:1.0',
          orbId: orbId,
          objectKey: 'NameService',
          channel: namingChannel,
          profiles: reverbConfig.isNotEmpty ? [reverbConfig] : const [],
        ),
      );

  NamingClient naming() => NamingClient(this, resolveNameService());

  EventChannel events() => _eventChannel ??= EventChannel(
        orbId: orbId,
        transport: transport,
        channelPrefix: '$channelPrefix.event',
      );

  AVStreamsManager av() => _avManager ??= AVStreamsManager(this);

  String nextRequestId() => '$orbId-${++_seq}-${DateTime.now().microsecondsSinceEpoch}';
}
