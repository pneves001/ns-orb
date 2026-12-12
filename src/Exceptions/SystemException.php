<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Exceptions;

class SystemException extends OrbException
{
    public const OBJECT_NOT_EXIST = 'IDL:omg.org/CORBA/OBJECT_NOT_EXIST:1.0';
    public const BAD_OPERATION = 'IDL:omg.org/CORBA/BAD_OPERATION:1.0';
    public const BAD_PARAM = 'IDL:omg.org/CORBA/BAD_PARAM:1.0';
    public const COMM_FAILURE = 'IDL:omg.org/CORBA/COMM_FAILURE:1.0';
    public const TRANSIENT = 'IDL:omg.org/CORBA/TRANSIENT:1.0';
    public const TIMEOUT = 'IDL:omg.org/CORBA/TIMEOUT:1.0';
    public const INV_OBJREF = 'IDL:omg.org/CORBA/INV_OBJREF:1.0';
    public const MARSHAL = 'IDL:omg.org/CORBA/MARSHAL:1.0';
    public const INTERNAL = 'IDL:omg.org/CORBA/INTERNAL:1.0';

    public function __construct(
        public readonly string $exceptionId,
        string $message = '',
        public readonly int $minorCode = 0,
        public readonly string $completionStatus = 'COMPLETED_NO',
    ) {
        parent::__construct($message !== '' ? $message : $exceptionId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => 'system',
            'exception_id' => $this->exceptionId,
            'message' => $this->getMessage(),
            'minor_code' => $this->minorCode,
            'completion_status' => $this->completionStatus,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            exceptionId: (string) ($data['exception_id'] ?? self::INTERNAL),
            message: (string) ($data['message'] ?? ''),
            minorCode: (int) ($data['minor_code'] ?? 0),
            completionStatus: (string) ($data['completion_status'] ?? 'COMPLETED_NO'),
        );
    }
}
