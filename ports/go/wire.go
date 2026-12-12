package nsorb

import (
	"encoding/base64"
	"encoding/json"
	"fmt"
	"strconv"
	"strings"
)

const GiopProtocol = "NS-GIOP/1.0"
const IorPrefix = "NSIOR:"

type GiopMessage struct {
	Protocol        string         `json:"protocol"`
	Type            string         `json:"type"`
	RequestID       string         `json:"request_id"`
	SourceOrbID     string         `json:"source_orb_id"`
	ReplyChannel    string         `json:"reply_channel,omitempty"`
	ObjectKey       string         `json:"object_key,omitempty"`
	Operation       string         `json:"operation,omitempty"`
	Oneway          bool           `json:"oneway,omitempty"`
	ReplyStatus     string         `json:"reply_status,omitempty"`
	LocateStatus    string         `json:"locate_status,omitempty"`
	Payload         map[string]any `json:"payload"`
	ServiceContexts map[string]any `json:"service_contexts,omitempty"`
}

func NewGiopRequest(reqID, srcOrb, replyCh, objKey, op string, args []any, oneway bool) GiopMessage {
	return GiopMessage{
		Protocol:     GiopProtocol,
		Type:         "Request",
		RequestID:    reqID,
		SourceOrbID:  srcOrb,
		ReplyChannel: replyCh,
		ObjectKey:    objKey,
		Operation:    op,
		Oneway:       oneway,
		Payload:      map[string]any{"arguments": args},
	}
}

func NewGiopReplyOK(reqID, srcOrb string, result any) GiopMessage {
	return GiopMessage{
		Protocol:    GiopProtocol,
		Type:        "Reply",
		RequestID:   reqID,
		SourceOrbID: srcOrb,
		ReplyStatus: "NO_EXCEPTION",
		Payload:     map[string]any{"result": result},
	}
}

func NewGiopReplyError(reqID, srcOrb string, err error) GiopMessage {
	status := "SYSTEM_EXCEPTION"
	var wire map[string]any
	switch e := err.(type) {
	case *UserException:
		status = "USER_EXCEPTION"
		wire = e.ToWire()
	case *SystemException:
		wire = e.ToWire()
	default:
		wire = NewSystemException(ErrInternal, err.Error()).ToWire()
	}
	return GiopMessage{
		Protocol:    GiopProtocol,
		Type:        "Reply",
		RequestID:   reqID,
		SourceOrbID: srcOrb,
		ReplyStatus: status,
		Payload:     map[string]any{"exception": wire},
	}
}

type Ior struct {
	V         int              `json:"v"`
	TypeID    string           `json:"type_id"`
	OrbID     string           `json:"orb_id"`
	ObjectKey string           `json:"object_key"`
	Channel   string           `json:"channel"`
	Profiles  []map[string]any `json:"profiles"`
	Metadata  map[string]any   `json:"metadata,omitempty"`
}

func (i Ior) Encode() (string, error) {
	if i.V == 0 {
		i.V = 1
	}
	raw, err := json.Marshal(i)
	if err != nil {
		return "", NewSystemException(ErrMarshal, err.Error())
	}
	return IorPrefix + base64.RawURLEncoding.EncodeToString(raw), nil
}

func (i Ior) ToCorbaloc() string {
	scheme := "reverb"
	host := "127.0.0.1"
	port := 8080
	appKey := ""
	if len(i.Profiles) > 0 {
		p := i.Profiles[0]
		if s, ok := p["scheme"].(string); ok && s == "https" {
			scheme = "reverbs"
		}
		if h, ok := p["host"].(string); ok && h != "" {
			host = h
		}
		if pt, ok := p["port"].(float64); ok {
			port = int(pt)
		} else if pt, ok := p["port"].(int); ok {
			port = pt
		}
		if ak, ok := p["app_key"].(string); ok {
			appKey = ak
		}
	}
	if appKey != "" {
		return fmt.Sprintf("corbaloc:%s://%s@%s:%d/%s/%s", scheme, appKey, host, port, i.OrbID, i.ObjectKey)
	}
	return fmt.Sprintf("corbaloc:%s://%s:%d/%s/%s", scheme, host, port, i.OrbID, i.ObjectKey)
}

func ParseIor(reference string) (Ior, error) {
	if strings.HasPrefix(reference, IorPrefix) {
		encoded := strings.TrimPrefix(reference, IorPrefix)
		raw, err := base64.RawURLEncoding.DecodeString(encoded)
		if err != nil {
			return Ior{}, NewSystemException(ErrInvObjref, err.Error())
		}
		var out Ior
		if err := json.Unmarshal(raw, &out); err != nil {
			return Ior{}, NewSystemException(ErrInvObjref, err.Error())
		}
		return out, nil
	}

	if strings.HasPrefix(reference, "corbaloc:reverb://") || strings.HasPrefix(reference, "corbaloc:reverbs://") {
		isTLS := strings.HasPrefix(reference, "corbaloc:reverbs://")
		trimmed := strings.TrimPrefix(strings.TrimPrefix(reference, "corbaloc:reverbs://"), "corbaloc:reverb://")
		parts := strings.SplitN(trimmed, "/", 3)
		if len(parts) < 3 {
			return Ior{}, NewSystemException(ErrInvObjref, "malformed corbaloc URI: "+reference)
		}
		authority, orbID, objKey := parts[0], parts[1], parts[2]
		appKey := ""
		hostPort := authority
		if at := strings.IndexByte(authority, '@'); at >= 0 {
			appKey = authority[:at]
			hostPort = authority[at+1:]
		}
		host := hostPort
		port := 8080
		if isTLS {
			port = 443
		}
		if colon := strings.LastIndexByte(hostPort, ':'); colon >= 0 {
			host = hostPort[:colon]
			if parsed, err := strconv.Atoi(hostPort[colon+1:]); err == nil {
				port = parsed
			}
		}
		scheme := "http"
		if isTLS {
			scheme = "https"
		}
		return Ior{
			V:         1,
			TypeID:    "IDL:omg.org/CORBA/Object:1.0",
			OrbID:     orbID,
			ObjectKey: objKey,
			Channel:   "orb.node." + orbID,
			Profiles: []map[string]any{{
				"transport": "reverb",
				"scheme":    scheme,
				"host":      host,
				"port":      port,
				"app_key":   appKey,
			}},
		}, nil
	}

	return Ior{}, NewSystemException(ErrInvObjref, "unsupported object reference: "+reference)
}
