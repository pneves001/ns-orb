import { useEffect, useMemo, useState } from 'react';
import { createOrbFromInertiaProps, type InertiaOrbSharedProps, type Orb, type OrbEvent, type OrbEventListener } from './index.ts';

export interface UseOrbResult {
  orb: Orb;
  connected: boolean;
  error: Error | null;
}

/**
 * React hook for Inertia.js pages using Laravel Reverb + ns-orb.
 * Pass `usePage<{ orb: InertiaOrbSharedProps }>().props.orb`.
 */
export function useOrb(props: InertiaOrbSharedProps): UseOrbResult {
  const orb = useMemo(
    () => createOrbFromInertiaProps(props),
    [props.orbId, props.reverb.scheme, props.reverb.host, props.reverb.port, props.reverb.appKey],
  );
  const [connected, setConnected] = useState(false);
  const [error, setError] = useState<Error | null>(null);

  useEffect(() => {
    let active = true;
    orb
      .init()
      .then(() => {
        if (active) setConnected(true);
      })
      .catch((err: unknown) => {
        if (active) setError(err instanceof Error ? err : new Error(String(err)));
      });

    return () => {
      active = false;
      void orb.shutdown();
    };
  }, [orb]);

  return { orb, connected, error };
}

/**
 * Subscribe to live ORB EventChannel topics inside an Inertia React component.
 */
export function useOrbEvent<T = unknown>(
  orb: Orb | null,
  topic: string,
  listener: OrbEventListener<T>,
): OrbEvent<T> | null {
  const [lastEvent, setLastEvent] = useState<OrbEvent<T> | null>(null);

  useEffect(() => {
    if (!orb) return;
    let subId = '';
    let active = true;

    void orb.events().subscribe<T>(topic, async (evt) => {
      if (!active) return;
      setLastEvent(evt);
      await listener(evt);
    }).then((id) => {
      subId = id;
    });

    return () => {
      active = false;
      if (subId) orb.events().unsubscribe(subId);
    };
  }, [orb, topic]);

  return lastEvent;
}
