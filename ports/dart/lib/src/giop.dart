import 'dart:convert';
import 'exceptions.dart';

enum GiopMessageType {
  request('Request'),
  reply('Reply'),
  cancelRequest('CancelRequest'),
  locateRequest('LocateRequest'),
  locateReply('LocateReply'),
  closeConnection('CloseConnection'),
  messageError('MessageError');

  final String wireValue;
  const GiopMessageType(this.wireValue);

  static GiopMessageType fromWire(String v) => values.firstWhere(
        (e) => e.wireValue == v,
        orElse: () => throw OrbSystemException(
          OrbSystemException.marshal,
          'Unsupported GIOP type: $v',
        ),
      );
}

enum GiopReplyStatus {
  noException('NO_EXCEPTION'),
  userException('USER_EXCEPTION'),
  systemException('SYSTEM_EXCEPTION'),
  locationForward('LOCATION_FORWARD');

  final String wireValue;
  const GiopReplyStatus(this.wireValue);

  static GiopReplyStatus? tryFromWire(String? v) {
    if (v == null) return null;
    for (final item in values) {
      if (item.wireValue == v) return item;
    }
    return null;
  }
}

enum GiopLocateStatus {
  unknownObject('UNKNOWN_OBJECT'),
  objectHere('OBJECT_HERE'),
  objectForward('OBJECT_FORWARD');

  final String wireValue;
  const GiopLocateStatus(this.wireValue);

  static GiopLocateStatus? tryFromWire(String? v) {
    if (v == null) return null;
    for (final item in values) {
      if (item.wireValue == v) return item;
    }
    return null;
  }
}

final class GiopMessage {
  static const String protocol = 'NS-GIOP/1.0';

  final GiopMessageType type;
  final String requestId;
  final String sourceOrbId;
  final String replyChannel;
  final String objectKey;
  final String operation;
  final Map<String, dynamic> payload;
  final Map<String, dynamic> serviceContexts;
  final GiopReplyStatus? replyStatus;
  final GiopLocateStatus? locateStatus;
  final bool oneway;

  const GiopMessage({
    required this.type,
    required this.requestId,
    required this.sourceOrbId,
    this.replyChannel = '',
    this.objectKey = '',
    this.operation = '',
    this.payload = const {},
    this.serviceContexts = const {},
    this.replyStatus,
    this.locateStatus,
    this.oneway = false,
  });

  factory GiopMessage.request({
    required String requestId,
    required String sourceOrbId,
    required String replyChannel,
    required String objectKey,
    required String operation,
    List<dynamic> arguments = const [],
    bool oneway = false,
    Map<String, dynamic> serviceContexts = const {},
  }) =>
      GiopMessage(
        type: GiopMessageType.request,
        requestId: requestId,
        sourceOrbId: sourceOrbId,
        replyChannel: replyChannel,
        objectKey: objectKey,
        operation: operation,
        payload: {'arguments': arguments},
        serviceContexts: serviceContexts,
        oneway: oneway,
      );

  factory GiopMessage.reply({
    required String requestId,
    required String sourceOrbId,
    required GiopReplyStatus status,
    dynamic result,
    Map<String, dynamic>? exception,
    String? forwardIor,
  }) {
    final payload = switch (status) {
      GiopReplyStatus.noException => {'result': result},
      GiopReplyStatus.locationForward => {'forward_ior': forwardIor},
      GiopReplyStatus.userException ||
      GiopReplyStatus.systemException =>
        {'exception': exception ?? const <String, dynamic>{}},
    };
    return GiopMessage(
      type: GiopMessageType.reply,
      requestId: requestId,
      sourceOrbId: sourceOrbId,
      payload: payload,
      replyStatus: status,
    );
  }

  factory GiopMessage.locateRequest({
    required String requestId,
    required String sourceOrbId,
    required String replyChannel,
    required String objectKey,
  }) =>
      GiopMessage(
        type: GiopMessageType.locateRequest,
        requestId: requestId,
        sourceOrbId: sourceOrbId,
        replyChannel: replyChannel,
        objectKey: objectKey,
      );

  factory GiopMessage.locateReply({
    required String requestId,
    required String sourceOrbId,
    required GiopLocateStatus status,
    String? forwardIor,
  }) =>
      GiopMessage(
        type: GiopMessageType.locateReply,
        requestId: requestId,
        sourceOrbId: sourceOrbId,
        payload: forwardIor != null ? {'forward_ior': forwardIor} : const {},
        locateStatus: status,
      );

  Map<String, dynamic> toJson() => {
        'protocol': protocol,
        'type': type.wireValue,
        'request_id': requestId,
        'source_orb_id': sourceOrbId,
        if (replyChannel.isNotEmpty) 'reply_channel': replyChannel,
        if (objectKey.isNotEmpty) 'object_key': objectKey,
        if (operation.isNotEmpty) 'operation': operation,
        if (oneway) 'oneway': true,
        if (replyStatus != null) 'reply_status': replyStatus!.wireValue,
        if (locateStatus != null) 'locate_status': locateStatus!.wireValue,
        'payload': payload,
        if (serviceContexts.isNotEmpty) 'service_contexts': serviceContexts,
      };

  String toJsonString() => jsonEncode(toJson());

  factory GiopMessage.fromJson(Map<String, dynamic> json) => GiopMessage(
        type: GiopMessageType.fromWire((json['type'] as String?) ?? ''),
        requestId: (json['request_id'] as String?) ?? '',
        sourceOrbId: (json['source_orb_id'] as String?) ?? '',
        replyChannel: (json['reply_channel'] as String?) ?? '',
        objectKey: (json['object_key'] as String?) ?? '',
        operation: (json['operation'] as String?) ?? '',
        payload: (json['payload'] as Map?)?.cast<String, dynamic>() ?? const {},
        serviceContexts:
            (json['service_contexts'] as Map?)?.cast<String, dynamic>() ??
                const {},
        replyStatus: GiopReplyStatus.tryFromWire(json['reply_status'] as String?),
        locateStatus:
            GiopLocateStatus.tryFromWire(json['locate_status'] as String?),
        oneway: (json['oneway'] as bool?) ?? false,
      );
}
