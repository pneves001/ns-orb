export const GIOP_PROTOCOL = 'NS-GIOP/1.0';
export const IOR_PREFIX = 'NSIOR:';

export class OrbSystemException extends Error {
  constructor(exceptionId, message = '', minorCode = 0, completionStatus = 'COMPLETED_NO') {
    super(message || exceptionId);
    this.name = 'OrbSystemException';
    this.exceptionId = exceptionId;
    this.minorCode = minorCode;
    this.completionStatus = completionStatus;
  }

  toWire() {
    return {
      kind: 'system',
      exception_id: this.exceptionId,
      message: this.message,
      minor_code: this.minorCode,
      completion_status: this.completionStatus,
    };
  }

  static fromWire(data = {}) {
    return new OrbSystemException(
      String(data.exception_id ?? 'IDL:omg.org/CORBA/INTERNAL:1.0'),
      String(data.message ?? ''),
      Number(data.minor_code ?? 0),
      String(data.completion_status ?? 'COMPLETED_NO'),
    );
  }
}

export class OrbUserException extends Error {
  constructor(exceptionId, message = '', fields = {}) {
    super(message || exceptionId);
    this.name = 'OrbUserException';
    this.exceptionId = exceptionId;
    this.fields = fields;
  }

  toWire() {
    return {
      kind: 'user',
      exception_id: this.exceptionId,
      message: this.message,
      fields: this.fields,
    };
  }

  static fromWire(data = {}) {
    return new OrbUserException(
      String(data.exception_id ?? 'IDL:Orb/UserException:1.0'),
      String(data.message ?? ''),
      data.fields && typeof data.fields === 'object' ? data.fields : {},
    );
  }
}

export const GiopMessage = {
  request({
    requestId,
    sourceOrbId,
    replyChannel = '',
    objectKey,
    operation,
    arguments: args = [],
    oneway = false,
    serviceContexts = {},
  }) {
    return {
      protocol: GIOP_PROTOCOL,
      type: 'Request',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      ...(replyChannel ? { reply_channel: replyChannel } : {}),
      object_key: objectKey,
      operation,
      ...(oneway ? { oneway: true } : {}),
      payload: { arguments: args },
      ...(Object.keys(serviceContexts).length > 0 ? { service_contexts: serviceContexts } : {}),
    };
  },

  replyOk({ requestId, sourceOrbId, result = null }) {
    return {
      protocol: GIOP_PROTOCOL,
      type: 'Reply',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      reply_status: 'NO_EXCEPTION',
      payload: { result },
    };
  },

  replyForward({ requestId, sourceOrbId, forwardIor }) {
    return {
      protocol: GIOP_PROTOCOL,
      type: 'Reply',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      reply_status: 'LOCATION_FORWARD',
      payload: { forward_ior: forwardIor },
    };
  },

  replyError({ requestId, sourceOrbId, error }) {
    if (error instanceof OrbUserException) {
      return {
        protocol: GIOP_PROTOCOL,
        type: 'Reply',
        request_id: requestId,
        source_orb_id: sourceOrbId,
        reply_status: 'USER_EXCEPTION',
        payload: { exception: error.toWire() },
      };
    }
    const sysErr = error instanceof OrbSystemException
      ? error
      : new OrbSystemException('IDL:omg.org/CORBA/INTERNAL:1.0', error instanceof Error ? error.message : String(error));
    return {
      protocol: GIOP_PROTOCOL,
      type: 'Reply',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      reply_status: 'SYSTEM_EXCEPTION',
      payload: { exception: sysErr.toWire() },
    };
  },

  locateRequest({ requestId, sourceOrbId, replyChannel, objectKey }) {
    return {
      protocol: GIOP_PROTOCOL,
      type: 'LocateRequest',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      reply_channel: replyChannel,
      object_key: objectKey,
      payload: {},
    };
  },

  locateReply({ requestId, sourceOrbId, locateStatus, forwardIor = null }) {
    return {
      protocol: GIOP_PROTOCOL,
      type: 'LocateReply',
      request_id: requestId,
      source_orb_id: sourceOrbId,
      locate_status: locateStatus,
      payload: forwardIor ? { forward_ior: forwardIor } : {},
    };
  },
};

export class Ior {
  constructor(typeId, orbId, objectKey, channel, profiles = [], metadata = {}) {
    this.typeId = typeId;
    this.orbId = orbId;
    this.objectKey = objectKey;
    this.channel = channel;
    this.profiles = profiles;
    this.metadata = metadata;
  }

  encode() {
    const json = JSON.stringify({
      v: 1,
      type_id: this.typeId,
      orb_id: this.orbId,
      object_key: this.objectKey,
      channel: this.channel,
      profiles: this.profiles,
      metadata: this.metadata,
    });
    return IOR_PREFIX + toBase64Url(json);
  }

  toCorbaloc() {
    const p = this.profiles[0];
    const scheme = p?.scheme === 'https' ? 'reverbs' : 'reverb';
    const host = p?.host ?? '127.0.0.1';
    const port = p?.port ?? 8080;
    const authority = p?.app_key ? `${p.app_key}@${host}:${port}` : `${host}:${port}`;
    return `corbaloc:${scheme}://${authority}/${this.orbId}/${this.objectKey}`;
  }

  static parse(reference) {
    if (reference.startsWith(IOR_PREFIX)) {
      const json = fromBase64Url(reference.slice(IOR_PREFIX.length));
      const data = JSON.parse(json);
      return new Ior(
        String(data.type_id ?? 'IDL:omg.org/CORBA/Object:1.0'),
        String(data.orb_id ?? ''),
        String(data.object_key ?? ''),
        String(data.channel ?? ''),
        Array.isArray(data.profiles) ? data.profiles : [],
        data.metadata && typeof data.metadata === 'object' ? data.metadata : {},
      );
    }

    if (reference.startsWith('corbaloc:reverb://') || reference.startsWith('corbaloc:reverbs://')) {
      const isTls = reference.startsWith('corbaloc:reverbs://');
      const trimmed = reference.slice(isTls ? 'corbaloc:reverbs://'.length : 'corbaloc:reverb://'.length);
      const [authority, orbId, ...rest] = trimmed.split('/');
      const objectKey = rest.join('/');
      if (!authority || !orbId || !objectKey) {
        throw new OrbSystemException('IDL:omg.org/CORBA/INV_OBJREF:1.0', `Malformed corbaloc URI: ${reference}`);
      }

      let appKey = '';
      let hostPort = authority;
      if (authority.includes('@')) {
        const at = authority.indexOf('@');
        appKey = authority.slice(0, at);
        hostPort = authority.slice(at + 1);
      }

      const colon = hostPort.lastIndexOf(':');
      const host = colon >= 0 ? hostPort.slice(0, colon) : hostPort;
      const port = colon >= 0 ? Number(hostPort.slice(colon + 1)) : (isTls ? 443 : 8080);

      return new Ior(
        'IDL:omg.org/CORBA/Object:1.0',
        orbId,
        objectKey,
        `orb.node.${orbId}`,
        [{ transport: 'reverb', scheme: isTls ? 'https' : 'http', host, port, app_key: appKey }],
      );
    }

    throw new OrbSystemException('IDL:omg.org/CORBA/INV_OBJREF:1.0', `Unsupported reference: ${reference}`);
  }
}

function toBase64Url(input) {
  const bytes = new TextEncoder().encode(input);
  let bin = '';
  for (const b of bytes) bin += String.fromCharCode(b);
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function fromBase64Url(input) {
  const padded = input.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(input.length / 4) * 4, '=');
  const bin = atob(padded);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return new TextDecoder().decode(bytes);
}
