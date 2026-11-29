<?php
declare(strict_types=1);

namespace Dabing;

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/services/ScriptImport.php
 * Module Type: Service
 * Purpose: Validate and decode imported script JSON versions 1 and 2.
 * Responsibilities: Enforce import limits and normalize globally ordered lines.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Validates supported JSON script import formats. */
final class ScriptImport
{
    /**
     * Type: int; Units: bytes; Scope: script-import request; Consumers:
     * validate(); Rationale: bounds memory spent decoding user supplied JSON.
     */
    public const MAX_BYTES = 20000000;

    /** Type: int; Units: levels; Scope: one import; Consumers: validate();
     * Rationale: bounds decoder recursion while supporting the fixed schema. */
    public const MAX_JSON_DEPTH = 32;
    /** Type: int; Units: chapters; Scope: one script; Consumers: validate();
     * Rationale: bounds project creation work; matches the published limit. */
    public const MAX_CHAPTERS = 200;
    /** Type: int; Units: lines; Scope: one script; Consumers: validate();
     * Rationale: matches the four-digit global filename ordinal. */
    public const MAX_LINES = TakeNaming::MAX_LINE_NUMBER;
    /** Type: int; Units: Unicode code points; Scope: each title; Consumers:
     * validate(); Rationale: keeps display titles readable and bounded. */
    public const MAX_TITLE_LENGTH = 200;
    /** Type: int; Units: Unicode code points; Scope: character label;
     * Consumers: validate(); Rationale: bounds speaker names. */
    public const MAX_CHARACTER_LENGTH = 100;
    /** Type: int; Units: Unicode code points; Scope: one line; Consumers:
     * validate(); Rationale: bounds individual utterances. */
    public const MAX_TEXT_LENGTH = 10000;

    /** Validate and decode a supported JSON script payload.
     * @param string $json Raw JSON bytes supplied by the project author.
     * @return array{title:string,chapters:list<array{title:string,lines:list<array{number:int,character:string,text:string}>}>} Normalized script.
     * @throws FormError When syntax, structure, numbering, or limits are invalid.
     */
    public function validate(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new FormError('Scénář překračuje limit velikosti.', 'script.size');
        }
        $json = $this->stripUtf8Bom($json);
        try {
            $data = json_decode($json, false, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            $diagnostic = JsonSyntaxDiagnostic::diagnose($json, $error->getCode());
            throw new FormError($diagnostic['message'], $diagnostic['id'], $error);
        }
        if (!($data instanceof \stdClass)) {
            throw new FormError('Kořen scénáře musí být objekt JSON.', 'script.root');
        }
        $version = $this->requiredField($data, 'version', 'Verze scénáře');
        if (!is_int($version)) {
            throw new FormError(
                'Verze scénáře musí být celé JSON číslo, přijato '
                . $this->valueType($version) . '.',
                'script.version.type'
            );
        }
        if (!in_array($version, [1, 2], true)) {
            throw new FormError('Nepodporovaná verze scénáře ' . $version . '; podporované verze jsou 1 a 2.', 'script.version.unsupported');
        }
        $title = $this->text(
            $this->requiredField($data, 'title', 'Název knihy'),
            'Název knihy',
            self::MAX_TITLE_LENGTH,
            'script.title',
            false
        );
        $chapters = $this->requiredField($data, 'chapters', 'Kapitoly');
        if (!is_array($chapters) || !array_is_list($chapters)) {
            throw new FormError('Kapitoly: očekává se neprázdné pole.', 'script.chapters.type');
        }
        if ($chapters === []) {
            throw new FormError('Scénář musí obsahovat alespoň jednu kapitolu.', 'script.chapters.empty');
        }
        if (count($chapters) > self::MAX_CHAPTERS) {
            throw new FormError(
                'Kapitoly: přijato ' . count($chapters) . ', maximum je '
                . self::MAX_CHAPTERS . '.',
                'script.chapters.limit'
            );
        }
        $result = [];
        $lineCount = 0;
        $expectedNumber = 1;
        foreach ($chapters as $chapterIndex => $chapter) {
            $location = 'Kapitola ' . ($chapterIndex + 1);
            if (!($chapter instanceof \stdClass)) {
                throw new FormError($location . ': očekává se objekt.', 'script.chapter.type');
            }
            $chapterTitle = $this->text(
                $this->requiredField($chapter, 'title', $location . ', název'),
                $location . ', název',
                self::MAX_TITLE_LENGTH,
                'script.chapter.title',
                false
            );
            $lines = $this->requiredField($chapter, 'lines', $location . ', repliky');
            if (!is_array($lines) || !array_is_list($lines)) {
                throw new FormError($location . ': očekává se neprázdné pole replik.', 'script.chapter.lines.type');
            }
            if ($lines === []) {
                throw new FormError($location . ': kapitola neobsahuje žádné repliky.', 'script.chapter.lines.empty');
            }
            $normalizedLines = [];
            foreach ($lines as $lineIndex => $line) {
                ++$lineCount;
                $lineLocation = $location . ', replika ' . ($lineIndex + 1);
                if ($lineCount > self::MAX_LINES) {
                    throw new FormError(
                        $lineLocation . ': přijato ' . $lineCount
                        . ', maximum je ' . self::MAX_LINES . ' replik.',
                        'script.lines.limit'
                    );
                }
                if (!($line instanceof \stdClass)) {
                    throw new FormError($lineLocation . ': očekává se objekt.', 'script.line.type');
                }
                if ($version === 2) {
                    $number = $this->requiredField($line, 'number', $lineLocation . ', číslo');
                    if (!is_int($number)) {
                        throw new FormError(
                            $lineLocation . ': number musí být celé JSON číslo, přijato '
                            . $this->valueType($number) . '.',
                            'script.numbering.type'
                        );
                    }
                    if ($number !== $expectedNumber) {
                        throw new FormError($lineLocation . ': očekává se globální číslo ' . $expectedNumber . ', přijato ' . $number . '.', 'script.numbering');
                    }
                }
                $normalizedLines[] = [
                    'number' => $expectedNumber,
                    'character' => $this->text(
                        $this->requiredField($line, 'character', $lineLocation . ', postava'),
                        $lineLocation . ', postava',
                        self::MAX_CHARACTER_LENGTH,
                        'script.character',
                        false
                    ),
                    'text' => $this->text(
                        $this->requiredField($line, 'text', $lineLocation . ', text'),
                        $lineLocation . ', text',
                        self::MAX_TEXT_LENGTH,
                        'script.text'
                    ),
                ];
                ++$expectedNumber;
            }
            $result[] = ['title' => $chapterTitle, 'lines' => $normalizedLines];
        }
        return ['title' => $title, 'chapters' => $result];
    }

    /** Remove only a leading UTF-8 BOM, preserving BOM characters in values.
     * @param string $json Payload after size checking.
     * @return string JSON bytes without a leading UTF-8 signature.
     */
    private function stripUtf8Bom(string $json): string
    {
        if (str_starts_with($json, "\xEF\xBB\xBF")) {
            return substr($json, 3);
        }
        foreach (["\x00\x00\xFE\xFF", "\xFF\xFE\x00\x00", "\xFE\xFF", "\xFF\xFE"] as $bom) {
            if (str_starts_with($json, $bom)) {
                throw new FormError('Import podporuje pouze UTF-8; soubor je v UTF-16/32.', 'script.encoding');
            }
        }
        return $json;
    }

    /** Return a required object property or report it as missing.
     * @param \stdClass $object Decoded JSON object.
     * @param string $property Required property name.
     * @param string $location User-visible field location.
     * @return mixed Decoded property value, including explicit null.
     */
    private function requiredField(\stdClass $object, string $property, string $location): mixed
    {
        if (!property_exists($object, $property)) {
            throw new FormError($location . ': chybí povinné pole ' . $property . '.', 'script.field.' . $property . '.missing');
        }
        return $object->{$property};
    }

    /** Describe a decoded value's type without echoing arbitrary contents.
     * @param mixed $value Decoded JSON value.
     * @return string Safe type label.
     */
    private function valueType(mixed $value): string
    {
        if (is_string($value)) {
            return 'text';
        }
        if (is_float($value)) {
            return 'desetinné nebo mimo rozsah celé číslo';
        }
        if (is_bool($value)) {
            return 'logická hodnota';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_array($value)) {
            return 'pole';
        }
        return 'objekt';
    }

    /** Validate text fields while preserving accepted source content.
     * @param mixed $value Candidate value decoded from JSON.
     * @param string $location Human-readable field location.
     * @param int $maximumLength Maximum Unicode code point count.
     * @param string $diagnosticId Stable machine-readable error identifier.
     * @param bool $preserve Whether to preserve value exactly; false trims labels.
     * @return string Accepted value; literary text is preserved and labels trimmed.
     */
    private function text(
        mixed $value,
        string $location,
        int $maximumLength,
        string $diagnosticId,
        bool $preserve = true
    ): string
    {
        if (!is_string($value)) {
            throw new FormError($location . ': očekává se text.', $diagnosticId . '.type');
        }
        if (preg_match('//u', $value) !== 1) {
            throw new FormError($location . ': text není platné UTF-8.', 'script.utf8');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $value, $match, PREG_OFFSET_CAPTURE) === 1) {
            $codepoint = ord($match[0][0]);
            throw new FormError(sprintf('%s: nepovolený řídicí znak U+%04X.', $location, $codepoint), 'script.control');
        }
        $text = $preserve ? $value : trim($value);
        if (preg_match('/^\s*$/u', $text) === 1) {
            throw new FormError(
                $location . ': hodnota nesmí být prázdná ani tvořená pouze bílými znaky.',
                $diagnosticId . '.empty'
            );
        }
        $length = mb_strlen($text, 'UTF-8');
        if ($length === false || $length > $maximumLength) {
            throw new FormError(
                $location . ': přijato ' . $length . ', maximum je '
                . $maximumLength . ' znaků.',
                $diagnosticId . '.length'
            );
        }
        return $text;
    }
}
