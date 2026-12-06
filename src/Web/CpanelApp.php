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

    public function __construct(AccountStore $store, Client $client, Config $config, FormGuard $guard, View $view, Uapi $uapi, ?\Closure $fetch = null)
    {
        $this->app = new App($store, $client, $config, $guard, $view, new CpanelPanel($uapi, dirname($store->directory())), $fetch);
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
