<?php

declare(strict_types=1);

namespace SslPlugin\Cpanel;

/**
 * The cPanel page frame (top bar, menu, footer) around a plugin page.
 *
 * cPanel builds the frame from the theme's "_assets/empty.html.tt". Meridian (cPanel 138) has no such file: it is a
 * React shell whose extension system only offers cards, not pages, so cPanel's helper stops with a fatal error there
 * for every third-party page. The frame is asked for carefully and a plain page of our own is used when it is
 * missing. When the theme folder has Meridian's fonts the plain page uses them, so it looks like the rest of cPanel.
 * Should a later cPanel give Meridian a frame, it is used without any change here.
 */
final class PageFrame
{
    /** Meridian's own font stylesheet, relative to the theme folder */
    private const THEME_FONTS = 'styles/fonts.min.css';

    private string $header;
    private string $footer;
    private bool $native;

    /**
     * @param object $cpanel   the CPANEL live API object of the running page
     * @param string $themeDir the folder of the cPanel theme the page runs in ('' = unknown)
     */
    public function __construct(object $cpanel, string $title, string $appKey, string $themeDir = '')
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
            $fonts        = $themeDir !== '' && is_file(rtrim($themeDir, '/') . '/' . self::THEME_FONTS);
            $this->header = self::plainHeader($title, $fonts);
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

    /** @param bool $themeFonts the theme has Meridian's fonts (the page sits one folder below the theme) */
    private static function plainHeader(string $title, bool $themeFonts): string
    {
        $t     = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $link  = $themeFonts ? '<link rel="stylesheet" href="../' . self::THEME_FONTS . '">' . "\n" : '';
        $font  = ($themeFonts ? '"Plus Jakarta Sans",' : '') . 'system-ui,-apple-system,"Segoe UI",Roboto,sans-serif';
        $var   = $themeFonts ? ";--sp-font:" . $font : "";

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$t}</title>
{$link}<style>
body{margin:0;font:15px/1.5 {$font};color:#0f172a;background:#f8fafc{$var}}
.sp-bar{position:sticky;top:0;z-index:5;display:flex;align-items:center;gap:16px;min-height:56px;padding:0 24px;background:#fff;border-bottom:1px solid #e2e8f0}
.sp-bar a{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border-radius:8px;color:#334155;text-decoration:none;font-weight:500}
.sp-bar a:hover,.sp-bar a:focus-visible{background:#f1f5f9;color:#0f172a}
.sp-bar strong{font-size:16px;font-weight:600}
main{max-width:1100px;margin:24px auto;padding:0 24px}
</style>
</head>
<body>
<div class="sp-bar"><a href="../index.html"><span aria-hidden="true">&larr;</span> Back to cPanel</a><strong>{$t}</strong></div>
<main>

HTML;
    }
}
