use crate::error::OrbError;
use base64::{engine::general_purpose::URL_SAFE_NO_PAD, Engine as _};
use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use std::collections::HashMap;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub enum GiopMessageType {
    Request,
    Reply,
    CancelRequest,
    LocateRequest,
    LocateReply,
    CloseConnection,
    MessageError,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[allow(non_camel_case_types)]
pub enum GiopReplyStatus {
    NO_EXCEPTION,
    USER_EXCEPTION,
    SYSTEM_EXCEPTION,
    LOCATION_FORWARD,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
#[allow(non_camel_case_types)]
pub enum GiopLocateStatus {
    UNKNOWN_OBJECT,
    OBJECT_HERE,
    OBJECT_FORWARD,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct GiopMessage {
    pub protocol: String,
    #[serde(rename = "type")]
    pub msg_type: GiopMessageType,
    pub request_id: String,
    pub source_orb_id: String,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub reply_channel: String,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub object_key: String,
    #[serde(default, skip_serializing_if = "String::is_empty")]
    pub operation: String,
    #[serde(default, skip_serializing_if = "is_false")]
    pub oneway: bool,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub reply_status: Option<GiopReplyStatus>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub locate_status: Option<GiopLocateStatus>,
    #[serde(default)]
    pub payload: Value,
    #[serde(default, skip_serializing_if = "HashMap::is_empty")]
    pub service_contexts: HashMap<String, Value>,
}

fn is_false(b: &bool) -> bool {
    !*b
}

impl GiopMessage {
    pub const PROTOCOL: &'static str = "NS-GIOP/1.0";

    pub fn request(
        request_id: impl Into<String>,
        source_orb_id: impl Into<String>,
        reply_channel: impl Into<String>,
        object_key: impl Into<String>,
        operation: impl Into<String>,
        arguments: Vec<Value>,
        oneway: bool,
    ) -> Self {
        Self {
            protocol: Self::PROTOCOL.to_string(),
            msg_type: GiopMessageType::Request,
            request_id: request_id.into(),
            source_orb_id: source_orb_id.into(),
            reply_channel: reply_channel.into(),
            object_key: object_key.into(),
            operation: operation.into(),
            oneway,
            reply_status: None,
            locate_status: None,
            payload: json!({ "arguments": arguments }),
            service_contexts: HashMap::new(),
        }
    }

    pub fn reply_ok(
        request_id: impl Into<String>,
        source_orb_id: impl Into<String>,
        result: Value,
    ) -> Self {
        Self {
            protocol: Self::PROTOCOL.to_string(),
            msg_type: GiopMessageType::Reply,
            request_id: request_id.into(),
            source_orb_id: source_orb_id.into(),
            reply_channel: String::new(),
            object_key: String::new(),
            operation: String::new(),
            oneway: false,
            reply_status: Some(GiopReplyStatus::NO_EXCEPTION),
            locate_status: None,
            payload: json!({ "result": result }),
            service_contexts: HashMap::new(),
        }
    }

    pub fn reply_error(
        request_id: impl Into<String>,
        source_orb_id: impl Into<String>,
        err: &OrbError,
    ) -> Self {
        let status = match err {
            OrbError::User { .. } => GiopReplyStatus::USER_EXCEPTION,
            OrbError::System { .. } => GiopReplyStatus::SYSTEM_EXCEPTION,
        };
        Self {
            protocol: Self::PROTOCOL.to_string(),
            msg_type: GiopMessageType::Reply,
            request_id: request_id.into(),
            source_orb_id: source_orb_id.into(),
            reply_channel: String::new(),
            object_key: String::new(),
            operation: String::new(),
            oneway: false,
            reply_status: Some(status),
            locate_status: None,
            payload: json!({ "exception": err.to_wire_value() }),
            service_contexts: HashMap::new(),
        }
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Ior {
    #[serde(default = "default_version")]
    pub v: u8,
    pub type_id: String,
    pub orb_id: String,
    pub object_key: String,
    pub channel: String,
    #[serde(default)]
    pub profiles: Vec<Value>,
    #[serde(default)]
    pub metadata: HashMap<String, Value>,
}

fn default_version() -> u8 {
    1
}

impl Ior {
    pub const PREFIX: &'static str = "NSIOR:";

    pub fn encode(&self) -> Result<String, OrbError> {
        let raw = serde_json::to_vec(self)
            .map_err(|e| OrbError::system(OrbError::MARSHAL, e.to_string()))?;
        Ok(format!("{}{}", Self::PREFIX, URL_SAFE_NO_PAD.encode(raw)))
    }

    pub fn to_corbaloc(&self) -> String {
        let p = self.profiles.first();
        let scheme = p
            .and_then(|v| v.get("scheme"))
            .and_then(Value::as_str)
            .unwrap_or("http");
        let corba_scheme = if scheme == "https" { "reverbs" } else { "reverb" };
        let host = p
            .and_then(|v| v.get("host"))
            .and_then(Value::as_str)
            .unwrap_or("127.0.0.1");
        let port = p.and_then(|v| v.get("port")).and_then(Value::as_u64).unwrap_or(8080);
        let app_key = p.and_then(|v| v.get("app_key")).and_then(Value::as_str).unwrap_or("");
        if app_key.is_empty() {
            format!("corbaloc:{corba_scheme}://{host}:{port}/{}/{}", self.orb_id, self.object_key)
        } else {
            format!(
                "corbaloc:{corba_scheme}://{app_key}@{host}:{port}/{}/{}",
                self.orb_id, self.object_key
            )
        }
    }

    pub fn parse(reference: &str) -> Result<Self, OrbError> {
        if let Some(encoded) = reference.strip_prefix(Self::PREFIX) {
            let bytes = URL_SAFE_NO_PAD
                .decode(encoded)
                .map_err(|e| OrbError::system(OrbError::INV_OBJREF, e.to_string()))?;
            return serde_json::from_slice(&bytes)
                .map_err(|e| OrbError::system(OrbError::INV_OBJREF, e.to_string()));
        }

        if let Some(rest) = reference
            .strip_prefix("corbaloc:reverbs://")
            .or_else(|| reference.strip_prefix("corbaloc:reverb://"))
        {
            let is_tls = reference.starts_with("corbaloc:reverbs://");
            let parts: Vec<&str> = rest.splitn(3, '/').collect();
            if parts.len() < 3 {
                return Err(OrbError::system(
                    OrbError::INV_OBJREF,
                    format!("Malformed corbaloc URI: {reference}"),
                ));
            }
            let (app_key, host_port) = match parts[0].split_once('@') {
                Some((k, hp)) => (k, hp),
                None => ("", parts[0]),
            };
            let (host, port) = match host_port.rsplit_once(':') {
                Some((h, p)) => (h, p.parse::<u16>().unwrap_or(if is_tls { 443 } else { 8080 })),
                None => (host_port, if is_tls { 443 } else { 8080 }),
            };
            let orb_id = parts[1].to_string();
            let object_key = parts[2].to_string();
            return Ok(Self {
                v: 1,
                type_id: "IDL:omg.org/CORBA/Object:1.0".to_string(),
                channel: format!("orb.node.{orb_id}"),
                orb_id,
                object_key,
                profiles: vec![json!({
                    "transport": "reverb",
                    "scheme": if is_tls { "https" } else { "http" },
                    "host": host,
                    "port": port,
                    "app_key": app_key,
                })],
                metadata: HashMap::new(),
            });
        }

        Err(OrbError::system(
            OrbError::INV_OBJREF,
            format!("Unsupported IOR format: {reference}"),
        ))
    }
}
