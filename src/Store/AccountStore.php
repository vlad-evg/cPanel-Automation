<?php

declare(strict_types=1);

namespace SslPlugin\Store;

/**
 * The account's own data: one JSON file in a private folder of its home directory.
 *
 *   ~/.sslplugin/            0700, owned by the account
 *   ~/.sslplugin/store.json  0600
 *   ~/.sslplugin/store.lock  0600, taken for every read and change
 *
 * Runs as the account only. Root never opens this folder: a path inside a home directory can be
 * swapped for a link by its owner, and following it as root would be a way to read or damage other files.
 * Changes are written to a new file and moved into place, so a crash leaves the old data or the new, never half.
 */
final class AccountStore
{
    public const DIR_NAME = '.sslplugin';

    private string $dir;
    private string $file;
    private string $lockFile;

    /**
     * @param string $home    the account's home directory
     * @param string $serverId ServerId::current() of this server
     * @param int    $lockWait seconds to wait for another run before giving up
     */
    public function __construct(string $home, private readonly string $serverId, private readonly int $lockWait = 20)
    {
        $home = rtrim($home, '/');
        if ($home === '' || !is_dir($home)) {
            throw new StoreException('The home directory of the account was not found.', StoreException::IO);
        }
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            throw new StoreException('Account data is never opened as root.', StoreException::UNSAFE);
        }
        $this->dir      = $home . '/' . self::DIR_NAME;
        $this->file     = $this->dir . '/store.json';
        $this->lockFile = $this->dir . '/store.lock';
    }

    public function directory(): string
    {
        return $this->dir;
    }

    /** The current content. An account that never used the plugin gets an empty store; nothing is created. */
    public function read(): StoreData
    {
        if (!file_exists($this->dir) && !is_link($this->dir)) {
            return new StoreData($this->serverId);
        }
        $this->checkDirectory();
        $lock = $this->lock(LOCK_SH);
        try {
            return $this->load();
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Change the store. The callback gets the current content under an exclusive lock; what it leaves
     * in it is saved. Its return value is passed back. If it throws, nothing is saved.
     *
     * @template T
     * @param callable(StoreData):T $change
     * @return T
     */
    public function update(callable $change): mixed
    {
        $this->prepareDirectory();
        $lock = $this->lock(LOCK_EX);
        try {
            $data   = $this->load();
            $moved  = $this->isFromAnotherServer($data);
            $result = $change($data);
            if (!$moved) {
                $data->serverId = $this->serverId;
            }
            $this->save($data);

            return $result;
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * The account owner confirmed that this server now looks after the certificates: the store becomes this
     * server's, and every issued certificate is looked at again (is its key here, does the website serve it).
     */
    public function claim(): void
    {
        $this->prepareDirectory();
        $lock = $this->lock(LOCK_EX);
        try {
            $data = $this->load();
            foreach ($data->all() as $record) {
                if ($record->stage === 'issued') {
                    $record->unseenSince = time();
                    $data->put($record);
                }
            }
            $data->serverId = $this->serverId;
            $this->save($data);
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * True when the data was last written on another server (account moved or restored from a backup).
     * It stays that way, and everything automatic is paused, until claim() is called.
     */
    public function isFromAnotherServer(StoreData $data): bool
    {
        return $data->serverId !== '' && $data->all() !== [] && !hash_equals($data->serverId, $this->serverId);
    }

    private function load(): StoreData
    {
        if (!file_exists($this->file) && !is_link($this->file)) {
            return new StoreData($this->serverId);
        }
        if (is_link($this->file) || !is_file($this->file)) {
            throw new StoreException('The certificate data file of this account is not a regular file.', StoreException::UNSAFE);
        }
        $json = @file_get_contents($this->file);
        if ($json === false) {
            throw new StoreException('The certificate data of this account could not be read.', StoreException::IO);
        }
        if (trim($json) === '') {
            return new StoreData($this->serverId);
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new StoreException('The certificate data of this account is damaged. It was left untouched.', StoreException::CORRUPT);
        }

        return StoreData::fromArray($data);
    }

    private function save(StoreData $data): void
    {
        $json = json_encode($data->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $temp = $this->dir . '/store.' . bin2hex(random_bytes(6)) . '.tmp';
        $old  = umask(0077);
        try {
            $handle = @fopen($temp, 'xb');
            if ($handle === false) {
                throw new StoreException('The certificate data of this account could not be saved.', StoreException::IO);
            }
            $ok = fwrite($handle, $json . "\n") !== false && fflush($handle) && (!function_exists('fsync') || fsync($handle));
            fclose($handle);
            if (!$ok || !@rename($temp, $this->file)) {
                @unlink($temp);
                throw new StoreException('The certificate data of this account could not be saved (disk full or over quota?).', StoreException::IO);
            }
        } finally {
            umask($old);
        }
    }

    private function prepareDirectory(): void
    {
        if (!file_exists($this->dir) && !is_link($this->dir)) {
            $old = umask(0077);
            $ok  = @mkdir($this->dir, 0700);
            umask($old);
            if (!$ok && !is_dir($this->dir)) {
                throw new StoreException('The plugin folder could not be created in the home directory.', StoreException::IO);
            }
        }
        $this->checkDirectory();
    }

    private function checkDirectory(): void
    {
        if (is_link($this->dir) || !is_dir($this->dir)) {
            throw new StoreException('The plugin folder in the home directory is not a real folder.', StoreException::UNSAFE);
        }
        if (function_exists('posix_geteuid') && fileowner($this->dir) !== posix_geteuid()) {
            throw new StoreException('The plugin folder in the home directory belongs to another user.', StoreException::UNSAFE);
        }
        if ((fileperms($this->dir) & 0077) !== 0 && !@chmod($this->dir, 0700)) {
            throw new StoreException('The plugin folder in the home directory is open to other users.', StoreException::UNSAFE);
        }
    }

    /** @return resource */
    private function lock(int $mode)
    {
        if (is_link($this->lockFile)) {
            throw new StoreException('The lock file of this account is not a regular file.', StoreException::UNSAFE);
        }
        $old    = umask(0077);
        $handle = @fopen($this->lockFile, 'cb');
        umask($old);
        if ($handle === false) {
            throw new StoreException('The certificate data of this account could not be locked.', StoreException::IO);
        }
        $deadline = microtime(true) + $this->lockWait;
        while (!flock($handle, $mode | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                fclose($handle);
                throw new StoreException('Another certificate task of this account is still running. Please try again in a minute.', StoreException::BUSY);
            }
            usleep(100000);
        }

        return $handle;
    }

    /** @param resource $handle */
    private function unlock($handle): void
    {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
