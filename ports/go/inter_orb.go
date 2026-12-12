package nsorb

import (
	"context"
	"sync"
	"time"
)

type OrbPeer struct {
	Alias         string
	OrbID         string
	ChannelPrefix string
	Transport     Transport
}

type InterOrbBridge struct {
	localOrb      *Orb
	bridgeChannel string

	mu    sync.RWMutex
	peers map[string]OrbPeer
}

func NewInterOrbBridge(localOrb *Orb, bridgeChannel string) *InterOrbBridge {
	if bridgeChannel == "" {
		bridgeChannel = "orb.inter"
	}
	return &InterOrbBridge{
		localOrb:      localOrb,
		bridgeChannel: bridgeChannel,
		peers:         make(map[string]OrbPeer),
	}
}

func (b *InterOrbBridge) RegisterPeer(peer OrbPeer) {
	b.mu.Lock()
	b.peers[peer.Alias] = peer
	b.mu.Unlock()
}

func (b *InterOrbBridge) Start(ctx context.Context) error {
	b.localOrb.ActivateServant("InterOrbBridge", &bridgeControlServant{bridge: b})
	err := b.localOrb.Transport.Subscribe(b.bridgeChannel, func(msg GiopMessage) {
		go func() {
			if reply := b.localOrb.POA.HandleGiop(ctx, msg); reply != nil && msg.ReplyChannel != "" {
				_ = b.localOrb.Transport.Publish(ctx, msg.ReplyChannel, *reply)
			}
		}()
	})
	if err != nil {
		return err
	}
	return b.localOrb.Init(ctx)
}

func (b *InterOrbBridge) PingPeer(ctx context.Context, alias string) (any, error) {
	b.mu.RLock()
	peer, ok := b.peers[alias]
	b.mu.RUnlock()
	if !ok {
		return nil, NewSystemException(ErrInvObjref, "unknown peer: "+alias)
	}
	if err := peer.Transport.Connect(ctx); err != nil {
		return nil, err
	}
	req := NewGiopRequest(b.localOrb.NextRequestID(), b.localOrb.OrbID, b.localOrb.ReplyChannel(), "InterOrbBridge", "ping", nil, false)
	reply, err := peer.Transport.Request(ctx, peer.ChannelPrefix+".node."+peer.OrbID, b.localOrb.ReplyChannel(), req, 5*time.Second)
	if err != nil {
		return nil, err
	}
	return reply.Payload["result"], nil
}

type bridgeControlServant struct {
	bridge *InterOrbBridge
}

func (s *bridgeControlServant) InterfaceID() string {
	return "IDL:NevesSoftware/Orb/InterOrbBridge:1.0"
}

func (s *bridgeControlServant) Dispatch(_ context.Context, operation string, _ []any) (any, error) {
	if operation == "ping" {
		s.bridge.mu.RLock()
		aliases := make([]string, 0, len(s.bridge.peers))
		for k := range s.bridge.peers {
			aliases = append(aliases, k)
		}
		s.bridge.mu.RUnlock()
		return map[string]any{"orb_id": s.bridge.localOrb.OrbID, "peers": aliases}, nil
	}
	return nil, NewSystemException(ErrBadOperation, operation)
}
