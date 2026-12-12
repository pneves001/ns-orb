package nsorb

import "fmt"

const (
	ErrObjectNotExist = "IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0"
	ErrBadOperation   = "IDL:omg.org/CORBA/BAD_OPERATION:1.0"
	ErrBadParam       = "IDL:omg.org/CORBA/BAD_PARAM:1.0"
	ErrCommFailure    = "IDL:omg.org/CORBA/COMM_FAILURE:1.0"
	ErrTransient      = "IDL:omg.org/CORBA/TRANSIENT:1.0"
	ErrTimeout        = "IDL:omg.org/CORBA/TIMEOUT:1.0"
	ErrInvObjref      = "IDL:omg.org/CORBA/INV_OBJREF:1.0"
	ErrMarshal        = "IDL:omg.org/CORBA/MARSHAL:1.0"
	ErrInternal       = "IDL:omg.org/CORBA/INTERNAL:1.0"
)

type SystemException struct {
	ExceptionID      string `json:"exception_id"`
	Message          string `json:"message"`
	MinorCode        int    `json:"minor_code"`
	CompletionStatus string `json:"completion_status"`
}

func NewSystemException(id, msg string) *SystemException {
	return &SystemException{
		ExceptionID:      id,
		Message:          msg,
		CompletionStatus: "COMPLETED_NO",
	}
}

func (e *SystemException) Error() string {
	return fmt.Sprintf("CORBA SystemException %s: %s", e.ExceptionID, e.Message)
}

func (e *SystemException) ToWire() map[string]any {
	return map[string]any{
		"kind":              "system",
		"exception_id":      e.ExceptionID,
		"message":           e.Message,
		"minor_code":        e.MinorCode,
		"completion_status": e.CompletionStatus,
	}
}

type UserException struct {
	ExceptionID string         `json:"exception_id"`
	Message     string         `json:"message"`
	Fields      map[string]any `json:"fields"`
}

func NewUserException(id, msg string, fields map[string]any) *UserException {
	return &UserException{ExceptionID: id, Message: msg, Fields: fields}
}

func (e *UserException) Error() string {
	return fmt.Sprintf("CORBA UserException %s: %s", e.ExceptionID, e.Message)
}

func (e *UserException) ToWire() map[string]any {
	return map[string]any{
		"kind":         "user",
		"exception_id": e.ExceptionID,
		"message":      e.Message,
		"fields":       e.Fields,
	}
}
