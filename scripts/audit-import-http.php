<?php
declare(strict_types=1);

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: scripts/audit-import-http.php
 * Module Type: HTTP and MariaDB integration audit
 * Purpose: Exercise authenticated imports through an isolated loopback runtime.
 * Responsibilities: Seed unique fixtures, verify HTTP and persistence, clean owned rows.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

/** Fail one audit assertion without exposing request payloads or credentials.
 * @param bool $condition Whether the expected result was observed.
 * @param string $stage Safe short audit stage identifier.
 * @return void No value is returned.
 */
function auditAssert(bool $condition, string $stage): void
{
    $GLOBALS['dabingHttpAuditStage'] = $stage;
    if (!$condition) {
        throw new RuntimeException('HTTP import audit failed at ' . $stage . '.');
    }
}

/** Recursively copy one fixed repository directory into the disposable runtime.
 * @param string $source Existing repository directory.
 * @param string $destination Directory inside the unique audit stage.
 * @return void No value is returned.
 */
function auditCopyTree(string $source, string $destination): void
{
    if (!mkdir($destination, 0700, true)) {
        throw new RuntimeException('Could not prepare isolated runtime.');
    }
    $entries = scandir($source);
    if (!is_array($entries)) {
        throw new RuntimeException('Could not read runtime source.');
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $from = $source . DIRECTORY_SEPARATOR . $entry;
        $to = $destination . DIRECTORY_SEPARATOR . $entry;
        if (is_link($from)) {
            continue;
        }
        if (is_dir($from)) {
            auditCopyTree($from, $to);
        } elseif (is_file($from) && !copy($from, $to)) {
            throw new RuntimeException('Could not copy isolated runtime source.');
        }
    }
}

/** Remove only descendants of this invocation's random temporary directory.
 * @param string $path Existing file or directory under the audit stage.
 * @param string $stage Canonical unique audit stage root.
 * @return void No value is returned.
 */
function auditRemoveTree(string $path, string $stage): void
{
    $root = realpath($stage);
    $target = realpath($path);
    if ($root === false || $target === false
        || ($target !== $root && !str_starts_with(
            $target,
            $root . DIRECTORY_SEPARATOR
        ))) {
        return;
    }
    if (is_dir($target) && !is_link($target)) {
        $entries = scandir($target);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    auditRemoveTree($target . DIRECTORY_SEPARATOR . $entry, $stage);
                }
            }
        }
        @rmdir($target);
        return;
    }
    if (is_file($target) || is_link($target)) {
        unlink($target);
    }
}

/** Remove one fixture file, retrying briefly while Windows releases cURL handles.
 * @param string $path File created by this audit under its unique stage.
 * @param string $stage Unique audit directory that owns the file.
 * @return void No value is returned.
 */
function auditRemoveFixtureFile(string $path, string $stage): void
{
    $root = realpath($stage);
    $target = realpath($path);
    if ($root === false || $target === false
        || !str_starts_with($target, $root . DIRECTORY_SEPARATOR)) {
        return;
    }
    for ($attempt = 0; $attempt < 10 && is_file($target); ++$attempt) {
        if (@unlink($target)) {
            return;
        }
        usleep(50_000);
    }
    if (is_file($target)) {
        throw new RuntimeException('Could not remove an isolated HTTP audit fixture.');
    }
}

/** Send one request through a reusable cookie-enabled cURL session.
 * @param CurlHandle $handle Authenticated or anonymous HTTP session.
 * @param string $url Absolute loopback URL.
 * @param array<string,mixed>|string|null $post Form fields, raw body, or null for GET.
 * @param list<string> $headers Optional HTTP request headers.
 * @return array{status:int,body:string,location:string} Response metadata.
 */
function auditHttp(
    CurlHandle $handle,
    string $url,
    array|string|null $post = null,
    array $headers = []
): array
{
    $sessionKey = spl_object_id($handle);
    $cookies = $GLOBALS['dabingHttpAuditCookies'][$sessionKey] ?? [];
    $options = [
        CURLOPT_URL => $url,
        CURLOPT_POST => $post !== null,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADER => false,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 90,
        CURLOPT_HTTPHEADER => array_merge(['Expect:'], $headers),
        CURLOPT_COOKIE => implode('; ', $cookies),
        CURLOPT_HEADERFUNCTION => static function (
            CurlHandle $curl,
            string $header
        ) use ($sessionKey): int {
            if (stripos($header, 'Set-Cookie:') === 0) {
                $cookie = trim(explode(';', substr($header, 11), 2)[0]);
                $separator = strpos($cookie, '=');
                if ($separator !== false) {
                    $name = substr($cookie, 0, $separator);
                    $GLOBALS['dabingHttpAuditCookies'][$sessionKey][$name] = $cookie;
                }
            }
            return strlen($header);
        },
    ];
    if ($post === null) {
        $options[CURLOPT_HTTPGET] = true;
    } else {
        $options[CURLOPT_POSTFIELDS] = $post;
    }
    curl_setopt_array($handle, $options);
    $body = curl_exec($handle);
    if (!is_string($body)) {
        throw new RuntimeException('Loopback HTTP request failed.');
    }
    $response = [
        'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
        'body' => $body,
        'location' => (string) curl_getinfo($handle, CURLINFO_REDIRECT_URL),
    ];
    // Reset drops retained CURLFile handles; the loopback session cookie is kept above.
    curl_reset($handle);
    return $response;
}

/** Upload one tiny synthetic valid MPEG frame through the real take endpoint.
 * @param CurlHandle $handle Authenticated browser session.
 * @param string $baseUrl Isolated loopback application URL.
 * @param string $stage Unique test directory for the temporary media payload.
 * @param int $projectId Target project ID.
 * @param int $lineId Target line belonging to that project.
 * @param string $csrf Current session CSRF token.
 * @param string $frameMarker Distinguishing byte repeated after the MP3 header.
 * @return array{recording_id:int,attempt_no:int,file_name:string} Stored take response.
 */
function auditUploadTake(
    CurlHandle $handle,
    string $baseUrl,
    string $stage,
    int $projectId,
    int $lineId,
    string $csrf,
    string $frameMarker
): array {
    $path = tempnam($stage, 'mp3-');
    if (!is_string($path)) {
        throw new RuntimeException('Could not create synthetic MP3 fixture.');
    }
    $frame = "\xFF\xFB\x90\x64" . str_repeat($frameMarker, 413);
    file_put_contents($path, $frame);
    try {
        $response = auditHttp(
            $handle,
            $baseUrl . '?route=upload&id=' . $projectId,
            [
                'csrf' => $csrf,
                'line_id' => (string) $lineId,
                'take_token' => bin2hex(random_bytes(16)),
                'audio' => new CURLFile($path, 'audio/mpeg', 'synthetic.mp3'),
            ],
            ['Accept: application/json']
        );
    } finally {
        auditRemoveFixtureFile($path, $stage);
    }
    $result = json_decode($response['body'], true);
    if ($response['status'] !== 200 || !is_array($result)
        || ($result['ok'] ?? false) !== true) {
        throw new RuntimeException('Synthetic audio upload failed at HTTP endpoint.');
    }
    return [
        'recording_id' => (int) $result['recording_id'],
        'attempt_no' => (int) $result['attempt_no'],
        'file_name' => (string) $result['file_name'],
    ];
}

/** Return a valid four-module chain with reverb enabled for media export tests.
 * @return list<array{type:string,enabled:bool,settings:array<string,mixed>}> Chain.
 */
function auditProfileChain(): array
{
    $bands = [];
    foreach ([80, 200, 500, 1250, 3150, 8000] as $frequency) {
        $bands[] = [
            'frequency' => $frequency,
            'gain' => 0,
            'q' => 1,
            'cutoff' => false,
        ];
    }
    return [
        ['type' => 'eq', 'enabled' => false, 'settings' => ['bands' => $bands]],
        ['type' => 'compressor', 'enabled' => false, 'settings' => [
            'threshold' => -18, 'ratio' => 3, 'gain' => 0,
        ]],
        ['type' => 'normalize', 'enabled' => false, 'settings' => ['target' => -3]],
        ['type' => 'reverb', 'enabled' => true, 'settings' => [
            'mix' => 10, 'decay' => 1,
        ]],
    ];
}

/** Create one named shared profile through the administrator HTTP route.
 * @param CurlHandle $handle Administrator browser session.
 * @param string $baseUrl Isolated loopback application URL.
 * @param string $name Unique profile name.
 * @param string $csrf Current session token.
 * @return int Newly created profile ID.
 */
function auditCreateProfile(
    CurlHandle $handle,
    string $baseUrl,
    string $name,
    string $csrf
): int {
    $response = auditHttp($handle, $baseUrl . '?route=audio-profiles', [
        'csrf' => $csrf,
        'name' => $name,
        'chain' => json_encode(auditProfileChain(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    ]);
    if ($response['status'] !== 303) {
        throw new RuntimeException('Audio profile creation failed at HTTP endpoint.');
    }
    parse_str((string) parse_url($response['location'], PHP_URL_QUERY), $query);
    $id = filter_var($query['id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);
    if ($id === false || $id === null) {
        throw new RuntimeException('Audio profile creation returned no identifier.');
    }
    return (int) $id;
}

/** Assign one audio profile at a project scope through its JSON HTTP endpoint.
 * @param CurlHandle $handle Administrator browser session.
 * @param string $baseUrl Isolated loopback application URL.
 * @param int $projectId Target book.
 * @param string $csrf Current session token.
 * @param array<string,string|int> $fields Scope-specific form fields.
 * @return int HTTP status returned by the endpoint.
 */
function auditAssignProfile(
    CurlHandle $handle,
    string $baseUrl,
    int $projectId,
    string $csrf,
    array $fields
): int {
    $response = auditHttp(
        $handle,
        $baseUrl . '?route=assign-audio-profile&id=' . $projectId,
        ['csrf' => $csrf] + $fields,
        ['Accept: application/json']
    );
    return $response['status'];
}

/** Extract one CSRF token from an authenticated same-origin HTML page.
 * @param string $html HTML response body.
 * @return string CSRF token found in a named hidden field.
 */
function auditCsrf(string $html): string
{
    if (preg_match('/name="csrf"\s+value="([a-f0-9]{64})"/i', $html, $match) !== 1) {
        throw new RuntimeException('HTTP import audit could not read a CSRF token.');
    }
    return $match[1];
}

/** Run the opt-in browser regression against the isolated authenticated project.
 * @param string $baseUrl Public loopback URL ending in index.php.
 * @param int $projectId Isolated project opened by the HTTP audit.
 * @param string $email Generated administrator fixture address.
 * @param string $password Generated administrator fixture password.
 * @return void No value is returned.
 */
function auditInviteBrowser(
    string $baseUrl,
    int $projectId,
    string $email,
    string $password
): void
{
    if (getenv('DABING_INVITE_BROWSER_AUDIT') !== '1') {
        return;
    }
    $modulePath = getenv('DABING_PLAYWRIGHT_MODULE');
    auditAssert(
        is_string($modulePath) && $modulePath !== '',
        'invite-browser-playwright-module'
    );
    $modulePath = (string) $modulePath;
    auditAssert(is_dir($modulePath), 'invite-browser-playwright-module');
    $script = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . 'scripts' . DIRECTORY_SEPARATOR . 'audit-invite-browser.js';
    auditAssert(is_file($script), 'invite-browser-script');

    $environment = array_replace(getenv(), [
        'DABING_PLAYWRIGHT_MODULE' => $modulePath,
        'DABING_INVITE_BROWSER_EMAIL' => $email,
        'DABING_INVITE_BROWSER_PASSWORD' => $password,
    ]);
    $command = [
        'node', $script, $baseUrl, (string) $projectId,
    ];
    $GLOBALS['dabingHttpAuditStage'] = 'invite-browser';
    $process = proc_open(
        $command,
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ],
        $pipes,
        dirname(__DIR__),
        $environment
    );
    auditAssert(is_resource($process), 'invite-browser-start');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);
    if (is_string($output) && $output !== '') {
        fwrite(STDOUT, $output);
    }
    auditAssert($status === 0, 'invite-browser-result');
    fwrite(
        STDOUT,
        "PASS invitation browser regression: Odeslat used the expected fetch "
            . "POST URL; request was intercepted before mail delivery.\n"
    );
}

/** Build a deterministic synthetic V2 import with cross-chapter numbering.
 * @param int $count Number of script lines, from 1 through 9999.
 * @param string $title Unique fixture project title.
 * @param string $marker Character marker used by rollback fault injection.
 * @return string Valid UTF-8 JSON with CRLF line endings.
 */
function auditPayload(
    int $count,
    string $title,
    string $marker = '',
    bool $splitChapters = true
): string
{
    $lines = [];
    $roles = ['Vypravěč', 'Dark', 'Lebeda', 'Jechop', 'Blovis', 'Tuthana', 'Ranhojič', 'Tesař'];
    for ($number = 1; $number <= $count; ++$number) {
        $lines[] = [
            'number' => $number,
            'character' => $marker !== '' && $number === 1
                ? $marker : $roles[($number - 1) % count($roles)],
            'text' => $number === 25
                ? 'Český text 😀 ' . str_repeat('dlouhá replika ', 75)
                : 'Replika ' . $number . ' – ' . $roles[($number - 1) % count($roles)],
        ];
    }
    if ($splitChapters) {
        $chapters = [];
        $first = array_splice($lines, 0, max(1, (int) ceil($count / 2)));
        $chapters[] = ['title' => 'První část', 'lines' => $first];
        if ($lines !== []) {
            $chapters[] = ['title' => 'Druhá část', 'lines' => $lines];
        }
    } else {
        $chapters = [['title' => 'Celá kapitola', 'lines' => $lines]];
    }
    $json = json_encode([
        'version' => 2,
        'title' => $title,
        'chapters' => $chapters,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    return str_replace("\n", "\r\n", $json);
}

$host = getenv('DABING_DB_HOST');
if (!is_string($host) || $host === '') {
    if (getenv('DABING_INVITE_BROWSER_AUDIT') === '1') {
        fwrite(STDERR, "FAIL invitation browser regression requires DABING_DB_HOST.\n");
        exit(1);
    }
    fwrite(STDOUT, "SKIP HTTP/MariaDB import integration: DABING_DB_HOST is unset.\n");
    exit(0);
}
foreach (['DABING_DB_NAME', 'DABING_DB_USER', 'DABING_DB_PASSWORD'] as $required) {
    if (!is_string(getenv($required)) || getenv($required) === '') {
        fwrite(STDERR, 'FAIL: HTTP/MariaDB integration requires ' . $required . ".\n");
        exit(1);
    }
}
if (!extension_loaded('curl') || !extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: HTTP/MariaDB integration requires cURL and pdo_mysql.\n");
    exit(1);
}

$repo = dirname(__DIR__);
$portText = getenv('DABING_DB_PORT') ?: '3306';
$databaseName = (string) getenv('DABING_DB_NAME');
$databaseUser = (string) getenv('DABING_DB_USER');
$databasePassword = (string) getenv('DABING_DB_PASSWORD');
$database = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int) $portText, $databaseName),
    $databaseUser,
    $databasePassword,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$database->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$hasUsersTable = (int) $database->query(
    "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='dabing_users'"
)->fetchColumn() > 0;
$freshInstall = !$hasUsersTable;
$suffix = bin2hex(random_bytes(6));
$titlePrefix = 'HTTP audit ' . $suffix . ' ';
$emailAdmin = 'http-audit-admin-' . $suffix . '@example.test';
$emailVoice = 'http-audit-voice-' . $suffix . '@example.test';
$password = 'audit-password-' . bin2hex(random_bytes(8));
$stage = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . 'dabing-http-' . $suffix;
$adminId = null;
$voiceId = null;
$projectIds = [];
$profileIds = [];
$recordingIds = [];
$triggerName = 'dabing_http_fail_' . $suffix;
$triggerCreated = false;
$server = null;
$adminHttp = null;
$voiceHttp = null;
$anonymousHttp = null;
$serverLog = null;
$exitStatus = 0;
$GLOBALS['dabingHttpAuditStage'] = 'prepare-runtime';
$GLOBALS['dabingHttpAuditCookies'] = [];

try {
    if (!mkdir($stage, 0700)) {
        throw new RuntimeException('Could not create isolated HTTP audit directory.');
    }
    foreach (['app', 'database', 'public'] as $directory) {
        auditCopyTree($repo . DIRECTORY_SEPARATOR . $directory, $stage . DIRECTORY_SEPARATOR . $directory);
    }
    foreach (['index.php', 'version.json'] as $file) {
        if (!copy($repo . DIRECTORY_SEPARATOR . $file, $stage . DIRECTORY_SEPARATOR . $file)) {
            throw new RuntimeException('Could not prepare isolated HTTP entry point.');
        }
    }
    $storage = $stage . DIRECTORY_SEPARATOR . 'storage';
    mkdir($storage, 0700);
    $config = ['runtime' => [
        'host' => $host,
        'port' => (int) $portText,
        'name' => $databaseName,
        'user' => $databaseUser,
        'password' => $databasePassword,
    ]];
    if (!$freshInstall) {
        file_put_contents(
            $storage . DIRECTORY_SEPARATOR . 'config.php',
            "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config, true) . ";\n",
            LOCK_EX
        );
        chmod($storage . DIRECTORY_SEPARATOR . 'config.php', 0600);
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
    if (!is_resource($socket)) {
        throw new RuntimeException('Could not allocate isolated loopback port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $baseUrl = 'http://127.0.0.1:' . $port . '/index.php';
    $serverLog = $stage . DIRECTORY_SEPARATOR . 'server.log';
    $log = fopen($serverLog, 'ab');
    $command = [
        PHP_BINARY, '-d', 'session.save_path=' . $storage,
        '-d', 'post_max_size=32M', '-d', 'upload_max_filesize=24M',
        '-S', '127.0.0.1:' . $port, '-t', $stage,
    ];
    $server = proc_open($command, [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes, $stage);
    fclose($pipes[0]);
    fclose($log);
    if (!is_resource($server)) {
        throw new RuntimeException('Could not start isolated PHP HTTP server.');
    }
    $ready = false;
    for ($attempt = 0; $attempt < 50; ++$attempt) {
        $probe = @file_get_contents($baseUrl . '?route=' . ($freshInstall ? 'install' : 'login'));
        if (is_string($probe)) {
            $ready = true;
            break;
        }
        usleep(100_000);
    }
    auditAssert($ready, 'server-ready');

    if ($freshInstall) {
        $installHttp = curl_init();
        $GLOBALS['dabingHttpAuditStage'] = 'fresh-install-form';
        $installPage = auditHttp($installHttp, $baseUrl . '?route=install');
        if ($installPage['status'] !== 200) {
            $errorSummary = preg_match('/<h1>(.*?)<\/h1>/s', $installPage['body'], $errorMatch) === 1
                ? substr(trim(strip_tags($errorMatch[1])), 0, 100)
                : 'unclassified response';
            throw new RuntimeException(
                'Fresh install form returned HTTP ' . $installPage['status']
                    . ' (' . $errorSummary . ').'
            );
        }
        $installResponse = auditHttp($installHttp, $baseUrl . '?route=install', [
            'csrf' => auditCsrf($installPage['body']),
            'db_host' => $host,
            'db_port' => $portText,
            'db_name' => $databaseName,
            'db_user' => $databaseUser,
            'db_password' => $databasePassword,
            'name' => 'HTTP audit admin',
            'email' => $emailAdmin,
            'password' => $password,
        ]);
        auditAssert($installResponse['status'] === 303, 'fresh-install-submit');
        chmod($storage . DIRECTORY_SEPARATOR . 'config.php', 0600);
        $findAdmin = $database->prepare('SELECT id FROM dabing_users WHERE email=?');
        $findAdmin->execute([$emailAdmin]);
        $adminId = (int) $findAdmin->fetchColumn();
    } else {
        $createUser = $database->prepare(
            'INSERT INTO dabing_users (name,email,password_hash,is_admin,is_active) VALUES (?,?,?,?,1)'
        );
        $createUser->execute(['HTTP audit admin', $emailAdmin, password_hash($password, PASSWORD_DEFAULT), 1]);
        $adminId = (int) $database->lastInsertId();
    }
    auditAssert(is_int($adminId) && $adminId > 0, 'seed-admin');
    $createUser = $database->prepare(
        'INSERT INTO dabing_users (name,email,password_hash,is_admin,is_active) VALUES (?,?,?,?,1)'
    );
    $createUser->execute(['HTTP audit collaborator', $emailVoice, password_hash($password, PASSWORD_DEFAULT), 0]);
    $voiceId = (int) $database->lastInsertId();

    $login = static function (string $email) use ($baseUrl, $password): CurlHandle {
        $handle = curl_init();
        if (!$handle instanceof CurlHandle) {
            throw new RuntimeException('Could not initialize cURL session.');
        }
        $page = auditHttp($handle, $baseUrl . '?route=login');
        auditAssert($page['status'] === 200, 'login-form');
        $post = auditHttp($handle, $baseUrl . '?route=login', [
            'csrf' => auditCsrf($page['body']),
            'email' => $email,
            'password' => $password,
        ]);
        auditAssert($post['status'] === 303, 'login-submit');
        return $handle;
    };
    $adminHttp = $login($emailAdmin);
    $voiceHttp = $login($emailVoice);
    $anonymousHttp = curl_init();

    $file = tempnam($stage, 'upload-');
    if (!is_string($file)) {
        throw new RuntimeException('Could not create upload fixture.');
    }
    $fileTitle = $titlePrefix . 'upload';
    $fixture = auditPayload(193, $fileTitle);
    file_put_contents($file, $fixture);
    $adminPage = auditHttp($adminHttp, $baseUrl . '?route=projects');
    auditAssert($adminPage['status'] === 200, 'admin-project-list');
    $csrf = auditCsrf($adminPage['body']);
    // Omit the closing delimiter to exercise PHP's real UPLOAD_ERR_PARTIAL.
    $boundary = 'DabingAuditPartial' . $suffix;
    $partialBody = "--$boundary\r\nContent-Disposition: form-data; name=\"csrf\"\r\n\r\n"
        . "$csrf\r\n--$boundary\r\nContent-Disposition: form-data; "
        . "name=\"script_file\"; filename=\"partial.json\"\r\n"
        . "Content-Type: application/json\r\n\r\n{}";
    $partiallyUploaded = auditHttp(
        $adminHttp,
        $baseUrl . '?route=projects',
        $partialBody,
        ['Content-Type: multipart/form-data; boundary=' . $boundary]
    );
    auditAssert(
        $partiallyUploaded['status'] === 422
            && str_contains($partiallyUploaded['body'], 'data-diagnostic="import.upload.partial"'),
        'partial-upload-diagnostic'
    );
    $upload = new CURLFile($file, 'application/json', 'Příběh 193 replik.json');
    $created = auditHttp($adminHttp, $baseUrl . '?route=projects', [
        'csrf' => $csrf,
        'script' => auditPayload(1, $titlePrefix . 'paste must lose'),
        'script_file' => $upload,
    ]);
    auditAssert($created['status'] === 303, 'multipart-import');
    parse_str((string) parse_url($created['location'], PHP_URL_QUERY), $redirectQuery);
    $projectId = (int) ($redirectQuery['id'] ?? 0);
    auditAssert($projectId > 0 && ($redirectQuery['route'] ?? '') === 'project', 'upload-redirect');
    $projectIds[] = $projectId;
    $runtimeConfigPath = $storage . DIRECTORY_SEPARATOR . 'config.php';
    $originalRuntimeConfig = file_get_contents($runtimeConfigPath);
    auditAssert(is_string($originalRuntimeConfig), 'postcommit-read-runtime-config');
    $unavailableConfig = $config;
    $unavailableConfig['runtime']['password'] = 'invalid-postcommit-' . bin2hex(random_bytes(12));
    $openedDuringFailure = null;
    try {
        $written = file_put_contents(
            $runtimeConfigPath,
            "<?php\ndeclare(strict_types=1);\nreturn "
                . var_export($unavailableConfig, true) . ";\n",
            LOCK_EX
        );
        auditAssert(is_int($written) && chmod($runtimeConfigPath, 0600), 'postcommit-break-runtime-config');
        $openedDuringFailure = auditHttp(
            $adminHttp,
            $baseUrl . '?route=project&id=' . $projectId
        );
    } finally {
        $restored = file_put_contents(
            $runtimeConfigPath,
            $originalRuntimeConfig,
            LOCK_EX
        );
        if (!is_int($restored) || !chmod($runtimeConfigPath, 0600)
            || file_get_contents($runtimeConfigPath) !== $originalRuntimeConfig) {
            throw new RuntimeException('Could not restore isolated HTTP runtime configuration.');
        }
    }
    auditAssert(is_array($openedDuringFailure), 'postcommit-failure-response-present');
    auditAssert($openedDuringFailure['status'] === 503, 'postcommit-open-failure-status');
    auditAssert(
        str_contains(
            $openedDuringFailure['body'],
            'Kniha byla uložena, ale její otevření se nepodařilo.'
        ),
        'postcommit-open-failure-message'
    );
    $doctypeCount = preg_match_all('/<!doctype\s+html\b/i', $openedDuringFailure['body']);
    auditAssert($doctypeCount === 1, 'postcommit-doctype-count-' . (string) $doctypeCount);
    auditAssert(
        preg_match_all('/<main\b/i', $openedDuringFailure['body']) === 1,
        'postcommit-error-renders-one-main'
    );
    auditAssert(
        !str_contains($openedDuringFailure['body'], $databasePassword)
            && !str_contains($openedDuringFailure['body'], $databaseName)
            && !str_contains($openedDuringFailure['body'], 'SQLSTATE')
            && !str_contains($openedDuringFailure['body'], 'Access denied'),
        'postcommit-error-hides-database-details'
    );
    $persistedProject = $database->prepare(
        'SELECT COUNT(*) FROM dabing_projects WHERE id=? AND title=?'
    );
    $persistedProject->execute([$projectId, $fileTitle]);
    auditAssert((int) $persistedProject->fetchColumn() === 1, 'postcommit-project-remains-persisted');
    $projectPage = auditHttp($adminHttp, $baseUrl . '?route=project&id=' . $projectId);
    auditAssert($projectPage['status'] === 200, 'postcommit-project-opens-after-config-restore');
    auditInviteBrowser($baseUrl, $projectId, $emailAdmin, $password);
    $dbCount = $database->prepare(
        'SELECT COUNT(*) FROM dabing_project_chapters c JOIN dabing_script_lines l ON l.chapter_id=c.id WHERE c.project_id=?'
    );
    $dbCount->execute([$projectId]);
    auditAssert((int) $dbCount->fetchColumn() === 193, 'upload-line-count');
    $longLineQuery = $database->prepare(
        'SELECT l.text FROM dabing_project_chapters c '
        . 'JOIN dabing_script_lines l ON l.chapter_id=c.id '
        . 'WHERE c.project_id=? AND c.position=1 AND l.position=25'
    );
    $longLineQuery->execute([$projectId]);
    auditAssert(
        $longLineQuery->fetchColumn() === 'Český text 😀 ' . str_repeat('dlouhá replika ', 75),
        'database-exact-unicode-long-line'
    );
    $roleCount = $database->prepare(
        'SELECT COUNT(DISTINCT l.character_name) FROM dabing_project_chapters c '
        . 'JOIN dabing_script_lines l ON l.chapter_id=c.id WHERE c.project_id=?'
    );
    $roleCount->execute([$projectId]);
    auditAssert((int) $roleCount->fetchColumn() === 8, 'database-eight-roles');
    auditAssert(str_contains($projectPage['body'], 'Český text 😀'), 'unicode-long-line');
    auditAssert(str_contains($projectPage['body'], 'Replika 193'), 'last-line-present');

    $second = auditHttp($adminHttp, $baseUrl . '?route=projects', [
        'csrf' => auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']),
        'script' => auditPayload(2, $fileTitle),
    ]);
    auditAssert($second['status'] === 303, 'paste-import');
    parse_str((string) parse_url($second['location'], PHP_URL_QUERY), $secondQuery);
    $secondId = (int) ($secondQuery['id'] ?? 0);
    auditAssert($secondId > 0 && $secondId !== $projectId, 'duplicate-project-identities');
    $projectIds[] = $secondId;
    $dbCount->execute([$secondId]);
    auditAssert((int) $dbCount->fetchColumn() === 2, 'pasted-line-count');

    foreach ([199, 200, 201, 9999] as $count) {
        $response = auditHttp($adminHttp, $baseUrl . '?route=projects', [
            'csrf' => auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']),
            'script' => auditPayload(
                $count,
                $titlePrefix . 'boundary ' . $count,
                '',
                false
            ),
        ]);
        auditAssert($response['status'] === 303, 'batch-' . $count);
        parse_str((string) parse_url($response['location'], PHP_URL_QUERY), $query);
        $id = (int) ($query['id'] ?? 0);
        auditAssert($id > 0, 'batch-redirect-' . $count);
        $projectIds[] = $id;
        $dbCount->execute([$id]);
        auditAssert((int) $dbCount->fetchColumn() === $count, 'batch-database-' . $count);
    }

    $tooLarge = tempnam($stage, 'oversize-');
    if (!is_string($tooLarge)) {
        throw new RuntimeException('Could not create bounded size fixture.');
    }
    file_put_contents($tooLarge, str_repeat(' ', 20_000_001));
    $sizePage = auditHttp($adminHttp, $baseUrl . '?route=projects');
    $tooLargeUpload = auditHttp($adminHttp, $baseUrl . '?route=projects', [
        'csrf' => auditCsrf($sizePage['body']),
        'script_file' => new CURLFile($tooLarge, 'application/json', 'oversized.json'),
    ]);
    auditAssert($tooLargeUpload['status'] === 413, 'oversized-file-413');
    auditRemoveFixtureFile($tooLarge, $stage);

    $voicePage = auditHttp($voiceHttp, $baseUrl . '?route=projects');
    auditAssert($voicePage['status'] === 200, 'collaborator-list');
    auditAssert(!str_contains($voicePage['body'], 'data-project-import'), 'collaborator-no-import-ui');
    $assignVoice = $database->prepare(
        'INSERT INTO dabing_voice_assignments (project_id,character_name,user_id) VALUES (?,?,?)'
    );
    $assignVoice->execute([$projectId, 'Dark', $voiceId]);
    $assignedBook = auditHttp($voiceHttp, $baseUrl . '?route=project&id=' . $projectId);
    auditAssert($assignedBook['status'] === 200, 'assigned-project-readable');
    $unassignedBook = auditHttp($voiceHttp, $baseUrl . '?route=project&id=' . $secondId);
    auditAssert($unassignedBook['status'] === 404, 'unassigned-project-hidden');
    $deniedDelete = auditHttp($voiceHttp, $baseUrl . '?route=delete-project', [
        'csrf' => auditCsrf($voicePage['body']),
        'project_id' => (string) $projectId,
    ]);
    auditAssert($deniedDelete['status'] === 403, 'collaborator-delete-forbidden');
    $deniedImport = auditHttp($voiceHttp, $baseUrl . '?route=projects', [
        'csrf' => auditCsrf($voicePage['body']),
        'script' => auditPayload(1, $titlePrefix . 'denied'),
    ]);
    auditAssert($deniedImport['status'] === 403, 'collaborator-import-forbidden');
    $unauthorized = auditHttp($anonymousHttp, $baseUrl . '?route=projects', [
        'script' => auditPayload(1, $titlePrefix . 'anonymous'),
    ]);
    auditAssert($unauthorized['status'] === 401, 'anonymous-import-unauthorized');
    $missingCsrf = auditHttp($adminHttp, $baseUrl . '?route=projects', [
        'script' => auditPayload(1, $titlePrefix . 'csrf'),
    ]);
    auditAssert($missingCsrf['status'] === 403, 'csrf-forbidden');

    $triggerMarker = 'Rollback' . $suffix;
    try {
        $database->exec(
            'CREATE TRIGGER `' . $triggerName . '` BEFORE INSERT ON dabing_script_lines '
            . 'FOR EACH ROW BEGIN IF NEW.character_name = ' . $database->quote($triggerMarker)
            . ' THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'audit rollback\'; END IF; END'
        );
        $triggerCreated = true;
    } catch (PDOException) {
        fwrite(STDOUT, "SKIP HTTP rollback injection: database account cannot create the isolated trigger.\n");
    }
    if ($triggerCreated) {
        $rollbackTitle = $titlePrefix . 'rollback';
        $response = auditHttp($adminHttp, $baseUrl . '?route=projects', [
            'csrf' => auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']),
            'script' => auditPayload(2, $rollbackTitle, $triggerMarker),
        ]);
        auditAssert($response['status'] === 503, 'rollback-response');
        $findTitle = $database->prepare('SELECT COUNT(*) FROM dabing_projects WHERE title=?');
        $findTitle->execute([$rollbackTitle]);
        auditAssert((int) $findTitle->fetchColumn() === 0, 'rollback-no-project');
    }

    $deletePage = auditHttp($adminHttp, $baseUrl . '?route=projects');
    $deleteToken = auditCsrf($deletePage['body']);
    $softDelete = auditHttp($adminHttp, $baseUrl . '?route=delete-project', [
        'csrf' => $deleteToken,
        'project_id' => (string) $projectId,
    ]);
    auditAssert($softDelete['status'] === 303, 'admin-soft-delete');
    $deleted = $database->prepare('SELECT deleted_at FROM dabing_projects WHERE id=?');
    $deleted->execute([$projectId]);
    auditAssert($deleted->fetchColumn() !== null, 'soft-delete-marker');
    $dbCount->execute([$projectId]);
    auditAssert((int) $dbCount->fetchColumn() === 193, 'soft-delete-retains-lines');
    $hidden = auditHttp($adminHttp, $baseUrl . '?route=project&id=' . $projectId);
    auditAssert($hidden['status'] === 404, 'deleted-project-direct-get');
    $listAfterDelete = auditHttp($adminHttp, $baseUrl . '?route=projects');
    $deletedLink = preg_match(
        '/route=project(?:&amp;|&)id=' . preg_quote((string) $projectId, '/') . '["\']/',
        $listAfterDelete['body']
    );
    auditAssert($deletedLink === 0, 'deleted-project-not-listed');

    $sameTitle = $titlePrefix . 'same-name isolation';
    $sameNameIds = [];
    foreach (['book-a', 'book-b'] as $label) {
        $page = auditHttp($adminHttp, $baseUrl . '?route=projects');
        $response = auditHttp($adminHttp, $baseUrl . '?route=projects', [
            'csrf' => auditCsrf($page['body']),
            'script' => auditPayload(2, $sameTitle),
        ]);
        auditAssert($response['status'] === 303, 'same-name-import-' . $label);
        parse_str((string) parse_url($response['location'], PHP_URL_QUERY), $query);
        $id = (int) ($query['id'] ?? 0);
        auditAssert($id > 0, 'same-name-id-' . $label);
        $sameNameIds[$label] = $id;
        $projectIds[] = $id;
    }
    $sameA = $sameNameIds['book-a'];
    $sameB = $sameNameIds['book-b'];
    auditAssert($sameA !== $sameB, 'same-name-project-ids-isolated');
    $findLines = $database->prepare(
        'SELECT l.id FROM dabing_project_chapters c '
        . 'JOIN dabing_script_lines l ON l.chapter_id=c.id '
        . 'WHERE c.project_id=? ORDER BY c.position,l.position'
    );
    $findLines->execute([$sameA]);
    $sameALines = array_map('intval', $findLines->fetchAll(PDO::FETCH_COLUMN));
    $findLines->execute([$sameB]);
    $sameBLines = array_map('intval', $findLines->fetchAll(PDO::FETCH_COLUMN));
    auditAssert(count($sameALines) === 2 && count($sameBLines) === 2, 'same-name-lines-isolated');

    $profileCsrf = auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=audio-profiles')['body']);
    $voiceProfile = auditCreateProfile($adminHttp, $baseUrl, $titlePrefix . 'voice profile', $profileCsrf);
    $profileIds[] = $voiceProfile;
    $lineProfile = auditCreateProfile($adminHttp, $baseUrl, $titlePrefix . 'line profile', $profileCsrf);
    $profileIds[] = $lineProfile;
    $takeProfile = auditCreateProfile($adminHttp, $baseUrl, $titlePrefix . 'take profile', $profileCsrf);
    $profileIds[] = $takeProfile;
    $profileCsrf = auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']);
    $assignedRole = auditHttp(
        $adminHttp,
        $baseUrl . '?route=assign-voice&id=' . $sameA,
        [
            'csrf' => $profileCsrf,
            'character' => 'Dark',
            'user_id' => (string) $voiceId,
            'assigned' => '1',
        ],
        ['Accept: application/json']
    );
    auditAssert($assignedRole['status'] === 200, 'assign-role-through-http');

    $csrfVoice = auditCsrf(auditHttp($voiceHttp, $baseUrl . '?route=projects')['body']);
    $csrfAdmin = auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']);
    $deniedFile = tempnam($stage, 'denied-mp3-');
    file_put_contents($deniedFile, "\xFF\xFB\x90\x64" . str_repeat("\x01", 413));
    $deniedNarrator = auditHttp(
        $voiceHttp,
        $baseUrl . '?route=upload&id=' . $sameA,
        [
            'csrf' => $csrfVoice,
            'line_id' => (string) $sameALines[0],
            'take_token' => bin2hex(random_bytes(16)),
            'audio' => new CURLFile($deniedFile, 'audio/mpeg', 'denied.mp3'),
        ],
        ['Accept: application/json']
    );
    auditRemoveFixtureFile($deniedFile, $stage);
    auditAssert($deniedNarrator['status'] === 422, 'assigned-member-denied-other-role');
    $deniedOtherBookFile = tempnam($stage, 'denied-book-mp3-');
    file_put_contents($deniedOtherBookFile, "\xFF\xFB\x90\x64" . str_repeat("\x01", 413));
    $deniedOtherBook = auditHttp(
        $voiceHttp,
        $baseUrl . '?route=upload&id=' . $sameB,
        [
            'csrf' => $csrfVoice,
            'line_id' => (string) $sameBLines[1],
            'take_token' => bin2hex(random_bytes(16)),
            'audio' => new CURLFile($deniedOtherBookFile, 'audio/mpeg', 'denied-book.mp3'),
        ],
        ['Accept: application/json']
    );
    auditRemoveFixtureFile($deniedOtherBookFile, $stage);
    auditAssert($deniedOtherBook['status'] === 422, 'same-role-unassigned-book-record-denied');
    $takeNarrA = auditUploadTake(
        $adminHttp, $baseUrl, $stage, $sameA, $sameALines[0], $csrfAdmin, "\x01"
    );
    $takeVoiceA = auditUploadTake(
        $voiceHttp, $baseUrl, $stage, $sameA, $sameALines[1], $csrfVoice, "\x02"
    );
    $takeAdminDarkA = auditUploadTake(
        $adminHttp, $baseUrl, $stage, $sameA, $sameALines[1], $csrfAdmin, "\x03"
    );
    $takeNarrB = auditUploadTake(
        $adminHttp, $baseUrl, $stage, $sameB, $sameBLines[0], $csrfAdmin, "\x04"
    );
    $recordingIds = [
        $takeNarrA['recording_id'], $takeVoiceA['recording_id'],
        $takeAdminDarkA['recording_id'], $takeNarrB['recording_id'],
    ];
    auditAssert(
        count(array_unique($recordingIds)) === 4,
        'recording-identities-isolated'
    );
    auditAssert(
        $takeNarrA['file_name'] === $takeNarrB['file_name']
            && str_ends_with($takeNarrA['file_name'], '_0001_001.mp3'),
        'same-filename-pattern-across-books'
    );

    $selectResponse = auditHttp(
        $adminHttp,
        $baseUrl . '?route=select-take&id=' . $sameA,
        [
            'csrf' => $csrfAdmin,
            'line_id' => (string) $sameALines[1],
            'recording_id' => (string) $takeAdminDarkA['recording_id'],
        ],
        ['Accept: application/json']
    );
    auditAssert($selectResponse['status'] === 200, 'select-take-http');
    $selected = $database->prepare(
        'SELECT selected_recording_id FROM dabing_script_lines WHERE id=?'
    );
    $selected->execute([$sameALines[1]]);
    auditAssert((int) $selected->fetchColumn() === $takeAdminDarkA['recording_id'], 'take-selection-project-a');
    $selected->execute([$sameBLines[0]]);
    auditAssert((int) $selected->fetchColumn() === $takeNarrB['recording_id'], 'take-selection-project-b');

    $profileAssignments = [
        [$sameA, [
            'scope' => 'voice', 'character' => 'Dark',
            'user_id' => $voiceId, 'profile' => $voiceProfile,
        ], 'profile-voice-assignment'],
        [$sameA, [
            'scope' => 'line', 'target_id' => $sameALines[0],
            'profile' => $lineProfile,
        ], 'profile-line-assignment'],
        [$sameA, [
            'scope' => 'take', 'target_id' => $takeAdminDarkA['recording_id'],
            'profile' => $takeProfile,
        ], 'profile-take-assignment'],
    ];
    foreach ($profileAssignments as [$targetProject, $fields, $stageName]) {
        auditAssert(
            auditAssignProfile(
                $adminHttp, $baseUrl, $targetProject, $csrfAdmin, $fields
            ) === 200,
            $stageName
        );
    }
    auditAssert(
        auditAssignProfile($adminHttp, $baseUrl, $sameB, $csrfAdmin, [
            'scope' => 'line', 'target_id' => $sameALines[0],
            'profile' => $lineProfile,
        ]) === 404,
        'cross-project-line-profile-target-denied'
    );

    $manifestAResponse = auditHttp($adminHttp, $baseUrl . '?route=audio-export&id=' . $sameA);
    $manifestBResponse = auditHttp($adminHttp, $baseUrl . '?route=audio-export&id=' . $sameB);
    auditAssert($manifestAResponse['status'] === 200, 'audio-manifest-a');
    auditAssert($manifestBResponse['status'] === 200, 'audio-manifest-b');
    $manifestA = json_decode($manifestAResponse['body'], true);
    $manifestB = json_decode($manifestBResponse['body'], true);
    auditAssert(is_array($manifestA) && is_array($manifestB), 'audio-manifest-json');
    $manifestTakeA = [];
    foreach ($manifestA['takes'] as $take) {
        $manifestTakeA[(int) $take['id']] = $take;
    }
    $manifestTakeB = [];
    foreach ($manifestB['takes'] as $take) {
        $manifestTakeB[(int) $take['id']] = $take;
    }
    auditAssert(
        isset($manifestTakeA[$takeNarrA['recording_id']],
            $manifestTakeA[$takeVoiceA['recording_id']],
            $manifestTakeA[$takeAdminDarkA['recording_id']],
            $manifestTakeB[$takeNarrB['recording_id']]),
        'manifest-project-recording-scope'
    );
    auditAssert(
        $manifestTakeA[$takeNarrA['recording_id']]['profile_id'] === $lineProfile
            && $manifestTakeA[$takeVoiceA['recording_id']]['profile_id'] === $voiceProfile
            && $manifestTakeA[$takeAdminDarkA['recording_id']]['profile_id'] === $takeProfile
            && $manifestTakeB[$takeNarrB['recording_id']]['profile_id'] === null,
        'profile-voice-line-take-precedence-and-project-scope'
    );
    auditAssert(
        $manifestTakeA[$takeNarrA['recording_id']]['file_name']
            === $manifestTakeB[$takeNarrB['recording_id']]['file_name'],
        'manifest-name-collision-is-project-scoped'
    );

    $audioA = auditHttp($adminHttp, $baseUrl . '?route=audio&id=' . $takeNarrA['recording_id']);
    $audioB = auditHttp($adminHttp, $baseUrl . '?route=audio&id=' . $takeNarrB['recording_id']);
    auditAssert(
        $audioA['status'] === 200 && $audioB['status'] === 200
            && $audioA['body'] !== $audioB['body'],
        'same-name-audio-ids-return-distinct-bytes'
    );
    $memberAudio = auditHttp($voiceHttp, $baseUrl . '?route=audio&id=' . $takeVoiceA['recording_id']);
    $memberOtherBookAudio = auditHttp($voiceHttp, $baseUrl . '?route=audio&id=' . $takeNarrB['recording_id']);
    auditAssert($memberAudio['status'] === 200, 'assigned-member-audio-access');
    auditAssert($memberOtherBookAudio['status'] === 404, 'same-name-other-book-audio-denied');

    if (class_exists(ZipArchive::class)) {
        $zipAResponse = auditHttp($adminHttp, $baseUrl . '?route=export-book&id=' . $sameA);
        $zipBResponse = auditHttp($adminHttp, $baseUrl . '?route=export-book&id=' . $sameB);
        auditAssert($zipAResponse['status'] === 200, 'book-zip-a');
        auditAssert($zipBResponse['status'] === 200, 'book-zip-b');
        $zipBytes = [];
        foreach ([
            [$zipAResponse['body'], $sameA, 'a'],
            [$zipBResponse['body'], $sameB, 'b'],
        ] as [$zipBody, $zipProject, $zipLabel]) {
            $zipPath = tempnam($stage, 'book-zip-');
            file_put_contents($zipPath, $zipBody);
            $archive = new ZipArchive();
            auditAssert($archive->open($zipPath) === true, 'zip-open-' . $zipLabel);
            $zipEntry = $archive->getFromName($takeNarrA['file_name']);
            $archive->close();
            auditRemoveFixtureFile($zipPath, $stage);
            auditAssert(is_string($zipEntry), 'zip-entry-' . $zipLabel);
            $zipBytes[] = $zipEntry;
        }
        auditAssert($zipBytes[0] !== $zipBytes[1], 'same-name-zip-files-remain-isolated');
    } else {
        fwrite(STDOUT, "SKIP per-book ZIP byte isolation: PHP ZipArchive is unavailable.\n");
    }

    $voicePage = auditHttp($voiceHttp, $baseUrl . '?route=projects');
    auditAssert(
        auditHttp($voiceHttp, $baseUrl . '?route=project&id=' . $sameA)['status'] === 200,
        'assigned-same-name-book-visible'
    );
    auditAssert(
        auditHttp($voiceHttp, $baseUrl . '?route=project&id=' . $sameB)['status'] === 404,
        'unassigned-same-name-book-hidden'
    );
    $deleteSameA = auditHttp($adminHttp, $baseUrl . '?route=delete-project', [
        'csrf' => auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']),
        'project_id' => (string) $sameA,
    ]);
    auditAssert($deleteSameA['status'] === 303, 'soft-delete-audio-project');
    $retained = $database->prepare(
        'SELECT r.storage_key FROM dabing_recordings r '
        . 'JOIN dabing_script_lines l ON l.id=r.line_id '
        . 'JOIN dabing_project_chapters c ON c.id=l.chapter_id '
        . 'WHERE c.project_id=? ORDER BY r.id'
    );
    $retained->execute([$sameA]);
    $retainedKeys = $retained->fetchAll(PDO::FETCH_COLUMN);
    auditAssert(count($retainedKeys) === 3, 'soft-delete-keeps-audio-rows');
    foreach ($retainedKeys as $key) {
        auditAssert(
            is_file($storage . DIRECTORY_SEPARATOR . 'recordings' . DIRECTORY_SEPARATOR . $key),
            'soft-delete-keeps-audio-file'
        );
    }
    auditAssert(
        auditHttp($adminHttp, $baseUrl . '?route=audio&id=' . $takeNarrA['recording_id'])['status'] === 404,
        'soft-deleted-audio-denied'
    );
    auditAssert(
        auditHttp($adminHttp, $baseUrl . '?route=export-book&id=' . $sameA)['status'] === 404,
        'soft-deleted-book-export-denied'
    );
    auditAssert(
        auditHttp($adminHttp, $baseUrl . '?route=audio-export&id=' . $sameA)['status'] === 404,
        'soft-deleted-manifest-denied'
    );
    auditAssert(
        auditHttp($adminHttp, $baseUrl . '?route=project&id=' . $sameA . '&view=revision')['status'] === 404,
        'soft-deleted-revision-denied'
    );
    $deletedInvite = auditHttp(
        $adminHttp,
        $baseUrl . '?route=email-invite&id=' . $sameA,
        [
            'csrf' => auditCsrf(auditHttp($adminHttp, $baseUrl . '?route=projects')['body']),
            'action' => 'send',
            'email' => 'deleted-book@example.test',
            'roles_end' => '1',
            'roles' => ['Dark'],
        ],
        ['Accept: application/json']
    );
    auditAssert(
        $deletedInvite['status'] === 422,
        'soft-deleted-invite-denied-' . $deletedInvite['status']
    );
    $inviteCount = $database->prepare(
        'SELECT COUNT(*) FROM dabing_email_invites WHERE project_id=?'
    );
    $inviteCount->execute([$sameA]);
    auditAssert((int) $inviteCount->fetchColumn() === 0, 'soft-deleted-no-invite-created');
    auditAssert(
        auditAssignProfile($adminHttp, $baseUrl, $sameA, $csrfAdmin, [
            'scope' => 'line', 'target_id' => $sameALines[0],
            'profile' => $lineProfile,
        ]) === 404,
        'soft-deleted-audio-assignment-denied'
    );

    fwrite(STDOUT, "PASS project audio isolation: same-name books keep recording IDs, selected takes, role-scoped upload/read access, per-book ZIP bytes and voice/line/take profile resolution isolated; soft-deleted rows/files remain stored while protected routes reject access.\n");

    fwrite(STDOUT, "PASS HTTP/MariaDB import integration: file, paste, Unicode/CRLF, duplicate titles, batch sizes 199/200/201/9999, 413 size rejection, authorization, CSRF, rollback, soft delete, and isolated audio.\n");
} catch (Throwable $error) {
    $safeStage = is_string($GLOBALS['dabingHttpAuditStage'] ?? null)
        ? $GLOBALS['dabingHttpAuditStage'] : 'unknown';
    fwrite(STDERR, 'FAIL HTTP/MariaDB integration at safe stage: ' . $safeStage . PHP_EOL);
    $exitStatus = 1;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        for ($attempt = 0; $attempt < 30; ++$attempt) {
            $serverState = proc_get_status($server);
            if (!is_array($serverState) || empty($serverState['running'])) {
                break;
            }
            usleep(100_000);
        }
        proc_close($server);
    }
    foreach ([$adminHttp, $voiceHttp, $anonymousHttp] as $httpSession) {
        if ($httpSession instanceof CurlHandle) {
            curl_close($httpSession);
        }
    }
    if ($triggerCreated) {
        try {
            $database->exec('DROP TRIGGER IF EXISTS `' . $triggerName . '`');
        } catch (Throwable) {
            fwrite(STDERR, "WARN: isolated rollback trigger cleanup needs attention.\n");
        }
    }
    if ($projectIds !== []) {
        $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
        $cleanupProjects = $database->prepare(
            'DELETE FROM dabing_projects WHERE id IN (' . $placeholders . ')'
        );
        $cleanupProjects->execute($projectIds);
    }
    foreach (array_unique($profileIds) as $profileId) {
        $cleanupProfile = $database->prepare(
            'DELETE FROM dabing_audio_profiles WHERE id=?'
        );
        $cleanupProfile->execute([$profileId]);
    }
    foreach ([$adminId, $voiceId] as $userId) {
        if (is_int($userId) && $userId > 0) {
            $cleanupUser = $database->prepare('DELETE FROM dabing_users WHERE id=?');
            $cleanupUser->execute([$userId]);
        }
    }
    if (is_dir($stage)) {
        for ($attempt = 0; $attempt < 10 && is_dir($stage); ++$attempt) {
            auditRemoveTree($stage, $stage);
            if (is_dir($stage)) {
                usleep(100_000);
            }
        }
        if (is_dir($stage)) {
            $remaining = scandir($stage);
            $names = is_array($remaining)
                ? array_values(array_diff($remaining, ['.', '..'])) : [];
            fwrite(STDERR, 'WARN: isolated HTTP audit temporary entries remain: '
                . implode(', ', $names) . ".\n");
        }
    }
}
if ($exitStatus !== 0) {
    exit(1);
}
