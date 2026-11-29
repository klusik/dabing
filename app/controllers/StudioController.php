<?php
declare(strict_types=1);

namespace Dabing;

use PDO;

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/controllers/StudioController.php
 * Module Type: Controller
 * Purpose: Handle authenticated studio project HTTP actions.
 * Responsibilities: Enforce request methods, authorization, CSRF, and view models.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Dispatches user-facing studio project operations. */
final class StudioController
{
    /**
     * Type: int; Units: bytes; Scope: audio response; Consumers: audio().
     * Rationale: bounds output buffering at 8 KiB for streaming playback.
     */
    private const AUDIO_CHUNK_BYTES = 8192;

    /**
     * Type: int; Units: bytes; Scope: multipart form overhead; Consumers:
     * scriptLimits(); Rationale: reserve 1 MiB for boundaries and form fields.
     */
    private const SCRIPT_MULTIPART_HEADROOM_BYTES = 1048576;

    /**
     * Type: int; Units: bytes; Scope: same-request import error rendering;
     * Consumers: projects(); Rationale: bounds escaped textarea output while
     * preserving ordinary repairable pasted drafts.
     */
    private const MAX_RETAINED_SCRIPT_BYTES = 1048576;

    private readonly StudioModel $model;
    private readonly StudioService $service;
    private readonly PDO $database;

    /**
     * Build the controller with configured persistence and private storage.
     *
     * @param PDO $database Shared database connection.
     * @param string $storageDirectory Absolute private storage root.
     * @param array{id:int,name:string,email:string,is_admin:bool} $user Authenticated account data.
     * @return void
     */
    public function __construct(
        PDO $database,
        string $storageDirectory,
        private readonly array $user
    ) {
        $this->database = $database;
        $this->model = new StudioModel($database);
        $this->service = new StudioService(
            $this->model,
            new ScriptImport(),
            new RecordingStorage($storageDirectory)
        );
    }

    /**
     * Show or create the user's private project list.
     *
     * @return void
     */
    public function projects(): void
    {
        if (Http::method() === 'POST') {
            if (empty($this->user['is_admin'])) {
                throw new HttpError(403, 'Import knih může provádět pouze správce.');
            }
            if ($this->requestBodyExceedsPostLimit()) {
                throw new HttpError(
                    413,
                    'Požadavek překračuje limit post_max_size. Zvolte menší soubor.'
                );
            }
            Http::requireCsrf();
            $script = '';
            try {
                $projectId = $this->service->createProject(
                    $this->userId(),
                    $script = $this->scriptPayload()
                );
            } catch (FormError $error) {
                $isSizeError = str_starts_with($error->diagnosticId, 'import.size.')
                    || $error->diagnosticId === 'script.size';
                $status = $isSizeError ? 413
                    : ($error->diagnosticId === 'import.database.packet_limit' ? 503
                        : ($error->diagnosticId === 'import.authorization.revoked'
                            ? 403 : 422));
                if ($error->diagnosticId === 'import.authorization.revoked') {
                    throw new HttpError(403, $error->getMessage());
                }
                $requestId = Http::requestId();
                error_log(json_encode([
                    'event' => 'dabing.import.rejected',
                    'stage' => 'input_validation',
                    'request_id' => $requestId,
                    'diagnostic_id' => $error->diagnosticId,
                    'chapters' => null,
                    'lines' => null,
                    'sqlstate' => null,
                ], JSON_UNESCAPED_SLASHES));
                $limits = $this->scriptLimits();
                $submittedPaste = Http::post('script', false);
                $keepPaste = strlen($submittedPaste) <= min(
                    $limits['paste'],
                    self::MAX_RETAINED_SCRIPT_BYTES
                );
                $errorMessage = $error->getMessage();
                if (!$keepPaste && $submittedPaste !== '') {
                    $errorMessage .= ' Vložený text byl příliš dlouhý a nebyl zachován.';
                }
                Http::render('projects', 'Moje knihy', [
                    'projects' => $this->model->projectsForUser($this->userId(), true),
                    'is_admin' => true,
                    'max_script_bytes' => $limits['file'],
                    'max_script_paste_bytes' => $limits['paste'],
                    'script_limits' => $this->scriptLimitContract(),
                    'script_example' => $this->scriptExample(),
                    'script' => $keepPaste ? $submittedPaste : '',
                    'import_error' => [
                        'message' => $errorMessage,
                        'diagnostic' => $error->diagnosticId,
                    ],
                ], $this->user, $status);
                return;
            }
            // A committed project remains successful even if the next page cannot open.
            $_SESSION['committed_import_project_id'] = $projectId;
            Http::redirect('project', ['id' => $projectId, 'paging' => 'on']);
        }
        $isAdmin = !empty($this->user['is_admin']);
        $projects = $this->model->projectsForUser($this->userId(), $isAdmin);
        $limits = $this->scriptLimits();
        Http::render('projects', 'Moje knihy', [
            'projects' => $projects,
            'is_admin' => $isAdmin,
            'max_script_bytes' => $limits['file'],
            'max_script_paste_bytes' => $limits['paste'],
            'script_limits' => $this->scriptLimitContract(),
            'script' => '',
            'import_error' => null,
            'script_example' => $isAdmin
                ? $this->scriptExample() : '',
        ], $this->user);
    }

    /** Soft-delete a project through the administrator-only POST action.
     * @return void Sends a 303 response to the project list.
     */
    public function deleteProject(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        if (empty($this->user['is_admin'])) {
            throw new HttpError(403, 'Knihu může odstranit pouze správce.');
        }
        Http::requireCsrf();
        $projectId = Http::postId('project_id');
        if ($projectId === null) {
            throw new HttpError(422, 'Vyberte platnou knihu.');
        }
        try {
            $deleted = $this->service->deleteProject(
                $projectId,
                $this->userId()
            );
        } catch (FormError $error) {
            if ($error->diagnosticId === 'project.delete.authorization') {
                throw new HttpError(403, $error->getMessage());
            }
            throw $error;
        }
        if (!$deleted) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        Http::notice('success', 'Kniha byla odstraněna. Její data zůstávají bezpečně uchována.');
        Http::redirect('projects');
    }

    /** Build the stable import limits contract consumed by the help panel.
     * @param array{file:int,paste:int} $limits Effective transport byte caps.
     * @return array{application_bytes:int,chapters:int,lines:int,title:int,character:int,text:int,depth:int,takes:int} Public validator limits.
     */
    private function scriptLimitContract(): array
    {
        return [
            'application_bytes' => ScriptImport::MAX_BYTES,
            'chapters' => ScriptImport::MAX_CHAPTERS,
            'lines' => ScriptImport::MAX_LINES,
            'title' => ScriptImport::MAX_TITLE_LENGTH,
            'character' => ScriptImport::MAX_CHARACTER_LENGTH,
            'text' => ScriptImport::MAX_TEXT_LENGTH,
            'depth' => ScriptImport::MAX_JSON_DEPTH,
            'takes' => TakeNaming::MAX_ATTEMPTS,
        ];
    }

    /** Read the fixed public example JSON for administrators.
     * @return string Example contents, or an empty string if unavailable.
     */
    private function scriptExample(): string
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public'
            . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'example.json';
        $contents = is_file($path) ? file_get_contents($path) : false;
        return is_string($contents) ? $contents : '';
    }

    /**
     * Show an authorized project and its takes.
     *
     * @return void
     */
    public function project(): void
    {
        if (Http::method() !== 'GET') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        $projectId = Http::queryId('id');
        if ($projectId === null) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        $isAdmin = !empty($this->user['is_admin']);
        if (Http::query('view') === 'revision') {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            $revision = $this->model->projectRevision(
                $projectId, $this->userId(), $isAdmin
            );
            if ($revision === null) {
                throw new HttpError(404, 'Kniha nebyla nalezena.');
            }
            Http::json(['ok' => true, 'revision' => $revision]);
        }
        $characters = [];
        $filter = Http::query('filter');
        if ($filter === 'characters') {
            if ($this->model->projectRevision(
                $projectId, $this->userId(), $isAdmin
            ) === null) {
                throw new HttpError(404, 'Kniha nebyla nalezena.');
            }
            $projectRoles = $this->model->projectRoles($projectId);
            $submitted = $_GET['characters'] ?? [];
            if (is_array($submitted)
                && count(array_filter($submitted, 'is_string')) === count($submitted)) {
                foreach ($submitted as $character) {
                    if (in_array($character, $projectRoles, true)
                        && !in_array($character, $characters, true)) {
                        $characters[] = $character;
                    }
                }
            }
            if ($characters === []) {
                $filter = 'all';
            }
        }
        $paging = Http::query('paging');
        $hasPageBookmark = Http::queryId('page') !== null;
        $view = $this->model->projectView(
            $projectId,
            $this->userId(),
            Http::queryId('page') ?? 1,
            $isAdmin,
            $filter === 'mine',
            $characters,
            $paging === 'on' || ($paging === '' && $hasPageBookmark)
        );
        if ($view === null) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        $audioModel = new AudioProfileModel($this->database);
        $audioProfiles = $audioModel->profiles(
            !empty($this->user['is_admin']) ? null : $projectId
        );
        $projectAudioProfiles = $audioModel->profiles($projectId);
        $audioService = new AudioProfileService($audioModel);
        $profileById = [];
        $hasAudioEffects = false;
        foreach ($projectAudioProfiles as $audioProfile) {
            $profileById[$audioProfile['id']] = $audioProfile;
            if ($audioService->hasEnabledEffects($audioProfile['chain'])) {
                $hasAudioEffects = true;
            }
        }        $audioAssignments = $audioService->indexAssignments(
            $audioModel->assignments($projectId)
        );
        $audioRules = $audioAssignments['voice'];
        $lineOverrides = $audioAssignments['line'];
        $view['audio_profiles'] = $audioProfiles;
        $view['audio_voice_rules'] = $audioRules;
        $view['audio_has_effects'] = $hasAudioEffects;
        foreach ($view['chapters'] as &$audioChapter) {
            foreach ($audioChapter['lines'] as &$audioLine) {
                $lineId = $audioLine['id'];
                $audioLine['audio_profile_override'] = $lineOverrides[$lineId] ?? null;
                $character = $audioLine['character'];
                foreach ($audioLine['takes'] as &$audioTake) {
                    $takeId = $audioTake['id'];
                    $takeActorId = $audioTake['user_id'];
                    $resolved = $audioService->resolveAssignment(
                        $audioAssignments, $lineId, $takeId, $character, $takeActorId
                    );
                    $audioTake['audio_profile_override'] = array_key_exists(
                        $takeId, $audioAssignments['take']
                    ) ? $audioAssignments['take'][$takeId] : null;
                    $audioTake['audio_profile_source'] = $resolved['source'];
                    $audioTake['audio_profile_id'] = $resolved['profile_id'] !== null
                        && isset($profileById[$resolved['profile_id']])
                        ? $resolved['profile_id'] : null;
                }
                unset($audioTake);
            }
            unset($audioLine);
        }
        unset($audioChapter);
        $filterVoices = $view['voices'];
        $collator = class_exists(\Collator::class)
            ? new \Collator('cs_CZ') : null;
        usort($filterVoices, static function (array $left, array $right) use (
            $collator
        ): int {
            $leftName = $left['character'];
            $rightName = $right['character'];
            $comparison = $collator?->compare($leftName, $rightName);
            if (!is_int($comparison) || $comparison === 0) {
                $comparison = strnatcasecmp($leftName, $rightName);
            }
            return $comparison === 0
                ? strcmp($leftName, $rightName) : $comparison;
        });
        $view['filter_voices'] = $filterVoices;
        foreach ($view['chapters'] as &$chapter) {
            foreach ($chapter['lines'] as &$line) {
                foreach ($line['takes'] as &$take) {
                    $take['file_name'] = TakeNaming::fileName(
                        $view['project']['title'],
                        $line['number'],
                        $take['attempt_no'],
                        $take['media_type']
                    );
                    $take['audio_url'] = Http::url(
                        'audio', ['id' => $take['id']]
                    );
                    $take['download_url'] = Http::url('audio', [
                        'id' => $take['id'],
                        'download' => 1,
                    ]);
                }
                unset($take);
            }
            unset($line);
        }
        unset($chapter);
        foreach ($view['playlist'] as &$track) {
            $track['file_name'] = TakeNaming::fileName(
                $view['project']['title'],
                $track['line_number'],
                $track['attempt_no'],
                $track['media_type']
            );
            $track['audio_url'] = Http::url(
                'audio', ['id' => $track['recording_id']]
            );
            $track['download_url'] = Http::url('audio', [
                'id' => $track['recording_id'],
                'download' => 1,
            ]);
            $takeId = $track['recording_id'];
            $lineId = $track['line_id'];
            $resolved = $audioService->resolveAssignment(
                $audioAssignments, $lineId, $takeId,
                $track['character'], $track['user_id']
            );
            $track['audio_profile_source'] = $resolved['source'];
            $track['audio_profile_id'] = $resolved['profile_id'] !== null
                && isset($profileById[$resolved['profile_id']])
                ? $resolved['profile_id'] : null;
        }
        unset($track);
        $view['can_invite'] = $view['project']['role'] === 'owner';
        $view['is_admin'] = !empty($this->user['is_admin']);
        $view['filter'] = $filter === 'mine' ? 'mine'
            : ($filter === 'characters' ? 'characters' : 'all');
        $view['characters'] = $characters;
        $view['email_invites'] = $view['project']['role'] !== 'owner'
            ? [] : (new EmailInviteService(
                $this->database,
                dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
            ))->listForOwner($projectId, $this->userId());
        $view['role_users'] = [];
        if (!empty($this->user['is_admin'])) {
            $view['role_users'] = (new UserAdminService(
                $this->database
            ))->castingUsers();
            $knownUsers = array_fill_keys(
                array_map(static fn (array $roleUser): int => $roleUser['id'], $view['role_users']),
                true
            );
            foreach ($view['members'] as $member) {
                if (!$member['is_active'] && !isset($knownUsers[$member['id']])) {
                    $view['role_users'][] = [
                        'id' => $member['id'],
                        'name' => $member['name'],
                        'email' => '',
                        'is_active' => false,
                    ];
                }
            }
        }
        $view['export_url'] = Http::url('export-book', ['id' => $projectId]);
        Http::render('project', $view['project']['title'], $view, $this->user);
        if (session_status() === PHP_SESSION_ACTIVE
            && ($_SESSION['committed_import_project_id'] ?? null) === $projectId) {
            unset($_SESSION['committed_import_project_id']);
        }
    }

    /**
     * Accept an authenticated audio take upload and return JSON status.
     *
     * @return void
     */
    public function upload(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        Http::requireCsrf();
        $projectId = Http::queryId('id');
        $lineId = Http::postId('line_id');
        $file = Http::file('audio');
        if ($projectId === null || $lineId === null || $file === null) {
            Http::json(['ok' => false, 'message' => 'Chybí kniha, replika nebo nahrávka.'], 422);
            return;
        }
        $tokenValue = Http::post('take_token');
        $takeToken = $tokenValue === '' ? null : $tokenValue;
        try {
            $result = $this->service->addTake(
                $projectId,
                $lineId,
                $this->userId(),
                $file,
                $takeToken,
                !empty($this->user['is_admin'])
            );
        } catch (FormError $error) {
            Http::json(['ok' => false, 'message' => $error->getMessage()], 422);
            return;
        }
        Http::json([
            'ok' => true,
            'message' => $result['reused']
                ? 'Pokus už byl uložen.' : 'Nový pokus byl uložen.',
            'recording_id' => $result['recording_id'],
            'attempt_no' => $result['attempt_no'],
            'reused' => $result['reused'],
            'file_name' => $result['file_name'],
            'audio_url' => Http::url('audio', ['id' => $result['recording_id']]),
            'download_url' => Http::url('audio', [
                'id' => $result['recording_id'],
                'download' => 1,
            ]),
        ]);
    }

    /**
     * Assign or clear one script character for a project member.
     *
     * @return void No value is returned.
     */
    public function assignVoice(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        Http::requireCsrf();
        $projectId = Http::queryId('id');
        if ($projectId === null) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        $page = Http::postId('page') ?? 1;
        $userId = $this->userId();
        if (empty($this->user['is_admin'])) {
            throw new HttpError(403, 'Obsazení může upravit pouze správce.');
        }
        $wantsJson = str_contains(
            (string) ($_SERVER['HTTP_ACCEPT'] ?? ''),
            'application/json'
        );
        $character = Http::post('character');
        $targetUserId = Http::postId('user_id');
        if ($targetUserId === null) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => 'Vyberte platný účet.',
                ], 422);
                return;
            }
            Http::notice('error', 'Vyberte platný účet.');
            Http::redirect('project', [
                'id' => $projectId,
                'page' => $page,
                'filter' => Http::post('filter') ?: 'all',
            ]);
        }
        $assigned = Http::post('assigned') === '1';
        try {
            (new UserAdminService($this->database))->setRole(
                $userId, $targetUserId, $projectId, $character, $assigned
            );
        } catch (FormError $error) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => $error->getMessage(),
                ], 422);
                return;
            }
            Http::notice('error', $error->getMessage());
            Http::redirect('project', ['id' => $projectId, 'page' => $page, 'cast' => 1]);
        }
        if ($wantsJson) {
            Http::json([
                'ok' => true,
                'assigned' => $assigned,
                'message' => $assigned ? 'Hlas byl přiřazen.' : 'Hlas byl odebrán.',
            ]);
            return;
        }
        Http::notice('success', $assigned ? 'Hlas byl přiřazen.' : 'Hlas byl odebrán.');
        Http::redirect('project', [
            'id' => $projectId,
            'page' => $page,
            'filter' => Http::post('filter') ?: 'all',
            'cast' => 1,
        ]);
    }

    /**
     * Let project owners select one collaborator take for a line.
     *
     * @return void
     */
    public function selectTake(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        Http::requireCsrf();
        $wantsJson = Http::wantsJson();
        $projectId = Http::queryId('id');
        $page = Http::postId('page') ?? 1;
        $lineId = Http::postId('line_id');
        $recordingId = Http::postId('recording_id');
        if ($projectId === null || $lineId === null || $recordingId === null
            || !$this->model->selectTake(
                $projectId,
                $lineId,
                $recordingId,
                $this->userId(),
                !empty($this->user['is_admin'])
            )) {
            throw new HttpError(403, 'Tento záznam nelze vybrat.');
        }
        if ($wantsJson) {
            Http::json(['ok' => true, 'message' => 'Pokus byl vybrán.']);
        }
        $this->redirectToProject($projectId, $page);
    }

    /**
     * Delete an owner-authorized or self-created take and return to its page.
     *
     * @return void No value is returned.
     */
    public function deleteTake(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        Http::requireCsrf();
        $wantsJson = Http::wantsJson();
        $projectId = Http::queryId('id');
        $lineId = Http::postId('line_id');
        $recordingId = Http::postId('recording_id');
        $page = Http::postId('page') ?? 1;
        if (empty($this->user['is_admin'])) {
            throw new HttpError(403, 'Pokus může trvale odstranit pouze správce.');
        }
        if ($projectId === null || $lineId === null || $recordingId === null) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => 'Chybí kniha, replika nebo pokus.',
                ], 422);
            }
            Http::notice('error', 'Chybí kniha, replika nebo pokus.');
            Http::redirect('projects');
        }
        try {
            $this->service->deleteTake(
                $projectId,
                $lineId,
                $recordingId,
                $this->userId(),
                !empty($this->user['is_admin'])
            );
        } catch (FormError $error) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => $error->getMessage(),
                ], 422);
            }
            Http::notice('error', $error->getMessage());
            $this->redirectToProject($projectId, $page);
        }
        if ($wantsJson) {
            Http::json(['ok' => true, 'message' => 'Pokus byl trvale odstraněn.']);
        }
        Http::notice('success', 'Pokus byl odstraněn.');
        $this->redirectToProject($projectId, $page);
    }

    /** Hide or restore one of the current user's takes in a project.
     * @return void No value is returned.
     */
    public function hideTake(): void
    {
        if (Http::method() !== 'POST') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        Http::requireCsrf();
        $wantsJson = Http::wantsJson();
        $projectId = Http::queryId('id');
        $lineId = Http::postId('line_id');
        $recordingId = Http::postId('recording_id');
        $hiddenValue = Http::post('hidden', false);
        if ($projectId === null || $lineId === null || $recordingId === null
            || !in_array($hiddenValue, ['0', '1'], true)) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => 'Chybí kniha, replika, pokus nebo platný stav.',
                ], 422);
            }
            Http::notice('error', 'Chybí kniha, replika, pokus nebo platný stav.');
            Http::redirect('projects');
        }
        $hidden = $hiddenValue === '1';
        try {
            $this->service->setTakeHidden(
                $projectId,
                $lineId,
                $recordingId,
                $this->userId(),
                $hidden,
                !empty($this->user['is_admin'])
            );
        } catch (FormError $error) {
            if ($wantsJson) {
                Http::json([
                    'ok' => false,
                    'message' => $error->getMessage(),
                ], 422);
            }
            Http::notice('error', $error->getMessage());
            $this->redirectToProject($projectId);
        }
        $message = $hidden ? 'Pokus byl skryt.' : 'Pokus byl obnoven.';
        if ($wantsJson) {
            Http::json(['ok' => true, 'message' => $message]);
        }
        Http::notice('success', $message);
        $this->redirectToProject($projectId);
    }

    /**
     * Build and stream every saved take in an authorized book as one ZIP.
     *
     * @return void No value is returned.
     */
    public function exportBook(): void
    {
        if (Http::method() !== 'GET') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        $projectId = Http::queryId('id');
        if ($projectId === null) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        try {
            $archive = $this->service->createBookArchive(
                $projectId,
                $this->userId(),
                !empty($this->user['is_admin'])
            );
        } catch (FormError $error) {
            throw new HttpError(422, $error->getMessage());
        }
        if ($archive === null) {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        http_response_code(200);
        header('Content-Type: application/zip');
        header('Content-Length: ' . $archive['size']);
        header('Content-Disposition: attachment; filename="'
            . $archive['file_name'] . '"');
        header('Cache-Control: private, no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        $previousIgnoreAbort = ignore_user_abort(true);
        try {
            fpassthru($archive['stream']);
        } finally {
            ignore_user_abort((bool) $previousIgnoreAbort);
            $this->service->closeBookArchive(
                $archive['stream'],
                $archive['key']
            );
        }
    }

    /**
     * Stream authorized private audio with HEAD and single byte-range support.
     *
     * @return void
     */
    public function audio(): void
    {
        $method = Http::method();
        if ($method !== 'GET' && $method !== 'HEAD') {
            throw new HttpError(405, 'Metoda není podporována.');
        }
        $recordingId = Http::queryId('id');
        $opened = $recordingId === null
            ? null
            : $this->service->openRecording(
                $recordingId,
                $this->userId(),
                !empty($this->user['is_admin'])
            );
        if ($opened === null) {
            throw new HttpError(404, 'Nahrávka nebyla nalezena.');
        }
        $recording = $opened['recording'];
        $stream = $opened['stream'];
        $download = Http::query('download') === '1';
        $fileName = TakeNaming::fileName(
            $recording['project_title'],
            $recording['line_number'],
            $recording['attempt_no'],
            $recording['media_type']
        );
        $size = (int) $recording['byte_size'];
        $start = 0;
        $end = $size - 1;
        $status = 200;
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        if (is_string($range) && $range !== '') {
            if (preg_match('/\Abytes=(\d*)-(\d*)\z/D', trim($range), $matches) !== 1
                || $size < 1) {
                $this->service->closeRecording($stream);
                header('Content-Range: bytes */' . $size);
                throw new HttpError(416, 'Požadovaný rozsah není podporován.');
            }
            if ($matches[1] === '' && $matches[2] === '') {
                $this->service->closeRecording($stream);
                header('Content-Range: bytes */' . $size);
                throw new HttpError(416, 'Požadovaný rozsah není podporován.');
            }
            if ($matches[1] === '') {
                $suffix = (int) $matches[2];
                if ($suffix < 1) {
                    $this->service->closeRecording($stream);
                    header('Content-Range: bytes */' . $size);
                    throw new HttpError(416, 'Požadovaný rozsah není podporován.');
                }
                $start = max(0, $size - $suffix);
            } else {
                $start = (int) $matches[1];
                $end = $matches[2] === '' ? $end : (int) $matches[2];
            }
            if ($start >= $size || $end < $start) {
                $this->service->closeRecording($stream);
                header('Content-Range: bytes */' . $size);
                throw new HttpError(416, 'Požadovaný rozsah je mimo nahrávku.');
            }
            $end = min($end, $size - 1);
            $status = 206;
        }
        $length = $end - $start + 1;
        if (fseek($stream, $start) !== 0) {
            $this->service->closeRecording($stream);
            throw new HttpError(500, 'Nahrávku nelze přečíst.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        http_response_code($status);
        header('Content-Type: ' . $recording['media_type']);
        header('Content-Length: ' . $length);
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
        if ($download) {
            header(
                'Content-Disposition: attachment; filename="' . $fileName
                . '"; filename*=UTF-8\'\'' . rawurlencode($fileName)
            );
        }
        if ($status === 206) {
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        }
        if ($method === 'GET') {
            $remaining = $length;
            while ($remaining > 0 && !feof($stream)) {
                $chunk = fread($stream, min(self::AUDIO_CHUNK_BYTES, $remaining));
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                echo $chunk;
                $remaining -= strlen($chunk);
            }
        }
        $this->service->closeRecording($stream);
    }

    /**
     * Return effective file-import and paste limits after PHP configuration.
     *
     * @return array{file:int,paste:int} Byte caps for the two script entry paths.
     */
    private function scriptLimits(): array
    {
        $postLimit = $this->iniByteLimit('post_max_size');
        $usablePostLimit = max(
            0,
            $postLimit - self::SCRIPT_MULTIPART_HEADROOM_BYTES
        );
        $fileUploadsEnabled = $this->fileUploadsEnabled();
        return [
            'file' => !$fileUploadsEnabled ? 0 : min(
                ScriptImport::MAX_BYTES,
                $this->iniByteLimit('upload_max_filesize'),
                $usablePostLimit
            ),
            'paste' => min(ScriptImport::MAX_BYTES, $usablePostLimit),
        ];
    }

    /**
     * Parse a PHP INI size quantity without PHP 8.2-only helpers.
     *
     * @param string $directive Name of a byte-size PHP INI setting.
     * @return int Parsed byte limit, or PHP_INT_MAX for an unlimited setting.
     */
    private function iniByteLimit(string $directive): int
    {
        $value = ini_get($directive);
        if (!is_string($value)) {
            return PHP_INT_MAX;
        }
        if (preg_match('/\\A(-?\\d+)\\s*([KMG]?)B?\\z/i', trim($value), $matches) !== 1) {
            return 0;
        }
        $amount = (int) $matches[1];
        if ($amount <= 0) {
            return PHP_INT_MAX;
        }
        $scale = match (strtoupper($matches[2])) {
            'K' => 1024,
            'M' => 1048576,
            'G' => 1073741824,
            default => 1,
        };
        if ($amount > intdiv(PHP_INT_MAX, $scale)) {
            return PHP_INT_MAX;
        }
        return $amount * $scale;
    }

    /**
     * Detect a request PHP discarded because its content length exceeds post_max_size.
     *
     * @return bool True when the declared request body exceeds the configured cap.
     */
    private function requestBodyExceedsPostLimit(): bool
    {
        $contentLength = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (!is_string($contentLength) || !ctype_digit($contentLength)) {
            return false;
        }
        $normalizedLength = ltrim($contentLength, '0');
        $normalizedLength = $normalizedLength === '' ? '0' : $normalizedLength;
        $limit = (string) $this->iniByteLimit('post_max_size');
        return strlen($normalizedLength) > strlen($limit)
            || (strlen($normalizedLength) === strlen($limit)
                && strcmp($normalizedLength, $limit) > 0);
    }

    /**
     * Read bounded JSON from the selected file or paste fallback.
     *
     * @return string Raw JSON bytes within the effective input limit.
     * @throws FormError When upload, size, or request data is invalid.
     */
    /** Read bounded JSON from the selected file or paste fallback.
     * @return string Raw JSON bytes within the effective input limit.
     * @throws FormError When upload, size, or request data is invalid.
     */
    private function scriptPayload(): string
    {
        $limits = $this->scriptLimits();
        $file = Http::file('script_file');
        if ($file === null) {
            if ($this->requestBodyExceedsPostLimit()) {
                throw new FormError(
                    'Požadavek překračuje limit post_max_size. Zvolte menší soubor.',
                    'import.size.post'
                );
            }
            if (array_key_exists('script_file', $_FILES)) {
                $rawFile = $_FILES['script_file'];
                $rawSize = is_array($rawFile)
                    && is_numeric($rawFile['size'] ?? null)
                    ? (int) $rawFile['size'] : null;
                if ($rawSize !== null && $rawSize > ScriptImport::MAX_BYTES) {
                    throw new FormError(
                        'Scénář překračuje aplikační limit '
                        . ScriptImport::MAX_BYTES . ' bajtů.',
                        'import.size.application'
                    );
                }
                if ($rawSize !== null && $rawSize > $limits['file']) {
                    throw new FormError(
                        'Soubor překračuje účinný limit serveru '
                        . $limits['file'] . ' bajtů.',
                        'import.size.file'
                    );
                }
                throw new FormError(
                    'Metadata nahraného souboru nejsou platná. Vyberte soubor znovu.',
                    'import.upload.metadata'
                );
            }
            return $this->pastedScript($limits['paste']);
        }
        if ($file['error'] === UPLOAD_ERR_NO_FILE) {
            return $this->pastedScript($limits['paste']);
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            [$message, $diagnosticId] = match ($file['error']) {
                UPLOAD_ERR_INI_SIZE => [
                    'PHP upload_max_filesize omezuje tento soubor. '
                    . 'Aktuální účinný limit je ' . $limits['file'] . ' bajtů.',
                    'import.size.upload_max_filesize',
                ],
                UPLOAD_ERR_FORM_SIZE => [
                    'Soubor překročil limit formuláře. Zvolte menší soubor.',
                    'import.size.form',
                ],
                UPLOAD_ERR_PARTIAL => [
                    'Soubor se nahrál pouze částečně. Nahrajte jej znovu.',
                    'import.upload.partial',
                ],
                UPLOAD_ERR_NO_TMP_DIR => [
                    'Server nemá dostupnou dočasnou složku pro upload.',
                    'import.upload.temp_unavailable',
                ],
                UPLOAD_ERR_CANT_WRITE => [
                    'Server nemohl nahraný soubor uložit.',
                    'import.upload.write_failed',
                ],
                UPLOAD_ERR_EXTENSION => [
                    'Nahrání souboru zastavilo rozšíření serveru.',
                    'import.upload.blocked',
                ],
                default => [
                    'Soubor se nepodařilo nahrát. Zkuste jej vybrat znovu.',
                    'import.upload.failed',
                ],
            };
            $sizeFailure = in_array($file['error'], [
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE,
            ], true);
            throw new FormError(
                $message,
                $sizeFailure ? $diagnosticId : $diagnosticId
            );
        }
        if ($file['size'] < 1) {
            throw new FormError(
                'Vybraný soubor je prázdný.',
                'import.upload.empty'
            );
        }
        if ($file['size'] > ScriptImport::MAX_BYTES) {
            throw new FormError(
                'Scénář překračuje aplikační limit '
                . ScriptImport::MAX_BYTES . ' bajtů.',
                'import.size.application'
            );
        }
        if ($file['size'] > $limits['file']) {
            $uploadLimit = $this->iniByteLimit('upload_max_filesize');
            if ($this->fileUploadsEnabled() && $file['size'] > $uploadLimit) {
                $diagnosticId = 'import.size.upload_max_filesize';
                $message = 'Soubor překračuje upload_max_filesize.';
            } else {
                $diagnosticId = 'import.size.post';
                $message = 'Soubor překračuje účinný limit post_max_size '
                    . $limits['file'] . ' bajtů.';
            }
            throw new FormError($message, $diagnosticId);
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            throw new FormError(
                'Nahraný soubor nebyl serverem ověřen jako upload.',
                'import.upload.invalid'
            );
        }
        $contents = @file_get_contents(
            $file['tmp_name'],
            false,
            null,
            0,
            $limits['file'] + 1
        );
        if (!is_string($contents) || strlen($contents) !== $file['size']) {
            throw new FormError(
                'Server nepřečetl celý nahraný soubor. Nahrajte jej znovu.',
                'import.upload.read'
            );
        }
        if (strlen($contents) > ScriptImport::MAX_BYTES) {
            throw new FormError(
                'Scénář překračuje aplikační limit '
                . ScriptImport::MAX_BYTES . ' bajtů.',
                'import.size.application'
            );
        }
        return $contents;
    }

    /** Validate and return exact pasted JSON bytes without trimming.
     * @param int $byteLimit Effective paste byte limit for this request.
     * @return string Submitted JSON bytes.
     * @throws FormError When paste is malformed, empty, or exceeds its cap.
     */
    private function pastedScript(int $byteLimit): string
    {
        if (array_key_exists('script', $_POST)
            && !is_string($_POST['script'])) {
            throw new FormError(
                'Vložený scénář musí být textové pole.',
                'import.paste.invalid'
            );
        }
        $script = $_POST['script'] ?? '';
        if (!is_string($script)) {
            $script = '';
        }
        if (strlen($script) > $byteLimit) {
            throw new FormError(
                'Vložený scénář překračuje aktuální limit '
                . $byteLimit . ' bajtů.',
                'import.size.paste'
            );
        }
        if (trim($script) === '') {
            throw new FormError(
                'Vyberte soubor JSON nebo vložte jeho obsah.',
                'import.input.missing'
            );
        }
        return $script;
    }

    /** Return whether PHP accepts multipart file uploads in this request context.
     * @return bool True when the file_uploads directive is enabled.
     */
    private function fileUploadsEnabled(): bool
    {
        $fileUploads = ini_get('file_uploads');
        $maximumFiles = ini_get('max_file_uploads');
        return is_string($fileUploads)
            && !in_array(strtolower(trim($fileUploads)),
                ['', '0', 'off', 'false', 'no'], true)
            && is_string($maximumFiles)
            && (int) $maximumFiles !== 0;

    }
    private function redirectToProject(int $projectId, ?int $page = null): never
    {
        $filter = Http::post('filter') ?: Http::query('filter');
        if (!in_array($filter, ['mine', 'characters'], true)) {
            $filter = 'all';
        }
        $params = [
            'id' => $projectId,
            'page' => $page ?? Http::postId('page')
                ?? Http::queryId('page') ?? 1,
            'filter' => $filter,
        ];
        $paging = Http::post('paging') ?: Http::query('paging');
        $hasPageBookmark = Http::postId('page') !== null
            || Http::queryId('page') !== null;
        if ($paging === 'on' || ($paging === '' && $hasPageBookmark)) {
            $params['paging'] = 'on';
        }
        Http::redirect('project', $params);
    }

    /** Return the authenticated user's numeric identifier.
     * @return int Authenticated user id.
     * @throws HttpError If the user row has no valid id.
     */
    private function userId(): int
    {
        $id = $this->user['id'] ?? null;
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            throw new HttpError(401, 'Přihlášení vypršelo.');
        }
        return (int) $id;
    }
}
