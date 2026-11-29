<?php
declare(strict_types=1);

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: scripts/audit-script-import.php
 * Module Type: Focused CLI regression audit
 * Purpose: Exercise production script-import validation without a database.
 * Responsibilities: Check supported limits, lossless text, and JSON diagnostics.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

require_once dirname(__DIR__) . '/app/FormError.php';
require_once dirname(__DIR__) . '/app/services/TakeNaming.php';
require_once dirname(__DIR__) . '/app/services/JsonSyntaxDiagnostic.php';
require_once dirname(__DIR__) . '/app/services/ScriptImport.php';

use Dabing\FormError;
use Dabing\ScriptImport;

/** Assert a regression expectation or terminate with a concise failure.
 * @param bool $condition Expected condition.
 * @param string $message Assertion description.
 * @return void
 */
function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

/** Build a valid V2 payload for supplied chapter line entries.
 * @param list<array{number:int,character:string,text:string}> $lines Entries.
 * @param string $title Book title.
 * @return string UTF-8 JSON payload.
 */
function payload(array $lines, string $title = 'Zkouška'): string
{
    return json_encode([
        'version' => 2,
        'title' => $title,
        'chapters' => [['title' => 'Kapitola', 'lines' => $lines]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Assert the production validator rejects a payload with an expected ID.
 * @param ScriptImport $validator Production validator.
 * @param string $input Invalid payload.
 * @param string $diagnosticId Expected stable identifier.
 * @return FormError Captured validation failure.
 */
function expectError(ScriptImport $validator, string $input, string $diagnosticId): FormError
{
    try {
        $validator->validate($input);
    } catch (FormError $error) {
        check($error->diagnosticId === $diagnosticId, 'diagnostic ID ' . $diagnosticId);
        return $error;
    }
    check(false, 'expected rejection ' . $diagnosticId);
    throw new RuntimeException('Unreachable assertion state.');
}

$validator = new ScriptImport();
$examplePath = dirname(__DIR__) . '/public/assets/example.json';
$exampleJson = file_get_contents($examplePath);
check(is_string($exampleJson), 'downloadable JSON example can be read');
$exampleResult = $validator->validate($exampleJson);

$readme = file_get_contents(dirname(__DIR__) . '/README.md');
check(is_string($readme), 'README can be read');
$fenceCount = preg_match_all('/```json\s*([\s\S]*?)\s*```/i', $readme, $fenceMatches);
check($fenceCount === 1, 'README has one import JSON example');
$readmeResult = $validator->validate(trim($fenceMatches[1][0]));
check($readmeResult === $exampleResult, 'README and downloadable examples normalize identically');

$validLine = ['number' => 1, 'character' => ' Vypravěč ', 'text' => " Ahoj\t\n😀 ,} ``` " ];
$decoded = $validator->validate(payload([$validLine]));
check($decoded['chapters'][0]['lines'][0]['text'] === $validLine['text'], 'accepted text is preserved');
check($decoded['chapters'][0]['lines'][0]['character'] === 'Vypravěč', 'display labels keep historical trimming');
check($validator->validate("\xEF\xBB\xBF" . payload([$validLine]))['title'] === 'Zkouška', 'UTF-8 BOM');
check($validator->validate(json_encode([
    'version' => 1,
    'title' => 'V1',
    'chapters' => [['title' => 'K', 'lines' => [['character' => 'H', 'text' => 'T']]]],
], JSON_THROW_ON_ERROR))['chapters'][0]['lines'][0]['number'] === 1, 'V1 numbering');

$badJson = "{\n \"title\": \"X\"\n \"version\": 2}";
$syntax = expectError($validator, $badJson, 'script.json_syntax.expected_comma');
check(str_contains($syntax->getMessage(), 'řádku 3, sloupci 2.'), 'exact syntax diagnostic location');
$comma = expectError($validator, '{"version":2,"title":"x",}', 'script.json_syntax.trailing_comma');
check(str_contains($comma->getMessage(), 'řádku 1, sloupci'), 'trailing comma location');
expectError($validator, '{"version":2,"title":"\\q"}', 'script.json_syntax.invalid_escape');
expectError($validator, '{"version":2,"title":"unfinished', 'script.json_syntax.truncated');
expectError($validator, '{"n":1 "x":2}', 'script.json_syntax.expected_comma');
expectError($validator, '{"n":{} "x":2}', 'script.json_syntax.expected_comma');
expectError($validator, '{"n":[] "x":2}', 'script.json_syntax.expected_comma');
expectError($validator, "\xFF", 'script.utf8');
expectError($validator, "\xFF\xFE{\x00}", 'script.encoding');
expectError($validator, '```json' . payload([$validLine]) . '```', 'script.markdown_fence');
expectError($validator, payload([['number' => 1, 'character' => ' ', 'text' => 'x']]), 'script.character.empty');
expectError($validator, '{"version":2,"chapters":[]}', 'script.field.title.missing');
expectError($validator, '{"version":2,"title":false,"chapters":[]}', 'script.title.type');
expectError($validator, payload([['number' => '1', 'character' => 'A', 'text' => 'x']]), 'script.numbering.type');
expectError($validator, '{"version":3,"title":"x","chapters":[]}', 'script.version.unsupported');
expectError($validator, '{"version":2,"title":"x","chapters":[]}', 'script.chapters.empty');
expectError($validator, '{"version":2,"title":"x","chapters":[{"title":"k","lines":[]}]}', 'script.chapter.lines.empty');

$lines = [];
for ($number = 1; $number <= ScriptImport::MAX_LINES; ++$number) {
    $lines[] = ['number' => $number, 'character' => 'A', 'text' => 'T'];
}
check(count($validator->validate(payload($lines))['chapters'][0]['lines']) === ScriptImport::MAX_LINES, 'maximum line count');
$lines[] = ['number' => ScriptImport::MAX_LINES + 1, 'character' => 'A', 'text' => 'T'];
expectError($validator, payload($lines), 'script.lines.limit');
expectError($validator, payload([$validLine], str_repeat('x', ScriptImport::MAX_TITLE_LENGTH + 1)), 'script.title.length');
expectError($validator, str_repeat(' ', ScriptImport::MAX_BYTES + 1), 'script.size');

fwrite(STDOUT, "PASS: production ScriptImport syntax, structure, preservation, and limits\n");
