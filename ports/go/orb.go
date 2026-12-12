package nsorb

import (
	"context"
	"fmt"
	"sync/atomic"
	"time"
)

type Orb struct {
	OrbID         string
	ChannelPrefix string
	Transport     Transport
	POA           *PortableObjectAdapter
	ReverbProfile map[string]any
	seq           atomic.Uint64
}

func NewOrb(orbID string, transport Transport, reverbProfile map[string]any) *Orb {
	nodeCh := "orb.node." + orbID
	return &Orb{
		OrbID:         orbID,
		ChannelPrefix: "orb",
		Transport:     transport,
		POA:           NewPOA(orbID, nodeCh, reverbProfile),
		ReverbProfile: reverbProfile,
	}
}

func (o *Orb) NodeChannel() string   { return o.ChannelPrefix + ".node." + o.OrbID }
func (o *Orb) ReplyChannel() string  { return o.ChannelPrefix + ".reply." + o.OrbID }
func (o *Orb) NamingChannel() string { return o.ChannelPrefix + ".naming" }

func (o *Orb) Init(ctx context.Context) error {
	err := o.Transport.Subscribe(o.NodeChannel(), func(msg GiopMessage) {
		go func() {
			if reply := o.POA.HandleGiop(ctx, msg); reply != nil && msg.ReplyChannel != "" {
				_ = o.Transport.Publish(ctx, msg.ReplyChannel, *reply)
			}
		}()
	})
	if err != nil {
		return err
	}
	_ = o.Transport.Subscribe(o.ReplyChannel(), func(GiopMessage) {})
	return o.Transport.Connect(ctx)
}

func (o *Orb) ActivateServant(objectKey string, servant Servant) Ior {
	return o.POA.ActivateObject(objectKey, servant)
}

func (o *Orb) StringToObject(ref string) (*ObjectProxy, error) {
	ior, err := ParseIor(ref)
	if err != nil {
		return nil, err
	}
	return &ObjectProxy{orb: o, ior: ior}, nil
}

func (o *Orb) NextRequestID() string {
	return fmt.Sprintf("%s-%d-%d", o.OrbID, o.seq.Add(1), time.Now().UnixNano())
}

func (o *Orb) Events() *EventChannel {
	return NewEventChannel(o.OrbID, o.Transport, o.ChannelPrefix+".event")
}

type ObjectProxy struct {
	orb *Orb
	ior Ior
}

func (p *ObjectProxy) Invoke(ctx context.Context, operation string, args []any) (any, error) {
	for forwards := 3; forwards >= 0; forwards-- {
		targetCh := p.ior.Channel
		if targetCh == "" {
			targetCh = p.orb.ChannelPrefix + ".node." + p.ior.OrbID
		}
		req := NewGiopRequest(p.orb.NextRequestID(), p.orb.OrbID, p.orb.ReplyChannel(), p.ior.ObjectKey, operation, args, false)
		reply, err := p.orb.Transport.Request(ctx, targetCh, p.orb.ReplyChannel(), req, 10*time.Second)
		if err != nil {
			return nil, err
		}
		switch reply.ReplyStatus {
		case "LOCATION_FORWARD":
			fwd, _ := reply.Payload["forward_ior"].(string)
			nextIor, err := ParseIor(fwd)
			if err != nil {
				return nil, err
			}
			p.ior = nextIor
		case "USER_EXCEPTION", "SYSTEM_EXCEPTION":
			ex, _ := reply.Payload["exception"].(map[string]any)
			id, _ := ex["exception_id"].(string)
			msg, _ := ex["message"].(string)
			if reply.ReplyStatus == "USER_EXCEPTION" {
				fields, _ := ex["fields"].(map[string]any)
				return nil, NewUserException(id, msg, fields)
			}
			return nil, NewSystemException(id, msg)
		default:
			return reply.Payload["result"], nil
		}
	}
	return nil, NewSystemException(ErrTransient, "exceeded LOCATION_FORWARD hops")
}

func (p *ObjectProxy) InvokeOneway(ctx context.Context, operation string, args []any) error {
	targetCh := p.ior.Channel
	if targetCh == "" {
		targetCh = p.orb.ChannelPrefix + ".node." + p.ior.OrbID
	}
	req := NewGiopRequest(p.orb.NextRequestID(), p.orb.OrbID, "", p.ior.ObjectKey, operation, args, true)
	return p.orb.Transport.Publish(ctx, targetCh, req)
}
