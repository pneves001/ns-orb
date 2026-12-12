use crate::error::OrbError;
use crate::poa::Servant;
use crate::transport::OrbTransport;
use crate::wire::GiopMessage;
use async_trait::async_trait;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::collections::{HashMap, HashSet, VecDeque};
use std::sync::Arc;
use std::time::{SystemTime, UNIX_EPOCH};
use tokio::sync::RwLock;
use uuid::Uuid;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct OrbEvent {
    pub event_id: String,
    pub topic: String,
    pub source_orb_id: String,
    pub payload: Value,
    #[serde(default)]
    pub headers: HashMap<String, Value>,
    pub timestamp: u64,
}

pub type OrbEventListener = Arc<dyn Fn(OrbEvent) + Send + Sync>;

pub struct EventChannel {
    pub orb_id: String,
    pub channel_prefix: String,
    pub max_buffer_size: usize,
    transport: Arc<dyn OrbTransport>,
    subscriptions: Arc<RwLock<HashMap<String, (String, OrbEventListener)>>>,
    wire_subscribed: Arc<RwLock<HashSet<String>>>,
    buffer: Arc<RwLock<VecDeque<OrbEvent>>>,
}

impl EventChannel {
    pub fn new(orb_id: impl Into<String>, transport: Arc<dyn OrbTransport>, channel_prefix: impl Into<String>) -> Self {
        Self {
            orb_id: orb_id.into(),
            channel_prefix: channel_prefix.into(),
            max_buffer_size: 200,
            transport,
            subscriptions: Arc::new(RwLock::new(HashMap::new())),
            wire_subscribed: Arc::new(RwLock::new(HashSet::new())),
            buffer: Arc::new(RwLock::new(VecDeque::new())),
        }
    }

    pub fn wire_channel(&self, topic: &str) -> String {
        if topic.contains('*') {
            format!("{}.*", self.channel_prefix)
        } else {
            format!("{}.{}", self.channel_prefix, topic)
        }
    }

    pub async fn publish(&self, topic: &str, payload: Value) -> Result<OrbEvent, OrbError> {
        let ts = SystemTime::now().duration_since(UNIX_EPOCH).unwrap_or_default().as_secs();
        let event = OrbEvent {
            event_id: format!("{}-evt-{}", self.orb_id, Uuid::new_v4()),
            topic: topic.to_string(),
            source_orb_id: self.orb_id.clone(),
            payload,
            headers: HashMap::new(),
            timestamp: ts,
        };

        let mut giop = GiopMessage::request(
            &event.event_id,
            &self.orb_id,
            "",
            "EventChannel",
            "push",
            vec![serde_json::to_value(&event).unwrap_or(Value::Null)],
            true,
        );
        giop.service_contexts.insert("event_topic".to_string(), json!(topic));

        let exact = format!("{}.{}", self.channel_prefix, topic);
        let firehose = format!("{}.*", self.channel_prefix);
        self.transport.publish(&exact, &giop).await?;
        if firehose != exact {
            self.transport.publish(&firehose, &giop).await?;
        }

        Ok(event)
    }

    pub async fn subscribe(&self, topic_pattern: &str, listener: OrbEventListener) -> Result<String, OrbError> {
        let sub_id = format!("sub-{}", Uuid::new_v4());
        self.subscriptions
            .write()
            .await
            .insert(sub_id.clone(), (topic_pattern.to_string(), listener));

        let wire_ch = self.wire_channel(topic_pattern);
        if self.wire_subscribed.write().await.insert(wire_ch.clone()) {
            let subs = self.subscriptions.clone();
            let buf = self.buffer.clone();
            let max_buf = self.max_buffer_size;
            self.transport
                .subscribe(
                    &wire_ch,
                    Arc::new(move |msg| {
                        let subs = subs.clone();
                        let buf = buf.clone();
                        tokio::spawn(async move {
                            let arg = msg
                                .payload
                                .get("arguments")
                                .and_then(Value::as_array)
                                .and_then(|a| a.first())
                                .cloned();
                            if let Some(val) = arg {
                                if let Ok(evt) = serde_json::from_value::<OrbEvent>(val) {
                                    let mut guard = buf.write().await;
                                    if guard.iter().any(|e| e.event_id == evt.event_id) {
                                        return;
                                    }
                                    guard.push_back(evt.clone());
                                    if guard.len() > max_buf {
                                        guard.pop_front();
                                    }
                                    drop(guard);

                                    let listeners: Vec<(String, OrbEventListener)> =
                                        subs.read().await.values().cloned().collect();
                                    for (pattern, cb) in listeners {
                                        if topic_matches(&pattern, &evt.topic) {
                                            cb(evt.clone());
                                        }
                                    }
                                }
                            }
                        });
                    }),
                )
                .await?;
        }

        Ok(sub_id)
    }

    pub async fn pull(&self, topic_pattern: &str, limit: usize) -> Vec<OrbEvent> {
        let matched: Vec<OrbEvent> = self
            .buffer
            .read()
            .await
            .iter()
            .filter(|e| topic_matches(topic_pattern, &e.topic))
            .cloned()
            .collect();
        matched.into_iter().rev().take(limit).collect::<Vec<_>>().into_iter().rev().collect()
    }
}

pub fn topic_matches(pattern: &str, topic: &str) -> bool {
    if pattern == "*" || pattern == topic {
        return true;
    }
    if let Some(prefix) = pattern.strip_suffix(".*") {
        return topic.starts_with(prefix);
    }
    false
}

pub struct EventChannelServant {
    pub channel: Arc<EventChannel>,
}

#[async_trait]
impl Servant for EventChannelServant {
    fn interface_id(&self) -> &'static str {
        "IDL:omg.org/CosEventChannelAdmin/EventChannel:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "pull" => {
                let pat = args.first().and_then(Value::as_str).unwrap_or("*");
                Ok(json!(self.channel.pull(pat, 50).await))
            }
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown EventChannel op: {operation}"))),
        }
    }
}
