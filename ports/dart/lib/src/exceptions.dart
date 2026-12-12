sealed class OrbException implements Exception {
  final String message;
  const OrbException(this.message);

  @override
  String toString() => '$runtimeType: $message';
}

final class OrbSystemException extends OrbException {
  static const String objectNotExist = 'IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0';
  static const String badOperation = 'IDL:omg.org/CORBA/BAD_OPERATION:1.0';
  static const String badParam = 'IDL:omg.org/CORBA/BAD_PARAM:1.0';
  static const String commFailure = 'IDL:omg.org/CORBA/COMM_FAILURE:1.0';
  static const String transient = 'IDL:omg.org/CORBA/TRANSIENT:1.0';
  static const String timeout = 'IDL:omg.org/CORBA/TIMEOUT:1.0';
  static const String invObjref = 'IDL:omg.org/CORBA/INV_OBJREF:1.0';
  static const String marshal = 'IDL:omg.org/CORBA/MARSHAL:1.0';
  static const String internal = 'IDL:omg.org/CORBA/INTERNAL:1.0';

  final String exceptionId;
  final int minorCode;
  final String completionStatus;

  const OrbSystemException(
    this.exceptionId, [
    String message = '',
    this.minorCode = 0,
    this.completionStatus = 'COMPLETED_NO',
  ]) : super(message == '' ? exceptionId : message);

  Map<String, dynamic> toJson() => {
        'kind': 'system',
        'exception_id': exceptionId,
        'message': message,
        'minor_code': minorCode,
        'completion_status': completionStatus,
      };

  factory OrbSystemException.fromJson(Map<String, dynamic> json) =>
      OrbSystemException(
        (json['exception_id'] as String?) ?? internal,
        (json['message'] as String?) ?? '',
        (json['minor_code'] as num?)?.toInt() ?? 0,
        (json['completion_status'] as String?) ?? 'COMPLETED_NO',
      );
}

base class OrbUserException extends OrbException {
  final String exceptionId;
  final Map<String, dynamic> fields;

  const OrbUserException(
    this.exceptionId, [
    String message = '',
    this.fields = const {},
  ]) : super(message == '' ? exceptionId : message);

  Map<String, dynamic> toJson() => {
        'kind': 'user',
        'exception_id': exceptionId,
        'message': message,
        'fields': fields,
      };

  factory OrbUserException.fromJson(Map<String, dynamic> json) =>
      OrbUserException(
        (json['exception_id'] as String?) ?? 'IDL:Orb/UserException:1.0',
        (json['message'] as String?) ?? '',
        (json['fields'] as Map?)?.cast<String, dynamic>() ?? const {},
      );
}
