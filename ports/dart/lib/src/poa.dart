import 'dart:async';
import 'exceptions.dart';
import 'giop.dart';
import 'ior.dart';

abstract interface class Servant {
  String get interfaceId;
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  );
}

final class DynamicServant implements Servant {
  @override
  final String interfaceId;
  final Map<String, FutureOr<dynamic> Function(List<dynamic> args)> operations;

  const DynamicServant(this.interfaceId, this.operations);

  @override
  Future<dynamic> dispatch(
    String operation,
    List<dynamic> args,
    Map<String, dynamic> context,
  ) async {
    final fn = operations[operation];
    if (fn == null) {
      throw OrbSystemException(
        OrbSystemException.badOperation,
        'Unknown operation [$operation] on [$interfaceId].',
      );
    }
    return await fn(args);
  }
}

final class PortableObjectAdapter {
  final String orbId;
  final String nodeChannel;
  final Map<String, dynamic> reverbProfile;
  final Map<String, Servant> _servants = {};
  final Map<String, String> _forwards = {};

  PortableObjectAdapter({
    required this.orbId,
    required this.nodeChannel,
    this.reverbProfile = const {},
  });

  Ior activateObject(String objectKey, Servant servant) {
    _servants[objectKey] = servant;
    _forwards.remove(objectKey);
    return createIor(objectKey, servant.interfaceId);
  }

  void deactivateObject(String objectKey) => _servants.remove(objectKey);

  void registerForward(String objectKey, String targetIor) =>
      _forwards[objectKey] = targetIor;

  Servant? findServant(String objectKey) => _servants[objectKey];

  Ior createIor(
    String objectKey, [
    String typeId = 'IDL:omg.org/CORBA/Object:1.0',
  ]) =>
      Ior(
        typeId: typeId,
        orbId: orbId,
        objectKey: objectKey,
        channel: nodeChannel,
        profiles: reverbProfile.isNotEmpty ? [reverbProfile] : const [],
      );

  Future<GiopMessage?> handleGiopMessage(GiopMessage msg) async {
    if (msg.type == GiopMessageType.locateRequest) {
      if (_forwards.containsKey(msg.objectKey)) {
        return GiopMessage.locateReply(
          requestId: msg.requestId,
          sourceOrbId: orbId,
          status: GiopLocateStatus.objectForward,
          forwardIor: _forwards[msg.objectKey],
        );
      }
      return GiopMessage.locateReply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: _servants.containsKey(msg.objectKey)
            ? GiopLocateStatus.objectHere
            : GiopLocateStatus.unknownObject,
      );
    }

    if (msg.type != GiopMessageType.request) return null;

    if (_forwards.containsKey(msg.objectKey)) {
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.locationForward,
        forwardIor: _forwards[msg.objectKey],
      );
    }

    final servant = _servants[msg.objectKey];
    if (servant == null) {
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.systemException,
        exception: OrbSystemException(
          OrbSystemException.objectNotExist,
          'Object [${msg.objectKey}] not activated on [$orbId].',
        ).toJson(),
      );
    }

    try {
      final rawArgs = msg.payload['arguments'];
      final args = rawArgs is List ? rawArgs : [rawArgs];
      final result = await servant.dispatch(msg.operation, args, msg.serviceContexts);
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.noException,
        result: result,
      );
    } on OrbUserException catch (e) {
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.userException,
        exception: e.toJson(),
      );
    } on OrbSystemException catch (e) {
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.systemException,
        exception: e.toJson(),
      );
    } catch (e) {
      if (msg.oneway) return null;
      return GiopMessage.reply(
        requestId: msg.requestId,
        sourceOrbId: orbId,
        status: GiopReplyStatus.systemException,
        exception: OrbSystemException(OrbSystemException.internal, e.toString()).toJson(),
      );
    }
  }
}
