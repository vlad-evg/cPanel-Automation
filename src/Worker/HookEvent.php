<?php

declare(strict_types=1);

namespace SslPlugin\Worker;

/**
 * What the plugin does when cPanel reports a change to an account (Standardized Hooks). It only decides how the
 * scheduler is started; the work itself is done by the scheduler and the account's own job, as on every run.
 *
 *   account removed                  -> the account leaves the overview at once
 *   account modified (also renamed)  -> the old name leaves the overview, the account's job runs and looks at its websites
 *   domain or subdomain removed      -> the account's job runs and looks at its websites
 *   account restored or transferred  -> the account's job runs (it finds the certificates "moved from another server")
 *
 * Everything here would also happen without the hooks, only later: the scheduler drops accounts that are gone on
 * its next run, and a certificate whose website is gone is noticed by the daily look.
 */
final class HookEvent
{
    /** the events the hook script is registered for: category, event, stage */
    public const EVENTS = [
        ['Whostmgr', 'Accounts::Remove', 'post'],
        ['Whostmgr', 'Accounts::Modify', 'post'],
        ['Whostmgr', 'Domain::unpark', 'post'],
        ['Whostmgr', 'Domain::delsubdomain', 'post'],
        ['PkgAcct', 'Restore', 'post'],
    ];

    /** seconds the scheduler waits after a domain change, so cPanel has finished its own clean-up */
    public const DOMAIN_DELAY = 15;
    public const RESTORE_DELAY = 5;

    /**
     * @param mixed $input what cPanel passed to the hook script, decoded
     * @return string[]|null arguments for the scheduler, or null when there is nothing to do
     */
    public static function plan(mixed $input): ?array
    {
        if (!is_array($input) || !is_array($input['context'] ?? null)) {
            return null;
        }
        $event = (string)($input['context']['category'] ?? '') . ' ' . (string)($input['context']['event'] ?? '');
        if (($input['context']['stage'] ?? '') !== 'post') {
            return null;
        }
        $data = is_array($input['data'] ?? null) ? $input['data'] : [];
        $user = self::name($data['user'] ?? null);
        $new  = self::name($data['newuser'] ?? null);

        switch ($event) {
            case 'Whostmgr Accounts::Remove':
                return $user !== '' ? ['--gone=' . $user] : null;

            case 'Whostmgr Accounts::Modify':
                $now = $new !== '' ? $new : $user;
                if ($now === '') {
                    return null;
                }

                return array_merge($user !== '' && $user !== $now ? ['--gone=' . $user] : [], ['--only=' . $now, '--sites']);

            case 'Whostmgr Domain::unpark':
            case 'Whostmgr Domain::delsubdomain':
                return $user !== '' ? ['--only=' . $user, '--sites', '--delay=' . self::DOMAIN_DELAY] : null;

            case 'PkgAcct Restore':
                $now = $new !== '' ? $new : $user;

                // without a usable name every account is run once: the restored one is among them
                return $now !== '' ? ['--only=' . $now, '--delay=' . self::RESTORE_DELAY] : ['--now'];
        }

        return null;
    }

    /** A cPanel account name, or '' when the value is not one. */
    public static function name(mixed $value): string
    {
        return is_string($value) && preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $value) === 1 && $value !== 'system' && $value !== 'root' ? $value : '';
    }

    /**
     * The list cPanel reads to register the hook script (its --describe answer).
     *
     * @return array<int,array<string,string>>
     */
    public static function describe(string $script): array
    {
        $rows = [];
        foreach (self::EVENTS as [$category, $event, $stage]) {
            $rows[] = ['category' => $category, 'event' => $event, 'stage' => $stage, 'hook' => $script . ' --run', 'exectype' => 'script'];
        }

        return $rows;
    }
}
