<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The cPanel page frame (top bar, menu, footer) around a plugin page.
 *
 * cPanel builds the frame from the theme's "_assets/empty.html.tt". A theme without that file
 * (Meridian on cPanel 138) answers nothing and cPanel's own helper then stops with a fatal error,
 * so the frame is asked for carefully and a plain page of our own is used when it is missing.
 */
final class PageFrame
{
    private string $header;
    private string $footer;
    private bool $native;

    /** @param object $cpanel the CPANEL live API object of the running page */
    public function __construct(object $cpanel, string $title, string $appKey)
    {
        try {
            $header = $cpanel->header($title, $appKey);
            $footer = $cpanel->footer($title);
            if (!is_string($header) || $header === '' || !is_string($footer)) {
                throw new \UnexpectedValueException('empty page frame');
            }
            $this->header = $header;
            $this->footer = $footer;
            $this->native = true;
        } catch (\Throwable $e) {
            $this->header = self::plainHeader($title);
            $this->footer = "</main>\n</body>\n</html>\n";
            $this->native = false;
        }
    }

    public function header(): string
    {
        return $this->header;
    }

    public function footer(): string
    {
        return $this->footer;
    }

    /** False when the theme gave no frame and the plain page is shown. */
    public function isNative(): bool
    {
        return $this->native;
    }

    private static function plainHeader(string $title): string
    {
        $t = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t}</title>
<style>
body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:#1f2937;background:#f6f7f9}
.sp-bar{display:flex;align-items:center;gap:16px;padding:12px 24px;background:#fff;border-bottom:1px solid #e5e7eb}
.sp-bar a{color:#2563eb;text-decoration:none}
.sp-bar strong{font-size:16px}
main{max-width:1100px;margin:24px auto;padding:0 24px}
</style>
</head>
<body>
<div class="sp-bar"><a href="../index.html">&larr; Back to cPanel</a><strong>{$t}</strong></div>
<main>

HTML;
    }
}
