<?php

declare(strict_types=1);

namespace SslPlugin\Web;

use SslPlugin\Branding\Logo;
use SslPlugin\Config;
use SslPlugin\Version;
use SslPlugin\View\View;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\Index;

/**
 * The WHM side, for the root user only: turns a request into the HTML of the content area.
 *
 *   ?page=           overview of every account's certificates (POST do=run starts the scheduler now)
 *   ?page=settings   test mode, branding (name, logo, colour) and links (POST saves)
 */
final class WhmApp
{
    public const SELF = 'index.php';

    /** @param \Closure():bool $startScheduler starts a scheduler run in the background, true when it was started */
    public function __construct(
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly \Closure $startScheduler,
        private readonly string $settingsFile = Config::FILE,
        private readonly string $indexFile = Index::FILE,
        private readonly string $cronFile = '/etc/cron.d/sslplugin',
        private readonly string $autosslFile = '/var/cpanel/autossl.json',
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads uploaded files by field name, already read
     */
    public function handle(string $method, array $query, array $post, array $uploads = []): string
    {
        return ($query['page'] ?? '') === 'settings' ? $this->settings($method, $post, $uploads) : $this->overview($method, $post);
    }

    /** @param array<string,mixed> $post */
    private function overview(string $method, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            if (($post['do'] ?? '') === 'run' && $this->guard->accepts('run', $method, $post)) {
                $flash = ($this->startScheduler)()
                    ? ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every account is checked now. Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'Check that the scheduler file of the module is in place.'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        $overview = Overview::load($this->indexFile);

        return $this->view->render('whm/overview', [
            'flash'     => $flash,
            'rows'      => $overview->rows,
            'counts'    => $overview->counts,
            'writtenAt' => $overview->writtenAt,
            'scheduled' => is_file($this->cronFile),
            'sandbox'   => Settings::current($this->settingsFile)['environment'] === 'sandbox',
            'autosslReplaces' => self::autosslReplaces($this->autosslFile),
            'version'   => Version::current(),
        ]);
    }

    /** True when the server lets AutoSSL replace certificates it did not issue (WHM: Manage AutoSSL, Options). */
    public static function autosslReplaces(string $file): bool
    {
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;

        return is_array($data) && !empty($data['metadata']['clobber_externally_signed']) && ($data['provider'] ?? '') !== '';
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads
     */
    private function settings(string $method, array $post, array $uploads = []): string
    {
        $dir   = dirname($this->settingsFile);
        $saved = Settings::current($this->settingsFile);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => Version::current(), 'logoUri' => Logo::dataUri($dir, $saved['logo'])];
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('whm/settings', $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('whm/settings', $state);
        }

        $checked = Settings::fromForm($post);
        // the logo: kept as it is, taken away, or replaced by an uploaded picture that passed the check
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $upload  = $uploads['logo'] ?? null;
        if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int)$upload['error'] !== UPLOAD_ERR_OK) {
                $checked['errors']['logo'] = 'The picture did not arrive (it may be larger than 1 MB). Please try again.';
            } else {
                try {
                    $picture = Logo::prepare((string)($upload['bytes'] ?? ''));
                } catch (\InvalidArgumentException $e) {
                    $checked['errors']['logo'] = $e->getMessage();
                }
            }
        }
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];

            return $this->view->render('whm/settings', $state);
        }
        if ($picture !== null) {
            $name = Logo::store($picture['bytes'], $picture['extension'], $dir);
            if ($name === '') {
                $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];

                return $this->view->render('whm/settings', $state);
            }
            $checked['values']['logo'] = $state['values']['logo'] = $name;
        }
        if (!Settings::save($checked['values'], $this->settingsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            Logo::clean($dir, $checked['values']['logo']);
            $state['logoUri'] = Logo::dataUri($dir, $checked['values']['logo']);
            $state['flash']   = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every account from the next page view.'];
        }

        return $this->view->render('whm/settings', $state);
    }
}
