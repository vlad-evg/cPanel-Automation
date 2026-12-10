<?php

declare(strict_types=1);

/**
 * WHM side: the one page of the module for the hosting provider. Root only: AppConfig limits it to the "all" ACL
 * and the page checks the user again, so a reseller without root never reaches server-wide settings.
 * It only connects the parts; what happens is decided in SslPlugin\Web\WhmApp.
 */

require_once '/usr/local/cpanel/php/WHM.php';
require '/usr/local/cpanel/3rdparty/sslplugin/src/Autoload.php';

use SslPlugin\Branding\Logo;
use SslPlugin\Config;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;

if (getenv('REMOTE_USER') !== 'root') {
    header('HTTP/1.1 403 Forbidden');
    exit('Only the root user can open this page.');
}

const SP_CORE = '/usr/local/cpanel/3rdparty/sslplugin';

$guard = FormGuard::fromEnvironment();
$view  = new View(SP_CORE . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
$start = static function (): bool {
    $scheduler = SP_CORE . '/bin/scheduler.php';
    if (!is_file($scheduler)) {
        return false;
    }
    // detached, so the page answers at once; the scheduler's own lock keeps two runs apart
    exec('nohup /usr/local/cpanel/3rdparty/bin/php ' . escapeshellarg($scheduler) . ' --now >/dev/null 2>&1 &');

    return true;
};

// the self-update runs as its own root process, detached: it replaces these pages while it works
$update = static function (string $do): bool {
    $program = SP_CORE . '/bin/update.php';
    if (!is_file($program) || !in_array($do, ['check', 'install', 'rollback'], true)) {
        return false;
    }
    exec('nohup /usr/local/cpanel/3rdparty/bin/php ' . escapeshellarg($program) . ' ' . escapeshellarg($do) . ' >/dev/null 2>&1 &');

    return true;
};

// an uploaded logo is read here, where PHP knows it really is an upload; the app only ever sees its content
$uploads = [];
$file    = $_FILES['logo'] ?? null;
if (is_array($file) && is_int($file['error'] ?? null)) {
    $error = $file['error'];
    $bytes = '';
    if ($error === UPLOAD_ERR_OK) {
        $path = (string)($file['tmp_name'] ?? '');
        if (is_uploaded_file($path) && (int)@filesize($path) <= Logo::MAX_UPLOAD) {
            $bytes = (string)@file_get_contents($path);
        } else {
            $error = UPLOAD_ERR_FORM_SIZE;
        }
    }
    $uploads['logo'] = ['error' => $error, 'bytes' => $bytes];
}

try {
    $app  = new WhmApp($guard, $view, $start, startUpdate: $update);
    $file = $app->download((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET);
    if ($file !== null) {
        header('Content-Type: ' . $file['type']);
        header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
        header('Content-Length: ' . strlen($file['body']));
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        echo $file['body'];
        exit;
    }
    $content = $app->handle((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $_POST, $uploads);
} catch (Throwable $e) {
    error_log('sslplugin: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $content = $view->render('cpanel/problem', ['title' => 'Something went wrong', 'text' => 'The page could not be shown.', 'code' => 'WHM-PAGE']);
}

$accent = Config::load()->accentColour();
$css    = (string)@file_get_contents(SP_CORE . '/assets/sslplugin.css');

// WHM's header for PHP pages does not get the user's saved answer to its "Consent and Privacy" box, so the box
// would slide out on every visit. When an answer is on file, tell the header's own script it was answered.
ob_start();
WHM::header('SSL Certificates', 0, 0);
$header = (string)ob_get_clean();
$user   = preg_replace('/[^a-z0-9_.-]/i', '', (string)($_SERVER['REMOTE_USER'] ?? ''));
$saved  = $user !== '' ? (string)@file_get_contents('/var/cpanel/whm/nvdata/' . $user . '.yaml') : '';
if (preg_match('/^(analytics|slideoutDismissed):/m', $saved)) {
    $header = str_replace('slideoutDismissed = false;', 'slideoutDismissed = true;', $header);
}
echo $header;
?>
<style><?= str_replace('</', '<\/', $css) ?></style>
<div class="sp sp--whm"<?= $accent !== '' ? ' style="--sp-accent:' . View::e($accent) . '"' : '' ?>>
<?= $content ?>
</div>
<?php
WHM::footer();
