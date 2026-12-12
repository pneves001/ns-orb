export * from '@nevessoftware/ns-orb-js';
export * from './bindings.d.ts';

import type {
  Orb,
  OrbEventListener,
  Servant,
} from '@nevessoftware/ns-orb-js';
import type {
  OrbSymbol,
  UseOrbEventOptions,
  UseOrbEventReturn,
  UseOrbProxyOptions,
  UseOrbProxyReturn,
  UseOrbReturn,
  UseOrbServantOptions,
  UseOrbServantReturn,
  UseOrbStreamOptions,
  UseOrbStreamReturn,
  VueOrbOptions,
  VueOrbPlugin,
} from './bindings.d.ts';

export declare const OrbSymbol: typeof OrbSymbol;
export declare function createOrbPlugin(options?: VueOrbOptions): VueOrbPlugin;
export declare function useOrb(options?: VueOrbOptions | null): UseOrbReturn;
export declare function useOrbProxy<T extends object = Record<string, (...args: unknown[]) => unknown>>(
  reference: string,
  options?: UseOrbProxyOptions,
): UseOrbProxyReturn<T>;
export declare function useOrbEvent<T = unknown>(
  topic: string,
  listener?: OrbEventListener<T> | null,
  options?: UseOrbEventOptions,
): UseOrbEventReturn<T>;
export declare function useOrbServant(
  objectKey: string,
  interfaceId: string,
  implementation: Servant | object,
  options?: UseOrbServantOptions,
): UseOrbServantReturn;
export declare function useOrbStream(options?: UseOrbStreamOptions): UseOrbStreamReturn;
