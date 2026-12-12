use crate::error::OrbError;
use crate::wire::GiopMessage;
use async_trait::async_trait;
use futures_util::{SinkExt, StreamExt};
use hmac::{Hmac, Mac};
use md5::{Digest, Md5};
use serde_json::{json, Value};
use sha2::Sha256;
use std::collections::HashMap;
use std::sync::Arc;
use std::time::{Duration, SystemTime, UNIX_EPOCH};
use tokio::sync::{oneshot, RwLock};
use tokio_tungstenite::{connect_async, tungstenite::Message};

type HmacSha256 = Hmac<Sha256>;

pub type GiopHandler = Arc<dyn Fn(GiopMessage) + Send + Sync>;

#[async_trait]
pub trait OrbTransport: Send + Sync {
    async fn connect(&self) -> Result<(), OrbError>;
    async fn disconnect(&self) -> Result<(), OrbError>;
    async fn subscribe(&self, channel: &str, handler: GiopHandler) -> Result<(), OrbError>;
    async fn publish(&self, channel: &str, msg: &GiopMessage) -> Result<(), OrbError>;
    async fn request(
        &self,
        target_channel: &str,
        reply_channel: &str,
        msg: GiopMessage,
        timeout: Duration,
    ) -> Result<GiopMessage, OrbError>;
}

#[derive(Default)]
pub struct InMemoryBus {
    channels: RwLock<HashMap<String, Vec<GiopHandler>>>,
}

impl InMemoryBus {
    pub fn new() -> Arc<Self> {
        Arc::new(Self::default())
    }
}

pub struct InMemoryTransport {
    bus: Arc<InMemoryBus>,
}

impl InMemoryTransport {
    pub fn new(bus: Arc<InMemoryBus>) -> Self {
        Self { bus }
    }
}

#[async_trait]
impl OrbTransport for InMemoryTransport {
    async fn connect(&self) -> Result<(), OrbError> {
        Ok(())
    }

    async fn disconnect(&self) -> Result<(), OrbError> {
        Ok(())
    }

    async fn subscribe(&self, channel: &str, handler: GiopHandler) -> Result<(), OrbError> {
        let mut guard = self.bus.channels.write().await;
        guard.entry(channel.to_string()).or_default().push(handler);
        Ok(())
    }

    async fn publish(&self, channel: &str, msg: &GiopMessage) -> Result<(), OrbError> {
        let handlers = {
            let guard = self.bus.channels.read().await;
            guard.get(channel).cloned().unwrap_or_default()
        };
        for h in handlers {
            h(msg.clone());
        }
        Ok(())
    }

    async fn request(
        &self,
        target_channel: &str,
        reply_channel: &str,
        msg: GiopMessage,
        timeout: Duration,
    ) -> Result<GiopMessage, OrbError> {
        let (tx, rx) = oneshot::channel();
        let tx_cell = Arc::new(tokio::sync::Mutex::new(Some(tx)));
        let req_id = msg.request_id.clone();

        self.subscribe(
            reply_channel,
            Arc::new(move |incoming| {
                if incoming.request_id == req_id {
                    if let Ok(mut guard) = tx_cell.try_lock() {
                        if let Some(sender) = guard.take() {
                            let _ = sender.send(incoming);
                        }
                    }
                }
            }),
        )
        .await?;

        self.publish(target_channel, &msg).await?;

        tokio::time::timeout(timeout, rx)
            .await
            .map_err(|_| OrbError::system(OrbError::TIMEOUT, "GIOP request timed out"))?
            .map_err(|_| OrbError::system(OrbError::COMM_FAILURE, "Reply channel closed"))
    }
}

pub struct ReverbTransport {
    pub scheme: String,
    pub host: String,
    pub port: u16,
    pub app_id: String,
    pub app_key: String,
    pub app_secret: String,
    pub dispatch_mode: String,
    http: reqwest::Client,
    subscriptions: Arc<RwLock<HashMap<String, Vec<GiopHandler>>>>,
    pending: Arc<RwLock<HashMap<String, oneshot::Sender<GiopMessage>>>>,
    ws_out: Arc<RwLock<Option<tokio::sync::mpsc::UnboundedSender<String>>>>,
    socket_id: Arc<RwLock<Option<String>>>,
}

impl ReverbTransport {
    pub fn new(
        scheme: impl Into<String>,
        host: impl Into<String>,
        port: u16,
        app_id: impl Into<String>,
        app_key: impl Into<String>,
        app_secret: impl Into<String>,
    ) -> Self {
        Self {
            scheme: scheme.into(),
            host: host.into(),
            port,
            app_id: app_id.into(),
            app_key: app_key.into(),
            app_secret: app_secret.into(),
            dispatch_mode: "auto".to_string(),
            http: reqwest::Client::new(),
            subscriptions: Arc::new(RwLock::new(HashMap::new())),
            pending: Arc::new(RwLock::new(HashMap::new())),
            ws_out: Arc::new(RwLock::new(None)),
            socket_id: Arc::new(RwLock::new(None)),
        }
    }

    fn sign_hmac(&self, message: &str) -> String {
        let mut mac = HmacSha256::new_from_slice(self.app_secret.as_bytes()).expect("hmac key");
        mac.update(message.as_bytes());
        hex::encode(mac.finalize().into_bytes())
    }
}

#[async_trait]
impl OrbTransport for ReverbTransport {
    async fn connect(&self) -> Result<(), OrbError> {
        if self.ws_out.read().await.is_some() {
            return Ok(());
        }
        let ws_scheme = if self.scheme == "https" { "wss" } else { "ws" };
        let url = format!(
            "{ws_scheme}://{}:{}/app/{}?protocol=7&client=ns-orb-rust&version=1.0",
            self.host, self.port, self.app_key
        );

        let (ws_stream, _) = connect_async(&url)
            .await
            .map_err(|e| OrbError::system(OrbError::COMM_FAILURE, e.to_string()))?;
        let (mut write, mut read) = ws_stream.split();
        let (tx, mut rx) = tokio::sync::mpsc::unbounded_channel::<String>();
        *self.ws_out.write().await = Some(tx.clone());

        tokio::spawn(async move {
            while let Some(payload) = rx.recv().await {
                if write.send(Message::Text(payload)).await.is_err() {
                    break;
                }
            }
        });

        let subscriptions = self.subscriptions.clone();
        let pending = self.pending.clone();
        let socket_id = self.socket_id.clone();
        let app_key = self.app_key.clone();
        let app_secret = self.app_secret.clone();

        tokio::spawn(async move {
            while let Some(Ok(Message::Text(raw))) = read.next().await {
                let Ok(frame) = serde_json::from_str::<Value>(&raw) else {
                    continue;
                };
                let event = frame.get("event").and_then(Value::as_str).unwrap_or("");
                let mut data = frame.get("data").cloned().unwrap_or(Value::Null);
                if let Some(s) = data.as_str() {
                    if let Ok(parsed) = serde_json::from_str::<Value>(s) {
                        data = parsed;
                    }
                }

                if event == "pusher:connection_established" {
                    let sid = data.get("socket_id").and_then(Value::as_str).map(str::to_string);
                    *socket_id.write().await = sid.clone();
                    let chans: Vec<String> = subscriptions.read().await.keys().cloned().collect();
                    for ch in chans {
                        let mut sub_data = json!({ "channel": ch });
                        if ch.starts_with("private-") || ch.starts_with("presence-") {
                            let mut mac = HmacSha256::new_from_slice(app_secret.as_bytes()).unwrap();
                            mac.update(format!("{}:{ch}", sid.as_deref().unwrap_or("")).as_bytes());
                            sub_data["auth"] = json!(format!("{app_key}:{}", hex::encode(mac.finalize().into_bytes())));
                        }
                        let _ = tx.send(json!({ "event": "pusher:subscribe", "data": sub_data }).to_string());
                    }
                    continue;
                }

                if event == "pusher:ping" {
                    let _ = tx.send(json!({ "event": "pusher:pong", "data": {} }).to_string());
                    continue;
                }

                if event == "giop.message" || event == "client-giop" {
                    if let Ok(giop) = serde_json::from_value::<GiopMessage>(data) {
                        if giop.msg_type == crate::wire::GiopMessageType::Reply
                            || giop.msg_type == crate::wire::GiopMessageType::LocateReply
                        {
                            if let Some(sender) = pending.write().await.remove(&giop.request_id) {
                                let _ = sender.send(giop);
                                continue;
                            }
                        }
                        if let Some(ch) = frame.get("channel").and_then(Value::as_str) {
                            let handlers = subscriptions.read().await.get(ch).cloned().unwrap_or_default();
                            for h in handlers {
                                h(giop.clone());
                            }
                        }
                    }
                }
            }
        });

        Ok(())
    }

    async fn disconnect(&self) -> Result<(), OrbError> {
        *self.ws_out.write().await = None;
        Ok(())
    }

    async fn subscribe(&self, channel: &str, handler: GiopHandler) -> Result<(), OrbError> {
        let mut guard = self.subscriptions.write().await;
        let is_new = !guard.contains_key(channel);
        guard.entry(channel.to_string()).or_default().push(handler);
        drop(guard);

        if is_new {
            if let Some(tx) = self.ws_out.read().await.as_ref() {
                let mut sub_data = json!({ "channel": channel });
                if channel.starts_with("private-") || channel.starts_with("presence-") {
                    let sid = self.socket_id.read().await.clone().unwrap_or_default();
                    sub_data["auth"] = json!(format!("{}:{}", self.app_key, self.sign_hmac(&format!("{sid}:{channel}"))));
                }
                let _ = tx.send(json!({ "event": "pusher:subscribe", "data": sub_data }).to_string());
            }
        }
        Ok(())
    }

    async fn publish(&self, channel: &str, msg: &GiopMessage) -> Result<(), OrbError> {
        if self.dispatch_mode == "websocket" || (self.dispatch_mode == "auto" && channel.starts_with("private-")) {
            if let Some(tx) = self.ws_out.read().await.as_ref() {
                let frame = json!({
                    "event": "client-giop",
                    "channel": channel,
                    "data": msg,
                });
                tx.send(frame.to_string())
                    .map_err(|e| OrbError::system(OrbError::COMM_FAILURE, e.to_string()))?;
                return Ok(());
            }
        }

        let body = json!({
            "name": "giop.message",
            "channels": [channel],
            "data": serde_json::to_string(msg).map_err(|e| OrbError::system(OrbError::MARSHAL, e.to_string()))?,
        })
        .to_string();

        let path = format!("/apps/{}/events", self.app_id);
        let ts = SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .unwrap_or_default()
            .as_secs();
        let body_md5 = hex::encode(Md5::digest(body.as_bytes()));
        let query = format!(
            "auth_key={}&auth_timestamp={ts}&auth_version=1.0&body_md5={body_md5}",
            self.app_key
        );
        let sig = self.sign_hmac(&format!("POST\n{path}\n{query}"));
        let url = format!("{}://{}:{}{path}?{query}&auth_signature={sig}", self.scheme, self.host, self.port);

        let resp = self
            .http
            .post(url)
            .header("Content-Type", "application/json")
            .body(body)
            .send()
            .await
            .map_err(|e| OrbError::system(OrbError::COMM_FAILURE, e.to_string()))?;
        if !resp.status().is_success() {
            return Err(OrbError::system(
                OrbError::COMM_FAILURE,
                format!("Reverb HTTP trigger failed with status {}", resp.status()),
            ));
        }
        Ok(())
    }

    async fn request(
        &self,
        target_channel: &str,
        reply_channel: &str,
        msg: GiopMessage,
        timeout: Duration,
    ) -> Result<GiopMessage, OrbError> {
        self.connect().await?;
        self.subscribe(reply_channel, Arc::new(|_| {})).await?;

        let (tx, rx) = oneshot::channel();
        self.pending.write().await.insert(msg.request_id.clone(), tx);
        self.publish(target_channel, &msg).await?;

        tokio::time::timeout(timeout, rx)
            .await
            .map_err(|_| OrbError::system(OrbError::TIMEOUT, "GIOP request timed out"))?
            .map_err(|_| OrbError::system(OrbError::COMM_FAILURE, "Reply channel dropped"))
    }
}
