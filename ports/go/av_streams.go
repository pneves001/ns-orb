package nsorb

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"sync"
	"sync/atomic"
	"time"
)

type QoS struct {
	FlowName    string            `json:"flow_name"`
	MediaType   string            `json:"media_type"`
	Codec       string            `json:"codec"`
	BitrateKbps int               `json:"bitrate_kbps"`
	SampleRate  int               `json:"sample_rate"`
	Channels    int               `json:"channels"`
	Width       int               `json:"width"`
	Height      int               `json:"height"`
	FPS         int               `json:"fps"`
	Params      map[string]string `json:"params,omitempty"`
}

type StreamQoS struct {
	StreamName string `json:"stream_name"`
	Flows      []QoS  `json:"flows"`
}

type MediaFrame struct {
	StreamID    string         `json:"stream_id"`
	FlowName    string         `json:"flow_name"`
	MediaType   string         `json:"media_type"`
	Sequence    int64          `json:"sequence"`
	TimestampMs int64          `json:"timestamp_ms"`
	Codec       string         `json:"codec"`
	Keyframe    bool           `json:"keyframe"`
	DataBase64  string         `json:"data_base64"`
	Metadata    map[string]any `json:"metadata,omitempty"`
}

func NewMediaFrame(streamID, flowName, mediaType string, seq int64, codec string, rawBytes []byte, keyframe bool) MediaFrame {
	return MediaFrame{
		StreamID:    streamID,
		FlowName:    flowName,
		MediaType:   mediaType,
		Sequence:    seq,
		TimestampMs: time.Now().UnixMilli(),
		Codec:       codec,
		Keyframe:    keyframe,
		DataBase64:  base64.StdEncoding.EncodeToString(rawBytes),
	}
}

type VDev struct {
	DeviceName string
	mu         sync.RWMutex
	flows      map[string]QoS
}

func NewVDev(deviceName string, qos StreamQoS) *VDev {
	m := make(map[string]QoS)
	for _, f := range qos.Flows {
		m[f.FlowName] = f
	}
	return &VDev{DeviceName: deviceName, flows: m}
}

func (v *VDev) InterfaceID() string { return "IDL:omg.org/AVStreams/VDev:1.0" }
func (v *VDev) Dispatch(_ context.Context, op string, args []any) (any, error) {
	switch op {
	case "setFormat":
		flow, _ := args[0].(string)
		codec, _ := args[1].(string)
		v.mu.Lock()
		q := v.flows[flow]
		q.FlowName = flow
		q.Codec = codec
		v.flows[flow] = q
		v.mu.Unlock()
		return true, nil
	case "getFormat":
		flow, _ := args[0].(string)
		v.mu.RLock()
		codec := v.flows[flow].Codec
		v.mu.RUnlock()
		return codec, nil
	default:
		return nil, NewSystemException(ErrBadOperation, op)
	}
}

type StreamEndPoint struct {
	Orb        *Orb
	StreamID   string
	Role       string
	QoS        StreamQoS
	State      string
	mu         sync.RWMutex
	buffers    map[string][]MediaFrame
	subscribed map[string]bool
}

func NewStreamEndPoint(orb *Orb, streamID, role string, qos StreamQoS) *StreamEndPoint {
	return &StreamEndPoint{
		Orb:        orb,
		StreamID:   streamID,
		Role:       role,
		QoS:        qos,
		State:      "CREATED",
		buffers:    make(map[string][]MediaFrame),
		subscribed: make(map[string]bool),
	}
}

func (s *StreamEndPoint) InterfaceID() string {
	return "IDL:omg.org/AVStreams/StreamEndPoint_" + s.Role + ":1.0"
}

func (s *StreamEndPoint) FlowChannel(flowName string) string {
	return "orb.av.stream." + s.StreamID + "." + flowName
}

func (s *StreamEndPoint) PushFrame(ctx context.Context, frame MediaFrame) error {
	if s.Role == "A" {
		req := NewGiopRequest(
			fmt.Sprintf("%s-%s-%d", s.StreamID, frame.FlowName, frame.Sequence),
			s.Orb.OrbID, "", "StreamEndPoint_"+s.StreamID+"_B", "pushFrame", []any{frame}, true,
		)
		return s.Orb.Transport.Publish(ctx, s.FlowChannel(frame.FlowName), req)
	}
	s.ingestFrame(frame)
	return nil
}

func (s *StreamEndPoint) PullFrames(flowName string, limit int) []MediaFrame {
	s.mu.RLock()
	defer s.mu.RUnlock()
	list := s.buffers[flowName]
	if limit > 0 && len(list) > limit {
		return append([]MediaFrame(nil), list[len(list)-limit:]...)
	}
	return append([]MediaFrame(nil), list...)
}

func (s *StreamEndPoint) ingestFrame(frame MediaFrame) {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.State == "PAUSED" || s.State == "DESTROYED" {
		return
	}
	list := append(s.buffers[frame.FlowName], frame)
	if len(list) > 250 {
		list = list[len(list)-250:]
	}
	s.buffers[frame.FlowName] = list
}

func (s *StreamEndPoint) Dispatch(_ context.Context, op string, args []any) (any, error) {
	switch op {
	case "connect":
		if len(args) > 1 {
			b, _ := json.Marshal(args[1])
			_ = json.Unmarshal(b, &s.QoS)
		}
		if s.Role == "B" {
			for _, f := range s.QoS.Flows {
				ch := s.FlowChannel(f.FlowName)
				s.mu.Lock()
				already := s.subscribed[ch]
				s.subscribed[ch] = true
				s.mu.Unlock()
				if !already {
					_ = s.Orb.Transport.Subscribe(ch, func(msg GiopMessage) {
						rawArgs, _ := msg.Payload["arguments"].([]any)
						if len(rawArgs) == 0 {
							return
						}
						b, _ := json.Marshal(rawArgs[0])
						var frame MediaFrame
						if json.Unmarshal(b, &frame) == nil {
							s.ingestFrame(frame)
						}
					})
				}
			}
		}
		s.State = "BOUND"
		return true, nil
	case "start", "resume":
		s.State = "STARTED"
		return nil, nil
	case "pause":
		s.State = "PAUSED"
		return nil, nil
	case "stop":
		s.State = "STOPPED"
		return nil, nil
	case "pushFrame":
		if len(args) > 0 {
			b, _ := json.Marshal(args[0])
			var frame MediaFrame
			if json.Unmarshal(b, &frame) == nil {
				s.ingestFrame(frame)
			}
		}
		return true, nil
	case "pullFrames":
		flow, _ := args[0].(string)
		return s.PullFrames(flow, 50), nil
	default:
		return nil, NewSystemException(ErrBadOperation, op)
	}
}

type MMDevice struct {
	Orb        *Orb
	DeviceName string
	Direction  string
}

func (m *MMDevice) InterfaceID() string { return "IDL:omg.org/AVStreams/MMDevice:1.0" }
func (m *MMDevice) Dispatch(_ context.Context, op string, args []any) (any, error) {
	streamID, _ := args[0].(string)
	var qos StreamQoS
	if len(args) > 1 {
		b, _ := json.Marshal(args[1])
		_ = json.Unmarshal(b, &qos)
	}
	switch op {
	case "createVDev":
		ior := m.Orb.ActivateServant("AV_VDev_"+m.DeviceName+"_"+streamID, NewVDev(m.DeviceName, qos))
		return ior.Encode()
	case "createEndpoint", "create_A", "create_B":
		role := "A"
		if m.Direction == "sink" {
			role = "B"
		}
		ior := m.Orb.ActivateServant("AV_EndPoint_"+m.DeviceName+"_"+streamID+"_"+role, NewStreamEndPoint(m.Orb, streamID, role, qos))
		return ior.Encode()
	default:
		return nil, NewSystemException(ErrBadOperation, op)
	}
}

type StreamCtrl struct {
	Orb     *Orb
	mu      sync.RWMutex
	streams map[string]map[string]any
	seq     atomic.Uint64
}

func NewStreamCtrl(orb *Orb) *StreamCtrl {
	return &StreamCtrl{Orb: orb, streams: make(map[string]map[string]any)}
}

func (c *StreamCtrl) InterfaceID() string { return "IDL:omg.org/AVStreams/BasicStreamCtrl:1.0" }

func (c *StreamCtrl) BindDevs(ctx context.Context, aDevIOR, bDevIOR string, qos StreamQoS) (map[string]any, error) {
	streamID := fmt.Sprintf("%s-av-%d", c.Orb.OrbID, c.seq.Add(1))
	aDev, err := c.Orb.StringToObject(aDevIOR)
	if err != nil {
		return nil, err
	}
	bDev, err := c.Orb.StringToObject(bDevIOR)
	if err != nil {
		return nil, err
	}
	aEpRaw, err := aDev.Invoke(ctx, "createEndpoint", []any{streamID, qos})
	if err != nil {
		return nil, err
	}
	bEpRaw, err := bDev.Invoke(ctx, "createEndpoint", []any{streamID, qos})
	if err != nil {
		return nil, err
	}
	aEpIOR, _ := aEpRaw.(string)
	bEpIOR, _ := bEpRaw.(string)

	aEp, _ := c.Orb.StringToObject(aEpIOR)
	bEp, _ := c.Orb.StringToObject(bEpIOR)
	_, _ = aEp.Invoke(ctx, "connect", []any{bEpIOR, qos})
	_, _ = bEp.Invoke(ctx, "connect", []any{aEpIOR, qos})

	rec := map[string]any{
		"stream_id":           streamID,
		"source_endpoint_ior": aEpIOR,
		"sink_endpoint_ior":   bEpIOR,
		"state":               "BOUND",
		"qos":                 qos,
	}
	c.mu.Lock()
	c.streams[streamID] = rec
	c.mu.Unlock()
	return rec, nil
}

func (c *StreamCtrl) Start(ctx context.Context, streamID string) error {
	c.mu.RLock()
	rec := c.streams[streamID]
	c.mu.RUnlock()
	if rec == nil {
		return NewUserException("IDL:omg.org/AVStreams/StreamError:1.0", "unknown stream: "+streamID, nil)
	}
	sink, _ := c.Orb.StringToObject(rec["sink_endpoint_ior"].(string))
	src, _ := c.Orb.StringToObject(rec["source_endpoint_ior"].(string))
	_, _ = sink.Invoke(ctx, "start", nil)
	_, _ = src.Invoke(ctx, "start", nil)
	return nil
}

func (c *StreamCtrl) Dispatch(ctx context.Context, op string, args []any) (any, error) {
	if op == "bindDevs" {
		var qos StreamQoS
		b, _ := json.Marshal(args[2])
		_ = json.Unmarshal(b, &qos)
		return c.BindDevs(ctx, args[0].(string), args[1].(string), qos)
	}
	if op == "start" {
		return nil, c.Start(args[0].(string))
	}
	return nil, NewSystemException(ErrBadOperation, op)
}

type AVStreamsManager struct {
	Orb *Orb
}

func (o *Orb) AV() *AVStreamsManager {
	return &AVStreamsManager{Orb: o}
}

func (m *AVStreamsManager) CreateMMDevice(deviceName, direction string) *MMDevice {
	dev := &MMDevice{Orb: m.Orb, DeviceName: deviceName, Direction: direction}
	m.Orb.ActivateServant("AV_MMDevice_"+deviceName, dev)
	return dev
}

func (m *AVStreamsManager) StreamCtrl() *StreamCtrl {
	ctrl := NewStreamCtrl(m.Orb)
	m.Orb.ActivateServant("AV_StreamCtrl", ctrl)
	return ctrl
}
