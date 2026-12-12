<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl\Generators;

use NevesSoftware\Orb\Idl\EnumNode;
use NevesSoftware\Orb\Idl\ExceptionNode;
use NevesSoftware\Orb\Idl\IdlDocument;
use NevesSoftware\Orb\Idl\InterfaceNode;
use NevesSoftware\Orb\Idl\OperationNode;
use NevesSoftware\Orb\Idl\StructNode;
use NevesSoftware\Orb\Idl\TypeRef;

final class PhpLaravelGenerator extends AbstractGenerator
{
    public function target(): string
    {
        return 'php';
    }

    public function generate(IdlDocument $document, array $options = []): array
    {
        $baseNamespace = rtrim((string) ($options['php_namespace'] ?? 'App\\Orb\\Generated'), '\\');
        $files = [];

        foreach ($this->flattenScopes($document) as $scope) {
            $path = $scope['path'];
            $node = $scope['node'];
            $ns = $path === [] ? $baseNamespace : $baseNamespace . '\\' . implode('\\', $path);
            $dir = $path === [] ? '' : implode('/', $path) . '/';
            $idlPrefix = $path === [] ? '' : implode('/', $path) . '/';

            foreach ($node->enums as $enum) {
                $files["{$dir}{$enum->name}.php"] = $this->renderEnum($ns, $enum);
            }

            foreach ($node->structs as $struct) {
                $files["{$dir}{$struct->name}.php"] = $this->renderStruct($ns, $struct);
            }

            foreach ($node->exceptions as $exception) {
                $files["{$dir}{$exception->name}.php"] = $this->renderException($ns, $idlPrefix, $exception);
            }

            foreach ($node->interfaces as $interface) {
                $files["{$dir}{$interface->name}Interface.php"] = $this->renderInterface($ns, $interface);
                $files["{$dir}{$interface->name}Stub.php"] = $this->renderStub($ns, $idlPrefix, $interface);
                $files["{$dir}{$interface->name}Skeleton.php"] = $this->renderSkeleton($ns, $idlPrefix, $interface);
            }
        }

        return $files;
    }

    private function renderEnum(string $ns, EnumNode $enum): string
    {
        $cases = implode("\n", array_map(
            static fn (string $c): string => "    case {$c} = '{$c}';",
            $enum->cases
        ));

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

enum {$enum->name}: string
{
{$cases}
}

PHP;
    }

    private function renderStruct(string $ns, StructNode $struct): string
    {
        $ctorParams = [];
        $fromArrayArgs = [];
        $toArrayItems = [];

        foreach ($struct->fields as $field) {
            $phpType = $this->mapType($field->type);
            $ctorParams[] = "        public readonly {$phpType} \${$field->name},";
            $cast = $this->castFromArray($field->type, "\$data['{$field->name}'] ?? null");
            $fromArrayArgs[] = "            {$field->name}: {$cast},";
            $toArrayItems[] = "            '{$field->name}' => \$this->{$field->name},";
        }

        $paramsBlock = implode("\n", $ctorParams);
        $fromBlock = implode("\n", $fromArrayArgs);
        $toBlock = implode("\n", $toArrayItems);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

final class {$struct->name}
{
    public function __construct(
{$paramsBlock}
    ) {
    }

    /**
     * @param  array<string, mixed>  \$data
     */
    public static function fromArray(array \$data): self
    {
        return new self(
{$fromBlock}
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
{$toBlock}
        ];
    }
}

PHP;
    }

    private function renderException(string $ns, string $idlPrefix, ExceptionNode $exception): string
    {
        $idlId = "IDL:{$idlPrefix}{$exception->name}:1.0";
        $props = [];
        foreach ($exception->fields as $field) {
            $phpType = $this->mapType($field->type);
            $props[] = "        public readonly {$phpType} \${$field->name},";
        }
        $propsBlock = implode("\n", $props);
        $fieldsAssoc = implode(', ', array_map(
            static fn ($f): string => "'{$f->name}' => \${$f->name}",
            $exception->fields
        ));

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

use NevesSoftware\\Orb\\Exceptions\\UserException;

final class {$exception->name} extends UserException
{
    public const IDL_ID = '{$idlId}';

    public function __construct(
{$propsBlock}
        string \$message = '{$exception->name}',
    ) {
        parent::__construct(self::IDL_ID, \$message, [{$fieldsAssoc}]);
    }
}

PHP;
    }

    private function renderInterface(string $ns, InterfaceNode $interface): string
    {
        $methods = [];
        foreach ($interface->attributes as $attr) {
            $ret = $this->mapType($attr->type);
            $methods[] = "    public function get{$this->toPascalCase($attr->name)}(): {$ret};";
            if (! $attr->readonly) {
                $methods[] = "    public function set{$this->toPascalCase($attr->name)}({$ret} \$value): void;";
            }
        }
        foreach ($interface->operations as $op) {
            $methods[] = '    ' . $this->operationSignature($op) . ';';
        }
        $body = implode("\n\n", $methods);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

interface {$interface->name}Interface
{
{$body}
}

PHP;
    }

    private function renderStub(string $ns, string $idlPrefix, InterfaceNode $interface): string
    {
        $idlId = "IDL:{$idlPrefix}{$interface->name}:1.0";
        $methods = [];

        foreach ($interface->attributes as $attr) {
            $ret = $this->mapType($attr->type);
            $pascal = $this->toPascalCase($attr->name);
            $methods[] = <<<PHP
    public function get{$pascal}(): {$ret}
    {
        return \$this->proxy->invoke('_get_{$attr->name}');
    }
PHP;
            if (! $attr->readonly) {
                $methods[] = <<<PHP
    public function set{$pascal}({$ret} \$value): void
    {
        \$this->proxy->invoke('_set_{$attr->name}', [\$value]);
    }
PHP;
            }
        }

        foreach ($interface->operations as $op) {
            $sig = $this->operationSignature($op);
            $args = implode(', ', array_map(
                static fn ($p): string => $p->type->name === 'sequence' || $p->type->name === 'map'
                    ? "\${$p->name}"
                    : (in_array($p->type->name, ['void', 'boolean', 'short', 'long', 'long long', 'unsigned short', 'unsigned long', 'unsigned long long', 'float', 'double', 'string', 'any', 'octet'], true)
                        ? "\${$p->name}"
                        : "\${$p->name} instanceof \\BackedEnum ? \${$p->name}->value : (method_exists(\${$p->name}, 'toArray') ? \${$p->name}->toArray() : \${$p->name})"),
                $op->params
            ));
            $onewayFlag = $op->oneway ? 'true' : 'false';
            $retStmt = $op->returnType->name === 'void'
                ? "\$this->proxy->invoke('{$op->name}', [{$args}], {$onewayFlag});"
                : "return \$this->proxy->invoke('{$op->name}', [{$args}], {$onewayFlag});";

            $methods[] = <<<PHP
    {$sig}
    {
        {$retStmt}
    }
PHP;
        }

        $body = implode("\n\n", $methods);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

use NevesSoftware\\Orb\\Core\\ObjectProxy;

final class {$interface->name}Stub implements {$interface->name}Interface
{
    public const IDL_ID = '{$idlId}';

    public function __construct(
        private readonly ObjectProxy \$proxy,
    ) {
    }

    public function proxy(): ObjectProxy
    {
        return \$this->proxy;
    }

{$body}
}

PHP;
    }

    private function renderSkeleton(string $ns, string $idlPrefix, InterfaceNode $interface): string
    {
        $idlId = "IDL:{$idlPrefix}{$interface->name}:1.0";
        $cases = [];

        foreach ($interface->attributes as $attr) {
            $pascal = $this->toPascalCase($attr->name);
            $cases[] = "            '_get_{$attr->name}' => \$this->implementation->get{$pascal}(),";
            if (! $attr->readonly) {
                $cases[] = "            '_set_{$attr->name}' => \$this->handleSet('set{$pascal}', \$args[0] ?? null),";
            }
        }

        foreach ($interface->operations as $op) {
            $argList = [];
            foreach ($op->params as $idx => $param) {
                $argList[] = $this->castFromArray($param->type, "\$args[{$idx}] ?? null");
            }
            $callArgs = implode(', ', $argList);
            if ($op->returnType->name === 'void') {
                $cases[] = "            '{$op->name}' => (static function () use (\$args): null {\n"
                    . "                \$this->implementation->{$op->name}({$callArgs});\n"
                    . "                return null;\n"
                    . "            })(),";
            } else {
                $cases[] = "            '{$op->name}' => \$this->implementation->{$op->name}({$callArgs}),";
            }
        }

        $casesBlock = implode("\n", $cases);

        return <<<PHP
<?php

declare(strict_types=1);

namespace {$ns};

use NevesSoftware\\Orb\\Contracts\\ServantInterface;
use NevesSoftware\\Orb\\Exceptions\\SystemException;

final class {$interface->name}Skeleton implements ServantInterface
{
    public const IDL_ID = '{$idlId}';

    public function __construct(
        private readonly {$interface->name}Interface \$implementation,
    ) {
    }

    public function interfaceId(): string
    {
        return self::IDL_ID;
    }

    public function dispatch(string \$operation, array \$arguments = [], array \$context = []): mixed
    {
        \$args = array_values(\$arguments);

        return match (\$operation) {
{$casesBlock}
            default => throw new SystemException(
                SystemException::BAD_OPERATION,
                "Unknown operation [{\$operation}] on [{$idlId}]."
            ),
        };
    }

    private function handleSet(string \$method, mixed \$value): null
    {
        \$this->implementation->{\$method}(\$value);

        return null;
    }
}

PHP;
    }

    private function operationSignature(OperationNode $op): string
    {
        $params = implode(', ', array_map(
            fn ($p): string => $this->mapType($p->type) . " \${$p->name}",
            $op->params
        ));
        $ret = $this->mapType($op->returnType);

        return "public function {$op->name}({$params}): {$ret}";
    }

    private function mapType(TypeRef $type): string
    {
        return match ($type->name) {
            'void' => 'void',
            'boolean' => 'bool',
            'short', 'long', 'long long', 'unsigned short', 'unsigned long', 'unsigned long long', 'octet' => 'int',
            'float', 'double' => 'float',
            'string' => 'string',
            'any' => 'mixed',
            'sequence', 'map' => 'array',
            default => str_replace('::', '\\', $type->name),
        };
    }

    private function castFromArray(TypeRef $type, string $expr): string
    {
        return match ($type->name) {
            'boolean' => "(bool) ({$expr})",
            'short', 'long', 'long long', 'unsigned short', 'unsigned long', 'unsigned long long', 'octet' => "(int) ({$expr})",
            'float', 'double' => "(float) ({$expr})",
            'string' => "(string) ({$expr})",
            'any' => "({$expr})",
            'sequence', 'map' => "(array) ({$expr})",
            default => "({$expr})",
        };
    }
}
