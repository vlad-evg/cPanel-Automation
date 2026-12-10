<?php

declare(strict_types=1);

namespace SslPlugin\Update;

use SslPlugin\Version;

/**
 * The signed self-update (CP-21). Runs as root only: from the daily cron line, the WHM update page (which starts
 * it in the background) or the command line (bin/update.php).
 *
 *   check()    reads the newest signed release description and remembers whether it is newer than this one
 *   install()  download -> size + SHA-256 of the ZIP -> unpack outside the live folder, every file checked against
 *              the signed list -> copy of the installed version kept -> the new version's own installer ->
 *              health check -> on any failure the kept copy is installed again
 *   rollback() installs the kept copy again (only if it is older: one step back, never further)
 *
 * Nothing is installed unchecked: no signature check on this PHP = no update. No downgrades and no replays:
 * a release must be newer than what is installed. What happened is kept in update.json for the WHM page.
 */
final class Updater
{
    public const SOURCE  = 'https://ggssl.com/cdn/releases/cpanel-unified/';
    public const CORE    = '/usr/local/cpanel/3rdparty/sslplugin';
    public const WORK    = '/usr/local/cpanel/3rdparty/sslplugin-update';
    public const STATE   = '/var/cpanel/sslplugin/update.json';
    private const PHP    = '/usr/local/cpanel/3rdparty/bin/php';

    /**
     * @param \Closure(string):?string $fetch reads an https address, null when it cannot
     * @param \Closure(string):bool $download saves an https address to a file, false when it cannot
     * @param \Closure(string[]):array{0:int,1:string} $run runs a command (no shell) -> exit code, output
     * @param string[] $trustedKeys
     */
    public function __construct(
        private readonly \Closure $fetch,
        private readonly \Closure $download,
        private readonly \Closure $run,
        private readonly array $trustedKeys = TrustedKeys::KEYS,
        private readonly string $source = self::SOURCE,
        private readonly string $core = self::CORE,
        private readonly string $work = self::WORK,
        private readonly string $stateFile = self::STATE,
    ) {
    }

    /** @return array<string,mixed> what is known: last check, newest release, last install, a running update */
    public function state(): array
    {
        $data = is_file($this->stateFile) ? json_decode((string)@file_get_contents($this->stateFile), true) : null;
        $data = is_array($data) ? $data : [];
        $data['installed'] = $this->installedVersion();
        $data['running']   = $this->running();
        $data['available'] = is_string($data['latest'] ?? null) && $data['latest'] !== '' && $this->isNewer($data['latest']);
        $data['backup']    = $this->backupVersion();

        return $data;
    }

    /** @return array<string,mixed> the state after the check */
    public function check(?int $now = null): array
    {
        $now = $now ?? time();
        try {
            $release = $this->latest();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $release->version(), 'notes' => $release->notes(), 'released' => $release->released()]);
        } catch (UpdateException | SignatureUnavailableException $e) {
            $this->remember(['checked_at' => $now, 'check_error' => $e->getMessage()]);
        }

        return $this->state();
    }

    /**
     * @return array{ok:bool,message:string,from:string,to:string}
     */
    public function install(?int $now = null): array
    {
        $now  = $now ?? time();
        $from = $this->installedVersion();
        $lock = $this->lock();
        if ($lock === null) {
            return $this->finish(false, 'An update is already running.', $from, '', $now, false, false);
        }
        $to = '';
        try {
            $release = $this->latest();
            $to      = $release->version();
            $this->remember(['checked_at' => $now, 'check_error' => '', 'latest' => $to, 'notes' => $release->notes(), 'released' => $release->released()]);
            if (!$release->newerThan($from)) {
                return $this->finish(false, 'Version ' . $to . ' is not newer than the installed ' . $from . '. Nothing was changed.', $from, $to, $now, false);
            }
            if ($release->minPhp() !== '' && version_compare(PHP_VERSION, $release->minPhp(), '<')) {
                return $this->finish(false, 'Version ' . $to . ' needs PHP ' . $release->minPhp() . '; cPanel\'s PHP here is ' . PHP_VERSION . '. Nothing was changed.', $from, $to, $now, false);
            }
            $stage = $this->prepare($release);
        } catch (UpdateException | SignatureUnavailableException $e) {
            return $this->finish(false, $e->getMessage(), $from, $to, $now, false);
        }

        // from here on the live folder changes: keep the installed version, install, check, undo on failure
        $backup = $this->work . '/backup';
        [$code, $out] = ($this->run)(['rm', '-rf', $backup . '.new']);
        [$code, $out] = ($this->run)(['cp', '-a', $this->core, $backup . '.new']);
        if ($code !== 0) {
            $this->clean($stage);

            return $this->finish(false, 'The installed version could not be kept as a copy: ' . self::short($out) . ' Nothing was changed.', $from, $to, $now, false);
        }
        ($this->run)(['rm', '-rf', $backup]);
        ($this->run)(['mv', $backup . '.new', $backup]);

        [$code, $out] = ($this->run)(['bash', $stage . '/packaging/install.sh']);
        $problem = $code !== 0 ? 'The installer of version ' . $to . ' stopped: ' . self::short($out) : $this->health($to);
        $this->clean($stage);
        if ($problem === '') {
            return $this->finish(true, 'Version ' . $to . ' is installed.', $from, $to, $now, true);
        }

        $undo = $this->reinstall($backup, $from);

        return $this->finish(false, $problem . ($undo === '' ? ' Version ' . $from . ' was put back.' : ' Putting version ' . $from . ' back failed too: ' . $undo . ' Install the plugin by hand.'), $from, $to, $now, true);
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    public function rollback(?int $now = null): array
    {
        $now  = $now ?? time();
        $from = $this->installedVersion();
        $to   = $this->backupVersion();
        $lock = $this->lock();
        if ($lock === null) {
            return $this->finish(false, 'An update is already running.', $from, $to, $now, false, false);
        }
        if ($to === '' || !version_compare($to, $from, '<')) {
            return $this->finish(false, 'There is no earlier version to go back to.', $from, $to, $now, false, false);
        }
        $backup = $this->work . '/backup';
        // the kept copy is copied again first: its own installer replaces the live folder it came from
        $copy = $this->work . '/rollback';
        ($this->run)(['rm', '-rf', $copy]);
        [$code, $out] = ($this->run)(['cp', '-a', $backup, $copy]);
        if ($code !== 0) {
            return $this->finish(false, 'The kept copy could not be read: ' . self::short($out), $from, $to, $now, false);
        }
        $problem = $this->reinstall($copy, $to);
        ($this->run)(['rm', '-rf', $copy]);
        if ($problem === '') {
            ($this->run)(['rm', '-rf', $backup]); // one step back only
        }

        return $this->finish($problem === '', $problem === '' ? 'Version ' . $to . ' is installed again.' : $problem, $from, $to, $now, true);
    }

    /** The newest signed release description */
    private function latest(): Release
    {
        $json = ($this->fetch)($this->source . 'release.json');
        $sig  = ($this->fetch)($this->source . 'release.json.sig');
        if ($json === null || $sig === null) {
            throw new UpdateException('The update server could not be reached. Try again later.');
        }

        return Release::verified($json, $sig, $this->trustedKeys);
    }

    /** Downloads and unpacks a release outside the live folder; every file is checked against the signed list */
    private function prepare(Release $release): string
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true)) {
            throw new UpdateException('The work folder ' . $this->work . ' could not be made.');
        }
        @chmod($this->work, 0700);
        $zip = $this->work . '/' . $release->asset();
        @unlink($zip);
        if (!($this->download)($this->source . $release->version() . '/' . $release->asset(), $zip)) {
            @unlink($zip);
            throw new UpdateException('The package of version ' . $release->version() . ' could not be downloaded. Try again later.');
        }
        if (filesize($zip) !== $release->size() || hash_file('sha256', $zip) !== $release->sha256()) {
            @unlink($zip);
            throw new UpdateException('The downloaded package is not the signed one (size or checksum differ). Nothing was installed.');
        }
        $stage = $this->work . '/stage';
        ($this->run)(['rm', '-rf', $stage]);
        try {
            self::unpack($zip, $stage, $release->files());
        } catch (UpdateException $e) {
            ($this->run)(['rm', '-rf', $stage]);
            throw $e;
        } finally {
            @unlink($zip);
        }
        if (trim((string)file_get_contents($stage . '/VERSION')) !== $release->version()) {
            ($this->run)(['rm', '-rf', $stage]);
            throw new UpdateException('The package does not hold version ' . $release->version() . '. Nothing was installed.');
        }

        return $stage;
    }

    /**
     * Unpacks exactly the signed files: an entry outside the list, a missing file or a changed file stops it.
     *
     * @param array<string,string> $files path -> SHA-256
     */
    public static function unpack(string $zip, string $target, array $files): void
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new UpdateException('PHP\'s zip extension is missing, so the package cannot be opened.');
        }
        $archive = new \ZipArchive();
        if ($archive->open($zip, \ZipArchive::RDONLY) !== true) {
            throw new UpdateException('The package cannot be opened.');
        }
        try {
            $seen = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = (string)$archive->getNameIndex($i);
                if (str_ends_with($name, '/')) {
                    continue; // folders come with their files
                }
                if (!Release::safePath($name) || !isset($files[$name])) {
                    throw new UpdateException('The package holds a file that is not in the signed list (' . substr($name, 0, 100) . '). Nothing was installed.');
                }
                $body = $archive->getFromIndex($i);
                if (!is_string($body) || !hash_equals($files[$name], hash('sha256', $body))) {
                    throw new UpdateException('A file of the package differs from the signed list (' . $name . '). Nothing was installed.');
                }
                $path = $target . '/' . $name;
                if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true) || @file_put_contents($path, $body) === false) {
                    throw new UpdateException('The package could not be unpacked to ' . $target . '.');
                }
                @chmod($path, str_starts_with($name, 'bin/') || str_ends_with($name, '.sh') ? 0755 : 0644);
                $seen[$name] = true;
            }
            $missing = array_diff_key($files, $seen);
            if ($missing !== []) {
                throw new UpdateException('The package misses signed files (' . (string)array_key_first($missing) . '). Nothing was installed.');
            }
        } finally {
            $archive->close();
        }
    }

    /** '' when the installed plugin is the expected version and its parts are in place, otherwise what is wrong */
    private function health(string $version): string
    {
        [$code, $out] = ($this->run)([self::PHP, $this->core . '/bin/sslplugin.php', 'version']);
        // the version command says "X.Y.Z (PHP 8.4.28)"
        if ($code !== 0 || strtok(trim($out), " \n") !== $version) {
            return 'Version ' . $version . ' did not start after the install (' . self::short($out) . ').';
        }
        [$code, $out] = ($this->run)([self::PHP, '-l', $this->core . '/bin/scheduler.php']);
        if ($code !== 0) {
            return 'The scheduler of version ' . $version . ' does not load.';
        }
        foreach (['/packaging/install.sh', '/bin/update.php', '/assets/sslplugin.css'] as $part) {
            if (!is_file($this->core . $part)) {
                return 'Version ' . $version . ' is incomplete after the install (' . ltrim($part, '/') . ').';
            }
        }

        return '';
    }

    /** Installs a kept copy with its own installer; '' when it is back and healthy */
    private function reinstall(string $copy, string $version): string
    {
        if (!is_file($copy . '/packaging/install.sh')) {
            return 'The kept copy has no installer.';
        }
        [$code, $out] = ($this->run)(['bash', $copy . '/packaging/install.sh']);
        if ($code !== 0) {
            return 'The installer of version ' . $version . ' stopped: ' . self::short($out);
        }

        return $this->health($version);
    }

    private function clean(string $stage): void
    {
        ($this->run)(['rm', '-rf', $stage]);
    }

    /** The version in the folder this updater manages (the running copy, unless the folder is elsewhere) */
    private function installedVersion(): string
    {
        $file = $this->core . '/VERSION';

        return is_file($file) ? trim((string)file_get_contents($file)) : Version::current();
    }

    private function backupVersion(): string
    {
        $file = $this->work . '/backup/VERSION';

        return is_file($file) && is_file($this->work . '/backup/packaging/install.sh') ? trim((string)file_get_contents($file)) : '';
    }

    private function isNewer(string $version): bool
    {
        $installed = $this->installedVersion();

        return preg_match('/^\d+\.\d+\.\d+/', $installed) === 1 && version_compare($version, $installed, '>');
    }

    /** @return resource|null held until the object is gone */
    private function lock(): mixed
    {
        if (!is_dir($this->work) && !@mkdir($this->work, 0700, true)) {
            return null;
        }
        $handle = @fopen($this->work . '/lock', 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            return null;
        }
        $this->lockHandle = $handle;

        return $handle;
    }

    /** @var resource|null */
    private mixed $lockHandle = null;

    private function running(): bool
    {
        $handle = @fopen($this->work . '/lock', 'c');
        if ($handle === false) {
            return false;
        }
        $free = flock($handle, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return !$free && $this->lockHandle === null;
    }

    /** @return array{ok:bool,message:string,from:string,to:string} */
    private function finish(bool $ok, string $message, string $from, string $to, int $now, bool $changed, bool $record = true): array
    {
        $result = ['ok' => $ok, 'message' => $message, 'from' => $from, 'to' => $to];
        if ($record) { // a refusal before anything was tried keeps the last real result on the WHM page
            $this->remember(['last' => $result + ['at' => $now, 'changed' => $changed]]);
        }
        if ($this->lockHandle !== null) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);
            $this->lockHandle = null;
        }

        return $result;
    }

    /** @param array<string,mixed> $values */
    private function remember(array $values): void
    {
        $data = is_file($this->stateFile) ? json_decode((string)@file_get_contents($this->stateFile), true) : null;
        $data = array_merge(is_array($data) ? $data : [], $values);
        unset($data['installed'], $data['running'], $data['available'], $data['backup']);
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $temp = $this->stateFile . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, (string)json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false) {
            @chmod($temp, 0600);
            @rename($temp, $this->stateFile);
        }
    }

    private static function short(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), static fn (string $l): bool => $l !== ''));
        $last  = $lines === [] ? 'no output' : (string)end($lines);

        return mb_substr($last, 0, 300);
    }
}
