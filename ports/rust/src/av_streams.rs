use crate::error::OrbError;
use crate::orb::Orb;
use crate::poa::Servant;
use crate::wire::GiopMessage;
use async_trait::async_trait;
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::collections::{HashMap, VecDeque};
use std::sync::Arc;
use tokio::sync::RwLock;
use uuid::Uuid;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[allow(non_camel_case_types)]
pub enum StreamState {
    CREATED,
    BOUND,
    STARTED,
    PAUSED,
    STOPPED,
    DESTROYED,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct QoS {
    pub flow_name: String,
    pub media_type: String,
    pub codec: String,
    #[serde(default)]
    pub bitrate_kbps: u32,
    #[serde(default)]
    pub sample_rate: u32,
    #[serde(default)]
    pub channels: u16,
    #[serde(default)]
    pub width: u32,
    #[serde(default)]
    pub height: u32,
    #[serde(default)]
    pub fps: u32,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct StreamQoS {
    pub stream_name: String,
    pub flows: Vec<QoS>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MediaFrame {
    pub stream_id: String,
    pub flow_name: String,
    pub media_type: String,
    pub sequence: u64,
    pub timestamp_ms: u64,
    pub codec: String,
    #[serde(default)]
    pub keyframe: bool,
    pub data_base64: String,
}

pub struct VDev {
    pub device_name: String,
    flows: RwLock<HashMap<String, QoS>>,
}

impl VDev {
    pub fn new(device_name: impl Into<String>, qos: StreamQoS) -> Self {
        let mut map = HashMap::new();
        for f in qos.flows {
            map.insert(f.flow_name.clone(), f);
        }
        Self {
            device_name: device_name.into(),
            flows: RwLock::new(map),
        }
    }
}

#[async_trait]
impl Servant for VDev {
    fn interface_id(&self) -> &'static str {
        "IDL:omg.org/AVStreams/VDev:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "setFormat" => {
                let flow = args.first().and_then(Value::as_str).unwrap_or("audio").to_string();
                let codec = args.get(1).and_then(Value::as_str).unwrap_or("opus").to_string();
                let mut guard = self.flows.write().await;
                if let Some(q) = guard.get_mut(&flow) {
                    q.codec = codec;
                }
                Ok(Value::Bool(true))
            }
            "getFormat" => {
                let flow = args.first().and_then(Value::as_str).unwrap_or("audio");
                let codec = self.flows.read().await.get(flow).map(|q| q.codec.clone()).unwrap_or_else(|| "opus".into());
                Ok(Value::String(codec))
            }
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown VDev op: {operation}"))),
        }
    }
}

pub struct StreamEndPoint {
    pub orb: Arc<Orb>,
    pub stream_id: String,
    pub role: String,
    pub state: RwLock<StreamState>,
    pub qos: RwLock<StreamQoS>,
    buffers: Arc<RwLock<HashMap<String, VecDeque<MediaFrame>>>>,
}

impl StreamEndPoint {
    pub fn new(orb: Arc<Orb>, stream_id: impl Into<String>, role: impl Into<String>, qos: StreamQoS) -> Self {
        Self {
            orb,
            stream_id: stream_id.into(),
            role: role.into(),
            state: RwLock::new(StreamState::CREATED),
            qos: RwLock::new(qos),
            buffers: Arc::new(RwLock::new(HashMap::new())),
        }
    }

    pub fn flow_channel(&self, flow_name: &str) -> String {
        format!("orb.av.stream.{}.{}", self.stream_id, flow_name)
    }

    pub async fn push_frame(&self, frame: MediaFrame) -> Result<(), OrbError> {
        if self.role == "A" {
            let ch = self.flow_channel(&frame.flow_name);
            let giop = GiopMessage::request(
                format!("{}-{}-{}", self.stream_id, frame.flow_name, frame.sequence),
                &self.orb.orb_id,
                "",
                format!("StreamEndPoint_{}_B", self.stream_id),
                "pushFrame",
                vec![serde_json::to_value(&frame).unwrap_or(Value::Null)],
                true,
            );
            return self.orb.transport.publish(&ch, &giop).await;
        }
        self.ingest_frame(frame).await;
        Ok(())
    }

    pub async fn ingest_frame(&self, frame: MediaFrame) {
        let state = self.state.read().await.clone();
        if state == StreamState::PAUSED || state == StreamState::DESTROYED {
            return;
        }
        let mut guard = self.buffers.write().await;
        let q = guard.entry(frame.flow_name.clone()).or_default();
        q.push_back(frame);
        if q.len() > 250 {
            q.pop_front();
        }
    }

    pub async fn pull_frames(&self, flow_name: &str, limit: usize) -> Vec<MediaFrame> {
        self.buffers
            .read()
            .await
            .get(flow_name)
            .map(|q| q.iter().rev().take(limit).cloned().collect::<Vec<_>>().into_iter().rev().collect())
            .unwrap_or_default()
    }
}

#[async_trait]
impl Servant for StreamEndPoint {
    fn interface_id(&self) -> &'static str {
        if self.role == "B" {
            "IDL:omg.org/AVStreams/StreamEndPoint_B:1.0"
        } else {
            "IDL:omg.org/AVStreams/StreamEndPoint_A:1.0"
        }
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        match operation {
            "connect" => {
                if let Ok(new_qos) = serde_json::from_value::<StreamQoS>(args.get(1).cloned().unwrap_or(Value::Null)) {
                    if self.role == "B" {
                        for flow in &new_qos.flows {
                            let bufs = self.buffers.clone();
                            let ch = self.flow_channel(&flow.flow_name);
                            self.orb
                                .transport
                                .subscribe(
                                    &ch,
                                    Arc::new(move |msg| {
                                        let bufs = bufs.clone();
                                        tokio::spawn(async move {
                                            if let Some(val) = msg.payload.get("arguments").and_then(Value::as_array).and_then(|a| a.first()) {
                                                if let Ok(frame) = serde_json::from_value::<MediaFrame>(val.clone()) {
                                                    let mut guard = bufs.write().await;
                                                    let q = guard.entry(frame.flow_name.clone()).or_default();
                                                    q.push_back(frame);
                                                    if q.len() > 250 {
                                                        q.pop_front();
                                                    }
                                                }
                                            }
                                        });
                                    }),
                                )
                                .await?;
                        }
                    }
                    *self.qos.write().await = new_qos;
                }
                *self.state.write().await = StreamState::BOUND;
                Ok(Value::Bool(true))
            }
            "start" | "resume" => {
                *self.state.write().await = StreamState::STARTED;
                Ok(Value::Null)
            }
            "pause" => {
                *self.state.write().await = StreamState::PAUSED;
                Ok(Value::Null)
            }
            "stop" => {
                *self.state.write().await = StreamState::STOPPED;
                Ok(Value::Null)
            }
            "pushFrame" => {
                if let Ok(frame) = serde_json::from_value::<MediaFrame>(args.first().cloned().unwrap_or(Value::Null)) {
                    self.ingest_frame(frame).await;
                }
                Ok(Value::Bool(true))
            }
            "pullFrames" => {
                let flow = args.first().and_then(Value::as_str).unwrap_or("audio");
                let limit = args.get(1).and_then(Value::as_u64).unwrap_or(50) as usize;
                Ok(json!(self.pull_frames(flow, limit).await))
            }
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown StreamEndPoint op: {operation}"))),
        }
    }
}

pub struct MMDevice {
    pub orb: Arc<Orb>,
    pub device_name: String,
    pub direction: String,
}

#[async_trait]
impl Servant for MMDevice {
    fn interface_id(&self) -> &'static str {
        "IDL:omg.org/AVStreams/MMDevice:1.0"
    }

    async fn dispatch(&self, operation: &str, args: Vec<Value>) -> Result<Value, OrbError> {
        let stream_id = args.first().and_then(Value::as_str).unwrap_or("");
        let qos = serde_json::from_value::<StreamQoS>(args.get(1).cloned().unwrap_or(Value::Null))
            .unwrap_or(StreamQoS {
                stream_name: stream_id.to_string(),
                flows: vec![],
            });

        match operation {
            "createVDev" => {
                let vd = Arc::new(VDev::new(&self.device_name, qos));
                let ior = self.orb.activate_servant(&format!("AV_VDev_{}_{}", self.device_name, stream_id), vd).await;
                Ok(Value::String(ior.encode()?))
            }
            "createEndpoint" | "create_A" | "create_B" => {
                let role = if self.direction == "sink" { "B" } else { "A" };
                let ep = Arc::new(StreamEndPoint::new(self.orb.clone(), stream_id, role, qos));
                let ior = self
                    .orb
                    .activate_servant(&format!("AV_EndPoint_{}_{}_{}", self.device_name, stream_id, role), ep)
                    .await;
                Ok(Value::String(ior.encode()?))
            }
            _ => Err(OrbError::system(OrbError::BAD_OPERATION, format!("Unknown MMDevice op: {operation}"))),
        }
    }
}

pub struct StreamCtrl {
    pub orb: Arc<Orb>,
    streams: RwLock<HashMap<String, Value>>,
}

impl StreamCtrl {
    pub fn new(orb: Arc<Orb>) -> Self {
        Self {
            orb,
            streams: RwLock::new(HashMap::new()),
        }
    }

    pub async fn bind_devs(&self, a_dev_ior: &str, b_dev_ior: &str, qos: StreamQoS) -> Result<Value, OrbError> {
        let stream_id = format!("{}-av-{}", self.orb.orb_id, Uuid::new_v4());
        let a_dev = self.orb.string_to_object(a_dev_ior)?;
        let b_dev = self.orb.string_to_object(b_dev_ior)?;
        let qos_val = serde_json::to_value(&qos).unwrap_or(Value::Null);

        let a_vdev_ior = a_dev.invoke("createVDev", vec![json!(stream_id), qos_val.clone()]).await?.as_str().unwrap_or("").to_string();
        let b_vdev_ior = b_dev.invoke("createVDev", vec![json!(stream_id), qos_val.clone()]).await?.as_str().unwrap_or("").to_string();
        let a_ep_ior = a_dev.invoke("createEndpoint", vec![json!(stream_id), qos_val.clone()]).await?.as_str().unwrap_or("").to_string();
        let b_ep_ior = b_dev.invoke("createEndpoint", vec![json!(stream_id), qos_val.clone()]).await?.as_str().unwrap_or("").to_string();

        self.orb.string_to_object(&a_ep_ior)?.invoke("connect", vec![json!(b_ep_ior), qos_val.clone()]).await?;
        self.orb.string_to_object(&b_ep_ior)?.invoke("connect", vec![json!(a_ep_ior), qos_val.clone()]).await?;

        let binding = json!({
            "stream_id": stream_id,
            "source_endpoint_ior": a_ep_ior,
            "sink_endpoint_ior": b_ep_ior,
            "source_vdev_ior": a_vdev_ior,
            "sink_vdev_ior": b_vdev_ior,
            "state": "BOUND",
            "qos": qos_val,
        });
        self.streams.write().await.insert(stream_id, binding.clone());
        Ok(binding)
    }

    pub async fn start(&self, stream_id: &str) -> Result<(), OrbError> {
        let binding = self.streams.read().await.get(stream_id).cloned()
            .ok_or_else(|| OrbError::user("IDL:omg.org/AVStreams/StreamError:1.0", "Unknown stream", Value::Null))?;
        let sink = binding.get("sink_endpoint_ior").and_then(Value::as_str).unwrap_or("");
        let src = binding.get("source_endpoint_ior").and_then(Value::as_str).unwrap_or("");
        self.orb.string_to_object(sink)?.invoke("start", vec![]).await?;
        self.orb.string_to_object(src)?.invoke("start", vec![]).await?;
        Ok(())
    }
}

pub struct AVStreamsManager {
    pub orb: Arc<Orb>,
}

impl AVStreamsManager {
    pub async fn create_mm_device(&self, device_name: &str, direction: &str) -> Arc<MMDevice> {
        let dev = Arc::new(MMDevice {
            orb: self.orb.clone(),
            device_name: device_name.to_string(),
            direction: direction.to_string(),
        });
        self.orb.activate_servant(&format!("AV_MMDevice_{device_name}"), dev.clone()).await;
        dev
    }

    pub async fn stream_ctrl(&self) -> Arc<StreamCtrl> {
        let ctrl = Arc::new(StreamCtrl::new(self.orb.clone()));
        self.orb.activate_servant("AV_StreamCtrl", ctrl.clone()).await;
        ctrl
    }
}
