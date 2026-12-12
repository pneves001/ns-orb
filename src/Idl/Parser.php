<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

use NevesSoftware\Orb\Exceptions\OrbException;

final class Parser
{
    private const FORBIDDEN_IDENTIFIERS = [
        '__construct', '__destruct', '__call', '__callstatic', '__get', '__set',
        '__isset', '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize',
        '__tostring', '__invoke', '__clone', '__debuginfo', '__halt_compiler',
        'constructor', '__proto__', 'prototype', 'eval', 'this', 'self', 'parent',
    ];

    /** @var list<Token> */
    private array $tokens = [];
    private int $pos = 0;

    public function parse(string $source): IdlDocument
    {
        $this->tokens = (new Lexer())->tokenize($source);
        $this->pos = 0;

        $modules = [];
        $interfaces = [];
        $structs = [];
        $enums = [];
        $exceptions = [];
        $typedefs = [];
        $consts = [];

        while (! $this->is('EOF')) {
            $decl = $this->parseTopDeclaration();
            match (true) {
                $decl instanceof ModuleNode => $modules[] = $decl,
                $decl instanceof InterfaceNode => $interfaces[] = $decl,
                $decl instanceof StructNode => $structs[] = $decl,
                $decl instanceof EnumNode => $enums[] = $decl,
                $decl instanceof ExceptionNode => $exceptions[] = $decl,
                $decl instanceof TypedefNode => $typedefs[] = $decl,
                $decl instanceof ConstNode => $consts[] = $decl,
                default => null,
            };
        }

        return new IdlDocument($modules, $interfaces, $structs, $enums, $exceptions, $typedefs, $consts);
    }

    private function parseTopDeclaration(): object
    {
        return match ($this->peek()->type) {
            'MODULE' => $this->parseModule(),
            'INTERFACE' => $this->parseInterface(),
            'STRUCT' => $this->parseStruct(),
            'ENUM' => $this->parseEnum(),
            'EXCEPTION' => $this->parseException(),
            'TYPEDEF' => $this->parseTypedef(),
            'CONST' => $this->parseConst(),
            default => throw $this->error("Unexpected token '{$this->peek()->value}'"),
        };
    }

    private function parseModule(): ModuleNode
    {
        $this->expect('MODULE');
        $name = $this->expect('IDENT')->value;
        $this->expect('{');

        $modules = [];
        $interfaces = [];
        $structs = [];
        $enums = [];
        $exceptions = [];
        $typedefs = [];
        $consts = [];

        while (! $this->is('}')) {
            $decl = $this->parseTopDeclaration();
            match (true) {
                $decl instanceof ModuleNode => $modules[] = $decl,
                $decl instanceof InterfaceNode => $interfaces[] = $decl,
                $decl instanceof StructNode => $structs[] = $decl,
                $decl instanceof EnumNode => $enums[] = $decl,
                $decl instanceof ExceptionNode => $exceptions[] = $decl,
                $decl instanceof TypedefNode => $typedefs[] = $decl,
                $decl instanceof ConstNode => $consts[] = $decl,
                default => null,
            };
        }

        $this->expect('}');
        $this->consumeOptional(';');

        return new ModuleNode($name, $modules, $interfaces, $structs, $enums, $exceptions, $typedefs, $consts);
    }

    private function parseInterface(): InterfaceNode
    {
        $this->expect('INTERFACE');
        $name = $this->expect('IDENT')->value;

        $inherits = [];
        if ($this->match(':')) {
            do {
                $inherits[] = $this->parseScopedName();
            } while ($this->match(','));
        }

        // Forward declaration `interface Foo;`
        if ($this->match(';')) {
            return new InterfaceNode($name, $inherits);
        }

        $this->expect('{');
        $operations = [];
        $attributes = [];

        while (! $this->is('}')) {
            if ($this->is('READONLY') || $this->is('ATTRIBUTE')) {
                $attributes[] = $this->parseAttribute();
            } else {
                $operations[] = $this->parseOperation();
            }
        }

        $this->expect('}');
        $this->consumeOptional(';');

        return new InterfaceNode($name, $inherits, $operations, $attributes);
    }

    private function parseAttribute(): AttributeNode
    {
        $readonly = $this->match('READONLY');
        $this->expect('ATTRIBUTE');
        $type = $this->parseTypeRef();
        $name = $this->expect('IDENT')->value;
        $this->expect(';');

        return new AttributeNode($name, $type, $readonly);
    }

    private function parseOperation(): OperationNode
    {
        $oneway = $this->match('ONEWAY');
        $returnType = $this->parseTypeRef();
        $name = $this->expect('IDENT')->value;
        $this->expect('(');

        $params = [];
        if (! $this->is(')')) {
            do {
                $dir = 'in';
                if ($this->is('IN') || $this->is('OUT') || $this->is('INOUT')) {
                    $dir = strtolower($this->advance()->value);
                }
                $paramType = $this->parseTypeRef();
                $paramName = $this->expect('IDENT')->value;
                $params[] = new ParamNode($dir, $paramType, $paramName);
            } while ($this->match(','));
        }
        $this->expect(')');

        $raises = [];
        if ($this->match('RAISES')) {
            $this->expect('(');
            do {
                $raises[] = $this->parseScopedName();
            } while ($this->match(','));
            $this->expect(')');
        }

        $this->expect(';');

        return new OperationNode($name, $returnType, $params, $oneway, $raises);
    }

    private function parseStruct(): StructNode
    {
        $this->expect('STRUCT');
        $name = $this->expect('IDENT')->value;
        $this->expect('{');
        $fields = $this->parseFieldList();
        $this->expect('}');
        $this->consumeOptional(';');

        return new StructNode($name, $fields);
    }

    private function parseException(): ExceptionNode
    {
        $this->expect('EXCEPTION');
        $name = $this->expect('IDENT')->value;
        $this->expect('{');
        $fields = $this->parseFieldList();
        $this->expect('}');
        $this->consumeOptional(';');

        return new ExceptionNode($name, $fields);
    }

    /**
     * @return list<FieldNode>
     */
    private function parseFieldList(): array
    {
        $fields = [];
        while (! $this->is('}')) {
            $type = $this->parseTypeRef();
            $name = $this->expect('IDENT')->value;
            $this->expect(';');
            $fields[] = new FieldNode($name, $type);
        }

        return $fields;
    }

    private function parseEnum(): EnumNode
    {
        $this->expect('ENUM');
        $name = $this->expect('IDENT')->value;
        $this->expect('{');
        $cases = [];
        if (! $this->is('}')) {
            do {
                if ($this->is('}')) {
                    break;
                }
                $cases[] = $this->expect('IDENT')->value;
            } while ($this->match(','));
        }
        $this->expect('}');
        $this->consumeOptional(';');

        return new EnumNode($name, $cases);
    }

    private function parseTypedef(): TypedefNode
    {
        $this->expect('TYPEDEF');
        $target = $this->parseTypeRef();
        $name = $this->expect('IDENT')->value;
        $this->expect(';');

        return new TypedefNode($name, $target);
    }

    private function parseConst(): ConstNode
    {
        $this->expect('CONST');
        $type = $this->parseTypeRef();
        $name = $this->expect('IDENT')->value;
        $this->expect('=');
        $tok = $this->advance();
        $value = match ($tok->type) {
            'STRING' => '"' . $tok->value . '"',
            'NUMBER', 'TRUE', 'FALSE', 'IDENT' => $tok->value,
            default => throw $this->error("Invalid constant literal '{$tok->value}'"),
        };
        $this->expect(';');

        return new ConstNode($name, $type, $value);
    }

    private function parseTypeRef(): TypeRef
    {
        if ($this->match('SEQUENCE')) {
            $this->expect('<');
            $inner = $this->parseTypeRef();
            $this->expect('>');

            return new TypeRef('sequence', [$inner]);
        }

        if ($this->match('MAP')) {
            $this->expect('<');
            $key = $this->parseTypeRef();
            $this->expect(',');
            $val = $this->parseTypeRef();
            $this->expect('>');

            return new TypeRef('map', [$key, $val]);
        }

        if ($this->match('UNSIGNED')) {
            $next = $this->advance();
            $lower = strtolower($next->value);
            if ($lower === 'long' && $this->match('LONG')) {
                return new TypeRef('unsigned long long');
            }
            if (in_array($lower, ['short', 'long'], true)) {
                return new TypeRef("unsigned {$lower}");
            }
            throw $this->error("Invalid unsigned type '{$next->value}'");
        }

        if ($this->match('LONG')) {
            if ($this->match('LONG')) {
                return new TypeRef('long long');
            }

            return new TypeRef('long');
        }

        $tok = $this->peek();
        if (in_array($tok->type, ['VOID', 'BOOLEAN', 'SHORT', 'FLOAT', 'DOUBLE', 'STRING', 'ANY', 'OCTET'], true)) {
            $this->advance();

            return new TypeRef(strtolower($tok->value));
        }

        if ($tok->type === 'IDENT') {
            return new TypeRef($this->parseScopedName());
        }

        throw $this->error("Expected type specifier, got '{$tok->value}'");
    }

    private function parseScopedName(): string
    {
        $parts = [$this->expect('IDENT')->value];
        while ($this->match('SCOPE')) {
            $parts[] = $this->expect('IDENT')->value;
        }

        return implode('::', $parts);
    }

    private function peek(): Token
    {
        return $this->tokens[$this->pos] ?? new Token('EOF', '', 0, 0);
    }

    private function is(string $type): bool
    {
        return $this->peek()->type === $type;
    }

    private function match(string $type): bool
    {
        if ($this->is($type)) {
            $this->pos++;

            return true;
        }

        return false;
    }

    private function advance(): Token
    {
        $tok = $this->peek();
        if ($tok->type !== 'EOF') {
            $this->pos++;
        }

        return $tok;
    }

    private function expect(string $type): Token
    {
        $tok = $this->peek();
        if ($tok->type !== $type) {
            throw $this->error("Expected '{$type}', got '{$tok->value}'");
        }
        if ($type === 'IDENT') {
            $lower = strtolower($tok->value);
            if (str_starts_with($tok->value, '__') || in_array($lower, self::FORBIDDEN_IDENTIFIERS, true)) {
                throw $this->error("Forbidden or reserved identifier '{$tok->value}'");
            }
        }
        $this->pos++;

        return $tok;
    }

    private function consumeOptional(string $type): void
    {
        while ($this->is($type)) {
            $this->pos++;
        }
    }

    private function error(string $message): OrbException
    {
        $tok = $this->peek();

        return new OrbException("IDL parse error at line {$tok->line}, column {$tok->column}: {$message}");
    }
}
