<?php

declare(strict_types=1);

use SslPlugin\Alert\SendmailMailer;

/*
 * The sender of an alert mail: the user the job runs as, or an address the panel gives.
 */

/** a stand-in for sendmail that writes down how it was called and what it was given */
$fake = static function (): array {
    // not the temp folder: servers often forbid running programs from there
    $home = (string)getenv('HOME');
    $dir  = (is_dir($home) && is_writable($home) ? $home : sys_get_temp_dir()) . '/sslplugin-mail-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);
    $bin = $dir . '/sendmail';
    file_put_contents($bin, "#!/bin/sh\necho \"\$@\" > '$dir/args'\ncat > '$dir/message'\n");
    chmod($bin, 0700);

    return [$bin, $dir];
};
$clean = static function (string $dir): void {
    array_map('unlink', (array)glob($dir . '/*'));
    rmdir($dir);
};

return [
    'mail: an address of its own is the sender and takes the bounces' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin, 'support@host.tld'))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i -f support@host.tld', trim((string)file_get_contents($dir . '/args')));
        same(true, str_contains((string)file_get_contents($dir . '/message'), '<support@host.tld>'));
        $clean($dir);
    },
    'mail: without one the job\'s own user is the sender, as before' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i', trim((string)file_get_contents($dir . '/args')));
        $clean($dir);
    },
    'mail: an address that is not one is ignored' => static function () use ($fake, $clean): void {
        [$bin, $dir] = $fake();
        same(true, (new SendmailMailer('Hosting Co', $bin, "x@y.tld\nBcc: z@y.tld"))->send('a@b.tld', 'Subject', 'Body'));
        same('-t -i', trim((string)file_get_contents($dir . '/args')));
        same(false, str_contains((string)file_get_contents($dir . '/message'), 'z@y.tld'));
        $clean($dir);
    },
];
