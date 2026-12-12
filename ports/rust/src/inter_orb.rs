use crate::error::OrbError;
use crate::orb::Orb;
use crate::poa::Servant;
use crate::transport::OrbTransport;
use crate::wire::GiopMessage;
use async_trait::async_trait;
use serde_json::{json, Value};
use std::collections::HashMap;
use std::sync::Arc;
use std::time::Duration;
use tokio::sync::RwLock;

#[derive(Clone)]
pub struct OrbPeer {
    pub alias: String,
    pub orb_id: String,
    pub channel_prefix: String,
    pub transport: Arc<dyn OrbTransport>,
}

pub struct InterOrbBridge {
    local_orb: Arc<Orb>,
    bridge_channel: String,
    peers: Arc<RwLock<HashMap<String, OrbPeer>>>,
}

impl InterOrbBridge {
    pub fn new(local_orb: Arc<Orb>, bridge_channel: impl Into<String>) -> Self {
        Self {
            local_orb,
            bridge_channel: bridge_channel.into(),
            peers: Arc::new(RwLock::new(HashMap::new())),
        }
    }

    pub async fn register_peer(&self, peer: OrbPeer) {
        self.peers.write().await.insert(peer.alias.clone(), peer);
    }

    pub async fn start(&self) -> Result<(), OrbError> {
        let orb_id = self.local_orb.orb_id.clone();
        let peers = self.peers.clone();
        self.local_orb
            .activate_servant("InterOrbBridge", Arc::new(BridgeControlServant { orb_id, peers }))
            .await;

        let local_orb = self.local_orb.clone();
        let peer_map = self.peers.clone();
        self.local_orb
            .transport
            .subscribe(
                &self.bridge_channel,
                Arc::new(move |msg| {
                    let local_orb = local_orb.clone();
                    let peer_map = peer_map.clone();
                    tokio::spawn(async move {
                        let target_orb = msg
                            .service_contexts
                            .get("target_orb_id")
                            .and_then(Value::as_str)
                            .unwrap_or("")
                            .to_string();

                        if !target_orb.is_empty() && target_orb != local_orb.orb_id {
                            let peer = peer_map
                                .read()
                                .await
                                .values()
                                .find(|p| p.orb_id == target_orb)
                                .cloned();
                            if let Some(peer) = peer {
                                let target_ch = format!("{}.node.{}", peer.channel_prefix, peer.orb_id);
                                let reply_ch = if msg.reply_channel.is_empty() {
                                    local_orb.reply_channel()
                                } else {
                                    msg.reply_channel.clone()
                                };
                                if let Ok(reply) = peer.transport.request(&target_ch, &reply_ch, msg.clone(), Duration::from_secs(10)).await {
                                    if !msg.reply_channel.is_empty() {
                                        let _ = local_orb.transport.publish(&msg.reply_channel, &reply).await;
                                    }
                                }
                                return;
                            }
                        }

                        if let Some(reply) = local_orb.poa.handle_giop(msg.clone()).await {
                            if !msg.reply_channel.is_empty() {
                                let _ = local_orb.transport.publish(&msg.reply_channel, &reply).await;
                            }
                        }
                    });
                }),
            )
            .await?;

        self.local_orb.init().await
    }

    pub async fn ping_peer(&self, alias: &str) -> Result<Value, OrbError> {
        let peer = self
            .peers
            .read()
            .await
            .get(alias)
            .cloned()
            .ok_or_else(|| OrbError::system(OrbError::INV_OBJREF, format!("Unknown peer: {alias}")))?;
        peer.transport.connect().await?;
        let req = GiopMessage::request(
            self.local_orb.next_request_id(),
            &self.local_orb.orb_id,
            self.local_orb.reply_channel(),
            "InterOrbBridge",
            "ping",
            vec![],
            false,
        );
        let reply = peer
            .transport
            .request(
                &format!("{}.node.{}", peer.channel_prefix, peer.orb_id),
                &self.local_orb.reply_channel(),
                req,
                Duration::from_secs(5),
            )
            .await?;
        Ok(reply.payload.get("result").cloned().unwrap_or(Value::Null))
    }
}

struct BridgeControlServant {
    orb_id: String,
    peers: Arc<RwLock<HashMap<String, OrbPeer>>>,
}

#[async_trait]
impl Servant for BridgeControlServant {
    fn interface_id(&self) -> &'static str {
        "IDL:NevesSoftware/Orb/InterOrbBridge:1.0"
    }

    async fn dispatch(&self, operation: &str, _args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "ping" => {
                let keys: Vec<String> = self.peers.read().await.keys().cloned().collect();
                Ok(json!({ "orb_id": self.orb_id, "peers": keys }))
            }
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown bridge op: {operation}"))),
        }
    }
}
