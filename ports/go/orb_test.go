package nsorb

import (
	"context"
	"testing"
)

type echoServant struct{}

func (e *echoServant) InterfaceID() string { return "IDL:Demo/Echo:1.0" }
func (e *echoServant) Dispatch(_ context.Context, op string, args []any) (any, error) {
	if op == "ping" && len(args) > 0 {
		return "pong:" + args[0].(string), nil
	}
	return nil, NewSystemException(ErrBadOperation, op)
}

func TestGoOrbRoundtrip(t *testing.T) {
	ctx := context.Background()
	bus := NewInMemoryBus()
	server := NewOrb("go-server", NewInMemoryTransport(bus), nil)
	client := NewOrb("go-client", NewInMemoryTransport(bus), nil)

	ior := server.ActivateServant("Echo", &echoServant{})
	if err := server.Init(ctx); err != nil {
		t.Fatal(err)
	}
	if err := client.Init(ctx); err != nil {
		t.Fatal(err)
	}

	encoded, err := ior.Encode()
	if err != nil {
		t.Fatal(err)
	}

	proxy, err := client.StringToObject(encoded)
	if err != nil {
		t.Fatal(err)
	}
	res, err := proxy.Invoke(ctx, "ping", []any{"laravel-go"})
	if err != nil {
		t.Fatal(err)
	}
	if res != "pong:laravel-go" {
		t.Fatalf("unexpected reply: %v", res)
	}
}
