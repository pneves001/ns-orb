export * from './wire.ts';
export * from './transport.ts';
export * from './orb.ts';
export * from './events.ts';
export * from './av_streams.ts';

import { Orb, type InertiaOrbSharedProps } from './orb.ts';
import { ReverbWebSocketTransport } from './transport.ts';

/**
 * Create a browser Orb instance directly from Inertia shared page props (`page.props.orb`).
 */
export function createOrbFromInertiaProps(props: InertiaOrbSharedProps): Orb {
  const orbId = props.orbId ?? `inertia-${Math.random().toString(36).slice(2, 8)}`;
  const transport = new ReverbWebSocketTransport({
    scheme: props.reverb.scheme ?? 'http',
    host: props.reverb.host ?? '127.0.0.1',
    port: props.reverb.port ?? 8080,
    appKey: props.reverb.appKey,
  });

  return new Orb(orbId, transport, props.channelPrefix ?? 'orb', props.namingCorbaloc ?? null);
}
