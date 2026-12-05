<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * One call to cPanel's UAPI as the account. Two ways lead there: the live API of a page that is being
 * shown (UapiLive) and the uapi command for background runs (UapiCli). Services only know this interface.
 */
interface Uapi
{
    /**
     * @param array<string,scalar> $arguments
     * @return mixed the "data" part of the answer
     * @throws UapiException when cPanel reports a failure or cannot be reached
     */
    public function call(string $module, string $function, array $arguments = []): mixed;
}
