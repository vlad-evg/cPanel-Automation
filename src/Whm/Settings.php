<?php

declare(strict_types=1);

namespace SslPlugin\Whm;

use SslPlugin\Config;

/**
 * The server-wide settings a hosting provider makes in WHM, checked and written by root.
 * The file is world-readable on purpose (every account's pages read it), so nothing secret ever goes in.
 */
final class Settings
{
    public const DEFAULTS = ['environment' => 'production', 'brand_name' => '', 'accent_colour' => '', 'support_url' => '', 'renewal_url' => '', 'alerts' => 'on', 'alert_copy' => '', 'logo' => '', 'dns_email_hours' => '8', 'wildcard_dns_email_minutes' => '65', 'updates' => 'notify'];

    /** @return array<string,string> what is saved now, with defaults for what is missing */
    public static function current(string $file = Config::FILE): array
    {
        $data   = is_readable($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $values = self::DEFAULTS;
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if (isset($values[$key]) && is_string($value)) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /**
     * @param array<string,mixed> $form the posted fields
     * @return array{values:array<string,string>,errors:array<string,string>} values are what would be saved;
     *         the logo is never taken from the form (WhmApp sets it after checking the uploaded picture)
     */
    public static function fromForm(array $form): array
    {
        $text   = static fn (string $key): string => is_string($form[$key] ?? null) ? trim($form[$key]) : '';
        $errors = [];
        $values = self::DEFAULTS;

        $values['environment'] = $text('environment') === 'sandbox' ? 'sandbox' : 'production';

        $values['brand_name'] = $text('brand_name');
        if (mb_strlen($values['brand_name']) > 60 || preg_match('/[<>"\x00-\x1f\x7f]/', $values['brand_name'])) {
            $errors['brand_name'] = 'Up to 60 characters, without < > or quotes.';
        }

        $values['accent_colour'] = strtolower($text('accent_colour'));
        if ($values['accent_colour'] !== '' && !preg_match('/^#[0-9a-f]{6}$/', $values['accent_colour'])) {
            $errors['accent_colour'] = 'A colour looks like #2563eb. Leave it empty for the default.';
        }

        foreach (['support_url' => 'support page', 'renewal_url' => 'renewal page'] as $key => $what) {
            $values[$key] = $text($key);
            if ($values[$key] !== '' && (strlen($values[$key]) > 300 || !preg_match('#^https://[A-Za-z0-9.-]+(:[0-9]+)?(/[^\s"\'<>]*)?$#', $values[$key]))) {
                $errors[$key] = 'The address of the ' . $what . ' must start with https:// and contain no spaces or quotes.';
            }
        }

        // a form without the alert fields (an older page left open) changes nothing about them
        $values['alerts'] = !isset($form['alerts_shown']) || $text('alerts') === 'on' ? 'on' : 'off';
        $values['alert_copy'] = $text('alert_copy');
        if ($values['alert_copy'] !== '' && \SslPlugin\Alert\SendmailMailer::address($values['alert_copy']) === '') {
            $errors['alert_copy'] = 'Please enter one e-mail address, or leave it empty.';
        }

        // new versions: only shown in WHM (default), or installed by the daily check; an older form keeps the default
        $values['updates'] = isset($form['updates_shown']) && $text('updates') === 'auto' ? 'auto' : 'notify';

        // a form without these fields (an older page left open) keeps the defaults
        foreach (['dns_email_hours' => [72, 'hours, from 1 to 72'], 'wildcard_dns_email_minutes' => [4320, 'minutes, from 1 to 4320']] as $key => [$max, $what]) {
            if (!isset($form[$key])) {
                continue;
            }
            $values[$key] = $text($key);
            if (!preg_match('/^[0-9]{1,4}$/', $values[$key]) || (int)$values[$key] > $max) {
                $errors[$key] = 'A whole number of ' . $what . ', or 0 to never change to an approval e-mail.';
            } else {
                $values[$key] = (string)(int)$values[$key];
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * Saves checked values: new file first, then swapped in, so the pages never read half a file.
     *
     * @param array<string,string> $values from fromForm(), with no errors
     */
    public static function save(array $values, string $file = Config::FILE): bool
    {
        $values = array_intersect_key($values, self::DEFAULTS) + self::DEFAULTS;
        $dir    = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            return false;
        }
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, (string)json_encode($values, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false) {
            return false;
        }
        @chmod($temp, 0644);
        if (!@rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }
}
