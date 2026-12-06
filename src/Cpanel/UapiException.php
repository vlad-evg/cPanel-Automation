<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

final class UapiException extends \SslPlugin\Panel\PanelException
{
    /** @param string[] $errors cPanel's own error lines */
    public function __construct(public readonly string $call, public readonly array $errors, string $message = '')
    {
        parent::__construct($message !== '' ? $message : ($errors !== [] ? implode(' ', $errors) : 'cPanel did not complete ' . $call . '.'));
    }

    /**
     * Turns a decoded UAPI answer into its data, or throws.
     *
     * @param mixed $result the "result" object of the answer
     */
    public static function unwrap(string $call, mixed $result): mixed
    {
        if (!is_array($result)) {
            throw new self($call, [], 'cPanel gave no usable answer to ' . $call . '.');
        }
        if ((int)($result['status'] ?? 0) !== 1) {
            $errors = array_values(array_filter(array_map('strval', (array)($result['errors'] ?? [])), static fn (string $e): bool => trim($e) !== ''));
            throw new self($call, $errors);
        }

        return $result['data'] ?? null;
    }
}
