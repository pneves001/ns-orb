export declare const GIOP_PROTOCOL = 'NS-GIOP/1.0';
export declare const IOR_PREFIX = 'NSIOR:';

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

export interface GiopEnvelope {
  protocol: string;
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

export interface IorProfile {
  transport: string;
  scheme: 'http' | 'https';
  host: string;
  port: number;
  app_id?: string;
  app_key?: string;
}

export declare class OrbSystemException extends Error {
  readonly exceptionId: string;
  readonly minorCode: number;
  readonly completionStatus: string;
  constructor(exceptionId: string, message?: string, minorCode?: number, completionStatus?: string);
  toWire(): Record<string, unknown>;
  static fromWire(data?: Record<string, unknown>): OrbSystemException;
}

export declare class OrbUserException extends Error {
  readonly exceptionId: string;
  readonly fields: Record<string, unknown>;
  constructor(exceptionId: string, message?: string, fields?: Record<string, unknown>);
  toWire(): Record<string, unknown>;
  static fromWire(data?: Record<string, unknown>): OrbUserException;
}

export declare const GiopMessage: {
  request(params: {
    requestId: string;
    sourceOrbId: string;
    replyChannel?: string;
    objectKey: string;
    operation: string;
    arguments?: unknown[];
    oneway?: boolean;
    serviceContexts?: Record<string, unknown>;
  }): GiopEnvelope;
  replyOk(params: { requestId: string; sourceOrbId: string; result?: unknown }): GiopEnvelope;
  replyForward(params: { requestId: string; sourceOrbId: string; forwardIor: string }): GiopEnvelope;
  replyError(params: { requestId: string; sourceOrbId: string; error: unknown }): GiopEnvelope;
  locateRequest(params: {
    requestId: string;
    sourceOrbId: string;
    replyChannel: string;
    objectKey: string;
  }): GiopEnvelope;
  locateReply(params: {
    requestId: string;
    sourceOrbId: string;
    locateStatus: GiopLocateStatus;
    forwardIor?: string | null;
  }): GiopEnvelope;
};

export declare class Ior {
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
    profiles?: IorProfile[],
    metadata?: Record<string, unknown>,
  );
  encode(): string;
  toCorbaloc(): string;
  static parse(reference: string): Ior;
}
