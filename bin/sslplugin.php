#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

ini_set('serialize_precision', '-1'); // amounts print as 41.73, not 41.729999999999997

/**
 * Command line of the plugin, run as the cPanel account (never as root for account work).
 * A token is always read from standard input, never from the arguments, so it does not show in the process list.
 *
 *   sslplugin.php version
 *   sslplugin.php token:info        < token     which seller the token belongs to (no network)
 *   sslplugin.php gateway:details   < token     the order as the Gateway shows it
 *   sslplugin.php token:redeem      < token     add the token to this account
 *   sslplugin.php store:list                    the account's certificates (tokens masked)
 *   sslplugin.php store:remove ID               take a certificate off the list (its keys go with the next key:cleanup)
 *   sslplugin.php key:new ID NAMES CC STATE CITY ORG [TYPE]   new key + CSR in cPanel for a certificate
 *   sslplugin.php key:cleanup                   remove the plugin's own keys and requests nothing needs
 *   sslplugin.php reissue:run ID                replace a certificate now: new key, new request (the old one stays installed meanwhile)
 *   sslplugin.php job:run [--sites]             the unattended run for this account (started by the server's scheduler);
 *                                               --sites: also check that the websites of the certificates still exist
 *
 * SSLPLUGIN_ENV=sandbox switches TheSSLStore tokens to the sandbox Gateway.
 */

use SslPlugin\Config;
use SslPlugin\Cpanel\AccountDomains;
use SslPlugin\Cpanel\CsrSubject;
use SslPlugin\Cpanel\KeyService;
use SslPlugin\Cpanel\ProofDns;
use SslPlugin\Cpanel\ProofFile;
use SslPlugin\Cpanel\SiteCertificates;
use SslPlugin\Cpanel\UapiCli;
use SslPlugin\Cpanel\UapiException;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\Enroller;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Prover;
use SslPlugin\Order\RedeemException;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\ReissueException;
use SslPlugin\Order\Reissuer;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Store\StoreData;
use SslPlugin\Store\StoreException;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Support\Redactor;
use SslPlugin\Version;
use SslPlugin\Worker\AccountJob;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

$command     = $argv[1] ?? 'help';
$environment = static fn (): Environment => new Environment(getenv('SSLPLUGIN_ENV') === 'sandbox' ? Environment::SANDBOX : Environment::PRODUCTION);
$store       = static function (): AccountStore {
    // the real home of the running user, not $HOME, which sudo and cron may leave pointing elsewhere
    $user = posix_getpwuid(posix_geteuid());

    return new AccountStore((string)($user['dir'] ?? ''), ServerId::current());
};
$print = static function (mixed $data): void {
    echo json_encode(Redactor::data($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
};

try {
    switch ($command) {
        case 'version':
            echo Version::current(), ' (PHP ', PHP_VERSION, ")\n";
            exit(0);

        case 'token:info':
            $token = Token::parse((string)stream_get_contents(STDIN));
            echo json_encode(['vendor' => $token->vendor(), 'token' => $token->masked(), 'fingerprint' => $token->fingerprint()]), "\n";
            exit(0);

        case 'gateway:details':
            $token  = Token::parse((string)stream_get_contents(STDIN));
            $client = new Client(new CurlTransport(), new Environment(getenv('SSLPLUGIN_ENV') === 'sandbox' ? Environment::SANDBOX : Environment::PRODUCTION));
            echo json_encode(Redactor::data($client->details($token)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);

        case 'token:redeem':
            $result = (new Redeemer(new Client(new CurlTransport(), $environment(), (new ActivityLog($store()->directory()))->gateway(...)), $environment(), $store()))->redeem((string)stream_get_contents(STDIN));
            $print(['added' => $result['added'], 'certificate' => $result['record']->toArray()]);
            exit(0);

        case 'store:list':
            $data = $store()->read();
            $print(['server_id' => $data->serverId, 'other_server' => $store()->isFromAnotherServer($data), 'certificates' => array_map(static fn ($r) => $r->toArray(), $data->all())]);
            exit(0);

        case 'store:remove':
            $store()->update(static fn (StoreData $data) => $data->remove((string)($argv[2] ?? '')));
            exit(0);

        case 'key:new':
            if ($argc < 8) {
                fwrite(STDERR, "Usage: key:new ID NAMES CC STATE CITY ORG [TYPE]\n");
                exit(2);
            }
            $subject = new CsrSubject($argv[4], $argv[5], $argv[6], $argv[7]);
            $names   = KeyService::cleanNames(explode(',', $argv[3]));
            $keys    = new KeyService(new UapiCli());
            if ($store()->read()->get($argv[2]) === null) {
                fwrite(STDERR, "No such certificate.\n");
                exit(2);
            }
            $key = $keys->newKey($argv[8] ?? KeyService::DEFAULT_TYPE, $names[0]);
            // the key is written down before anything else happens with it, so it can never be orphaned
            $store()->update(static function (StoreData $data) use ($argv, $key): void {
                $record = $data->get($argv[2]);
                $record->ownsKey($key['id']);
                $data->put($record);
            });
            $csr = $keys->newCsr($key['id'], $names, $subject);
            $store()->update(static function (StoreData $data) use ($argv, $key, $csr): void {
                $record          = $data->get($argv[2]);
                $record->keyId   = $key['id'];
                $record->keyType = $key['type'];
                $record->csrId   = $csr['id'];
                $record->ownsCsr($csr['id']);
                $data->put($record);
            });
            echo json_encode(['key_id' => $key['id'], 'key_type' => $key['type'], 'csr_id' => $csr['id'], 'names' => $csr['names'], 'csr' => $csr['text']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
            exit(0);

        case 'key:cleanup':
            $keys    = new KeyService(new UapiCli());
            $removed = $store()->update(static function (StoreData $data) use ($keys): array {
                $removed = $keys->cleanup($data->ownKeyIds(), $data->ownCsrIds(), $data->keysInUse(), $data->csrsInUse());
                $data->forget($removed['keys'], $removed['csrs']);

                return $removed;
            });
            echo json_encode($removed), "\n";
            exit(0);

        case 'job:run':
            if (posix_geteuid() === 0) {
                fwrite(STDERR, "The account job never runs as root.\n");
                exit(2);
            }
            // sandbox or production comes from the server's settings, as on the pages
            $mode   = getenv('SSLPLUGIN_ENV') === 'sandbox' ? new Environment(Environment::SANDBOX) : Config::load()->environment();
            $log    = new ActivityLog($store()->directory());
            $client = new Client(new CurlTransport(), $mode, $log->gateway(...));
            $uapi   = new UapiCli();
            $files  = $store();
            $keys   = new KeyService($uapi, Config::load()->brandName() !== '' ? Config::load()->brandName() : 'SSL plugin');
            $sites  = new AccountDomains($uapi);
            $job    = new AccountJob(
                $files,
                $client,
                new Enroller($client, $files, $keys),
                new Prover($client, $files, $sites, new ProofFile(dirname($files->directory())), new ProofDns($uapi), null, Config::load()),
                new Installer($client, $files, $keys, $sites, new SiteCertificates($uapi)),
                $keys,
                new Reissuer($client, $files, $keys),
                new \SslPlugin\Alert\Alerts($files, new \SslPlugin\Alert\SendmailMailer(Config::load()->brandName()), static fn (): string => $sites->contactEmail(), Config::load()),
                $sites,
            );
            $report        = $job->run(in_array('--sites', $argv, true));
            $report['log'] = $log->recent(100, time() - 7 * 86400); // the scheduler keeps a copy for the WHM log page
            echo json_encode($report, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), "\n";
            exit(0);

        case 'reissue:run':
            if (posix_geteuid() === 0) {
                fwrite(STDERR, "Account work never runs as root.\n");
                exit(2);
            }
            $mode   = getenv('SSLPLUGIN_ENV') === 'sandbox' ? new Environment(Environment::SANDBOX) : Config::load()->environment();
            $files  = $store();
            $record = (new Reissuer(new Client(new CurlTransport(), $mode, (new ActivityLog($files->directory()))->gateway(...)), $files, new KeyService(new UapiCli(), Config::load()->brandName() !== '' ? Config::load()->brandName() : 'SSL plugin')))->reissue((string)($argv[2] ?? ''));
            $print(['stage' => $record->stage, 'vendor_status' => $record->vendorStatus, 'key_id' => $record->keyId, 'installed_key_id' => (string)($record->installed['key_id'] ?? '')]);
            exit(0);

        default:
            fwrite(STDERR, "Commands: version, token:info, gateway:details, token:redeem (token on standard input), store:list, store:remove, key:new, key:cleanup, reissue:run, job:run\n");
            exit($command === 'help' ? 0 : 2);
    }
} catch (InvalidTokenException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(3);
} catch (ReissueException $e) {
    fwrite(STDERR, $e->getMessage() . ($e->reference !== '' ? ' [' . $e->reference . ']' : '') . "\n");
    exit(6);
} catch (RedeemException | StoreException | UapiException | InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(5);
} catch (GatewayException $e) {
    fwrite(STDERR, $e->getMessage() . ' [' . $e->kind . ($e->httpCode ? ', HTTP ' . $e->httpCode : '') . ($e->gatewayCode !== '' ? ', ' . $e->gatewayCode : '') . "]\n");
    exit(4);
}
