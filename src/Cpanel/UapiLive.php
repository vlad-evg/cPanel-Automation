<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * UAPI through the live API object of the cPanel page that is being shown (the CPANEL class of cpanel.php).
 */
final class UapiLive implements Uapi
{
    /** @param object $cpanel the CPANEL object of the running page */
    public function __construct(private readonly object $cpanel)
    {
    }

    public function call(string $module, string $function, array $arguments = []): mixed
    {
        $call = $module . '::' . $function;
        try {
            $answer = $this->cpanel->uapi($module, $function, array_map(static fn ($v): string => is_bool($v) ? (string)(int)$v : (string)$v, $arguments));
        } catch (\Throwable $e) {
            throw new UapiException($call, [], 'cPanel could not complete ' . $call . '.');
        }

        return UapiException::unwrap($call, is_array($answer) ? ($answer['cpanelresult']['result'] ?? null) : null);
    }
}
