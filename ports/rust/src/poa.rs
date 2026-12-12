use crate::error::OrbError;
use crate::wire::{GiopLocateStatus, GiopMessage, GiopMessageType, GiopReplyStatus, Ior};
use async_trait::async_trait;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::sync::Arc;
use tokio::sync::RwLock;

#[async_trait]
pub trait Servant: Send + Sync {
    fn interface_id(&self) -> &'static str;
    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError>;
}

pub struct PortableObjectAdapter {
    pub orb_id: String,
    pub node_channel: String,
    pub reverb_profile: Option<Value>,
    servants: RwLock<HashMap<String, Arc<dyn Servant>>>,
    forwards: RwLock<HashMap<String, String>>,
}

impl PortableObjectAdapter {
    pub fn new(orb_id: impl Into<String>, node_channel: impl Into<String>, reverb_profile: Option<Value>) -> Self {
        Self {
            orb_id: orb_id.into(),
            node_channel: node_channel.into(),
            reverb_profile,
            servants: RwLock::new(HashMap::new()),
            forwards: RwLock::new(HashMap::new()),
        }
    }

    pub async fn activate_object(&self, object_key: impl Into<String>, servant: Arc<dyn Servant>) -> Ior {
        let key = object_key.into();
        let type_id = servant.interface_id().to_string();
        self.servants.write().await.insert(key.clone(), servant);
        self.forwards.write().await.remove(&key);
        self.create_ior(&key, &type_id)
    }

    pub async fn register_forward(&self, object_key: impl Into<String>, target_ior: impl Into<String>) {
        self.forwards.write().await.insert(object_key.into(), target_ior.into());
    }

    pub fn create_ior(&self, object_key: &str, type_id: &str) -> Ior {
        Ior {
            v: 1,
            type_id: type_id.to_string(),
            orb_id: self.orb_id.clone(),
            object_key: object_key.to_string(),
            channel: self.node_channel.clone(),
            profiles: self.reverb_profile.clone().into_iter().collect(),
            metadata: HashMap::new(),
        }
    }

    pub async fn handle_giop(&self, msg: GiopMessage) -> Option<GiopMessage> {
        match msg.msg_type {
            GiopMessageType::LocateRequest => {
                if let Some(fwd) = self.forwards.read().await.get(&msg.object_key).cloned() {
                    return Some(GiopMessage {
                        protocol: GiopMessage::PROTOCOL.to_string(),
                        msg_type: GiopMessageType::LocateReply,
                        request_id: msg.request_id,
                        source_orb_id: self.orb_id.clone(),
                        reply_channel: String::new(),
                        object_key: String::new(),
                        operation: String::new(),
                        oneway: false,
                        reply_status: None,
                        locate_status: Some(GiopLocateStatus::OBJECT_FORWARD),
                        payload: json!({ "forward_ior": fwd }),
                        service_contexts: HashMap::new(),
                    });
                }
                let exists = self.servants.read().await.contains_key(&msg.object_key);
                Some(GiopMessage {
                    protocol: GiopMessage::PROTOCOL.to_string(),
                    msg_type: GiopMessageType::LocateReply,
                    request_id: msg.request_id,
                    source_orb_id: self.orb_id.clone(),
                    reply_channel: String::new(),
                    object_key: String::new(),
                    operation: String::new(),
                    oneway: false,
                    reply_status: None,
                    locate_status: Some(if exists {
                        GiopLocateStatus::OBJECT_HERE
                    } else {
                        GiopLocateStatus::UNKNOWN_OBJECT
                    }),
                    payload: json!({}),
                    service_contexts: HashMap::new(),
                })
            }
            GiopMessageType::Request => {
                if let Some(fwd) = self.forwards.read().await.get(&msg.object_key).cloned() {
                    if msg.oneway {
                        return None;
                    }
                    return Some(GiopMessage {
                        protocol: GiopMessage::PROTOCOL.to_string(),
                        msg_type: GiopMessageType::Reply,
                        request_id: msg.request_id,
                        source_orb_id: self.orb_id.clone(),
                        reply_channel: String::new(),
                        object_key: String::new(),
                        operation: String::new(),
                        oneway: false,
                        reply_status: Some(GiopReplyStatus::LOCATION_FORWARD),
                        locate_status: None,
                        payload: json!({ "forward_ior": fwd }),
                        service_contexts: HashMap::new(),
                    });
                }

                let servant = self.servants.read().await.get(&msg.object_key).cloned();
                let Some(servant) = servant else {
                    if msg.oneway {
                        return None;
                    }
                    return Some(GiopMessage::reply_error(
                        msg.request_id,
                        &self.orb_id,
                        &OrbError::system(OrbError::OBJECT_NOT_EXIST, format!("Unknown object: {}", msg.object_key)),
                    ));
                };

                let args = msg
                    .payload
                    .get("arguments")
                    .and_then(Value::as_array)
                    .cloned()
                    .unwrap_or_default();

                let res = servant.dispatch(&msg.operation, args).await;
                if msg.oneway {
                    return None;
                }
                Some(match res {
                    Ok(val) => GiopMessage::reply_ok(msg.request_id, &self.orb_id, val),
                    Err(err) => GiopMessage::reply_error(msg.request_id, &self.orb_id, &err),
                })
            }
            _ => None,
        }
    }
}
