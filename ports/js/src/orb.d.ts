import type { AVStreamsManager } from './av_streams.d.ts';
import type { EventChannel } from './events.d.ts';
import type { NamingClient } from './naming.d.ts';
import type { PortableObjectAdapter, Servant } from './poa.d.ts';
import type { OrbTransport } from './transport.d.ts';
import type { GiopLocateStatus, Ior, IorProfile } from './wire.d.ts';

export declare class ObjectProxy {
  readonly orb: Orb;
  ior: Ior;
  constructor(orb: Orb, ior: Ior, maxForwards?: number);
  invoke<T = unknown>(
    operation: string,
    args?: unknown[],
    oneway?: boolean,
    timeoutMs?: number,
    serviceContexts?: Record<string, unknown>,
  ): Promise<T>;
  locate(timeoutMs?: number): Promise<GiopLocateStatus>;
}

export type AsyncMethods<T> = {
  [K in keyof T]: T[K] extends (...args: infer A) => infer R
    ? (...args: A) => Promise<Awaited<R>>
    : never;
};

export type OrbProxy<T extends object = Record<string, (...args: unknown[]) => unknown>> = AsyncMethods<T> & {
  readonly $proxy: ObjectProxy;
  readonly $ior: Ior;
  $invoke<R = unknown>(operation: string, args?: unknown[], oneway?: boolean): Promise<R>;
  $oneway(operation: string, ...args: unknown[]): Promise<void>;
  $locate(timeoutMs?: number): Promise<GiopLocateStatus>;
};

export declare function createOrbProxy<T extends object = Record<string, (...args: unknown[]) => unknown>>(
  objectProxy: ObjectProxy,
): OrbProxy<T>;

export interface OrbOptions {
  channelPrefix?: string;
  usePrivateChannels?: boolean;
  namingCorbaloc?: string | null;
  reverbProfile?: IorProfile | null;
}

export declare class Orb {
  readonly orbId: string;
  readonly transport: OrbTransport;
  readonly channelPrefix: string;
  readonly usePrivateChannels: boolean;
  readonly namingCorbaloc: string | null;
  readonly reverbProfile: IorProfile | null;
  readonly poa: PortableObjectAdapter;
  readonly nodeChannel: string;
  readonly replyChannel: string;
  readonly namingChannel: string;
  constructor(orbId: string, transport: OrbTransport, options?: OrbOptions);
  nodeChannelFor(orbId: string): string;
  init(): Promise<this>;
  shutdown(): Promise<void>;
  activateServant(objectKey: string, servantOrObject: Servant | object, interfaceId?: string): Ior;
  objectToString(objectKey: string): string;
  stringToObject(reference: string): ObjectProxy;
  proxyFor<T extends object = Record<string, (...args: unknown[]) => unknown>>(reference: string): OrbProxy<T>;
  resolveInitialReferences(identifier: string): ObjectProxy;
  naming(): NamingClient;
  events(): EventChannel;
  av(): AVStreamsManager;
  nextRequestId(): string;
}
