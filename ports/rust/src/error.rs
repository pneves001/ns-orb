use serde::{Deserialize, Serialize};
use serde_json::Value;
use thiserror::Error;

#[derive(Debug, Clone, Error, Serialize, Deserialize)]
pub enum OrbError {
    #[error("CORBA SystemException {exception_id}: {message}")]
    System {
        exception_id: String,
        message: String,
        minor_code: u32,
        completion_status: String,
    },
    #[error("CORBA UserException {exception_id}: {message}")]
    User {
        exception_id: String,
        message: String,
        fields: Value,
    },
}

impl OrbError {
    pub const OBJECT_NOT_EXIST: &'static str = "IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0";
    pub const BAD_OPERATION: &'static str = "IDL:omg.org/CORBA/BAD_OPERATION:1.0";
    pub const BAD_PARAM: &'static str = "IDL:omg.org/CORBA/BAD_PARAM:1.0";
    pub const COMM_FAILURE: &'static str = "IDL:omg.org/CORBA/COMM_FAILURE:1.0";
    pub const TRANSIENT: &'static str = "IDL:omg.org/CORBA/TRANSIENT:1.0";
    pub const TIMEOUT: &'static str = "IDL:omg.org/CORBA/TIMEOUT:1.0";
    pub const INV_OBJREF: &'static str = "IDL:omg.org/CORBA/INV_OBJREF:1.0";
    pub const MARSHAL: &'static str = "IDL:omg.org/CORBA/MARSHAL:1.0";
    pub const INTERNAL: &'static str = "IDL:omg.org/CORBA/INTERNAL:1.0";

    pub fn system(exception_id: impl Into<String>, message: impl Into<String>) -> Self {
        Self::System {
            exception_id: exception_id.into(),
            message: message.into(),
            minor_code: 0,
            completion_status: "COMPLETED_NO".to_string(),
        }
    }

    pub fn user(exception_id: impl Into<String>, message: impl Into<String>, fields: Value) -> Self {
        Self::User {
            exception_id: exception_id.into(),
            message: message.into(),
            fields,
        }
    }

    pub fn to_wire_value(&self) -> Value {
        match self {
            Self::System {
                exception_id,
                message,
                minor_code,
                completion_status,
            } => serde_json::json!({
                "kind": "system",
                "exception_id": exception_id,
                "message": message,
                "minor_code": minor_code,
                "completion_status": completion_status,
            }),
            Self::User {
                exception_id,
                message,
                fields,
            } => serde_json::json!({
                "kind": "user",
                "exception_id": exception_id,
                "message": message,
                "fields": fields,
            }),
        }
    }

    pub fn from_wire_value(v: &Value) -> Self {
        let kind = v.get("kind").and_then(Value::as_str).unwrap_or("system");
        let exception_id = v
            .get("exception_id")
            .and_then(Value::as_str)
            .unwrap_or(Self::INTERNAL)
            .to_string();
        let message = v
            .get("message")
            .and_then(Value::as_str)
            .unwrap_or("")
            .to_string();

        if kind == "user" {
            Self::User {
                exception_id,
                message,
                fields: v.get("fields").cloned().unwrap_or(Value::Null),
            }
        } else {
            Self::System {
                exception_id,
                message,
                minor_code: v.get("minor_code").and_then(Value::as_u64).unwrap_or(0) as u32,
                completion_status: v
                    .get("completion_status")
                    .and_then(Value::as_str)
                    .unwrap_or("COMPLETED_NO")
                    .to_string(),
            }
        }
    }
}
