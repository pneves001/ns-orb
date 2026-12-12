use crate::av_streams::AVStreamsManager;
use crate::error::OrbError;
use crate::events::EventChannel;
use crate::naming::NamingClient;
use crate::poa::{PortableObjectAdapter, Servant};
use crate::transport::OrbTransport;
use crate::wire::{GiopMessage, GiopReplyStatus, Ior};
use serde_json::Value;
use std::sync::Arc;
use std::time::Duration;
use uuid::Uuid;

pub struct Orb {
    pub orb_id: String,
    pub channel_prefix: String,
    pub transport: Arc<dyn OrbTransport>,
    pub poa: Arc<PortableObjectAdapter>,
    pub reverb_profile: Option<Value>,
}

impl Orb {
    pub fn new(
        orb_id: impl Into<String>,
        transport: Arc<dyn OrbTransport>,
        reverb_profile: Option<Value>,
    ) -> Arc<Self> {
        let id = orb_id.into();
        let node_channel = format!("orb.node.{id}");
        let poa = Arc::new(PortableObjectAdapter::new(&id, node_channel, reverb_profile.clone()));
        Arc::new(Self {
            orb_id: id,
            channel_prefix: "orb".to_string(),
            transport,
            poa,
            reverb_profile,
        })
    }

    pub fn node_channel(&self) -> String {
        format!("{}.node.{}", self.channel_prefix, self.orb_id)
    }

    pub fn reply_channel(&self) -> String {
        format!("{}.reply.{}", self.channel_prefix, self.orb_id)
    }

    pub fn naming_channel(&self) -> String {
        format!("{}.naming", self.channel_prefix)
    }

    pub async fn init(self: &Arc<Self>) -> Result<(), OrbError> {
        let poa = self.poa.clone();
        let tx = self.transport.clone();
        self.transport
            .subscribe(
                &self.node_channel(),
                Arc::new(move |msg| {
                    let poa = poa.clone();
                    let tx = tx.clone();
                    tokio::spawn(async move {
                        if let Some(reply) = poa.handle_giop(msg.clone()).await {
                            if !msg.reply_channel.is_empty() {
                                let _ = tx.publish(&msg.reply_channel, &reply).await;
                            }
                        }
                    });
                }),
            )
            .await?;

        self.transport.subscribe(&self.reply_channel(), Arc::new(|_| {})).await?;
        self.transport.connect().await
    }

    pub async fn activate_servant(&self, object_key: &str, servant: Arc<dyn Servant>) -> Ior {
        self.poa.activate_object(object_key, servant).await
    }

    pub fn string_to_object(self: &Arc<Self>, reference: &str) -> Result<ObjectProxy, OrbError> {
        Ok(ObjectProxy::new(self.clone(), Ior::parse(reference)?))
    }

    pub fn naming(self: &Arc<Self>) -> NamingClient {
        let ior = Ior {
            v: 1,
            type_id: "IDL:omg.org/CosNaming/NamingContext:1.0".to_string(),
            orb_id: self.orb_id.clone(),
            object_key: "NameService".to_string(),
            channel: self.naming_channel(),
            profiles: self.reverb_profile.clone().into_iter().collect(),
            metadata: Default::default(),
        };
        NamingClient::new(self.clone(), ObjectProxy::new(self.clone(), ior))
    }

    pub fn events(&self) -> EventChannel {
        EventChannel::new(&self.orb_id, self.transport.clone(), format!("{}.event", self.channel_prefix))
    }

    pub fn av(self: &Arc<Self>) -> AVStreamsManager {
        AVStreamsManager { orb: self.clone() }
    }

    pub fn next_request_id(&self) -> String {
        format!("{}-{}", self.orb_id, Uuid::new_v4())
    }
}

pub struct ObjectProxy {
    orb: Arc<Orb>,
    ior: tokio::sync::Mutex<Ior>,
}

impl ObjectProxy {
    pub fn new(orb: Arc<Orb>, ior: Ior) -> Self {
        Self {
            orb,
            ior: tokio::sync::Mutex::new(ior),
        }
    }

    pub async fn invoke(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        let mut forwards = 3;
        loop {
            let ior = self.ior.lock().await.clone();
            let target_channel = if ior.channel.is_empty() {
                format!("{}.node.{}", self.orb.channel_prefix, ior.orb_id)
            } else {
                ior.channel.clone()
            };
            let req = GiopMessage::request(
                self.orb.next_request_id(),
                &self.orb.orb_id,
                self.orb.reply_channel(),
                ior.object_key,
                operation,
                args.clone(),
                false,
            );
            let reply = self
                .orb
                .transport
                .request(&target_channel, &self.orb.reply_channel(), req, Duration::from_secs(10))
                .await?;

            match reply.reply_status {
                Some(GiopReplyStatus::LOCATION_FORWARD) => {
                    if forwards == 0 {
                        return Err(OrbError::system(OrbError::TRANSIENT, "Exceeded LOCATION_FORWARD limit"));
                    }
                    forwards -= 1;
                    let fwd = reply
                        .payload
                        .get("forward_ior")
                        .and_then(Value::as_str)
                        .unwrap_or("");
                    *self.ior.lock().await = Ior::parse(fwd)?;
                }
                Some(GiopReplyStatus::USER_EXCEPTION) | Some(GiopReplyStatus::SYSTEM_EXCEPTION) => {
                    let ex = reply.payload.get("exception").unwrap_or(&Value::Null);
                    return Err(OrbError::from_wire_value(ex));
                }
                _ => {
                    return Ok(reply.payload.get("result").cloned().unwrap_or(Value::Null));
                }
            }
        }
    }

    pub async fn invoke_oneway(&self, operation: &str, args: Vec<Value>) -> Result<(), OrbError> {
        let ior = self.ior.lock().await.clone();
        let target_channel = if ior.channel.is_empty() {
            format!("{}.node.{}", self.orb.channel_prefix, ior.orb_id)
        } else {
            ior.channel.clone()
        };
        let req = GiopMessage::request(
            self.orb.next_request_id(),
            &self.orb.orb_id,
            "",
            ior.object_key,
            operation,
            args,
            true,
        );
        self.orb.transport.publish(&target_channel, &req).await
    }
}
