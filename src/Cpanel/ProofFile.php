<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The validation file a certificate authority looks for on the website:
 *   <website folder>/.well-known/pki-validation/<name given by the authority>
 *
 * Runs as the account. It writes only inside the account's home directory, never through a link that leads
 * out of it, and only a file name of plain letters, digits, dots, dashes and underscores.
 */
final class ProofFile implements \SslPlugin\Panel\ProofFiles
{
    public const FOLDER = '.well-known/pki-validation';

    private readonly string $home;

    public function __construct(string $home)
    {
        $real       = realpath($home);
        $this->home = $real === false ? '' : rtrim($real, '/');
    }

    /**
     * Writes the file (or leaves it when it is already there with this content).
     *
     * @return string the full path of the file
     * @throws ProofException with a reason the customer can read
     */
    public function place(string $websiteFolder, string $fileName, string $content): string
    {
        $folder = $this->folderFor($websiteFolder, $fileName, true);
        $path   = $folder . '/' . $fileName;
        if (is_link($path)) {
            throw new ProofException('The validation file on the website is a link, so it was left alone.');
        }
        if (is_file($path) && @file_get_contents($path) === $content) {
            return $path;
        }

        $temp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temp, $content, LOCK_EX) === false || !@chmod($temp, 0644) || !@rename($temp, $path)) {
            @unlink($temp);
            throw new ProofException('The validation file could not be written to the website folder (is the disk full or the folder read-only?).');
        }

        return $path;
    }

    /** Deletes a file this class placed earlier. Anything that is not a validation file inside the home directory is left alone. */
    public function remove(string $path): void
    {
        $folder = dirname($path);
        $real   = realpath($folder);
        if ($this->home === '' || $real === false || !str_starts_with($real . '/', $this->home . '/') || !str_ends_with($real, '/' . self::FOLDER)) {
            return;
        }
        if (!self::safeName(basename($path)) || is_link($path) || !is_file($path)) {
            return;
        }
        @unlink($path);
    }

    /** The address the certificate authority reads. */
    public static function url(string $name, string $fileName): string
    {
        return 'http://' . $name . '/' . self::FOLDER . '/' . $fileName;
    }

    public static function safeName(string $fileName): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/', $fileName) === 1 && !str_contains($fileName, '..');
    }

    private function folderFor(string $websiteFolder, string $fileName, bool $create): string
    {
        if (!self::safeName($fileName)) {
            throw new ProofException('The certificate authority gave a file name the plugin does not accept.');
        }
        $root = realpath($websiteFolder);
        if ($this->home === '' || $root === false || !is_dir($root) || !str_starts_with($root . '/', $this->home . '/')) {
            throw new ProofException('The folder of this website was not found in your home directory.');
        }

        $folder = $root;
        foreach (explode('/', self::FOLDER) as $part) {
            $folder .= '/' . $part;
            if (is_link($folder)) {
                throw new ProofException('The folder ' . self::FOLDER . ' of this website is a link, so the file was not placed.');
            }
            if (!is_dir($folder)) {
                if (!$create || file_exists($folder) || !@mkdir($folder, 0755)) {
                    throw new ProofException('The folder ' . self::FOLDER . ' could not be created in the website folder.');
                }
                @chmod($folder, 0755);
            }
        }

        return $folder;
    }
}
