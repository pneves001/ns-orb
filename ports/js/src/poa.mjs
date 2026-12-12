import { GiopMessage, Ior, OrbSystemException } from './wire.mjs';

const FORBIDDEN_JS_OPS = new Set([
  'constructor',
  '__proto__',
  'prototype',
  'toString',
  'valueOf',
  'toLocaleString',
  'hasOwnProperty',
  'isPrototypeOf',
  'propertyIsEnumerable',
]);

/**
 * Wrap any plain JS/TS object or class instance as a CORBA-like Servant.
 */
export function defineServant(interfaceId, target, allowedOperations = null) {
  return {
    interfaceId,
    async dispatch(operation, args = [], context = {}) {
      if (
        typeof operation !== 'string' ||
        operation.startsWith('_') ||
        FORBIDDEN_JS_OPS.has(operation) ||
        (Array.isArray(allowedOperations) && !allowedOperations.includes(operation))
      ) {
        throw new OrbSystemException(
          'IDL:omg.org/CORBA/BAD_OPERATION:1.0',
          `Operation [${operation}] is forbidden or not allowlisted on [${interfaceId}].`,
        );
      }
      if (target && typeof target.dispatch === 'function' && Object.hasOwn(target, 'dispatch')) {
        return target.dispatch(operation, args, context);
      }
      if (target && typeof target[operation] === 'function') {
        const owner = Object.hasOwn(target, operation)
          ? target
          : Object.getPrototypeOf(target);
        if (owner && owner !== Object.prototype && Object.hasOwn(owner, operation)) {
          return target[operation](...args);
        }
      }
      throw new OrbSystemException(
        'IDL:omg.org/CORBA/BAD_OPERATION:1.0',
        `Operation [${operation}] not implemented on [${interfaceId}].`,
      );
    },
  };
}

export class PortableObjectAdapter {
  #servants = new Map();
  #forwards = new Map();

  constructor(orbId, nodeChannel, reverbProfile = null) {
    this.orbId = orbId;
    this.nodeChannel = nodeChannel;
    this.reverbProfile = reverbProfile;
  }

  activateObject(objectKey, servantOrObject, interfaceId = `IDL:App/${objectKey}:1.0`) {
    const servant = typeof servantOrObject?.dispatch === 'function' && servantOrObject?.interfaceId
      ? servantOrObject
      : defineServant(interfaceId, servantOrObject);

    this.#servants.set(objectKey, servant);
    this.#forwards.delete(objectKey);
    return this.createIor(objectKey, servant.interfaceId);
  }

  deactivateObject(objectKey) {
    this.#servants.delete(objectKey);
  }

  registerForward(objectKey, targetIor) {
    this.#forwards.set(objectKey, targetIor);
  }

  findServant(objectKey) {
    return this.#servants.get(objectKey) ?? null;
  }

  createIor(objectKey, typeId = 'IDL:omg.org/CORBA/Object:1.0') {
    return new Ior(
      typeId,
      this.orbId,
      objectKey,
      this.nodeChannel,
      this.reverbProfile ? [this.reverbProfile] : [],
    );
  }

  async handleGiopMessage(msg) {
    if (msg.type === 'LocateRequest') {
      if (this.#forwards.has(msg.object_key)) {
        return GiopMessage.locateReply({
          requestId: msg.request_id,
          sourceOrbId: this.orbId,
          locateStatus: 'OBJECT_FORWARD',
          forwardIor: this.#forwards.get(msg.object_key),
        });
      }
      return GiopMessage.locateReply({
        requestId: msg.request_id,
        sourceOrbId: this.orbId,
        locateStatus: this.#servants.has(msg.object_key) ? 'OBJECT_HERE' : 'UNKNOWN_OBJECT',
      });
    }

    if (msg.type !== 'Request') return null;

    if (this.#forwards.has(msg.object_key)) {
      if (msg.oneway) return null;
      return GiopMessage.replyForward({
        requestId: msg.request_id,
        sourceOrbId: this.orbId,
        forwardIor: this.#forwards.get(msg.object_key),
      });
    }

    const servant = this.#servants.get(msg.object_key);
    if (!servant) {
      if (msg.oneway) return null;
      return GiopMessage.replyError({
        requestId: msg.request_id,
        sourceOrbId: this.orbId,
        error: new OrbSystemException(
          'IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0',
          `Object [${msg.object_key}] is not activated on ORB [${this.orbId}].`,
        ),
      });
    }

    try {
      const args = Array.isArray(msg.payload?.arguments) ? msg.payload.arguments : [];
      const result = await servant.dispatch(msg.operation, args, msg.service_contexts ?? {});
      if (msg.oneway) return null;
      return GiopMessage.replyOk({
        requestId: msg.request_id,
        sourceOrbId: this.orbId,
        result,
      });
    } catch (error) {
      if (msg.oneway) return null;
      return GiopMessage.replyError({
        requestId: msg.request_id,
        sourceOrbId: this.orbId,
        error,
      });
    }
  }
}
