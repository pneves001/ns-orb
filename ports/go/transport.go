package nsorb

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/md5"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"net/http"
	"strings"
	"sync"
	"time"

	"github.com/gorilla/websocket"
)

type GiopHandler func(msg GiopMessage)

type Transport interface {
	Connect(ctx context.Context) error
	Disconnect() error
	Subscribe(channel string, handler GiopHandler) error
	Publish(ctx context.Context, channel string, msg GiopMessage) error
	Request(ctx context.Context, targetChannel, replyChannel string, req GiopMessage, timeout time.Duration) (GiopMessage, error)
}

type InMemoryBus struct {
	mu       sync.RWMutex
	channels map[string][]GiopHandler
}

func NewInMemoryBus() *InMemoryBus {
	return &InMemoryBus{channels: make(map[string][]GiopHandler)}
}

type InMemoryTransport struct {
	bus *InMemoryBus
}

func NewInMemoryTransport(bus *InMemoryBus) *InMemoryTransport {
	return &InMemoryTransport{bus: bus}
}

func (t *InMemoryTransport) Connect(context.Context) error { return nil }
func (t *InMemoryTransport) Disconnect() error             { return nil }

func (t *InMemoryTransport) Subscribe(channel string, handler GiopHandler) error {
	t.bus.mu.Lock()
	defer t.bus.mu.Unlock()
	t.bus.channels[channel] = append(t.bus.channels[channel], handler)
	return nil
}

func (t *InMemoryTransport) Publish(_ context.Context, channel string, msg GiopMessage) error {
	t.bus.mu.RLock()
	handlers := append([]GiopHandler(nil), t.bus.channels[channel]...)
	t.bus.mu.RUnlock()
	for _, h := range handlers {
		h(msg)
	}
	return nil
}

func (t *InMemoryTransport) Request(ctx context.Context, targetChannel, replyChannel string, req GiopMessage, timeout time.Duration) (GiopMessage, error) {
	ch := make(chan GiopMessage, 1)
	_ = t.Subscribe(replyChannel, func(msg GiopMessage) {
		if msg.RequestID == req.RequestID {
			select {
			case ch <- msg:
			default:
			}
		}
	})
	if err := t.Publish(ctx, targetChannel, req); err != nil {
		return GiopMessage{}, err
	}
	select {
	case reply := <-ch:
		return reply, nil
	case <-time.After(timeout):
		return GiopMessage{}, NewSystemException(ErrTimeout, "GIOP request timed out")
	case <-ctx.Done():
		return GiopMessage{}, ctx.Err()
	}
}

type ReverbTransport struct {
	Scheme       string
	Host         string
	Port         int
	AppID        string
	AppKey       string
	AppSecret    string
	DispatchMode string

	mu            sync.RWMutex
	conn          *websocket.Conn
	socketID      string
	subscriptions map[string][]GiopHandler
	pending       map[string]chan GiopMessage
	httpClient    *http.Client
}

func NewReverbTransport(scheme, host string, port int, appID, appKey, appSecret string) *ReverbTransport {
	return &ReverbTransport{
		Scheme:        scheme,
		Host:          host,
		Port:          port,
		AppID:         appID,
		AppKey:        appKey,
		AppSecret:     appSecret,
		DispatchMode:  "auto",
		subscriptions: make(map[string][]GiopHandler),
		pending:       make(map[string]chan GiopMessage),
		httpClient:    &http.Client{Timeout: 5 * time.Second},
	}
}

func (t *ReverbTransport) Connect(ctx context.Context) error {
	t.mu.Lock()
	if t.conn != nil {
		t.mu.Unlock()
		return nil
	}
	wsScheme := "ws"
	if t.Scheme == "https" {
		wsScheme = "wss"
	}
	url := fmt.Sprintf("%s://%s:%d/app/%s?protocol=7&client=ns-orb-go&version=1.0", wsScheme, t.Host, t.Port, t.AppKey)
	c, _, err := websocket.DefaultDialer.DialContext(ctx, url, nil)
	if err != nil {
		t.mu.Unlock()
		return NewSystemException(ErrCommFailure, err.Error())
	}
	t.conn = c
	t.mu.Unlock()

	go t.readLoop(c)
	return nil
}

func (t *ReverbTransport) Disconnect() error {
	t.mu.Lock()
	defer t.mu.Unlock()
	if t.conn != nil {
		err := t.conn.Close()
		t.conn = nil
		return err
	}
	return nil
}

func (t *ReverbTransport) Subscribe(channel string, handler GiopHandler) error {
	t.mu.Lock()
	_, exists := t.subscriptions[channel]
	t.subscriptions[channel] = append(t.subscriptions[channel], handler)
	c := t.conn
	sid := t.socketID
	t.mu.Unlock()

	if !exists && c != nil {
		return t.sendSubscribe(c, channel, sid)
	}
	return nil
}

func (t *ReverbTransport) Publish(ctx context.Context, channel string, msg GiopMessage) error {
	t.mu.RLock()
	c := t.conn
	t.mu.RUnlock()

	if t.DispatchMode == "websocket" || (t.DispatchMode == "auto" && c != nil && strings.HasPrefix(channel, "private-")) {
		if c == nil {
			return NewSystemException(ErrCommFailure, "WebSocket not connected")
		}
		return c.WriteJSON(map[string]any{
			"event":   "client-giop",
			"channel": channel,
			"data":    msg,
		})
	}

	msgBytes, _ := json.Marshal(msg)
	bodyBytes, _ := json.Marshal(map[string]any{
		"name":     "giop.message",
		"channels": []string{channel},
		"data":     string(msgBytes),
	})
	path := fmt.Sprintf("/apps/%s/events", t.AppID)
	sum := md5.Sum(bodyBytes)
	bodyMD5 := hex.EncodeToString(sum[:])
	query := fmt.Sprintf("auth_key=%s&auth_timestamp=%d&auth_version=1.0&body_md5=%s", t.AppKey, time.Now().Unix(), bodyMD5)
	sig := t.signHMAC("POST\n" + path + "\n" + query)
	url := fmt.Sprintf("%s://%s:%d%s?%s&auth_signature=%s", t.Scheme, t.Host, t.Port, path, query, sig)

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(bodyBytes))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	resp, err := t.httpClient.Do(req)
	if err != nil {
		return NewSystemException(ErrCommFailure, err.Error())
	}
	_ = resp.Body.Close()
	if resp.StatusCode >= 400 {
		return NewSystemException(ErrCommFailure, fmt.Sprintf("Reverb HTTP trigger failed with status %d", resp.StatusCode))
	}
	return nil
}

func (t *ReverbTransport) Request(ctx context.Context, targetChannel, replyChannel string, req GiopMessage, timeout time.Duration) (GiopMessage, error) {
	if err := t.Connect(ctx); err != nil {
		return GiopMessage{}, err
	}
	_ = t.Subscribe(replyChannel, func(GiopMessage) {})

	ch := make(chan GiopMessage, 1)
	t.mu.Lock()
	t.pending[req.RequestID] = ch
	t.mu.Unlock()

	if err := t.Publish(ctx, targetChannel, req); err != nil {
		t.mu.Lock()
		delete(t.pending, req.RequestID)
		t.mu.Unlock()
		return GiopMessage{}, err
	}

	select {
	case reply := <-ch:
		return reply, nil
	case <-time.After(timeout):
		t.mu.Lock()
		delete(t.pending, req.RequestID)
		t.mu.Unlock()
		return GiopMessage{}, NewSystemException(ErrTimeout, "GIOP request timed out")
	case <-ctx.Done():
		return GiopMessage{}, ctx.Err()
	}
}

func (t *ReverbTransport) readLoop(c *websocket.Conn) {
	for {
		_, raw, err := c.ReadMessage()
		if err != nil {
			return
		}
		var frame map[string]any
		if json.Unmarshal(raw, &frame) != nil {
			continue
		}
		event, _ := frame["event"].(string)
		data := frame["data"]
		if s, ok := data.(string); ok && s != "" {
			var parsed any
			if json.Unmarshal([]byte(s), &parsed) == nil {
				data = parsed
			}
		}

		switch event {
		case "pusher:connection_established":
			sid := ""
			if m, ok := data.(map[string]any); ok {
				sid, _ = m["socket_id"].(string)
			}
			t.mu.Lock()
			t.socketID = sid
			chans := make([]string, 0, len(t.subscriptions))
			for ch := range t.subscriptions {
				chans = append(chans, ch)
			}
			t.mu.Unlock()
			for _, ch := range chans {
				_ = t.sendSubscribe(c, ch, sid)
			}
		case "pusher:ping":
			_ = c.WriteJSON(map[string]any{"event": "pusher:pong", "data": map[string]any{}})
		case "giop.message", "client-giop":
			b, _ := json.Marshal(data)
			var giop GiopMessage
			if json.Unmarshal(b, &giop) != nil {
				continue
			}
			if giop.Type == "Reply" || giop.Type == "LocateReply" {
				t.mu.Lock()
				ch, ok := t.pending[giop.RequestID]
				if ok {
					delete(t.pending, giop.RequestID)
				}
				t.mu.Unlock()
				if ok {
					ch <- giop
					continue
				}
			}
			if chName, ok := frame["channel"].(string); ok {
				t.mu.RLock()
				handlers := append([]GiopHandler(nil), t.subscriptions[chName]...)
				t.mu.RUnlock()
				for _, h := range handlers {
					h(giop)
				}
			}
		}
	}
}

func (t *ReverbTransport) sendSubscribe(c *websocket.Conn, channel, socketID string) error {
	data := map[string]any{"channel": channel}
	if strings.HasPrefix(channel, "private-") || strings.HasPrefix(channel, "presence-") {
		data["auth"] = fmt.Sprintf("%s:%s", t.AppKey, t.signHMAC(socketID+":"+channel))
	}
	return c.WriteJSON(map[string]any{"event": "pusher:subscribe", "data": data})
}

func (t *ReverbTransport) signHMAC(msg string) string {
	mac := hmac.New(sha256.New, []byte(t.AppSecret))
	_, _ = mac.Write([]byte(msg))
	return hex.EncodeToString(mac.Sum(nil))
}
