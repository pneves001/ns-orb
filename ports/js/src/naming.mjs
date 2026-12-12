import { OrbSystemException, OrbUserException } from './wire.mjs';

export class NamingService {
  static NOT_FOUND = 'IDL:omg.org/CosNaming/NamingContext/NotFound:1.0';
  static ALREADY_BOUND = 'IDL:omg.org/CosNaming/NamingContext/AlreadyBound:1.0';
  static INVALID_NAME = 'IDL:omg.org/CosNaming/NamingContext/InvalidName:1.0';

  #bindings = new Map();

  bind(name, ior, kind = 'object') {
    const norm = this.#normalize(name);
    if (this.#bindings.has(norm)) {
      throw new OrbUserException(NamingService.ALREADY_BOUND, `Name [${norm}] is already bound.`, { name: norm });
    }
    this.#bindings.set(norm, { name: norm, kind, type: 'object', ior });
  }

  rebind(name, ior, kind = 'object') {
    const norm = this.#normalize(name);
    this.#bindings.set(norm, { name: norm, kind, type: 'object', ior });
  }

  unbind(name) {
    const norm = this.#normalize(name);
    if (!this.#bindings.delete(norm)) {
      throw new OrbUserException(NamingService.NOT_FOUND, `Name [${norm}] not found.`, { name: norm });
    }
  }

  resolve(name) {
    const norm = this.#normalize(name);
    const rec = this.#bindings.get(norm);
    if (!rec || typeof rec.ior !== 'string') {
      throw new OrbUserException(NamingService.NOT_FOUND, `Object binding [${norm}] not found.`, { name: norm });
    }
    return rec.ior;
  }

  list(prefix = '') {
    const norm = prefix.replace(/^\/+|\/+$/g, '');
    const out = {};
    for (const [k, v] of this.#bindings.entries()) {
      if (!norm || k === norm || k.startsWith(`${norm}/`)) {
        out[k] = v;
      }
    }
    return out;
  }

  #normalize(name) {
    const trimmed = String(name).trim().replace(/^\/+|\/+$/g, '');
    if (!trimmed || trimmed.includes('//')) {
      throw new OrbUserException(NamingService.INVALID_NAME, `Invalid CosNaming path: [${name}].`, { name });
    }
    return trimmed;
  }
}

export class NamingServant {
  interfaceId = 'IDL:omg.org/CosNaming/NamingContext:1.0';

  constructor(service = new NamingService()) {
    this.service = service;
  }

  dispatch(operation, args = []) {
    switch (operation) {
      case 'bind':
        this.service.bind(String(args[0] ?? ''), String(args[1] ?? ''), String(args[2] ?? 'object'));
        return true;
      case 'rebind':
        this.service.rebind(String(args[0] ?? ''), String(args[1] ?? ''), String(args[2] ?? 'object'));
        return true;
      case 'unbind':
        this.service.unbind(String(args[0] ?? ''));
        return true;
      case 'resolve':
        return this.service.resolve(String(args[0] ?? ''));
      case 'list':
        return this.service.list(String(args[0] ?? ''));
      default:
        throw new OrbSystemException('IDL:omg.org/CORBA/BAD_OPERATION:1.0', `Unknown naming op: ${operation}`);
    }
  }
}

export class NamingClient {
  constructor(orb, proxy) {
    this.orb = orb;
    this.proxy = proxy;
  }

  async bind(name, ior, kind = 'object') {
    await this.proxy.invoke('bind', [name, ior, kind]);
  }

  async rebind(name, ior, kind = 'object') {
    await this.proxy.invoke('rebind', [name, ior, kind]);
  }

  async unbind(name) {
    await this.proxy.invoke('unbind', [name]);
  }

  async resolveIor(name) {
    return String(await this.proxy.invoke('resolve', [name]));
  }

  async resolve(name) {
    return this.orb.stringToObject(await this.resolveIor(name));
  }

  async resolveProxy(name) {
    return this.orb.proxyFor(await this.resolveIor(name));
  }

  async list(prefix = '') {
    return (await this.proxy.invoke('list', [prefix])) ?? {};
  }
}
