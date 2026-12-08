<?php

declare(strict_types=1);

use SslPlugin\Branding\Logo;
use SslPlugin\Config;
use SslPlugin\Gateway\ErrorText;
use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;
use SslPlugin\Web\WhmApp;
use SslPlugin\Whm\Settings;

$dir = static function (): string {
    $dir = sys_get_temp_dir() . '/sslplugin-brand-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700);

    return $dir;
};
// a real 1 x 1 PNG
$png   = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
$canDraw = function_exists('imagecreatetruecolor') && function_exists('imagepng');
$big   = static function (int $w, int $h): string {
    $image = imagecreatetruecolor($w, $h);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 20, 90, 200));
    ob_start();
    imagepng($image);

    return (string)ob_get_clean();
};
$guard = new FormGuard('/cpsess1234567890', 'root');
$view  = new View(dirname(__DIR__) . '/templates', ['self' => WhmApp::SELF, 'guard' => $guard]);
$app   = static fn (string $d): WhmApp => new WhmApp($guard, $view, static fn (): bool => true, $d . '/config.json', $d . '/index.json', $d . '/cron');
$post  = static fn (array $fields = []): array => $fields + [FormGuard::FIELD => $guard->token('settings'), 'alerts_shown' => '1', 'alerts' => 'on'];
$file  = static fn (string $bytes, int $error = UPLOAD_ERR_OK): array => ['logo' => ['error' => $error, 'bytes' => $bytes]];

return [
    'logo: the kind of picture is read from its content, never from a name' => static function () use ($png): void {
        same('png', Logo::kind($png));
        same('jpg', Logo::kind("\xff\xd8\xff\xe0rest"));
        same('webp', Logo::kind('RIFF' . "\x10\x00\x00\x00" . 'WEBPVP8 '));
        same('', Logo::kind('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'));
        same('', Logo::kind('GIF89a'));
        same('', Logo::kind(''));
    },
    'logo: SVG, other files, empty and oversized uploads are refused with a sentence' => static function () use ($png): void {
        check(str_contains(throws(InvalidArgumentException::class, static fn () => Logo::prepare('<svg onload="x"></svg>'))->getMessage(), 'no SVG'), 'svg');
        check(str_contains(throws(InvalidArgumentException::class, static fn () => Logo::prepare('<?php echo 1;'))->getMessage(), 'PNG, JPG and WebP'), 'php');
        throws(InvalidArgumentException::class, static fn () => Logo::prepare(''));
        check(str_contains(throws(InvalidArgumentException::class, static fn () => Logo::prepare($png . str_repeat('x', Logo::MAX_UPLOAD)))->getMessage(), '1 MB'), 'too big');
        // the right first bytes, but no picture behind them
        check(str_contains(throws(InvalidArgumentException::class, static fn () => Logo::prepare("\x89PNG\r\n\x1a\n" . '<?php system($_GET[1]);'))->getMessage(), 'could not be read'), 'fake png');
    },
    'logo: a good picture is accepted; where PHP can draw it comes out as a small clean PNG' => static function () use ($png, $canDraw, $big): void {
        $kept = Logo::prepare($png, false);
        same(['bytes' => $png, 'extension' => 'png'], $kept, 'kept as it is without drawing');
        if (!$canDraw) {
            return;
        }
        $made = Logo::prepare($big(1200, 400) . 'APPENDED-AFTER-THE-PICTURE');
        same('png', $made['extension']);
        check(!str_contains($made['bytes'], 'APPENDED'), 'what is not picture is gone');
        $size = getimagesizefromstring($made['bytes']);
        same([288, 96], [$size[0], $size[1]], 'made to fit, shape kept');
        $small = getimagesizefromstring(Logo::prepare($big(100, 30))['bytes']);
        same([100, 30], [$small[0], $small[1]], 'a small one is not blown up');
    },
    'logo: without drawing, a picture that is too large in pixels is refused' => static function () use ($canDraw, $big): void {
        if ($canDraw) {
            check(str_contains(throws(InvalidArgumentException::class, static fn () => Logo::prepare($big(2000, 100), false))->getMessage(), 'too large'), 'refused');
        }
    },
    'logo: stored under a name of its own; only a file that is what its name says is shown' => static function () use ($dir, $png): void {
        $d    = $dir();
        $name = Logo::store($png, 'png', $d);
        check(preg_match('/^logo-[0-9a-f]{8}\.png$/', $name) === 1, $name);
        same('data:image/png;base64,' . base64_encode($png), Logo::dataUri($d, $name));
        same('data:image/png;base64,' . base64_encode($png), (new Config(['logo' => $name], $d))->logo());

        same('', Logo::store($png, 'jpg', $d), 'content and extension must agree');
        same('', Logo::store('<svg/>', 'png', $d));
        same('', Logo::dataUri($d, '../../etc/passwd'));
        same('', Logo::dataUri($d, 'logo-zzzzzzzz.png'));
        same('', Logo::dataUri($d, 'logo-00000000.png'), 'missing file');
        file_put_contents($d . '/logo-11111111.png', '<script>alert(1)</script>');
        same('', Logo::dataUri($d, 'logo-11111111.png'), 'not a picture');
        file_put_contents($d . '/logo-22222222.png', $png . str_repeat('x', Logo::MAX_STORED));
        same('', Logo::dataUri($d, 'logo-22222222.png'), 'too big to show');
        same('', (new Config(['logo' => $name]))->logo(), 'no folder, no logo');
        same('', (new Config([], $d))->logo());

        Logo::clean($d, $name);
        same([$name], array_map('basename', glob($d . '/logo-*')), 'only the one in use stays');
    },
    'settings: an uploaded logo is saved, shown, kept by later saves, replaced and removed' => static function () use ($dir, $app, $post, $file, $png): void {
        $d    = $dir();
        $html = $app($d)->handle('POST', ['page' => 'settings'], $post(['brand_name' => 'Hoster']), $file($png));
        check(str_contains($html, 'Settings saved'), 'saved');
        $first = Settings::current($d . '/config.json')['logo'];
        check(preg_match('/^logo-[0-9a-f]{8}\.png$/', $first) === 1 && is_file($d . '/' . $first), 'file written: ' . $first);
        same(0644, fileperms($d . '/' . $first) & 0777);
        check(str_contains($html, 'data:image/png;base64,') && str_contains($html, 'Remove this logo'), 'shown on the settings page');
        check(Config::load($d . '/config.json')->logo() !== '', 'the account pages get it');

        // a save without a new file keeps it; a posted file name is never believed
        $app($d)->handle('POST', ['page' => 'settings'], $post(['brand_name' => 'Hoster 2', 'logo' => '../../etc/passwd']), $file('', UPLOAD_ERR_NO_FILE));
        same($first, Settings::current($d . '/config.json')['logo']);

        $app($d)->handle('POST', ['page' => 'settings'], $post(), $file($png));
        $second = Settings::current($d . '/config.json')['logo'];
        check($second !== $first && !is_file($d . '/' . $first) && is_file($d . '/' . $second), 'replaced, the old file is gone');

        $html = $app($d)->handle('POST', ['page' => 'settings'], $post(['logo_remove' => '1']));
        same('', Settings::current($d . '/config.json')['logo']);
        same([], glob($d . '/logo-*'), 'file removed');
        check(!str_contains($html, 'Remove this logo'), 'no logo on the page');
    },
    'settings: a refused picture saves nothing at all, and a foreign form cannot upload' => static function () use ($dir, $app, $post, $file, $png, $guard): void {
        $d    = $dir();
        $html = $app($d)->handle('POST', ['page' => 'settings'], $post(['brand_name' => 'Hoster']), $file('<svg xmlns="http://www.w3.org/2000/svg"/>'));
        check(str_contains($html, 'no SVG') && str_contains($html, 'Nothing was saved'), 'told why');
        check(!file_exists($d . '/config.json') && glob($d . '/logo-*') === [], 'nothing written');

        $html = $app($d)->handle('POST', ['page' => 'settings'], $post(), $file('', UPLOAD_ERR_INI_SIZE));
        check(str_contains($html, 'did not arrive'), 'a broken upload is said');

        $html = $app($d)->handle('POST', ['page' => 'settings'], [FormGuard::FIELD => 'forged'], $file($png));
        check(str_contains($html, 'Nothing was saved') && glob($d . '/logo-*') === [], 'foreign form');

        // a good picture with a bad field: the picture is not stored either
        $app($d)->handle('POST', ['page' => 'settings'], $post(['accent_colour' => 'red']), $file($png));
        same([], glob($d . '/logo-*'));
    },
    'white-label: seller names and addresses never come through in an error from the certificate service' => static function (): void {
        $cases = [
            'Please contact support@gogetssl.com for details'                 => 'Please contact the certificate service for details',
            'See https://my.gogetssl.com/orders/123?x=1 to continue'           => 'See the certificate service to continue',
            'Order is not active at TheSSLStore'                               => 'Order is not active at the certificate service',
            'The SSL Store account balance is too low'                         => 'the certificate service account balance is too low',
            'Log in to www.thesslstore.com/client and retry'                   => 'Log in to the certificate service and retry',
            'SSLCenter rejected the request'                                   => 'the certificate service rejected the request',
            'Vendor returns error:ErrorCode:-9013|ErrorMessage:GoGetSSL: bad CSR' => 'the certificate service: bad CSR',
            'Sectigo could not validate the domain'                            => 'Sectigo could not validate the domain',
        ];
        foreach ($cases as $from => $to) {
            same($to, ErrorText::clean($from));
            check(preg_match('/sslstore|gogetssl|sslcenter/i', ErrorText::clean($from)) === 0, $from);
        }
    },
    'white-label: nothing a customer or a hosting provider reads in the pages names a seller' => static function (): void {
        $root  = dirname(__DIR__);
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = str_replace('\\', '/', substr((string)$file, strlen($root) + 1));
            if (!preg_match('#^(templates|pages|packaging|src)/#', $path) || !preg_match('/\.(php|css|json|conf|svg|sh)$/', $path)) {
                continue;
            }
            // the three files that have to know the sellers: where the service lives, what a token looks like, what to clean
            if (in_array($path, ['src/Gateway/Environment.php', 'src/Gateway/Token.php', 'src/Gateway/ErrorText.php'], true)) {
                continue;
            }
            if (preg_match('/the\s*ssl\s*store|sslstore|gogetssl|sslcenter/i', (string)file_get_contents((string)$file))) {
                $found[] = $path;
            }
        }
        same([], $found);
    },
];
