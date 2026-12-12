import type { App, Ref } from 'vue';
import type {
  Ior,
  Orb,
  OrbEvent,
  OrbEventListener,
  OrbProxy,
  OrbTransport,
  Servant,
} from '@nevessoftware/ns-orb-js';

export interface VueOrbReverbConfig {
  scheme?: 'http' | 'https';
  host?: string;
  port?: number;
  appId?: string;
  appKey: string;
  appSecret?: string;
  dispatchMode?: 'auto' | 'websocket' | 'http_trigger';
  authEndpoint?: string;
}

export interface VueOrbOptions {
  orbId?: string;
  orb?: Orb;
  transport?: OrbTransport;
  busName?: string;
  channelPrefix?: string;
  usePrivateChannels?: boolean;
  namingCorbaloc?: string | null;
  autoConnect?: boolean;
  reverb?: VueOrbReverbConfig;
}

export interface VueOrbPlugin {
  readonly orb: Orb;
  install(app: App): void;
}

export interface UseOrbReturn {
  orb: Orb;
  connected: Ref<boolean>;
  connecting: Ref<boolean>;
  error: Ref<Error | null>;
  connect(): Promise<void>;
  disconnect(): Promise<void>;
}

export interface UseOrbProxyOptions {
  orb?: Orb;
  fromNaming?: boolean;
  immediate?: boolean;
}

export interface UseOrbProxyReturn<T extends object> {
  proxy: Ref<OrbProxy<T> | null>;
  loading: Ref<boolean>;
  error: Ref<Error | null>;
  resolve(targetRef?: string): Promise<OrbProxy<T> | null>;
}

export interface UseOrbEventOptions {
  orb?: Orb;
  maxHistory?: number;
}

export interface UseOrbEventReturn<T = unknown> {
  lastEvent: Ref<OrbEvent<T> | null>;
  events: Ref<OrbEvent<T>[]>;
}

export interface UseOrbServantOptions {
  orb?: Orb;
}

export interface UseOrbServantReturn {
  ior: Ref<Ior | null>;
}

export declare const OrbSymbol: unique symbol;
export declare function createOrbFromConfig(config?: VueOrbOptions): Orb;
export declare function createVueOrbBindings(vueApi: unknown): {
  OrbSymbol: typeof OrbSymbol;
  createOrbPlugin(options?: VueOrbOptions): VueOrbPlugin;
  useOrb(options?: VueOrbOptions | null): UseOrbReturn;
  useOrbProxy<T extends object = Record<string, (...args: unknown[]) => unknown>>(
    reference: string,
    options?: UseOrbProxyOptions,
  ): UseOrbProxyReturn<T>;
  useOrbEvent<T = unknown>(
    topic: string,
    listener?: OrbEventListener<T> | null,
    options?: UseOrbEventOptions,
  ): UseOrbEventReturn<T>;
  useOrbServant(
    objectKey: string,
    interfaceId: string,
    implementation: Servant | object,
    options?: UseOrbServantOptions,
  ): UseOrbServantReturn;
};
