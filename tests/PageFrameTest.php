<?php

declare(strict_types=1);

use SslPlugin\Cpanel\PageFrame;

/** a CPANEL object whose header() works, or fails the way Meridian's does on cPanel 138 */
$cpanel = static fn (bool $works): object => new class ($works) {
    public function __construct(private readonly bool $works)
    {
    }

    public function header(string $title, string $appKey): string
    {
        if (!$this->works) {
            throw new RuntimeException('_assets/empty.html.tt not found');
        }

        return '<html><body><div id="cp-frame">' . $title . '</div>';
    }

    public function footer(string $title = ''): string
    {
        return '</body></html>';
    }
};
$theme = static function (bool $fonts): string {
    $dir = sys_get_temp_dir() . '/sslplugin-theme-' . bin2hex(random_bytes(5));
    mkdir($dir . '/styles', 0700, true);
    if ($fonts) {
        file_put_contents($dir . '/styles/fonts.min.css', '@font-face{}');
    }

    return $dir;
};

return [
    'frame: the theme\'s own frame is used when cPanel gives one' => static function () use ($cpanel, $theme): void {
        $frame = new PageFrame($cpanel(true), 'SSL Certificates', 'sslplugin', $theme(true));
        check($frame->isNative(), 'native frame');
        check(str_contains($frame->header(), 'id="cp-frame"'), 'cPanel header');
        check(!str_contains($frame->header(), 'Back to cPanel'), 'no plain bar');
    },
    'frame: without a theme frame (Meridian) the plain page uses Meridian\'s fonts' => static function () use ($cpanel, $theme): void {
        $frame = new PageFrame($cpanel(false), 'SSL <Certificates>', 'sslplugin', $theme(true));
        check(!$frame->isNative(), 'plain frame');
        $h = $frame->header();
        check(str_contains($h, '<link rel="stylesheet" href="../styles/fonts.min.css">'), 'theme fonts linked');
        check(str_contains($h, '"Plus Jakarta Sans",system-ui'), 'font stack');
        check(str_contains($h, ';--sp-font:"Plus Jakarta Sans"'), 'the page content gets the font too');
        check(str_contains($h, 'href="../index.html"') && str_contains($h, 'Back to cPanel'), 'way back');
        check(str_contains($h, 'SSL &lt;Certificates&gt;') && !str_contains($h, '<Certificates>'), 'title escaped');
        check(str_contains($frame->footer(), '</html>'), 'footer closes the page');
    },
    'frame: a theme without those fonts keeps the system fonts' => static function () use ($cpanel, $theme): void {
        foreach ([$theme(false), ''] as $dir) {
            $h = (new PageFrame($cpanel(false), 'SSL Certificates', 'sslplugin', $dir))->header();
            check(!str_contains($h, 'fonts.min.css') && !str_contains($h, 'Plus Jakarta'), 'no theme fonts for "' . $dir . '"');
            check(str_contains($h, 'font:15px/1.5 system-ui') && !str_contains($h, '--sp-font'), 'system fonts');
        }
    },
];
