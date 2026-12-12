package nsorb

import (
	"context"
	"sync"
)

type Servant interface {
	InterfaceID() string
	Dispatch(ctx context.Context, operation string, args []any) (any, error)
}

type PortableObjectAdapter struct {
	orbID         string
	nodeChannel   string
	reverbProfile map[string]any

	mu       sync.RWMutex
	servants map[string]Servant
	forwards map[string]string
}

func NewPOA(orbID, nodeChannel string, reverbProfile map[string]any) *PortableObjectAdapter {
	return &PortableObjectAdapter{
		orbID:         orbID,
		nodeChannel:   nodeChannel,
		reverbProfile: reverbProfile,
		servants:      make(map[string]Servant),
		forwards:      make(map[string]string),
	}
}

func (p *PortableObjectAdapter) ActivateObject(objectKey string, servant Servant) Ior {
	p.mu.Lock()
	p.servants[objectKey] = servant
	delete(p.forwards, objectKey)
	p.mu.Unlock()
	return p.CreateIOR(objectKey, servant.InterfaceID())
}

func (p *PortableObjectAdapter) CreateIOR(objectKey, typeID string) Ior {
	var profiles []map[string]any
	if p.reverbProfile != nil {
		profiles = []map[string]any{p.reverbProfile}
	}
	return Ior{
		V:         1,
		TypeID:    typeID,
		OrbID:     p.orbID,
		ObjectKey: objectKey,
		Channel:   p.nodeChannel,
		Profiles:  profiles,
	}
}

func (p *PortableObjectAdapter) HandleGiop(ctx context.Context, msg GiopMessage) *GiopMessage {
	if msg.Type != "Request" {
		return nil
	}

	p.mu.RLock()
	fwd, isFwd := p.forwards[msg.ObjectKey]
	servant := p.servants[msg.ObjectKey]
	p.mu.RUnlock()

	if isFwd {
		if msg.Oneway {
			return nil
		}
		reply := GiopMessage{
			Protocol:    GiopProtocol,
			Type:        "Reply",
			RequestID:   msg.RequestID,
			SourceOrbID: p.orbID,
			ReplyStatus: "LOCATION_FORWARD",
			Payload:     map[string]any{"forward_ior": fwd},
		}
		return &reply
	}

	if servant == nil {
		if msg.Oneway {
			return nil
		}
		reply := NewGiopReplyError(msg.RequestID, p.orbID, NewSystemException(ErrObjectNotExist, "unknown object: "+msg.ObjectKey))
		return &reply
	}

	args, _ := msg.Payload["arguments"].([]any)
	res, err := servant.Dispatch(ctx, msg.Operation, args)
	if msg.Oneway {
		return nil
	}
	if err != nil {
		reply := NewGiopReplyError(msg.RequestID, p.orbID, err)
		return &reply
	}
	reply := NewGiopReplyOK(msg.RequestID, p.orbID, res)
	return &reply
}
