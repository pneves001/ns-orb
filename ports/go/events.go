package nsorb

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"sync"
	"sync/atomic"
	"time"
)

type OrbEvent struct {
	EventID     string         `json:"event_id"`
	Topic       string         `json:"topic"`
	SourceOrbID string         `json:"source_orb_id"`
	Payload     any            `json:"payload"`
	Headers     map[string]any `json:"headers,omitempty"`
	Timestamp   int64          `json:"timestamp"`
}

type OrbEventListener func(event OrbEvent)

type eventSubscription struct {
	pattern  string
	listener OrbEventListener
}

type EventChannel struct {
	OrbID         string
	ChannelPrefix string
	MaxBufferSize int
	Transport     Transport

	mu             sync.RWMutex
	subscriptions  map[string]eventSubscription
	wireSubscribed map[string]bool
	buffer         []OrbEvent
	seq            atomic.Uint64
}

func NewEventChannel(orbID string, transport Transport, channelPrefix string) *EventChannel {
	if channelPrefix == "" {
		channelPrefix = "orb.event"
	}
	return &EventChannel{
		OrbID:          orbID,
		ChannelPrefix:  channelPrefix,
		MaxBufferSize:  200,
		Transport:      transport,
		subscriptions:  make(map[string]eventSubscription),
		wireSubscribed: make(map[string]bool),
	}
}

func (e *EventChannel) WireChannel(topic string) string {
	if strings.Contains(topic, "*") {
		return e.ChannelPrefix + ".*"
	}
	return e.ChannelPrefix + "." + topic
}

func (e *EventChannel) Publish(ctx context.Context, topic string, payload any, headers map[string]any) (OrbEvent, error) {
	evt := OrbEvent{
		EventID:     fmt.Sprintf("%s-evt-%d-%d", e.OrbID, e.seq.Add(1), time.Now().UnixNano()),
		Topic:       topic,
		SourceOrbID: e.OrbID,
		Payload:     payload,
		Headers:     headers,
		Timestamp:   time.Now().Unix(),
	}

	giop := NewGiopRequest(evt.EventID, e.OrbID, "", "EventChannel", "push", []any{evt}, true)
	giop.ServiceContexts = map[string]any{"event_topic": topic}

	exact := e.ChannelPrefix + "." + topic
	firehose := e.ChannelPrefix + ".*"
	if err := e.Transport.Publish(ctx, exact, giop); err != nil {
		return evt, err
	}
	if firehose != exact {
		if err := e.Transport.Publish(ctx, firehose, giop); err != nil {
			return evt, err
		}
	}
	return evt, nil
}

func (e *EventChannel) Subscribe(topicPattern string, listener OrbEventListener) (string, error) {
	subID := fmt.Sprintf("sub-%d", e.seq.Add(1))
	wireCh := e.WireChannel(topicPattern)

	e.mu.Lock()
	e.subscriptions[subID] = eventSubscription{pattern: topicPattern, listener: listener}
	alreadyWired := e.wireSubscribed[wireCh]
	e.wireSubscribed[wireCh] = true
	e.mu.Unlock()

	if !alreadyWired {
		err := e.Transport.Subscribe(wireCh, func(msg GiopMessage) {
			args, _ := msg.Payload["arguments"].([]any)
			if len(args) == 0 {
				return
			}
			b, err := json.Marshal(args[0])
			if err != nil {
				return
			}
			var evt OrbEvent
			if json.Unmarshal(b, &evt) == nil {
				e.Ingest(evt)
			}
		})
		if err != nil {
			return "", err
		}
	}
	return subID, nil
}

func (e *EventChannel) Ingest(evt OrbEvent) {
	e.mu.Lock()
	for _, existing := range e.buffer {
		if existing.EventID == evt.EventID {
			e.mu.Unlock()
			return
		}
	}
	e.buffer = append(e.buffer, evt)
	if len(e.buffer) > e.MaxBufferSize {
		e.buffer = e.buffer[1:]
	}
	subs := make([]eventSubscription, 0, len(e.subscriptions))
	for _, s := range e.subscriptions {
		subs = append(subs, s)
	}
	e.mu.Unlock()

	for _, s := range subs {
		if matchTopic(s.pattern, evt.Topic) {
			s.listener(evt)
		}
	}
}

func (e *EventChannel) Pull(topicPattern string, limit int) []OrbEvent {
	e.mu.RLock()
	defer e.mu.RUnlock()
	var out []OrbEvent
	for _, evt := range e.buffer {
		if matchTopic(topicPattern, evt.Topic) {
			out = append(out, evt)
		}
	}
	if limit > 0 && len(out) > limit {
		return out[len(out)-limit:]
	}
	return out
}

func matchTopic(pattern, topic string) bool {
	if pattern == "*" || pattern == topic {
		return true
	}
	if strings.HasSuffix(pattern, ".*") {
		return strings.HasPrefix(topic, strings.TrimSuffix(pattern, ".*"))
	}
	return false
}
