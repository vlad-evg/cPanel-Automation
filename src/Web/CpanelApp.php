<?php

declare(strict_types=1);

namespace SslPlugin\Web;

use SslPlugin\Config;
use SslPlugin\Cpanel\CpanelPanel;
use SslPlugin\Cpanel\Uapi;
use SslPlugin\Gateway\Client;
use SslPlugin\Store\AccountStore;
use SslPlugin\View\View;

/**
 * The shared customer pages (App) wired to cPanel: every panel call goes through UAPI as the account.
 */
final class CpanelApp
{
    public const SELF = 'index.live.php';

    private readonly App $app;

    public function __construct(AccountStore $store, Client $client, Config $config, FormGuard $guard, View $view, Uapi $uapi, ?\Closure $fetch = null, ?\Closure $lookup = null)
    {
        $this->app = new App($store, $client, $config, $guard, $view, new CpanelPanel($uapi, dirname($store->directory())), $fetch, $lookup);
        $this->app->offersDownloads = true; // index.live.php sends the file instead of a page
    }

    /**
     * A file of an installed certificate to send instead of a page, or null (handle() then shows the page).
     *
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @return array{name:string,type:string,body:string}|null
     */
    public function download(string $method, array $query, array $post): ?array
    {
        return $this->app->download($method, $query, $post);
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function handle(string $method, array $query, array $post): string
    {
        return $this->app->handle($method, $query, $post);
    }
}
