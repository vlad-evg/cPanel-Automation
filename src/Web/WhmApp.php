<?php

declare(strict_types=1);

namespace SslPlugin\Web;

use SslPlugin\Branding\Logo;
use SslPlugin\Config;
use SslPlugin\Update\Updater;
use SslPlugin\Version;
use SslPlugin\View\View;
use SslPlugin\Whm\Diagnostics;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\Index;
use SslPlugin\Worker\LogBook;

/**
 * The WHM side, for the root user only: turns a request into the HTML of the content area.
 *
 *   ?page=           overview of every account's certificates (POST do=run starts the scheduler now)
 *   ?page=settings   test mode, branding (name, logo, colour) and links (POST saves)
 *   ?page=logs       what the accounts' runs and pages did: Gateway calls, problems (&account=, &problems=1,
 *                    &download=1 gives the same entries as a text file for support)
 *   ?page=diagnostics  one text file for support: versions, scheduler, settings, certificates, recent problems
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
        private readonly string $logDir = LogBook::DIR,
        private readonly string $cpanelVersionFile = '/usr/local/cpanel/version',
        private readonly string $osFile = '/etc/os-release',
        /** starts bin/update.php check|install|rollback in the background, true when it was started @var (\Closure(string):bool)|null */
        private readonly ?\Closure $startUpdate = null,
        private readonly string $updateState = Updater::STATE,
        private readonly string $updateWork = Updater::WORK,
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads uploaded files by field name, already read
     */
    public function handle(string $method, array $query, array $post, array $uploads = []): string
    {
        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post, $uploads),
            'logs'     => $this->logs($query),
            'update'   => $this->update($method, $post),
            default    => $this->overview($method, $post),
        };
    }

    /**
     * The log as a text file instead of a page, or null when the request is not for one.
     *
     * @param array<string,mixed> $query
     * @return array{name:string,type:string,body:string}|null
     */
    public function download(string $method, array $query): ?array
    {
        if (strtoupper($method) === 'GET' && ($query['page'] ?? '') === 'diagnostics') {
            return $this->diagnostics();
        }
        if (strtoupper($method) !== 'GET' || ($query['page'] ?? '') !== 'logs' || ($query['download'] ?? '') !== '1') {
            return null;
        }
        $filter = $this->logFilter($query);
        $lines  = [];
        foreach (LogBook::read($this->logDir, $filter['account'], $filter['problems'], 5000) as $entry) {
            $lines[] = implode(chr(9), [
                gmdate('Y-m-d H:i:s', (int)$entry['t']) . ' UTC',
                $entry['account'] === LogBook::SERVER ? 'server' : $entry['account'],
                $entry['level'],
                $entry['what'],
                $entry['status'] > 0 ? (string)$entry['status'] : '',
                $entry['kind'] === 'gateway' ? $entry['seconds'] . 's' : '',
                $entry['trace'],
                $entry['text'],
            ]);
        }
        $name = 'ssl-log-' . ($filter['account'] !== '' ? str_replace('_', '', $filter['account']) . '-' : '') . gmdate('Ymd-His') . '.txt';

        $head = 'Module ' . Version::current() . ', ' . count($lines) . ' entries, newest first';

        return ['name' => $name, 'type' => 'text/plain; charset=utf-8', 'body' => implode(PHP_EOL, array_merge([$head], $lines)) . PHP_EOL];
    }

    /** @return array{name:string,type:string,body:string} */
    private function diagnostics(): array
    {
        preg_match('/^PRETTY_NAME="?([^"\n]*)/m', (string)@file_get_contents($this->osFile), $os);
        $server = [
            'cpanel'           => trim((string)@file_get_contents($this->cpanelVersionFile)),
            'php'              => PHP_VERSION,
            'os'               => (string)($os[1] ?? ''),
            'scheduled'        => is_file($this->cronFile),
            'autossl_replaces' => self::autosslReplaces($this->autosslFile),
        ];
        $body = Diagnostics::text($server, Settings::current($this->settingsFile), Overview::load($this->indexFile), LogBook::read($this->logDir, '', true, Diagnostics::PROBLEMS));

        return ['name' => 'ssl-diagnostics-' . gmdate('Ymd-His') . '.txt', 'type' => 'text/plain; charset=utf-8', 'body' => $body];
    }

    /** @param array<string,mixed> $query */
    private function logs(array $query): string
    {
        $filter = $this->logFilter($query);

        return $this->view->render('whm/logs', [
            'entries'  => LogBook::read($this->logDir, $filter['account'], $filter['problems'], 300),
            'accounts' => $filter['accounts'],
            'account'  => $filter['account'],
            'problems' => $filter['problems'],
            'version'  => Version::current(),
        ]);
    }

    /**
     * @param array<string,mixed> $query
     * @return array{account:string,problems:bool,accounts:string[]}
     */
    private function logFilter(array $query): array
    {
        $accounts = LogBook::accounts($this->logDir);
        $asked    = is_string($query['account'] ?? null) ? $query['account'] : '';

        return [
            'account'  => in_array($asked, $accounts, true) ? $asked : '',
            'problems' => ($query['problems'] ?? '') === '1',
            'accounts' => $accounts,
        ];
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
            'newVersion' => ($state = $this->updates()->state())['available'] ? (string)$state['latest'] : '',
        ]);
    }

    /** What the self-update knows; this object only reads, it never installs (that runs as bin/update.php) */
    private function updates(): Updater
    {
        $none = static fn (): mixed => null;

        return new Updater($none, static fn (): bool => false, static fn (): array => [1, ''], [], Updater::SOURCE, Updater::CORE, $this->updateWork, $this->updateState);
    }

    /** @param array<string,mixed> $post */
    private function update(string $method, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            $do = is_string($post['do'] ?? null) ? $post['do'] : '';
            if (!in_array($do, ['check', 'install', 'rollback'], true) || !$this->guard->accepts('update:' . $do, $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif ($this->updates()->state()['running']) {
                $flash = ['tone' => 'warning', 'title' => 'An update is already running', 'text' => 'Reload this page in a minute.'];
            } elseif ($this->startUpdate === null || !($this->startUpdate)($do)) {
                $flash = ['tone' => 'danger', 'title' => 'It could not be started', 'text' => 'The update program of the module is missing. Install the plugin again by hand.'];
            } else {
                $flash = match ($do) {
                    'check'   => ['tone' => 'success', 'title' => 'Looking for a new version', 'text' => 'Reload this page in a few seconds.'],
                    'install' => ['tone' => 'success', 'title' => 'The update was started', 'text' => 'It takes about a minute. Reload this page to see the result. The certificate pages keep working meanwhile.'],
                    default   => ['tone' => 'success', 'title' => 'Going back to the previous version', 'text' => 'It takes about a minute. Reload this page to see the result.'],
                };
            }
        }

        return $this->view->render('whm/update', [
            'flash'     => $flash,
            'state'     => $this->updates()->state(),
            'automatic' => Settings::current($this->settingsFile)['updates'] === 'auto',
            'signing'   => \SslPlugin\Update\Signature::available(),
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
