import 'naming.dart';
import 'orb.dart';
import 'poa.dart';
import 'transport.dart';

/// Daravel-compatible ServiceProvider registration helper.
/// Drop into a Daravel app's `bootstrap/app.dart` alongside `daravel_reverb`:
/// ```dart
/// final orbProvider = DaravelOrbServiceProvider(
///   orbId: 'daravel-edge',
///   host: '127.0.0.1',
///   port: 8080,
/// );
/// ```
final class DaravelOrbServiceProvider {
  final String orbId;
  final String scheme;
  final String host;
  final int port;
  final String appId;
  final String appKey;
  final String appSecret;

  const DaravelOrbServiceProvider({
    required this.orbId,
    this.scheme = 'http',
    this.host = '127.0.0.1',
    this.port = 8080,
    this.appId = 'ns-orb',
    this.appKey = 'ns-orb-key',
    this.appSecret = 'ns-orb-secret',
  });

  Orb createOrb({OrbTransport? transport}) {
    final tx = transport ??
        ReverbWebSocketTransport(
          scheme: scheme,
          host: host,
          port: port,
          appId: appId,
          appKey: appKey,
          appSecret: appSecret,
        );
    return Orb(
      orbId: orbId,
      transport: tx,
      reverbConfig: {
        'transport': 'reverb',
        'scheme': scheme,
        'host': host,
        'port': port,
        'app_id': appId,
        'app_key': appKey,
      },
    );
  }

  /// Mounts the CosNaming NameService servant onto the ORB's POA and naming channel.
  Future<NamingService> mountNamingServer(Orb orb) async {
    final service = NamingService();
    final servant = NamingServant(service);
    orb.activateServant('NameService', servant);
    final namingPoa = PortableObjectAdapter(
      orbId: orb.orbId,
      nodeChannel: orb.namingChannel,
      reverbProfile: orb.reverbConfig,
    )..activateObject('NameService', servant);

    await orb.transport.subscribe(orb.namingChannel, (msg) async {
      final reply = await namingPoa.handleGiopMessage(msg);
      if (reply != null && msg.replyChannel.isNotEmpty) {
        await orb.transport.publish(msg.replyChannel, reply);
      }
    });

    return service;
  }
}
