<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

/** Sends one plain-text e-mail. Implementations never throw: a mail that cannot be sent is tried again later. */
interface Mailer
{
    /** @param string[] $copies further recipients, already checked addresses */
    public function send(string $to, string $subject, string $body, array $copies = []): bool;
}
