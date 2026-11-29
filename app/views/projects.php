<?php
declare(strict_types=1);

use Dabing\Http;
/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/views/projects.php
 * Module Type: View
 * Purpose: Show a collaborator's private audiobook projects.
 * Responsibilities: Present project cards and create projects from JSON scripts.
 * Author: Rudolf Klusal
 * License: All rights reserved
 */
$projects = is_array($data['projects'] ?? null) ? $data['projects'] : [];
$isAdmin = (bool) ($data['is_admin'] ?? false);
$scriptExample = (string) ($data['script_example'] ?? '');
$importError = is_array($data['import_error'] ?? null) ? $data['import_error'] : null;
$retainedScript = (string) ($data['script'] ?? '');
if ($isAdmin) {
    $limits = $data['script_limits'];
    $maxScriptBytes = (int) $data['max_script_bytes'];
    $maxScriptPasteBytes = (int) $data['max_script_paste_bytes'];
}
if ($isAdmin):
/**
 * Type: Integer; Units: bytes; Scope: script file import; Consumers: help copy,
 * file input limit, and client preflight; Rationale: reflect app and host limits.
 * Value: Required Controller-provided cap for administrators; no view fallback.
 */
/**
 * Type: Integer; Units: bytes; Scope: pasted script; Consumers: text input guard;
 * Rationale: request body headroom may lower the safe pasted payload size.
 * Value: Required Controller-provided cap for administrators; no view fallback.
 */
/**
 * Type: Integer; Units: bytes per megabyte; Scope: limit labels; Consumers: UI.
 * Rationale: express transfer limits in decimal MB as requested.
 * Value: 1,000,000 bytes per MB.
 */
$bytesPerMegabyte = 1_000_000;
/**
 * Type: Integer; Units: tenths per megabyte; Scope: displayed limits; Consumers: labels.
 * Rationale: round down to one decimal so the visible cap never overstates the limit.
 * Value: 10 tenths per decimal megabyte.
 */
$tenthsPerMegabyte = 10;
$bytesPerTenthMegabyte = $bytesPerMegabyte / $tenthsPerMegabyte;
$maxScriptLabel = $maxScriptBytes >= $bytesPerMegabyte
    ? rtrim(rtrim(number_format(
        floor($maxScriptBytes / $bytesPerTenthMegabyte)
            / $tenthsPerMegabyte,
        1,
        '.',
        ''
    ), '0'), '.') . ' MB'
    : number_format($maxScriptBytes, 0, '.', ',') . ' bajtů';
$maxScriptPasteLabel = $maxScriptPasteBytes >= $bytesPerMegabyte
    ? rtrim(rtrim(number_format(
        floor($maxScriptPasteBytes / $bytesPerTenthMegabyte)
            / $tenthsPerMegabyte,
        1,
        '.',
        ''
    ), '0'), '.') . ' MB'
    : number_format($maxScriptPasteBytes, 0, '.', ',') . ' bajtů';
$formatLimit = static fn (int $value): string => $value === 0
    ? '0 (vypnuto)'
    : number_format($value, 0, ',', ' ');
$fileByteLimitPrompt = $formatLimit($maxScriptBytes);
$pasteByteLimitPrompt = $formatLimit($maxScriptPasteBytes);
$applicationByteLimitPrompt = $formatLimit((int) $limits['application_bytes']);
$jsonSlash = chr(92);
$validJsonEscapes = implode(', ', array_map(
    static fn (string $escape): string => $jsonSlash . $escape,
    ['"', $jsonSlash, '/', 'b', 'f', 'n', 'r', 't', 'uXXXX']
));
$allowedControlEscapes = implode(', ', array_map(
    static fn (string $escape): string => $jsonSlash . $escape,
    ['t', 'n', 'r']
));
$aiInstructions = <<<PROMPT
ÚKOL
Z přiloženého literárního textu vytvoř platný JSON verze 2 pro aplikaci Dabing.
Zachovej původní znění. Nepřepisuj ani nezkracuj příběh, neopravuj pravopis,
nepřidávej věty, repliky ani postavy.

STRUKTURA JSON
Kořen je objekt s povinnými vlastnostmi: version (celé číslo 2), title
(neprázdný název) a chapters (neprázdné pole). Kapitola má neprázdný title
a neprázdné pole lines. Replika má number (celé JSON číslo), character
(neprázdné jméno postavy či vypravěče) a text (neprázdný text k přednesu).
Nepřidávej další pole, metadata ani komentáře.

ČÍSLOVÁNÍ
Začni číslem 1 a každou repliku zvyš o jedna. Číslování pokračuje napříč
kapitolami. number musí být celé JSON číslo, například 42, nikoli "42" nebo
42.0.

LITERÁRNÍ OBSAH
Odděluj přímou řeč a vyprávění. Každá replika patří jedné postavě nebo
vypravěči; popisy a vnitřní monology přiřaď odpovídajícímu vypravěči. Při
vyprávění v první osobě může text číst tato postava. Zachovávej konzistentní
jména. Souvislý odstavec může být jedna replika. Příliš dlouhý odstavec rozděl
přirozeně bez změny či ztráty textu. Kapitoly rozděl podle nadpisů; pokud
chybí, vytvoř jednu smysluplně pojmenovanou kapitolu.

LIMITY
- Kapitoly: nejvýše {$limits['chapters']}; každá obsahuje alespoň jednu repliku.
- Repliky: celkem 1 až {$limits['lines']}; číslování je souvislé.
- Název knihy a kapitoly: nejvýše {$limits['title']} Unicode znaků.
- Název postavy: nejvýše {$limits['character']} Unicode znaků.
- Text repliky: nejvýše {$limits['text']} Unicode znaků.
- Hloubka JSON: nejvýše {$limits['depth']}.
- Pevný strop aplikace pro vstup: {$applicationByteLimitPrompt} bajtů.
- Soubor: nejvýše {$fileByteLimitPrompt} bajtů UTF-8.
- Vložený text: nejvýše {$pasteByteLimitPrompt} bajtů UTF-8.
  Nula znamená, že je tento způsob vstupu vypnutý.
- Povinné texty nesmějí být prázdné ani obsahovat jen bílé znaky.

KÓDOVÁNÍ A SYNTAXE
Použij validní JSON v UTF-8, přednostně bez BOM a s dvojitými uvozovkami.
V řetězcích používej pouze platná escapování JSON: {$validJsonEscapes}.
Import přijímá tabulátor, LF a CR pouze v escape podobě: {$allowedControlEscapes}.
Ostatní
řídicí znaky po dekódování nejsou povolené: U+0000–U+0008, U+000B, U+000C,
U+000E–U+001F a U+007F. Nepoužívej surové řídicí znaky, komentáře, koncové
čárky ani rozšíření JSON. Diakritiku můžeš ponechat přímo v UTF-8.

VÝSTUP
Vrať pouze kompletní JSON bez vysvětlení, Markdownu či code fences. Pokud můžeš
vytvořit soubor, vrať také skutečný soubor s příponou .json. Nezkracuj jej
výpustkami ani zástupnými hodnotami. Před odevzdáním ověř syntaxi, povinná
pole, limity, úplnost obsahu a souvislé číslování. Pokud celý text nelze
zpracovat v limitech, vyžádej si jeho rozdělení; nevydávej neúplný JSON za
úplnou knihu.
PROMPT;
endif;
?>
<section class="page-heading projects-heading">
    <h1>Moje knihy</h1>
</section>
<?php if ($projects !== []): ?>
    <section class="project-list" aria-label="Moje projekty">
        <?php foreach ($projects as $project): ?>
            <article class="project-row">
                <a class="project-row-title" href="<?= Http::escape(Http::url('project', ['id' => (string) $project['id']])) ?>"><?= Http::escape((string) $project['title']) ?></a>
                <span class="project-row-meta">
                    <span class="project-row-count"><?= Http::escape((string) $project['line_count']) ?> replik</span>
                    <span class="project-row-count"><?= Http::escape((string) $project['recording_count']) ?> nahrávek</span>
                </span>
                <?php if ($isAdmin): ?>
                    <details class="project-delete" data-project-delete>
                        <summary class="icon-control" title="Odstranit knihu" aria-label="Odstranit knihu <?= Http::escape((string) $project['title']) ?>">×</summary>
                        <div class="project-delete-panel">
                            <p>Odstranit „<?= Http::escape((string) $project['title']) ?>“?
                                Záznamy knihy a nahrávky zůstanou v úložišti
                                podle pravidel uchování dat.
                            </p>
                            <form method="post" action="<?= Http::escape(Http::url('delete-project')) ?>">
                                <input type="hidden" name="csrf" value="<?= Http::escape(Http::csrf()) ?>">
                                <input type="hidden" name="project_id" value="<?= Http::escape((string) $project['id']) ?>">
                                <button class="button-quiet" type="submit">Potvrdit odstranění</button>
                            </form>
                        </div>
                    </details>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </section>
<?php else: ?>
    <p class="projects-empty">Zatím nemáte žádnou knihu.</p>
<?php endif; ?>
<?php if ($isAdmin): ?>
<details id="novy-projekt" class="create-section" data-project-import<?= $importError !== null ? ' open' : '' ?>>
    <summary class="project-import-summary"><span>＋</span> Importovat scénář</summary>
    <div class="create-section-content">
    <div class="create-intro">
        <details class="json-guidance" data-json-guide>
            <summary class="icon-control help-toggle" title="Pokyny ke scénáři JSON v2" aria-label="Pokyny ke scénáři JSON v2"><span aria-hidden="true">?</span></summary>
            <div class="guidance-panel">
                <header class="guidance-header">
                    <div><h3>Scénář JSON v2</h3></div>
                    <div class="guidance-actions">
                        <button type="button" class="icon-control" data-fill-example title="Vložit ukázkový JSON" aria-label="Vložit ukázkový JSON"><span aria-hidden="true">↙</span></button>
                        <a class="icon-control" href="<?= Http::escape(Http::asset('example.json')) ?>" download="scenar-json-v2.json" title="Stáhnout ukázkový JSON" aria-label="Stáhnout ukázkový JSON"><span aria-hidden="true">↓</span></a>
                        <button type="button" class="icon-control" data-close-guide title="Zavřít pokyny" aria-label="Zavřít pokyny"><span aria-hidden="true">×</span></button>
                    </div>
                </header>
                <div class="guidance-grid">
                    <section class="guidance-structure" aria-labelledby="json-structure-title">
                        <h4 id="json-structure-title">Struktura a číslování</h4>
                        <ul>
                            <li>JSON V2: povinná pole <code>version</code>, <code>title</code>, <code>chapters</code>; kapitola má <code>title</code> a <code>lines</code>; replika má <code>number</code>, <code>character</code>, <code>text</code>.</li>
                            <li>Číslování celých čísel začíná 1 a pokračuje napříč kapitolami. Každá replika obsahuje text jedné postavy či vypravěče.</li>
                            <li>Limity: <?= Http::escape((string) $limits['chapters']) ?> kapitol; 1–<?= Http::escape((string) $limits['lines']) ?> replik; názvy <?= Http::escape((string) $limits['title']) ?> znaků; postava <?= Http::escape((string) $limits['character']) ?>; text repliky <?= Http::escape((string) $limits['text']) ?>; hloubka <?= Http::escape((string) $limits['depth']) ?>.</li>
                            <li>Soubor nejvýše <?= Http::escape($maxScriptLabel) ?> (<?= Http::escape((string) $maxScriptBytes) ?> bajtů); vložený text <?= Http::escape($maxScriptPasteLabel) ?> (<?= Http::escape((string) $maxScriptPasteBytes) ?> bajtů). Limit 0 vypíná daný způsob.</li>
                        </ul>
                        <pre class="json-example"><code data-script-example><?= Http::escape($scriptExample) ?></code></pre>
                    </section>
                    <section class="guidance-ai" aria-labelledby="json-ai-title">
                        <h4 id="json-ai-title">Pokyny pro AI</h4>
                        <pre data-ai-instructions><?= Http::escape($aiInstructions) ?></pre>
                        <button type="button" class="icon-control copy-prompt" data-copy-instructions title="Zkopírovat formát a pokyny" aria-label="Zkopírovat formát a pokyny"><span aria-hidden="true">⧉</span></button>
                        <span class="copy-status" data-copy-status aria-live="polite"></span>
                    </section>
                </div>
                <p class="filename-help"><code>o_pejskovi_0001_001.mp3</code> — replika 0001, pokus 001. Další pokus: <code>o_pejskovi_0001_002.mp3</code>. Repliky mají čtyři číslice; názvy MP3 a limit <?= Http::escape((string) $limits['takes']) ?> pokusů na repliku platí pro nahrávání, nikoli pro JSON import.</p>
            </div>
        </details>
    </div>
    <form method="post" enctype="multipart/form-data" action="<?= Http::escape(Http::url('projects')) ?>" class="create-card" data-script-form>
        <input type="hidden" name="csrf" value="<?= Http::escape(Http::csrf()) ?>">
        <?php if ($importError !== null): ?>
            <div
                class="form-error import-diagnostic"
                role="alert"
                aria-live="assertive"
                data-diagnostic="<?= Http::escape((string) ($importError['diagnostic'] ?? '')) ?>"
            >
                <strong><?= Http::escape((string) ($importError['message'] ?? 'Scénář se nepodařilo importovat.')) ?></strong>
            </div>
        <?php endif; ?>
        <?php foreach (($data['errors'] ?? []) as $error): ?><p class="form-error" role="alert"><?= Http::escape((string) $error) ?></p><?php endforeach; ?>
        <label class="json-file-label"><span class="file-action-icon" aria-hidden="true">↥</span><span class="sr-only">Scénář JSON</span><input type="file" name="script_file" accept=".json,application/json" data-script-file data-max-bytes="<?= Http::escape((string) $maxScriptBytes) ?>" data-max-label="<?= Http::escape($maxScriptLabel) ?>" aria-label="Vybrat soubor JSON, nejvýše <?= Http::escape($maxScriptLabel) ?>"<?= $maxScriptBytes === 0 ? ' disabled' : '' ?>></label>
        <div class="form-divider"><span>nebo</span></div>
        <label>Scénář JSON
            <textarea
                name="script"
                rows="8"
                data-script-editor
                data-max-bytes="<?= Http::escape((string) $maxScriptPasteBytes) ?>"
                data-max-label="<?= Http::escape($maxScriptPasteLabel) ?>"
                title="Vložit JSON, nejvýše <?= Http::escape($maxScriptPasteLabel) ?>"
                spellcheck="false"
                placeholder="Vložit JSON"<?= $maxScriptPasteBytes === 0 ? ' disabled' : '' ?>>
<?= Http::escape($retainedScript) ?></textarea>
        </label>
        <p class="form-hint">Vyberte soubor nebo vložte JSON. Pokud vyplníte obě možnosti, použije se soubor i při chybě jeho načtení.</p>
        <p class="form-hint" data-script-hint aria-live="polite"></p>

        <button class="icon-control create-submit" type="submit" title="Vytvořit projekt" aria-label="Vytvořit projekt"><span aria-hidden="true">＋</span></button>
    </form>
</div>
</div>
</details>
<?php endif; ?>
