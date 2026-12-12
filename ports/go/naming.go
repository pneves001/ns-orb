package nsorb

import (
	"context"
	"strings"
	"sync"
)

type NamingService struct {
	mu       sync.RWMutex
	bindings map[string]map[string]any
}

func NewNamingService() *NamingService {
	return &NamingService{bindings: make(map[string]map[string]any)}
}

func (n *NamingService) Rebind(name, ior string) {
	norm := strings.Trim(name, "/")
	n.mu.Lock()
	n.bindings[norm] = map[string]any{"name": norm, "kind": "object", "type": "object", "ior": ior}
	n.mu.Unlock()
}

func (n *NamingService) Resolve(name string) (string, error) {
	norm := strings.Trim(name, "/")
	n.mu.RLock()
	rec, ok := n.bindings[norm]
	n.mu.RUnlock()
	if !ok {
		return "", NewUserException("IDL:omg.org/CosNaming/NamingContext/NotFound:1.0", "not found: "+norm, nil)
	}
	ior, _ := rec["ior"].(string)
	return ior, nil
}

type NamingServant struct {
	Service *NamingService
}

func (s *NamingServant) InterfaceID() string {
	return "IDL:omg.org/CosNaming/NamingContext:1.0"
}

func (s *NamingServant) Dispatch(_ context.Context, operation string, args []any) (any, error) {
	switch operation {
	case "bind", "rebind":
		name, _ := args[0].(string)
		ior, _ := args[1].(string)
		s.Service.Rebind(name, ior)
		return true, nil
	case "resolve":
		name, _ := args[0].(string)
		return s.Service.Resolve(name)
	default:
		return nil, NewSystemException(ErrBadOperation, "unknown naming op: "+operation)
	}
}
