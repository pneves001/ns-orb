use crate::error::OrbError;
use crate::orb::{ObjectProxy, Orb};
use crate::poa::Servant;
use async_trait::async_trait;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::sync::Arc;
use tokio::sync::RwLock;

#[derive(Default)]
pub struct NamingService {
    bindings: RwLock<HashMap<String, Value>>,
}

impl NamingService {
    pub fn new() -> Self {
        Self::default()
    }

    pub async fn rebind(&self, name: &str, ior: &str) {
        let norm = name.trim_matches('/').to_string();
        self.bindings.write().await.insert(
            norm.clone(),
            json!({ "name": norm, "kind": "object", "type": "object", "ior": ior }),
        );
    }

    pub async fn resolve(&self, name: &str) -> Result<String, OrbError> {
        let norm = name.trim_matches('/');
        self.bindings
            .read()
            .await
            .get(norm)
            .and_then(|v| v.get("ior"))
            .and_then(Value::as_str)
            .map(str::to_string)
            .ok_or_else(|| OrbError::user("IDL:omg.org/CosNaming/NamingContext/NotFound:1.0", format!("Not found: {norm}"), Value::Null))
    }

    pub async fn unbind(&self, name: &str) -> Result<(), OrbError> {
        let norm = name.trim_matches('/');
        self.bindings
            .write()
            .await
            .remove(norm)
            .map(|_| ())
            .ok_or_else(|| OrbError::user("IDL:omg.org/CosNaming/NamingContext/NotFound:1.0", format!("Not found: {norm}"), Value::Null))
    }

    pub async fn list(&self) -> Value {
        Value::Object(
            self.bindings
                .read()
                .await
                .iter()
                .map(|(k, v)| (k.clone(), v.clone()))
                .collect(),
        )
    }
}

pub struct NamingServant {
    pub service: Arc<NamingService>,
}

#[async_trait]
impl Servant for NamingServant {
    fn interface_id(&self) -> &'static str {
        "IDL:omg.org/CosNaming/NamingContext:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "bind" | "rebind" => {
                let name = args.first().and_then(Value::as_str).unwrap_or("");
                let ior = args.get(1).and_then(Value::as_str).unwrap_or("");
                self.service.rebind(name, ior).await;
                Ok(Value::Bool(true))
            }
            "unbind" => {
                let name = args.first().and_then(Value::as_str).unwrap_or("");
                self.service.unbind(name).await?;
                Ok(Value::Bool(true))
            }
            "resolve" => {
                let name = args.first().and_then(Value::as_str).unwrap_or("");
                Ok(Value::String(self.service.resolve(name).await?))
            }
            "list" => Ok(self.service.list().await),
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown naming op: {operation}"))),
        }
    }
}

pub struct NamingClient {
    orb: Arc<Orb>,
    proxy: ObjectProxy,
}

impl NamingClient {
    pub fn new(orb: Arc<Orb>, proxy: ObjectProxy) -> Self {
        Self { orb, proxy }
    }

    pub async fn rebind(&self, name: &str, ior: &str) -> Result<(), OrbError> {
        let _ = self.proxy.invoke("rebind", vec![json!(name), json!(ior)]).await?;
        Ok(())
    }

    pub async fn resolve(&self, name: &str) -> Result<ObjectProxy, OrbError> {
        let val = self.proxy.invoke("resolve", vec![json!(name)]).await?;
        let ior_str = val
            .as_str()
            .ok_or_else(|| OrbError::system(OrbError::MARSHAL, "Expected string IOR from NamingService"))?;
        self.orb.string_to_object(ior_str)
    }
}
