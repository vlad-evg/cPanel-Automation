<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

/**
 * Hands the mail to the server's own mail system, as the cPanel account the job runs as. Nothing leaves through a
 * third party, and the hosting provider's mail rules (limits, signing, relays) apply as for any mail of the account.
 */
final class SendmailMailer implements Mailer
{
    public function __construct(
        /** shown as the sender's name; the address is the account's own on this server */
        private readonly string $fromName = '',
        private readonly string $binary = '/usr/sbin/sendmail',
        /**
         * the sender's address, for a panel whose job runs as a system user nobody can write to (Plesk);
         * empty = the user the job runs as, on this server
         */
        private readonly string $fromAddress = '',
    ) {
    }

    public function send(string $to, string $subject, string $body, array $copies = []): bool
    {
        $to     = self::address($to);
        $copies = array_values(array_filter(array_map([self::class, 'address'], $copies), static fn (string $a): bool => $a !== '' && $a !== $to));
        if ($to === '' || !is_executable($this->binary)) {
            return false;
        }
        $user = function_exists('posix_getpwuid') ? (string)(posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $host = (string)gethostname();
        $from = preg_match('/^[a-z0-9._-]+$/i', $user) && preg_match('/^[a-z0-9.-]+$/i', $host) ? $user . '@' . $host : '';
        $own  = self::address($this->fromAddress);
        $from = $own !== '' ? $own : $from;

        $headers = ['To: ' . $to];
        if ($copies !== []) {
            $headers[] = 'Cc: ' . implode(', ', $copies);
        }
        if ($from !== '') {
            $name      = self::line($this->fromName);
            $headers[] = 'From: ' . ($name !== '' ? self::encode($name) . ' <' . $from . '>' : $from);
        }
        $headers[] = 'Subject: ' . self::encode(self::line($subject));
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: text/plain; charset=UTF-8';
        $headers[] = 'Content-Transfer-Encoding: 8bit';
        $headers[] = 'Auto-Submitted: auto-generated';
        $headers[] = 'X-Auto-Response-Suppress: All';

        $message = implode("\n", $headers) . "\n\n" . str_replace(["\r\n", "\r"], "\n", $body) . "\n";
        // with an address of its own the mail also bounces to it, not to the system user
        $command = $own !== '' ? [$this->binary, '-t', '-i', '-f', $own] : [$this->binary, '-t', '-i'];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        fwrite($pipes[0], $message);
        fclose($pipes[0]);

        return proc_close($process) === 0;
    }

    /** One checked address, or '' when the text is not one. Line breaks can never reach a header. */
    public static function address(string $text): string
    {
        $text = trim($text);

        return strlen($text) <= 200 && !preg_match('/[\r\n,;<>"\s]/', $text) && filter_var($text, FILTER_VALIDATE_EMAIL) !== false ? $text : '';
    }

    private static function line(string $text): string
    {
        return trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
    }

    private static function encode(string $text): string
    {
        if (preg_match('/^[\x20-\x7e]*$/', $text) && !preg_match('/[<>"@,;:\\\\]/', $text)) {
            return $text;
        }

        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }
}
