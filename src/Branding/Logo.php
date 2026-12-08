<?php

declare(strict_types=1);

namespace SslPlugin\Branding;

/**
 * The hosting provider's logo, uploaded in WHM and shown above the pages in cPanel.
 *
 * Only PNG, JPG and WebP are taken: no SVG, because an SVG can carry script. The picture is checked by its
 * content, never by its file name, and (where this PHP can draw) redrawn as a small PNG, which drops everything
 * that is not picture: comments, camera data, anything appended. It is kept root-owned next to the settings and
 * handed to the page inside the HTML itself, so no account's web space and no extra address is involved.
 */
final class Logo
{
    /** the largest upload looked at */
    public const MAX_UPLOAD = 1048576;
    /** the largest file kept and shown */
    public const MAX_STORED = 131072;
    /** kept at twice the size it is shown at, for sharp screens */
    public const MAX_WIDTH  = 480;
    public const MAX_HEIGHT = 96;

    private const NAME  = '/^logo-[0-9a-f]{8}\.(png|jpg|webp)$/';
    private const MIMES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp'];

    /**
     * Checks an uploaded picture and makes it ready to keep.
     *
     * @param bool $draw redraw it when this PHP can (off only in tests)
     * @return array{bytes:string,extension:string}
     * @throws \InvalidArgumentException with a sentence for the settings page
     */
    public static function prepare(string $bytes, bool $draw = true): array
    {
        if ($bytes === '') {
            throw new \InvalidArgumentException('The file is empty.');
        }
        if (strlen($bytes) > self::MAX_UPLOAD) {
            throw new \InvalidArgumentException('The picture is larger than 1 MB. Please upload a smaller one.');
        }
        $kind = self::kind($bytes);
        if ($kind === '') {
            throw new \InvalidArgumentException('Only PNG, JPG and WebP pictures are accepted (no SVG).');
        }
        $size = @getimagesizefromstring($bytes);
        if (!is_array($size) || self::MIMES[$kind] !== ($size['mime'] ?? '') || $size[0] < 1 || $size[1] < 1 || $size[0] > 6000 || $size[1] > 6000) {
            throw new \InvalidArgumentException('The picture could not be read. Please save it again as PNG and upload that.');
        }
        [$width, $height] = [(int)$size[0], (int)$size[1]];

        if ($draw && function_exists('imagecreatefromstring') && function_exists('imagepng')) {
            $source = @imagecreatefromstring($bytes);
            if ($source === false) {
                throw new \InvalidArgumentException('The picture could not be read. Please save it again as PNG and upload that.');
            }
            $scale  = min(1, self::MAX_WIDTH / $width, self::MAX_HEIGHT / $height);
            $w      = max(1, (int)round($width * $scale));
            $h      = max(1, (int)round($height * $scale));
            $target = imagecreatetruecolor($w, $h);
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, (int)imagecolorallocatealpha($target, 0, 0, 0, 127));
            imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);
            ob_start();
            imagepng($target, null, 9);
            $bytes = (string)ob_get_clean();
            $kind  = 'png';
        } elseif ($width > self::MAX_WIDTH * 2 || $height > self::MAX_HEIGHT * 2) {
            // this PHP cannot make it smaller itself
            throw new \InvalidArgumentException('The picture is too large. Please upload one of up to ' . self::MAX_WIDTH . ' x ' . self::MAX_HEIGHT . ' pixels.');
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_STORED) {
            throw new \InvalidArgumentException('The picture is too large. Please upload a simpler or smaller one (up to ' . self::MAX_WIDTH . ' x ' . self::MAX_HEIGHT . ' pixels).');
        }

        return ['bytes' => $bytes, 'extension' => $kind];
    }

    /**
     * Writes a prepared picture next to the settings: new file first, then moved in place.
     *
     * @return string the file's name, '' when it could not be written
     */
    public static function store(string $bytes, string $extension, string $dir): string
    {
        if (!isset(self::MIMES[$extension]) || self::kind($bytes) !== $extension || (!is_dir($dir) && !@mkdir($dir, 0755, true))) {
            return '';
        }
        $name = 'logo-' . bin2hex(random_bytes(4)) . '.' . $extension;
        $temp = $dir . '/' . $name . '.tmp';
        if (@file_put_contents($temp, $bytes, LOCK_EX) === false) {
            return '';
        }
        @chmod($temp, 0644);
        if (!@rename($temp, $dir . '/' . $name)) {
            @unlink($temp);

            return '';
        }

        return $name;
    }

    /** Removes every logo file except the one in use ('' = none is). */
    public static function clean(string $dir, string $keep): void
    {
        foreach (glob($dir . '/logo-*') ?: [] as $file) {
            if (basename($file) !== $keep && preg_match('/^logo-[0-9a-f]{8}\.(png|jpg|webp)(\.tmp)?$/', basename($file))) {
                @unlink($file);
            }
        }
    }

    /**
     * The picture as an address that carries the picture itself, for an img tag. '' when there is none or the
     * file is not what its name says: the page then simply shows no logo.
     */
    public static function dataUri(string $dir, string $name): string
    {
        if ($dir === '' || !preg_match(self::NAME, $name, $match)) {
            return '';
        }
        $file = $dir . '/' . $name;
        if (!is_file($file) || is_link($file) || (int)@filesize($file) > self::MAX_STORED) {
            return '';
        }
        $bytes = (string)@file_get_contents($file);
        if ($bytes === '' || self::kind($bytes) !== $match[1]) {
            return '';
        }

        return 'data:' . self::MIMES[$match[1]] . ';base64,' . base64_encode($bytes);
    }

    /** png, jpg or webp by the first bytes of the content; '' for anything else. */
    public static function kind(string $bytes): string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($bytes, "\xff\xd8\xff")) {
            return 'jpg';
        }
        if (strlen($bytes) > 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return '';
    }
}
