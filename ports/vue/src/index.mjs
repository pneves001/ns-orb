import { inject, onMounted, onUnmounted, ref } from 'vue';
import { createOrbFromConfig, createVueOrbBindings } from './bindings.mjs';

export * from '@nevessoftware/ns-orb-js';
export { createOrbFromConfig, createVueOrbBindings };

const bindings = createVueOrbBindings({ ref, inject, onMounted, onUnmounted });

export const {
  OrbSymbol,
  createOrbPlugin,
  useOrb,
  useOrbProxy,
  useOrbEvent,
  useOrbServant,
  useOrbStream,
} = bindings;
