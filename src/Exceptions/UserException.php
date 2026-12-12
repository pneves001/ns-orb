<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Exceptions;

class UserException extends OrbException
{
    /**
     * @param  array<string, mixed>  $fields
     */
    public function __construct(
        public readonly string $exceptionId,
        string $message = '',
        public readonly array $fields = [],
    ) {
        parent::__construct($message !== '' ? $message : $exceptionId);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'kind' => 'user',
            'exception_id' => $this->exceptionId,
            'message' => $this->getMessage(),
            'fields' => $this->fields,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            exceptionId: (string) ($data['exception_id'] ?? 'IDL:Orb/UserException:1.0'),
            message: (string) ($data['message'] ?? ''),
            fields: is_array($data['fields'] ?? null) ? $data['fields'] : [],
        );
    }
}
