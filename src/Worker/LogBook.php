<?php

declare(strict_types=1);

namespace SslPlugin\Worker;

/**
 * The server's copy of the accounts' activity logs, kept by root for the WHM log page:
 * /var/cpanel/sslplugin/logs/<account>.json (0600, folder 0700), plus "_server" for the scheduler's own notes.
 *
 * The entries come from what an account's run printed, so they are cut down to known fields, plain values and
 * sane sizes before they are kept, exactly like the overview (Index). Root never opens the account's own log.
 */
final class LogBook
{
    public const DIR    = '/var/cpanel/sslplugin/logs';
    public const SERVER = '_server';

    private const KEEP       = 500;
    private const DAYS       = 30;
    private const PER_REPORT = 200;
    private const LEVELS     = ['info', 'warning', 'error'];
    private const KINDS      = ['gateway', 'note'];

    /**
     * @param mixed $entries what the account's run printed under "log", decoded
     * @return array<int,array<string,mixed>> entries safe to keep and to show
     */
    public static function clean(mixed $entries, ?int $now = null, int $max = self::PER_REPORT): array
    {
        $now ??= time();
        $out   = [];
        foreach (array_slice(is_array($entries) ? array_values($entries) : [], -$max) as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || !preg_match('/^[0-9a-f]{12}$/', $entry['id'])) {
                continue;
            }
            $time = (int)($entry['t'] ?? 0);
            if ($time < $now - self::DAYS * 86400 || $time > $now + 300) {
                continue;
            }
            $trace = is_string($entry['trace'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $entry['trace']) ? $entry['trace'] : '';
            $out[] = [
                'id'      => $entry['id'],
                't'       => $time,
                'kind'    => in_array($entry['kind'] ?? '', self::KINDS, true) ? $entry['kind'] : 'note',
                'level'   => in_array($entry['level'] ?? '', self::LEVELS, true) ? $entry['level'] : 'info',
                'what'    => self::plain($entry['what'] ?? '', 200),
                'status'  => max(0, min(999, (int)($entry['status'] ?? 0))),
                'seconds' => max(0.0, min(600.0, round((float)($entry['seconds'] ?? 0), 2))),
                'trace'   => $trace,
                'text'    => self::plain($entry['text'] ?? '', 300),
            ];
        }

        return $out;
    }

    /**
     * Adds new entries to an account's copy: known ones (same id) are not added twice, old ones fall off.
     *
     * @param array<int,array<string,mixed>> $entries cleaned
     */
    public static function merge(string $account, array $entries, string $dir = self::DIR, ?int $now = null): bool
    {
        if (!self::isAccount($account)) {
            return false;
        }
        $now ??= time();
        $kept  = [];
        foreach (array_merge(self::load($dir, $account), $entries) as $entry) {
            if ((int)$entry['t'] >= $now - self::DAYS * 86400) {
                $kept[$entry['id']] = $entry;
            }
        }
        $kept = array_values($kept);
        usort($kept, static fn (array $a, array $b): int => $a['t'] <=> $b['t']);

        return self::write($dir, $account, array_slice($kept, -self::KEEP));
    }

    /** The scheduler's own note, for example an account's run that gave no answer in time. */
    public static function server(string $level, string $text, string $dir = self::DIR, ?int $now = null): bool
    {
        $now ??= time();

        return self::merge(self::SERVER, self::clean([['id' => bin2hex(random_bytes(6)), 't' => $now, 'kind' => 'note', 'level' => $level, 'what' => $text]], $now), $dir, $now);
    }

    /**
     * Takes away the copies of accounts that are no longer on the server.
     *
     * @param array<string,mixed> $keep account names as keys
     */
    public static function prune(array $keep, string $dir = self::DIR): void
    {
        foreach (self::accounts($dir) as $account) {
            if ($account !== self::SERVER && !isset($keep[$account])) {
                @unlink(self::file($dir, $account));
            }
        }
    }

    public static function forget(string $account, string $dir = self::DIR): void
    {
        if (self::isAccount($account) && $account !== self::SERVER) {
            @unlink(self::file($dir, $account));
        }
    }

    /** @return string[] the accounts with a log, "_server" included, sorted */
    public static function accounts(string $dir = self::DIR): array
    {
        $out = [];
        foreach (glob(rtrim($dir, '/') . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            if (self::isAccount($name)) {
                $out[] = $name;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * Entries for the page, newest first, each with its account.
     *
     * @return array<int,array<string,mixed>>
     */
    public static function read(string $dir = self::DIR, string $account = '', bool $problemsOnly = false, int $max = 300): array
    {
        $all = [];
        foreach ($account !== '' ? [$account] : self::accounts($dir) as $name) {
            foreach (self::load($dir, $name) as $entry) {
                if ($problemsOnly && $entry['level'] === 'info') {
                    continue;
                }
                $all[] = ['account' => $name] + $entry;
            }
        }
        usort($all, static fn (array $a, array $b): int => [$b['t'], $b['id']] <=> [$a['t'], $a['id']]);

        return array_slice($all, 0, $max);
    }

    public static function isAccount(string $name): bool
    {
        return $name === self::SERVER || preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $name) === 1;
    }

    /** @return array<int,array<string,mixed>> */
    private static function load(string $dir, string $account): array
    {
        if (!self::isAccount($account)) {
            return [];
        }
        $file = self::file($dir, $account);
        $data = is_file($file) && !is_link($file) ? json_decode((string)@file_get_contents($file), true) : null;

        // the copy was cleaned when it was kept; cleaning again costs little and keeps a hand-edited file harmless
        return self::clean(is_array($data) ? $data : [], null, self::KEEP);
    }

    /** @param array<int,array<string,mixed>> $entries */
    private static function write(string $dir, string $account, array $entries): bool
    {
        $dir = rtrim($dir, '/');
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            return false;
        }
        $file = self::file($dir, $account);
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($entries, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false || @file_put_contents($temp, $json, LOCK_EX) === false) {
            return false;
        }
        @chmod($temp, 0600);
        if (!@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    private static function file(string $dir, string $account): string
    {
        return rtrim($dir, '/') . '/' . $account . '.json';
    }

    private static function plain(mixed $value, int $max): string
    {
        return is_scalar($value) ? mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$value)), 0, $max) : '';
    }
}
