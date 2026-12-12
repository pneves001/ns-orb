use ns_orb_rust::{
    transport::InMemoryBus, InMemoryTransport, Ior, Orb, OrbError, Servant,
};
use async_trait::async_trait;
use serde_json::{json, Value};
use std::sync::Arc;

struct GreeterServant;

#[async_trait]
impl Servant for GreeterServant {
    fn interface_id(&self) -> &'static str {
        "IDL:Demo/Greeter:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "ping" => Ok(json!(format!("pong:{}", args.first().and_then(Value::as_str).unwrap_or("")))),
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, "unknown")),
        }
    }
}

#[tokio::test]
async fn rust_orb_roundtrip() {
    let bus = InMemoryBus::new();
    let server = Orb::new("rust-server", Arc::new(InMemoryTransport::new(bus.clone())), None);
    let client = Orb::new("rust-client", Arc::new(InMemoryTransport::new(bus)), None);

    let ior = server.activate_servant("Greeter", Arc::new(GreeterServant)).await;
    server.init().await.unwrap();
    client.init().await.unwrap();

    let encoded = ior.encode().unwrap();
    let decoded = Ior::parse(&encoded).unwrap();
    assert_eq!(decoded.object_key, "Greeter");

    let proxy = client.string_to_object(&encoded).unwrap();
    let res = proxy.invoke("ping", vec![json!("laravel-rust")]).await.unwrap();
    assert_eq!(res, json!("pong:laravel-rust"));
}
