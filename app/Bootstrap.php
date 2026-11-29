<?php

declare(strict_types=1);

/**
 * Project: Dabing
 * Repository: klusik/dabing
 * File: app/Bootstrap.php
 * Module Type: Application bootstrap
 * Purpose: Bootstrap sessions, validate routes, and dispatch HTTP requests.
 * Responsibilities: Load fixed classes, enforce route policy, and contain safe errors.
 * Author: Rudolf Klusal
 * License: All rights reserved.
 */

use Dabing\AccountController;
use Dabing\AuthService;
use Dabing\FormError;
use Dabing\Http;
use Dabing\HttpError;
use Dabing\EmailInviteController;
use Dabing\EmailInviteService;
use Dabing\InstallService;
use Dabing\StudioController;
use Dabing\UserAdminController;

$root = dirname(__DIR__);
$storage = $root . DIRECTORY_SEPARATOR . 'storage';
require_once $root . DIRECTORY_SEPARATOR . 'app'
    . DIRECTORY_SEPARATOR . 'services'
    . DIRECTORY_SEPARATOR . 'ApplicationUpdateLock.php';
$applicationLock = new Dabing\ApplicationUpdateLock($storage);
if (is_file($storage . DIRECTORY_SEPARATOR . 'config.php')) {
    if (!$applicationLock->acquireShared()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Aplikace se právě aktualizuje. Zkuste to prosím za chvíli.';
        exit;
    }
    if ($applicationLock->recoveryRequired()) {
        $applicationLock->release();
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo 'Aplikace vyžaduje obnovu. Obnovte soubory ze zálohy podle README a poté odstraňte značku údržby.';
        exit;
    }
}
$classes = [
    'app/HttpError.php', 'app/FormError.php', 'app/Http.php',
    'app/ImportPersistenceException.php',
    'app/models/AccountModel.php', 'app/models/InstallModel.php',
    'app/models/UserAdminModel.php',
    'app/models/EmailInviteModel.php',
    'app/models/UpdateMigrationModel.php',
    'app/services/UpdateMigrationService.php',
    'app/services/InstallService.php', 'app/services/AuthService.php',
    'app/services/UserAdminService.php',
    'app/services/GitHubReleaseClient.php', 'app/services/UpdatePackage.php',
    'app/services/UpdateService.php',
    'app/services/TakeNaming.php', 'app/services/JsonSyntaxDiagnostic.php',
    'app/services/ScriptImport.php',
    'app/services/RecordingStorage.php',
    'app/models/StudioModel.php', 'app/services/StudioService.php',
    'app/models/AudioProfileModel.php', 'app/services/AudioProfileService.php',
    'app/services/InviteMailer.php', 'app/services/EmailInviteService.php',
    'app/controllers/AccountController.php', 'app/controllers/UpdateController.php',
    'app/controllers/UserAdminController.php',
    'app/controllers/StudioController.php',
    'app/controllers/AudioProfileController.php',
    'app/controllers/EmailInviteController.php',
];
foreach ($classes as $classFile) {
    require_once $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $classFile);
}

ini_set('display_errors', '0');
error_reporting(E_ALL);
Http::boot();
$routes = [
    'install' => ['GET', 'POST'], 'login' => ['GET', 'POST'],
    'account' => ['GET', 'POST'],
    'logout' => ['POST'], 'users' => ['GET', 'POST'],
    'projects' => ['GET', 'POST'], 'project' => ['GET'],
    'delete-project' => ['POST'],
    'audio-profiles' => ['GET', 'POST'],
    'assign-audio-profile' => ['POST'], 'audio-export' => ['GET'],
    'assign-voice' => ['POST'],
    'email-invite' => ['POST'], 'email-join' => ['GET', 'POST'],
    'update' => ['GET', 'POST'],
    'select-take' => ['POST'], 'upload' => ['POST'],
    'delete-take' => ['POST'], 'hide-take' => ['POST'],
    'audio' => ['GET', 'HEAD'],
    'export-book' => ['GET'],
];
$route = Http::query('route');
$route = $route === '' ? 'projects' : $route;
$method = Http::method();
$jsonEndpoint = Http::wantsJson()
    || ($route === 'project' && Http::query('view') === 'revision');
$jsonResponse = $jsonEndpoint && in_array($route, [
    'project', 'assign-voice', 'email-invite', 'select-take',
    'delete-take', 'hide-take',
    'assign-audio-profile', 'audio-export',
], true);

try {
    if (!isset($routes[$route])) {
        throw new HttpError(404, 'Požadovaná stránka nebyla nalezena.');
    }
    if (!in_array($method, $routes[$route], true)) {
        if (!headers_sent()) {
            header('Allow: ' . implode(', ', $routes[$route]));
        }
        throw new HttpError(405, 'Tato metoda není pro stránku povolena.');
    }

    $install = new InstallService($storage, $root . DIRECTORY_SEPARATOR . 'database');
    $account = new AccountController($install);
    $installed = $install->isInstalled();

    if (!$installed && $route !== 'install') {
        Http::redirect('install');
    }
    if ($route === 'install') {
        if ($installed) {
            $auth = new AuthService($install->database());
            Http::redirect($auth->currentUser() === null ? 'login' : 'projects');
        }
        $account->install();
        exit;
    }

    $database = $install->database();
    $auth = new AuthService($database);
    $user = $auth->currentUser();
    $emailInviteController = new EmailInviteController(
        new EmailInviteService($database, $storage)
    );
    if ($route === 'login') {
        $account->login($auth);
        exit;
    }
    if ($route === 'logout') {
        $account->logout($auth);
        exit;
    }
    if ($route === 'email-join') {
        $emailInviteController->join($auth);
        exit;
    }
    if ($route === 'update') {
        if ($user === null || !$user['is_admin']) {
            throw new HttpError(404, 'Požadovaná stránka nebyla nalezena.');
        }
        $updates = new Dabing\UpdateService($root, $install, $applicationLock);
        (new Dabing\UpdateController($updates))->handle($user);
        exit;
    }
    if ($user === null) {
        if (in_array($route, ['projects', 'delete-project'], true)
            && $method === 'POST') {
            throw new HttpError(401, 'Přihlášení vypršelo. Přihlaste se znovu a obnovte formulář.');
        }
        if ($route === 'audio') {
            throw new HttpError(404, 'Nahrávka nebyla nalezena.');
        }
        if ($route === 'export-book') {
            throw new HttpError(404, 'Kniha nebyla nalezena.');
        }
        if ($route === 'upload') {
            Http::json(['ok' => false, 'message' => 'Přihlášení vypršelo.'], 401);
        }
        if ($jsonResponse) {
            Http::json(['ok' => false, 'message' => 'Přihlášení vypršelo.'], 401);
        }
        Http::redirect('login');
    }

    if ($route === 'email-invite') {
        $emailInviteController->send(
            $user['id'], $user['email'], $user['name']
        );
        exit;
    }

    if ($route === 'account') {
        $account->changePassword($auth);
        exit;
    }

    if ($route === 'users') {
        (new UserAdminController($database))->handle($user);
        exit;
    }

    $studio = new StudioController($database, $storage, $user);
    $audioProfiles = new Dabing\AudioProfileController($database, $user);
    switch ($route) {
        case 'projects':
            $studio->projects();
            break;
        case 'delete-project':
            $studio->deleteProject();
            break;
        case 'project':
            $studio->project();
            break;
        case 'audio-profiles':
            $audioProfiles->handle();
            break;
        case 'assign-audio-profile':
            $audioProfiles->assign();
            break;
        case 'audio-export':
            $audioProfiles->exportManifest();
            break;
        case 'assign-voice':
            $studio->assignVoice();
            break;
        case 'select-take':
            $studio->selectTake();
            break;
        case 'upload':
            $studio->upload();
            break;
        case 'delete-take':
            $studio->deleteTake();
            break;
        case 'hide-take':
            $studio->hideTake();
            break;
        case 'audio':
            $studio->audio();
            break;
        case 'export-book':
            $studio->exportBook();
            break;
        default:
            throw new HttpError(404, 'Požadovaná stránka nebyla nalezena.');
    }
} catch (HttpError $error) {
    $committedImportId = $_SESSION['committed_import_project_id'] ?? null;
    $openingCommittedImport = $route === 'project'
        && $method === 'GET'
        && Http::query('view') !== 'revision'
        && is_int($committedImportId)
        && $committedImportId === Http::queryId('id');
    if ($openingCommittedImport && $error->status() >= 500) {
        $requestId = Http::requestId();
        error_log(json_encode([
            'event' => 'dabing.request.failed',
            'stage' => 'project_open_after_import',
            'request_id' => $requestId,
            'diagnostic_id' => 'import.open.failed',
            'chapters' => null,
            'lines' => null,
            'sqlstate' => null,
        ], JSON_UNESCAPED_SLASHES));
        $message = 'Kniha byla uložena, ale její otevření se nepodařilo. '
            . 'Obnovte stránku. Referenční kód: ' . $requestId;
        if ($jsonResponse) {
            Http::json([
                'ok' => false,
                'message' => $message,
                'diagnostic_id' => 'import.open.failed',
            ], $error->status());
        }
        Http::render('error', 'Chyba', [
            'status' => $error->status(),
            'message' => $message,
        ], isset($user) && is_array($user) ? $user : null, $error->status());
        exit;
    }
    if ($route === 'upload') {
        Http::json(['ok' => false, 'message' => $error->getMessage()], $error->status());
    }
    if ($jsonResponse) {
        Http::json(['ok' => false, 'message' => $error->getMessage()], $error->status());
    }
    Http::render('error', 'Chyba', [
        'status' => $error->status(), 'message' => $error->getMessage(),
    ], isset($user) && is_array($user) ? $user : null, $error->status());
} catch (Throwable $error) {
    $committedImportId = $_SESSION['committed_import_project_id'] ?? null;
    $openingCommittedImport = $route === 'project'
        && $method === 'GET'
        && Http::query('view') !== 'revision'
        && is_int($committedImportId)
        && $committedImportId === Http::queryId('id');
    $importPost = $route === 'projects' && $method === 'POST';
    $importFailure = $openingCommittedImport || $importPost;
    if (!$importFailure) {
        error_log(sprintf(
            'Dabing request failed: %s at %s:%d',
            get_class($error), $error->getFile(), $error->getLine()
        ));
        if ($route === 'upload') {
            Http::json(['ok' => false, 'message' => 'Požadavek se nepodařilo zpracovat.'], 500);
        }
        if ($jsonResponse) {
            Http::json([
                'ok' => false,
                'message' => 'Požadavek se nepodařilo zpracovat.',
            ], 500);
        }
        Http::render('error', 'Chyba', [
            'status' => 500, 'message' => 'Požadavek se nepodařilo zpracovat.',
        ], isset($user) && is_array($user) ? $user : null, 500);
        exit;
    }

    $requestId = Http::requestId();
    $diagnosticId = 'request.unexpected';
    $sqlState = null;
    if ($error instanceof Dabing\ImportPersistenceException) {
        $diagnosticId = $error->stage === 'commit'
            ? 'import.commit.outcome_unknown' : 'import.database.failure';
        $sqlException = $error->getPrevious();
        $sqlState = $sqlException instanceof PDOException
            ? (is_array($sqlException->errorInfo ?? null)
                ? ($sqlException->errorInfo[0] ?? null)
                : $sqlException->getCode())
            : null;
    } elseif ($error instanceof PDOException) {
        $diagnosticId = 'database.failure';
        $sqlState = is_array($error->errorInfo ?? null)
            ? ($error->errorInfo[0] ?? null) : $error->getCode();
    }
    if ($openingCommittedImport) {
        $diagnosticId = 'import.open.failed';
    }
    error_log(json_encode([
        'event' => 'dabing.request.failed',
        'stage' => $error instanceof Dabing\ImportPersistenceException
            ? $error->stage
            : ($openingCommittedImport ? 'project_open_after_import' : 'script_import'),
        'request_id' => $requestId,
        'diagnostic_id' => $diagnosticId,
        'chapters' => $error instanceof Dabing\ImportPersistenceException
            ? $error->chapters : null,
        'lines' => $error instanceof Dabing\ImportPersistenceException
            ? $error->lines : null,
        'sqlstate' => is_string($sqlState) ? $sqlState : null,
    ], JSON_UNESCAPED_SLASHES));
    $status = $openingCommittedImport
        ? 500
        : (in_array($diagnosticId, [
            'database.failure', 'import.database.failure',
            'import.commit.outcome_unknown',
        ], true) ? 503 : 500);
    $message = $openingCommittedImport
        ? 'Kniha byla uložena, ale její otevření se nepodařilo. '
            . 'Obnovte stránku. Referenční kód: ' . $requestId
        : ($diagnosticId === 'import.commit.outcome_unknown'
            ? 'Výsledek uložení knihy se nepodařilo ověřit. '
                . 'Obnovte seznam knih. Referenční kód: ' . $requestId
            : ($status === 503
                ? 'Databázovou operaci se nepodařilo dokončit. '
                    . 'Referenční kód: ' . $requestId
                : 'Požadavek se nepodařilo zpracovat. Referenční kód: '
                    . $requestId));
    if ($jsonResponse) {
        Http::json([
            'ok' => false,
            'message' => $message,
            'diagnostic_id' => $diagnosticId,
        ], $status);
    }
    Http::render('error', 'Chyba', [
        'status' => $status,
        'message' => $message,
        'diagnostic_id' => $diagnosticId,
    ], isset($user) && is_array($user) ? $user : null, $status);
}
