import type { Orb } from './orb.d.ts';
import type { OrbTransport } from './transport.d.ts';

export interface OrbPeerConfig {
  alias: string;
  orbId: string;
  channelPrefix?: string;
  transport: OrbTransport;
}

export declare class InterOrbBridge {
  readonly localOrb: Orb;
  readonly bridgeChannel: string;
  constructor(localOrb: Orb, bridgeChannel?: string);
  registerPeer(peer: OrbPeerConfig): void;
  start(): Promise<void>;
  pingPeer(alias: string): Promise<unknown>;
}
