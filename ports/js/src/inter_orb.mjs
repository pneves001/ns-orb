import { defineServant } from './poa.mjs';
import { GiopMessage, OrbSystemException } from './wire.mjs';

export class InterOrbBridge {
  #peers = new Map();

  constructor(localOrb, bridgeChannel = 'orb.inter') {
    this.localOrb = localOrb;
    this.bridgeChannel = bridgeChannel;
  }

  registerPeer(peer) {
    this.#peers.set(peer.alias, {
      channelPrefix: 'orb',
      ...peer,
    });
  }

  async start() {
    this.localOrb.activateServant(
      'InterOrbBridge',
      defineServant('IDL:NevesSoftware/Orb/InterOrbBridge:1.0', {
        ping: () => ({
          orb_id: this.localOrb.orbId,
          peers: [...this.#peers.keys()],
        }),
        peers: () => Object.fromEntries(this.#peers.entries()),
      }),
    );

    await this.localOrb.transport.subscribe(this.bridgeChannel, async (msg) => {
      if (msg.type !== 'Request') return;
      const targetOrbId = msg.service_contexts?.target_orb_id;
      if (targetOrbId && targetOrbId !== this.localOrb.orbId) {
        const peer = [...this.#peers.values()].find((p) => p.orbId === targetOrbId);
        if (peer) {
          const targetCh = `${peer.channelPrefix}.node.${peer.orbId}`;
          const replyCh = msg.reply_channel || this.localOrb.replyChannel;
          const reply = await peer.transport.request(targetCh, replyCh, msg);
          if (msg.reply_channel) {
            await this.localOrb.transport.publish(msg.reply_channel, reply);
          }
          return;
        }
      }
      const reply = await this.localOrb.poa.handleGiopMessage(msg);
      if (reply && msg.reply_channel) {
        await this.localOrb.transport.publish(msg.reply_channel, reply);
      }
    });

    await this.localOrb.init();
  }

  async pingPeer(alias) {
    const peer = this.#peers.get(alias);
    if (!peer) {
      throw new OrbSystemException('IDL:omg.org/CORBA/INV_OBJREF:1.0', `Unknown peer [${alias}].`);
    }
    await peer.transport.connect();
    const req = GiopMessage.request({
      requestId: this.localOrb.nextRequestId(),
      sourceOrbId: this.localOrb.orbId,
      replyChannel: this.localOrb.replyChannel,
      objectKey: 'InterOrbBridge',
      operation: 'ping',
    });
    const reply = await peer.transport.request(
      `${peer.channelPrefix}.node.${peer.orbId}`,
      this.localOrb.replyChannel,
      req,
    );
    return reply.payload?.result;
  }
}
