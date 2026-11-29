<?php
declare(strict_types=1);

namespace Dabing;

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/services/JsonSyntaxDiagnostic.php
 * Module Type: Service
 * Purpose: Explain native JSON decoder failures safely.
 * Responsibilities: Scan failed JSON with bounded grammar and locate its first error.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Produces Czech diagnostics only after native JSON decoding has failed. */
final class JsonSyntaxDiagnostic
{
    /** Source bytes currently scanned.
     * @var string UTF-8 JSON bytes from one failed decode.
     */
    private string $source = '';

    /** Current byte offset in source.
     * @var int Non-negative scanner position.
     */
    private int $offset = 0;

    /** First grammar failure category found by the scanner.
     * @var string|null Stable internal category or null when source parses.
     */
    private ?string $failure = null;

    /** Diagnose a failed native decode without exposing source excerpts.
     * @param string $json Original UTF-8 payload, without leading UTF-8 BOM.
     * @param int $jsonErrorCode Native JSON_ERROR_* code.
     * @return array{id:string,message:string} Stable diagnostic and safe text.
     */
    public static function diagnose(string $json, int $jsonErrorCode): array
    {
        if ($jsonErrorCode === JSON_ERROR_UTF8 || preg_match('//u', $json) !== 1) {
            return ['id' => 'script.utf8', 'message' => 'Vstup není platné UTF-8. Uložte JSON jako UTF-8 bez převodu obsahu.'];
        }
        if ($jsonErrorCode === JSON_ERROR_DEPTH) {
            return ['id' => 'script.depth', 'message' => 'JSON překračuje maximální povolenou hloubku.'];
        }
        if ($jsonErrorCode === JSON_ERROR_UTF16) {
            return ['id' => 'script.surrogate', 'message' => 'JSON obsahuje neplatnou dvojici Unicode surrogate znaků.'];
        }
        $scanner = new self();
        $scanner->source = $json;
        if ($scanner->containsFenceOutsideString()) {
            return [
                'id' => 'script.markdown_fence',
                'message' => 'Vstup obsahuje Markdown code fence mimo textovou hodnotu. Vložte pouze samotný JSON bez obalových značek ``` .' . $scanner->locationMessage(),
            ];
        }
        $scanner->skipWhitespace();
        $scanner->parseValue(0);
        $scanner->skipWhitespace();
        if ($scanner->failure === null && $scanner->offset < strlen($json)) {
            $scanner->fail('trailing_data');
        }
        if ($scanner->failure === null) {
            return ['id' => 'script.json_syntax.unclassified', 'message' => 'Nativní dekodér JSON odmítl vstup; přesnou syntaktickou příčinu nelze bezpečně určit.'];
        }
        if ($scanner->failure === 'control') {
            $byte = ord($json[$scanner->offset]);
            return [
                'id' => 'script.control',
                'message' => sprintf('JSON obsahuje nepovolený řídicí znak U+%04X.', $byte)
                    . $scanner->locationMessage(),
            ];
        }
        $messages = [
            'expected_key' => ['script.json_syntax.expected_key', 'Objekt očekává název vlastnosti v dvojitých uvozovkách.'],
            'expected_colon' => ['script.json_syntax.expected_colon', 'Za názvem vlastnosti chybí dvojtečka.'],
            'expected_comma' => ['script.json_syntax.expected_comma', 'Mezi položkami chybí čárka.'],
            'trailing_comma' => ['script.json_syntax.trailing_comma', 'Za poslední položkou je nadbytečná čárka.'],
            'invalid_escape' => ['script.json_syntax.invalid_escape', 'Řetězec obsahuje neplatnou escape sekvenci.'],
            'truncated' => ['script.json_syntax.truncated', 'JSON je neúplný nebo končí před dokončením hodnoty.'],
            'invalid_number' => ['script.json_syntax.number', 'Číselná hodnota nemá platný formát JSON.'],
            'expected_value' => ['script.json_syntax.value', 'Na tomto místě se očekává hodnota JSON.'],
            'trailing_data' => ['script.json_syntax.trailing_data', 'Za úplným JSON dokumentem jsou další znaky.'],
            'invalid' => ['script.json_syntax.invalid', 'JSON má neplatnou syntaxi.'],
            'depth' => ['script.depth', 'JSON překračuje maximální povolenou hloubku.'],
        ];
        $detail = $messages[$scanner->failure] ?? $messages['invalid'];
        return ['id' => $detail[0], 'message' => $detail[1] . $scanner->locationMessage()];
    }

    /** Parse one JSON value using the standard structural grammar.
     * @param int $depth Current container nesting depth.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseValue(int $depth): void
    {
        if ($this->failure !== null) {
            return;
        }
        $this->skipWhitespace();
        if ($this->offset >= strlen($this->source)) {
            $this->fail('truncated');
            return;
        }
        $char = $this->source[$this->offset];
        if ($char === '{') {
            if ($depth >= ScriptImport::MAX_JSON_DEPTH) {
                $this->fail('depth');
                return;
            }
            $this->parseObject($depth + 1);
        } elseif ($char === '[') {
            if ($depth >= ScriptImport::MAX_JSON_DEPTH) {
                $this->fail('depth');
                return;
            }
            $this->parseArray($depth + 1);
        } elseif ($char === '"') {
            $this->parseString();
        } elseif ($char === 't') {
            $this->parseLiteral('true');
        } elseif ($char === 'f') {
            $this->parseLiteral('false');
        } elseif ($char === 'n') {
            $this->parseLiteral('null');
        } elseif ($char === '-' || ($char >= '0' && $char <= '9')) {
            $this->parseNumber();
        } else {
            $this->fail('expected_value');
        }
    }

    /** Parse an object and identify missing keys, colons, or separators.
     * @param int $depth Nested container depth.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseObject(int $depth): void
    {
        ++$this->offset;
        $this->skipWhitespace();
        if ($this->consume('}')) {
            return;
        }
        while ($this->failure === null) {
            if ($this->offset >= strlen($this->source)) {
                $this->fail('truncated');
                return;
            }
            if ($this->source[$this->offset] !== '"') {
                $this->fail('expected_key');
                return;
            }
            $this->parseString();
            $this->skipWhitespace();
            if (!$this->consume(':')) {
                $this->fail($this->offset >= strlen($this->source) ? 'truncated' : 'expected_colon');
                return;
            }
            $this->parseValue($depth);
            $this->skipWhitespace();
            if ($this->consume('}')) {
                return;
            }
            if (!$this->consume(',')) {
                $this->fail($this->offset >= strlen($this->source) ? 'truncated' : 'expected_comma');
                return;
            }
            $this->skipWhitespace();
            if ($this->offset < strlen($this->source) && $this->source[$this->offset] === '}') {
                $this->fail('trailing_comma');
                return;
            }
        }
    }

    /** Parse an array and identify missing separators or trailing commas.
     * @param int $depth Nested container depth.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseArray(int $depth): void
    {
        ++$this->offset;
        $this->skipWhitespace();
        if ($this->consume(']')) {
            return;
        }
        while ($this->failure === null) {
            $this->parseValue($depth);
            $this->skipWhitespace();
            if ($this->consume(']')) {
                return;
            }
            if (!$this->consume(',')) {
                $this->fail($this->offset >= strlen($this->source) ? 'truncated' : 'expected_comma');
                return;
            }
            $this->skipWhitespace();
            if ($this->offset < strlen($this->source) && $this->source[$this->offset] === ']') {
                $this->fail('trailing_comma');
                return;
            }
        }
    }

    /** Parse a JSON string, validating escapes and raw control bytes.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseString(): void
    {
        ++$this->offset;
        $length = strlen($this->source);
        while ($this->offset < $length) {
            $byte = ord($this->source[$this->offset]);
            if ($byte < 0x20) {
                $this->fail('control');
                return;
            }
            if ($this->source[$this->offset] === '"') {
                ++$this->offset;
                return;
            }
            if ($this->source[$this->offset] === '\\') {
                ++$this->offset;
                if ($this->offset >= $length) {
                    $this->fail('truncated');
                    return;
                }
                $escape = $this->source[$this->offset];
                if (str_contains('"\\/bfnrt', $escape)) {
                    ++$this->offset;
                    continue;
                }
                if ($escape !== 'u') {
                    $this->fail('invalid_escape');
                    return;
                }
                $hex = substr($this->source, $this->offset + 1, 4);
                if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
                    $this->fail('invalid_escape');
                    return;
                }
                $this->offset += 5;
                continue;
            }
            ++$this->offset;
        }
        $this->fail('truncated');
    }

    /** Parse a JSON number and stop precisely before an invalid suffix.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseNumber(): void
    {
        $remaining = substr($this->source, $this->offset);
        if (preg_match('/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/', $remaining, $match) !== 1) {
            $this->fail('invalid_number');
            return;
        }
        $this->offset += strlen($match[0]);
        if ($this->offset < strlen($this->source)
            && !str_contains(" \t\r\n,]}", $this->source[$this->offset])) {
            $next = $this->source[$this->offset];
            if (str_contains('"[{', $next) || $next === 't' || $next === 'f' || $next === 'n'
                || $next === '-' || ($next >= '0' && $next <= '9')) {
                $this->fail('expected_comma');
            } else {
                $this->fail('invalid_number');
            }
        }
    }

    /** Parse one fixed JSON literal.
     * @param string $literal Literal spelling.
     * @return void No return value; failure is stored on this scanner.
     */
    private function parseLiteral(string $literal): void
    {
        if (substr($this->source, $this->offset, strlen($literal)) !== $literal) {
            $this->fail('expected_value');
            return;
        }
        $this->offset += strlen($literal);
        if ($this->offset < strlen($this->source)
            && !str_contains(" \t\r\n,]}", $this->source[$this->offset])) {
            $this->fail('expected_comma');
        }
    }

    /** Detect a Markdown fence only when it is outside a JSON string.
     * @return bool True if a triple backtick run appears outside a string.
     */
    private function containsFenceOutsideString(): bool
    {
        $quoted = false;
        $escaped = false;
        $length = strlen($this->source);
        for ($index = 0; $index < $length; ++$index) {
            $char = $this->source[$index];
            if ($quoted) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $quoted = false;
                }
            } elseif ($char === '"') {
                $quoted = true;
            } elseif (substr($this->source, $index, 3) === '```') {
                $this->offset = $index;
                $this->fail('invalid');
                return true;
            }
        }
        return false;
    }

    /** Skip the four JSON whitespace bytes.
     * @return void No return value.
     */
    private function skipWhitespace(): void
    {
        $length = strlen($this->source);
        while ($this->offset < $length
            && str_contains(" \t\r\n", $this->source[$this->offset])) {
            ++$this->offset;
        }
    }

    /** Consume the expected byte at current position.
     * @param string $byte One-byte punctuation character.
     * @return bool Whether the byte was consumed.
     */
    private function consume(string $byte): bool
    {
        if (($this->source[$this->offset] ?? null) !== $byte) {
            return false;
        }
        ++$this->offset;
        return true;
    }

    /** Record first failure category and leave its byte offset unchanged.
     * @param string $kind Internal diagnostic category.
     * @return void No return value.
     */
    private function fail(string $kind): void
    {
        if ($this->failure === null) {
            $this->failure = $kind;
        }
    }

    /** Format the exact one-based source position of the scanner failure.
     * @return string Czech line and column suffix.
     */
    private function locationMessage(): string
    {
        $prefix = substr($this->source, 0, $this->offset);
        $line = preg_match_all('/\r\n|\r|\n/', $prefix, $breaks) + 1;
        $lastCr = strrpos($prefix, "\r");
        $lastLf = strrpos($prefix, "\n");
        $lastNewline = max($lastCr === false ? -1 : $lastCr, $lastLf === false ? -1 : $lastLf);
        $linePrefix = substr($prefix, $lastNewline + 1);
        $column = mb_strlen($linePrefix, 'UTF-8') + 1;
        return ' Chyba na řádku ' . $line . ', sloupci ' . $column . '.';
    }
}
