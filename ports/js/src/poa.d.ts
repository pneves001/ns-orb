import type { GiopEnvelope, Ior, IorProfile } from './wire.d.ts';

export interface Servant {
  readonly interfaceId: string;
  dispatch(operation: string, args?: unknown[], context?: Record<string, unknown>): Promise<unknown> | unknown;
}

export declare function defineServant<T extends object>(interfaceId: string, target: T): Servant;

export declare class PortableObjectAdapter {
  readonly orbId: string;
  readonly nodeChannel: string;
  readonly reverbProfile: IorProfile | null;
  constructor(orbId: string, nodeChannel: string, reverbProfile?: IorProfile | null);
  activateObject(objectKey: string, servantOrObject: Servant | object, interfaceId?: string): Ior;
  deactivateObject(objectKey: string): void;
  registerForward(objectKey: string, targetIor: string): void;
  findServant(objectKey: string): Servant | null;
  createIor(objectKey: string, typeId?: string): Ior;
  handleGiopMessage(msg: GiopEnvelope): Promise<GiopEnvelope | null>;
}
