<?php

declare(strict_types=1);

namespace SslPlugin\Update;

/**
 * A signed release description (release.json), checked before anything else is believed (CP-21).
 *
 * release.json, made and signed by tools/release.js on the release manager's machine:
 *   format 1, product "sslplugin-cpanel", version, released, notes, min_php,
 *   asset (the ZIP's file name), size, sha256, files (path in the ZIP -> SHA-256 of the file)
 * release.json.sig: {"key": "<key name>", "sig": "<base64 Ed25519 signature of release.json's exact bytes>"}
 *
 * The same key pair signs the WHMCS module's releases (Q-05), so the product name is part of the signed data:
 * a release of another product is never installed here, even with a valid signature.
 */
final class Release
{
    public const PRODUCT  = 'sslplugin-cpanel';
    public const FORMAT   = 1;
    public const MAX_SIZE = 50 * 1024 * 1024;

    /** @param array<string,mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    /**
     * @param string[] $trustedKeys base64 raw Ed25519 public keys
     * @throws UpdateException when the description is not signed by a trusted key or is not one of this product
     * @throws SignatureUnavailableException when this PHP cannot check a signature
     */
    /** What a cPanel release must hold */
    public const NEEDED = ['VERSION', 'packaging/install.sh', 'src/Autoload.php', 'bin/update.php'];

    /**
     * @param string[] $trustedKeys base64 raw Ed25519 public keys
     * @param string $product the product this plugin is (another panel's release is refused)
     * @param string $packageType 'zip' or 'tar.gz': the only kind of package accepted
     * @param string[] $needed files a complete package of this product holds
     */
    public static function verified(string $json, string $signatureFile, array $trustedKeys, string $product = self::PRODUCT, string $packageType = 'zip', array $needed = self::NEEDED): self
    {
        $sig = json_decode($signatureFile, true);
        if (!is_array($sig) || !is_string($sig['sig'] ?? null) || !Signature::verify($json, $sig['sig'], $trustedKeys)) {
            throw new UpdateException('The release is not signed with a trusted key. Nothing was installed.');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['format'] ?? null) !== self::FORMAT) {
            throw new UpdateException('The release description has a format this version does not know. Please update by hand.');
        }
        if (($data['product'] ?? null) !== $product) {
            throw new UpdateException('The signed release is for another product. Nothing was installed.');
        }
        $version = $data['version'] ?? null;
        $asset   = $data['asset'] ?? null;
        $size    = $data['size'] ?? null;
        $sha     = $data['sha256'] ?? null;
        $files   = $data['files'] ?? null;
        if (!is_string($version) || !preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}(-[a-z0-9.]{1,20})?$/', $version)
            || !is_string($asset) || !preg_match('/^[A-Za-z0-9._-]{1,100}\.' . preg_quote($packageType, '/') . '$/', $asset)
            || !is_int($size) || $size < 1 || $size > self::MAX_SIZE
            || !is_string($sha) || !preg_match('/^[0-9a-f]{64}$/', $sha)
            || !is_array($files) || $files === []) {
            throw new UpdateException('The release description is incomplete. Nothing was installed.');
        }
        foreach ($files as $path => $hash) {
            if (!self::safePath((string)$path) || !is_string($hash) || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
                throw new UpdateException('The release names a file it may not contain. Nothing was installed.');
            }
        }
        foreach ($needed as $file) {
            if (!isset($files[$file])) {
                throw new UpdateException('The release is not a complete plugin (' . $file . ' is missing). Nothing was installed.');
            }
        }

        return new self($data);
    }

    /** A relative path below the package root: no "..", no absolute path, no backslash, no control characters */
    public static function safePath(string $path): bool
    {
        return $path !== '' && strlen($path) <= 300
            && preg_match('#^[A-Za-z0-9._@+-]+(/[A-Za-z0-9._@+-]+)*$#', $path) === 1
            && !preg_match('#(^|/)\.\.?(/|$)#', $path);
    }

    public function version(): string
    {
        return (string)$this->data['version'];
    }

    public function notes(): string
    {
        return is_string($this->data['notes'] ?? null) ? $this->data['notes'] : '';
    }

    public function released(): string
    {
        return is_string($this->data['released'] ?? null) ? $this->data['released'] : '';
    }

    public function asset(): string
    {
        return (string)$this->data['asset'];
    }

    public function size(): int
    {
        return (int)$this->data['size'];
    }

    public function sha256(): string
    {
        return (string)$this->data['sha256'];
    }

    /** @return array<string,string> path -> SHA-256 */
    public function files(): array
    {
        return $this->data['files'];
    }

    public function minPhp(): string
    {
        return is_string($this->data['min_php'] ?? null) ? $this->data['min_php'] : '';
    }

    /** True when this release is newer than the installed version; an equal or older one is never installed */
    public function newerThan(string $installed): bool
    {
        return preg_match('/^\d+\.\d+\.\d+/', $installed) === 1 && version_compare($this->version(), $installed, '>');
    }
}
