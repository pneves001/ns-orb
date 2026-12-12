<?php

declare(strict_types=1);

namespace NevesSoftware\Orb\Idl;

use NevesSoftware\Orb\Exceptions\OrbException;

final class Lexer
{
    private const KEYWORDS = [
        'module', 'interface', 'struct', 'enum', 'exception', 'typedef',
        'const', 'attribute', 'readonly', 'oneway', 'raises',
        'in', 'out', 'inout', 'void', 'boolean', 'short', 'long',
        'unsigned', 'float', 'double', 'string', 'any', 'octet',
        'sequence', 'map', 'true', 'false',
    ];

    /**
     * @return list<Token>
     */
    public function tokenize(string $source): array
    {
        $tokens = [];
        $len = strlen($source);
        $i = 0;
        $line = 1;
        $col = 1;

        while ($i < $len) {
            $ch = $source[$i];

            if ($ch === "\n") {
                $line++;
                $col = 1;
                $i++;
                continue;
            }

            if (ctype_space($ch)) {
                $col++;
                $i++;
                continue;
            }

            // Line comment // or preprocessor #
            if (($ch === '/' && ($source[$i + 1] ?? '') === '/') || $ch === '#') {
                while ($i < $len && $source[$i] !== "\n") {
                    $i++;
                }
                continue;
            }

            // Block comment /* ... */
            if ($ch === '/' && ($source[$i + 1] ?? '') === '*') {
                $i += 2;
                $col += 2;
                while ($i < $len && ! ($source[$i] === '*' && ($source[$i + 1] ?? '') === '/')) {
                    if ($source[$i] === "\n") {
                        $line++;
                        $col = 1;
                    } else {
                        $col++;
                    }
                    $i++;
                }
                $i += 2;
                $col += 2;
                continue;
            }

            // Scope resolution ::
            if ($ch === ':' && ($source[$i + 1] ?? '') === ':') {
                $tokens[] = new Token('SCOPE', '::', $line, $col);
                $i += 2;
                $col += 2;
                continue;
            }

            // Single-char punctuation
            if (str_contains('{};():,<>=', $ch)) {
                $tokens[] = new Token($ch, $ch, $line, $col);
                $i++;
                $col++;
                continue;
            }

            // String literal
            if ($ch === '"') {
                $startCol = $col;
                $i++;
                $col++;
                $buf = '';
                while ($i < $len && $source[$i] !== '"') {
                    if ($source[$i] === '\\' && $i + 1 < $len) {
                        $buf .= $source[$i + 1];
                        $i += 2;
                        $col += 2;
                        continue;
                    }
                    $buf .= $source[$i];
                    $i++;
                    $col++;
                }
                if ($i >= $len) {
                    throw new OrbException("Unterminated string literal at line {$line}, column {$startCol}.");
                }
                $i++;
                $col++;
                $tokens[] = new Token('STRING', $buf, $line, $startCol);
                continue;
            }

            // Numeric literal
            if (ctype_digit($ch) || ($ch === '-' && ctype_digit($source[$i + 1] ?? ''))) {
                $startCol = $col;
                $buf = $ch;
                $i++;
                $col++;
                while ($i < $len && (ctype_digit($source[$i]) || $source[$i] === '.')) {
                    $buf .= $source[$i];
                    $i++;
                    $col++;
                }
                $tokens[] = new Token('NUMBER', $buf, $line, $startCol);
                continue;
            }

            // Identifier or keyword
            if (ctype_alpha($ch) || $ch === '_') {
                $startCol = $col;
                $buf = $ch;
                $i++;
                $col++;
                while ($i < $len && (ctype_alnum($source[$i]) || $source[$i] === '_')) {
                    $buf .= $source[$i];
                    $i++;
                    $col++;
                }
                $lower = strtolower($buf);
                $type = in_array($lower, self::KEYWORDS, true) ? strtoupper($lower) : 'IDENT';
                $tokens[] = new Token($type, $buf, $line, $startCol);
                continue;
            }

            throw new OrbException("Unexpected character '{$ch}' in IDL at line {$line}, column {$col}.");
        }

        $tokens[] = new Token('EOF', '', $line, $col);

        return $tokens;
    }
}
