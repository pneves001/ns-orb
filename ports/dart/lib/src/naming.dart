import 'exceptions.dart';
import 'orb.dart';
import 'poa.dart';

final class NamingService {
  static const String notFound = 'IDL:omg.org/CosNaming/NamingContext/NotFound:1.0';
  static const String alreadyBound = 'IDL:omg.org/CosNaming/NamingContext/AlreadyBound:1.0';

  final Map<String, Map<String, dynamic>> _bindings = {};

  void bind(String name, String ior, [String kind = 'object']) {
    final norm = _normalize(name);
    if (_bindings.containsKey(norm)) {
      throw OrbUserException(alreadyBound, 'Already bound: $norm');
    }
    _bindings[norm] = {'name': norm, 'kind': kind, 'type': 'object', 'ior': ior};
  }

  void rebind(String name, String ior, [String kind = 'object']) {
    final norm = _normalize(name);
    _bindings[norm] = {'name': norm, 'kind': kind, 'type': 'object', 'ior': ior};
  }

  void unbind(String name) {
    final norm = _normalize(name);
    if (_bindings.remove(norm) == null) {
      throw OrbUserException(notFound, 'Not found: $norm');
    }
  }

  String resolve(String name) {
    final norm = _normalize(name);
    final rec = _bindings[norm];
    if (rec == null || rec['ior'] is! String) {
      throw OrbUserException(notFound, 'Not found: $norm');
    }
    return rec['ior'] as String;
  }

  Map<String, Map<String, dynamic>> list([String prefix = '']) {
    final norm = prefix.replaceAll(RegExp(r'^/+|/+$'), '');
    if (norm.isEmpty) return Map.unmodifiable(_bindings);
    return Map.fromEntries(
      _bindings.entries.where((e) => e.key == norm || e.key.startsWith('$norm/')),
    );
  }

  String _normalize(String name) => name.trim().replaceAll(RegExp(r'^/+|/+$'), '');
}

final class NamingServant implements Servant {
  final NamingService service;
  const NamingServant(this.service);

  @override
  String get interfaceId => 'IDL:omg.org/CosNaming/NamingContext:1.0';

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    switch (operation) {
      case 'bind':
        service.bind(args[0] as String, args[1] as String, args.length > 2 ? args[2] as String : 'object');
        return true;
      case 'rebind':
        service.rebind(args[0] as String, args[1] as String, args.length > 2 ? args[2] as String : 'object');
        return true;
      case 'unbind':
        service.unbind(args[0] as String);
        return true;
      case 'resolve':
        return service.resolve(args[0] as String);
      case 'list':
        return service.list(args.isNotEmpty ? args[0] as String : '');
      default:
        throw OrbSystemException(OrbSystemException.badOperation, 'Unknown operation: $operation');
    }
  }
}

final class NamingClient {
  final Orb orb;
  final ObjectProxy proxy;
  const NamingClient(this.orb, this.proxy);

  Future<void> bind(String name, String ior, [String kind = 'object']) async =>
      proxy.invoke('bind', [name, ior, kind]);

  Future<void> rebind(String name, String ior, [String kind = 'object']) async =>
      proxy.invoke('rebind', [name, ior, kind]);

  Future<void> unbind(String name) async => proxy.invoke('unbind', [name]);

  Future<String> resolveIor(String name) async =>
      (await proxy.invoke('resolve', [name])) as String;

  Future<ObjectProxy> resolve(String name) async =>
      orb.stringToObject(await resolveIor(name));
}
