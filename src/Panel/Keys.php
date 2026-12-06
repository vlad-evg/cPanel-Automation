<?php

declare(strict_types=1);

namespace SslPlugin\Panel;

/**
 * The panel's own storage of private keys. The key text never leaves it except to build a request or to
 * install a certificate.
 */
interface Keys
{
    /**
     * @return array{id:string,type:string,created:int}
     * @throws PanelException
     */
    public function newKey(string $type = KeyTypes::DEFAULT, string $forName = ''): array;

    /**
     * The private key in PEM. Sensitive: use it, pass it on, never log or store it.
     *
     * @throws PanelException
     */
    public function keyText(string $keyId): string;

    public function keyExists(string $keyId): bool;

    /**
     * Looks through the private keys kept in the panel for the one a certificate was issued for, whoever put
     * it there. Null when the panel has no such key.
     *
     * @param string[] $certificates PEM; the first one that has a key wins
     * @return array{id:string,text:string}|null
     */
    public function findKeyFor(array $certificates, int $limit = 60): ?array;

    /**
     * Removes the plugin's own keys and requests that nothing needs any more.
     *
     * @param string[] $ownKeyIds keys the plugin created
     * @param string[] $ownCsrIds requests the plugin created
     * @param string[] $keep      keys still referred to by a record
     * @param string[] $keepCsrs  requests still referred to by a record
     * @return array{keys:string[],csrs:string[]} what was removed
     */
    public function cleanup(array $ownKeyIds, array $ownCsrIds, array $keep, array $keepCsrs = []): array;
}
