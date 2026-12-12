import { onMounted, onUnmounted, ref, type Ref } from 'vue';
import { createOrbFromInertiaProps, type InertiaOrbSharedProps, type Orb } from './index.ts';

export interface UseVueOrbResult {
  orb: Orb;
  connected: Ref<boolean>;
  error: Ref<Error | null>;
}

/**
 * Vue 3 composable for Inertia.js pages using Laravel Reverb + ns-orb.
 * Pass `usePage().props.orb`.
 */
export function useOrb(props: InertiaOrbSharedProps): UseVueOrbResult {
  const orb = createOrbFromInertiaProps(props);
  const connected = ref(false);
  const error = ref<Error | null>(null);

  onMounted(async () => {
    try {
      await orb.init();
      connected.value = true;
    } catch (err) {
      error.value = err instanceof Error ? err : new Error(String(err));
    }
  });

  onUnmounted(() => {
    void orb.shutdown();
  });

  return { orb, connected, error };
}
