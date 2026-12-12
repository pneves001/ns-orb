import 'dart:convert';
import 'exceptions.dart';

final class Ior {
  static const String prefix = 'NSIOR:';

  final String typeId;
  final String orbId;
  final String objectKey;
  final String channel;
  final List<Map<String, dynamic>> profiles;
  final Map<String, dynamic> metadata;

  const Ior({
    required this.typeId,
    required this.orbId,
    required this.objectKey,
    required this.channel,
    this.profiles = const [],
    this.metadata = const {},
  });

  String encode() {
    final payload = jsonEncode({
      'v': 1,
      'type_id': typeId,
      'orb_id': orbId,
      'object_key': objectKey,
      'channel': channel,
      'profiles': profiles,
      'metadata': metadata,
    });
    final b64 = base64Url.encode(utf8.encode(payload)).replaceAll('=', '');
    return '$prefix$b64';
  }

  String toCorbaloc() {
    final p = profiles.isNotEmpty ? profiles.first : const <String, dynamic>{};
    final scheme = (p['scheme'] == 'https') ? 'reverbs' : 'reverb';
    final host = (p['host'] as String?) ?? '127.0.0.1';
    final port = (p['port'] as num?)?.toInt() ?? 8080;
    final appKey = (p['app_key'] as String?) ?? '';
    final authority = appKey.isNotEmpty ? '$appKey@$host:$port' : '$host:$port';
    return 'corbaloc:$scheme://$authority/$orbId/$objectKey';
  }

  factory Ior.parse(String reference) {
    if (reference.startsWith(prefix)) {
      final encoded = reference.substring(prefix.length);
      final padded = encoded.padRight((encoded.length + 3) ~/ 4 * 4, '=');
      final decoded = utf8.decode(base64Url.decode(padded));
      final map = (jsonDecode(decoded) as Map).cast<String, dynamic>();
      return Ior(
        typeId: (map['type_id'] as String?) ?? 'IDL:omg.org/CORBA/Object:1.0',
        orbId: (map['orb_id'] as String?) ?? '',
        objectKey: (map['object_key'] as String?) ?? '',
        channel: (map['channel'] as String?) ?? '',
        profiles: ((map['profiles'] as List?) ?? const [])
            .map((e) => (e as Map).cast<String, dynamic>())
            .toList(),
        metadata:
            (map['metadata'] as Map?)?.cast<String, dynamic>() ?? const {},
      );
    }

    if (reference.startsWith('corbaloc:reverb://') ||
        reference.startsWith('corbaloc:reverbs://')) {
      final isTls = reference.startsWith('corbaloc:reverbs://');
      final trimmed = reference.substring(
        isTls ? 'corbaloc:reverbs://'.length : 'corbaloc:reverb://'.length,
      );
      final slash1 = trimmed.indexOf('/');
      final slash2 = slash1 >= 0 ? trimmed.indexOf('/', slash1 + 1) : -1;
      if (slash1 < 0 || slash2 < 0) {
        throw OrbSystemException(
          OrbSystemException.invObjref,
          'Malformed corbaloc URI: $reference',
        );
      }

      final authority = trimmed.substring(0, slash1);
      final orbId = trimmed.substring(slash1 + 1, slash2);
      final objectKey = trimmed.substring(slash2 + 1);

      var appKey = '';
      var hostPort = authority;
      if (authority.contains('@')) {
        final at = authority.indexOf('@');
        appKey = authority.substring(0, at);
        hostPort = authority.substring(at + 1);
      }

      var host = hostPort;
      var port = isTls ? 443 : 8080;
      if (hostPort.contains(':')) {
        final colon = hostPort.lastIndexOf(':');
        host = hostPort.substring(0, colon);
        port = int.tryParse(hostPort.substring(colon + 1)) ?? port;
      }

      return Ior(
        typeId: 'IDL:omg.org/CORBA/Object:1.0',
        orbId: orbId,
        objectKey: objectKey,
        channel: 'orb.node.$orbId',
        profiles: [
          {
            'transport': 'reverb',
            'scheme': isTls ? 'https' : 'http',
            'host': host,
            'port': port,
            'app_key': appKey,
          }
        ],
      );
    }

    throw OrbSystemException(
      OrbSystemException.invObjref,
      'Unrecognized object reference: $reference',
    );
  }
}
