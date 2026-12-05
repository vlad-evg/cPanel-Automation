<?php

declare(strict_types=1);

/**
 * WHM side, home page (placeholder of the skeleton). Root only: AppConfig limits it to the "all" ACL and the page
 * checks the user again, so a reseller without root never reaches server-wide settings.
 */

require_once '/usr/local/cpanel/php/WHM.php';
require '/usr/local/cpanel/3rdparty/sslplugin/src/Autoload.php';

use SslPlugin\Version;

if (getenv('REMOTE_USER') !== 'root') {
    header('HTTP/1.1 403 Forbidden');
    exit('Only the root user can open this page.');
}
$h = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

WHM::header('SSL Certificates Module', 0, 0);
?>
<div class="body-content">
    <p>The module is installed. Settings, branding, update and logs arrive with the next builds.</p>
    <table class="table" style="max-width: 520px">
        <tr><th>Version</th><td><?= $h(Version::current()) ?></td></tr>
        <tr><th>PHP</th><td><?= $h(PHP_VERSION) ?></td></tr>
        <tr><th>Signature check</th><td><?= function_exists('sodium_crypto_sign_verify_detached') ? 'sodium' : (defined('OPENSSL_KEYTYPE_ED25519') ? 'OpenSSL Ed25519' : 'built-in verifier needed') ?></td></tr>
    </table>
</div>
<?php
WHM::footer();
