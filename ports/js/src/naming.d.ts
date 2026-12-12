import type { ObjectProxy, Orb, OrbProxy } from './orb.d.ts';
import type { Servant } from './poa.d.ts';

export interface NamingBindingRecord {
  name: string;
  kind: string;
  type: string;
  ior: string;
}

export declare class NamingService {
  static readonly NOT_FOUND: string;
  static readonly ALREADY_BOUND: string;
  static readonly INVALID_NAME: string;
  bind(name: string, ior: string, kind?: string): void;
  rebind(name: string, ior: string, kind?: string): void;
  unbind(name: string): void;
  resolve(name: string): string;
  list(prefix?: string): Record<string, NamingBindingRecord>;
}

export declare class NamingServant implements Servant {
  readonly interfaceId: string;
  readonly service: NamingService;
  constructor(service?: NamingService);
  dispatch(operation: string, args?: unknown[]): unknown;
}

export declare class NamingClient {
  readonly orb: Orb;
  readonly proxy: ObjectProxy;
  constructor(orb: Orb, proxy: ObjectProxy);
  bind(name: string, ior: string, kind?: string): Promise<void>;
  rebind(name: string, ior: string, kind?: string): Promise<void>;
  unbind(name: string): Promise<void>;
  resolveIor(name: string): Promise<string>;
  resolve(name: string): Promise<ObjectProxy>;
  resolveProxy<T extends object = Record<string, (...args: unknown[]) => unknown>>(name: string): Promise<OrbProxy<T>>;
  list(prefix?: string): Promise<Record<string, NamingBindingRecord>>;
}
