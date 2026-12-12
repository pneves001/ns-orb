export type GiopMessageType =
  | 'Request'
  | 'Reply'
  | 'CancelRequest'
  | 'LocateRequest'
  | 'LocateReply'
  | 'CloseConnection'
  | 'MessageError';

export type GiopReplyStatus =
  | 'NO_EXCEPTION'
  | 'USER_EXCEPTION'
  | 'SYSTEM_EXCEPTION'
  | 'LOCATION_FORWARD';

export type GiopLocateStatus =
  | 'UNKNOWN_OBJECT'
  | 'OBJECT_HERE'
  | 'OBJECT_FORWARD';

export interface GiopMessage {
  protocol: 'NS-GIOP/1.0';
  type: GiopMessageType;
  request_id: string;
  source_orb_id: string;
  reply_channel?: string;
  object_key?: string;
  operation?: string;
  oneway?: boolean;
  reply_status?: GiopReplyStatus;
  locate_status?: GiopLocateStatus;
  payload: Record<string, unknown>;
  service_contexts?: Record<string, unknown>;
}

export class OrbSystemException extends Error {
  readonly exceptionId: string;
  readonly minorCode: number;
  readonly completionStatus: string;

  constructor(
    exceptionId: string,
    message = '',
    minorCode = 0,
    completionStatus = 'COMPLETED_NO',
  ) {
    super(message || exceptionId);
    this.name = 'OrbSystemException';
    this.exceptionId = exceptionId;
    this.minorCode = minorCode;
    this.completionStatus = completionStatus;
  }
}

export class OrbUserException extends Error {
  readonly exceptionId: string;
  readonly fields: Record<string, unknown>;

  constructor(
    exceptionId: string,
    message = '',
    fields: Record<string, unknown> = {},
  ) {
    super(message || exceptionId);
    this.name = 'OrbUserException';
    this.exceptionId = exceptionId;
    this.fields = fields;
  }
}

export interface IorProfile {
  transport: string;
  scheme: 'http' | 'https';
  host: string;
  port: number;
  app_id?: string;
  app_key?: string;
}

export class Ior {
  static readonly PREFIX = 'NSIOR:';
  readonly typeId: string;
  readonly orbId: string;
  readonly objectKey: string;
  readonly channel: string;
  readonly profiles: IorProfile[];
  readonly metadata: Record<string, unknown>;

  constructor(
    typeId: string,
    orbId: string,
    objectKey: string,
    channel: string,
    profiles: IorProfile[] = [],
    metadata: Record<string, unknown> = {},
  ) {
    this.typeId = typeId;
    this.orbId = orbId;
    this.objectKey = objectKey;
    this.channel = channel;
    this.profiles = profiles;
    this.metadata = metadata;
  }

  encode(): string {
    const json = JSON.stringify({
      v: 1,
      type_id: this.typeId,
      orb_id: this.orbId,
      object_key: this.objectKey,
      channel: this.channel,
      profiles: this.profiles,
      metadata: this.metadata,
    });
    return Ior.PREFIX + toBase64Url(json);
  }

  toCorbaloc(): string {
    const p = this.profiles[0];
    const scheme = p?.scheme === 'https' ? 'reverbs' : 'reverb';
    const host = p?.host ?? '127.0.0.1';
    const port = p?.port ?? 8080;
    const authority = p?.app_key ? `${p.app_key}@${host}:${port}` : `${host}:${port}`;
    return `corbaloc:${scheme}://${authority}/${this.orbId}/${this.objectKey}`;
  }

  static parse(reference: string): Ior {
    if (reference.startsWith(Ior.PREFIX)) {
      const json = fromBase64Url(reference.slice(Ior.PREFIX.length));
      const data = JSON.parse(json) as Record<string, unknown>;
      return new Ior(
        String(data.type_id ?? 'IDL:omg.org/CORBA/Object:1.0'),
        String(data.orb_id ?? ''),
        String(data.object_key ?? ''),
        String(data.channel ?? ''),
        (data.profiles as IorProfile[]) ?? [],
        (data.metadata as Record<string, unknown>) ?? {},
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
        const [k, hp] = authority.split('@', 2);
        appKey = k;
        hostPort = hp;
      }

      const [host, portStr] = hostPort.split(':');
      const port = portStr ? Number(portStr) : isTls ? 443 : 8080;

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

function toBase64Url(input: string): string {
  const bytes = new TextEncoder().encode(input);
  let bin = '';
  for (const b of bytes) bin += String.fromCharCode(b);
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function fromBase64Url(input: string): string {
  const padded = input.replace(/-/g, '+').replace(/_/g, '/').padEnd(Math.ceil(input.length / 4) * 4, '=');
  const bin = atob(padded);
  const bytes = new Uint8Array(bin.length);
  for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
  return new TextDecoder().decode(bytes);
}
