import 'giop.dart';
import 'orb.dart';
import 'poa.dart';
import 'transport.dart';

final class OrbPeer {
  final String alias;
  final String orbId;
  final OrbTransport transport;
  final String channelPrefix;

  const OrbPeer({
    required this.alias,
    required this.orbId,
    required this.transport,
    this.channelPrefix = 'orb',
  });
}

final class InterOrbBridge {
  final Orb localOrb;
  final String bridgeChannel;
  final Map<String, OrbPeer> _peers = {};

  InterOrbBridge(this.localOrb, {this.bridgeChannel = 'orb.inter'});

  void registerPeer(OrbPeer peer) => _peers[peer.alias] = peer;

  Future<void> start() async {
    localOrb.activateServant(
      'InterOrbBridge',
      DynamicServant('IDL:NevesSoftware/Orb/InterOrbBridge:1.0', {
        'ping': (_) => {
              'orb_id': localOrb.orbId,
              'peers': _peers.keys.toList(),
            },
      }),
    );

    await localOrb.transport.subscribe(bridgeChannel, (msg) async {
      final targetOrbId = msg.serviceContexts['target_orb_id'] as String?;
      if (targetOrbId != null && targetOrbId != localOrb.orbId) {
        final peer = _peers.values.where((p) => p.orbId == targetOrbId).firstOrNull;
        if (peer != null) {
          final targetCh = '${peer.channelPrefix}.node.${peer.orbId}';
          final reply = await peer.transport.request(
            targetCh,
            msg.replyChannel.isNotEmpty ? msg.replyChannel : localOrb.replyChannel,
            msg,
          );
          if (msg.replyChannel.isNotEmpty) {
            await localOrb.transport.publish(msg.replyChannel, reply);
          }
          return;
        }
      }
      final reply = await localOrb.poa.handleGiopMessage(msg);
      if (reply != null && msg.replyChannel.isNotEmpty) {
        await localOrb.transport.publish(msg.replyChannel, reply);
      }
    });

    await localOrb.init();
  }

  Future<Map<String, dynamic>> pingPeer(String alias) async {
    final peer = _peers[alias];
    if (peer == null) throw StateError('Unknown ORB peer: $alias');
    await peer.transport.connect();
    final req = GiopMessage.request(
      requestId: localOrb.nextRequestId(),
      sourceOrbId: localOrb.orbId,
      replyChannel: localOrb.replyChannel,
      objectKey: 'InterOrbBridge',
      operation: 'ping',
    );
    final reply = await peer.transport.request(
      '${peer.channelPrefix}.node.${peer.orbId}',
      localOrb.replyChannel,
      req,
    );
    return (reply.payload['result'] as Map).cast<String, dynamic>();
  }
}
