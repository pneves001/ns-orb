import { useEffect, useMemo, useState } from 'react';
import { createOrbFromInertiaProps, type InertiaOrbSharedProps, type Orb } from './index.ts';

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
