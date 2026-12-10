# Administrator guide

For the hosting provider who runs the cPanel & WHM server. Account owners have their own guide:
[user-guide.md](user-guide.md).

> Development version. Not for production servers yet. See [compatibility.md](compatibility.md) for what
> has been tried and what is still missing.

## What the plugin does

A customer buys a certificate from you and gets a **token**. In cPanel they paste the token, pick the website,
and the plugin does the rest: creates the private key, places the order, proves the domain to the certificate
authority, installs the certificate and replaces it before it ends. Private keys never leave the server; they
are kept in the account's own cPanel SSL storage (SSL/TLS > Private Keys).

## Requirements

- cPanel & WHM on Linux (tried on version 138, AlmaLinux 9).
- cPanel's own PHP (`/usr/local/cpanel/3rdparty/bin/php`); 8.4 for the update signature check.
- Outgoing HTTPS from the server to the certificate service.
- cron (the scheduler runs every ten minutes).

## Install, update, remove

There is no release package yet. From an unpacked copy of the plugin, as root:

    bash packaging/install.sh

Running the install script of a newer version over an older one also updates it (see *Updates* below for the
update from inside WHM). Settings and the accounts' certificates are kept. The script puts the program in `/usr/local/cpanel/3rdparty/sslplugin/`, the pages in the
Jupiter and Meridian themes, the WHM page, the cron entry `/etc/cron.d/sslplugin` and cPanel hooks, and prints
the installed version.

Check an installation:

    /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/sslplugin/bin/sslplugin.php version

Remove:

    bash packaging/uninstall.sh

Removing takes the program, pages, cron entry and hooks away. Certificates, keys and what the websites serve are
**not** touched: they live in cPanel's own storage and stay installed. They are no longer replaced before they
end. Each account's list (`~/.sslplugin/`) is left in its home folder.

## Where things are

- **cPanel**: *SSL Certificates* in the *Security* section of every account that has the feature.
- **WHM**: *Plugins > SSL Certificates Module*, with *Overview*, *Logs* and *Settings*. Only root (and resellers
  with all privileges) can open it.

## Updates

The plugin looks for a new version once a day (a cron line in `/etc/cron.d/sslplugin`). A new version is shown on
the WHM overview and on the *Updates* page with its notes. *Install* starts the update in the background; it takes
about a minute and the customer pages keep working meanwhile. With *Install new versions automatically* (Settings)
the daily check installs it by itself.

Before anything changes, the plugin checks:

- the publisher's signature on the release description (the plugin carries the public keys);
- that the release is for this product and newer than the installed version (never the same or an older one);
- the size and checksum of the downloaded package, and every file in it against the signed list (a file too
  many, missing or changed stops the update).

The installed version is then kept as a copy, the new version is installed with its own installer and checked
(it must start and report its version). If it does not, the kept copy is installed again by itself. *Go back to
version X* on the Updates page does the same by hand, one step back only. Settings and the accounts' certificates
are not touched by an update or by going back.

The signature check needs PHP 8.4 (cPanel 138 ships it as its own PHP); with an older PHP the Updates page
says so and nothing is installed. The check reaches `https://ggssl.com/cdn/releases/cpanel-unified/` and sends
nothing but a normal web request.

From the command line, as root:

    /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/sslplugin/bin/update.php status|check|install|rollback

## Who may use it

- **Feature "SSL Certificates"** in *WHM > Feature Manager*. Switch it off in a feature list and the icon goes
  away for the accounts of the packages that use that list. Certificates that already exist keep being
  replaced and installed, so a website never runs into an expired certificate because of it.
- An account sees and manages only its own domains. Nothing is shared between accounts.

## Overview

Every account's certificates with status, end date and last check; what needs attention comes first.

- **Counters**: certificates, in progress, need attention, end within 30 days, orders to renew.
- **Check all accounts now**: starts the background run at once.
- **Download diagnostics**: one text file to send to support: plugin, cPanel, PHP and system versions, whether the
  scheduler is in place and when it last ran, the settings (addresses and links only as "set" or "not set"), every
  certificate with its state and problem, and the recent problems with their trace IDs. No tokens.
- Warnings at the top when test mode is on, when the cron entry is missing, when no run has finished for over an
  hour, and when AutoSSL is allowed to replace certificates it did not issue (see below).

## Logs

Every call to the certificate service and every noted problem, per account, newest first: time, account, what
was done, result, how long it took and the **trace ID**. Give the trace ID to support when you report a problem.
Each account keeps its own log in `~/.sslplugin/activity.jsonl` (the oldest entries go when it reaches 256 KB);
the scheduler keeps a copy for this page. Tokens are shortened and nothing secret is kept.

## Settings

| Setting | What it does |
| --- | --- |
| Name shown above the pages | Your brand name on the customer pages and in alert e-mails. |
| Logo | PNG, JPG or WebP up to 1 MB; made smaller on upload and shown in place of the name. |
| Accent colour | Colour of buttons and links on the customer pages. |
| Support page | Link shown to customers who need help, at the foot of every page. |
| Renewal page | Where a customer can buy the renewal; shown when an order ends soon. |
| E-mail alerts / Send a copy to | Alerts to the customer on or off, and an address that gets a copy. |
| Change a DNS record to an approval e-mail after (hours) | Default 8. 0 = never. |
| The same for a wildcard name, after (minutes) | Default 65. 0 = never. |
| Install new versions automatically | Off by default: a new version is only shown, you install it on the Updates page. |
| Test mode | Tokens are checked against the test environment; certificates are not trusted by browsers. Switch it off before customers use the plugin. |

## How a domain is proven

File and DNS record come first; an approval e-mail is only the fallback.

- **File**: placed in the website's folder under `/.well-known/pki-validation/` and removed after the
  certificate is issued. cPanel's HTTPS redirect leaves this folder on plain HTTP, so it works with the
  redirect on.
- **DNS record**: added to the domain's zone in cPanel when this server really answers for the domain.
  Otherwise the record is shown to the customer to add at their DNS provider. Wildcards are always proven by DNS.
- **Approval e-mail**: a DNS record that is not confirmed within the time set above is changed to an approval
  e-mail to `admin@` the domain, once per name. The customer is told by e-mail and on the page.

Before an order is sent the set-up form checks the domain the way the certificate authority will: a CAA record
that forbids the authority, a name that points nowhere or to another server, a validation file that cannot be
read from outside. The customer gets a warning and can fix it or order anyway.

## Alerts

Customers get an e-mail when validation is stuck, something failed, the order behind a certificate ends soon,
or a DNS proof was changed to an approval e-mail. Mails go to the account's contact address in cPanel and are
sent from the account's own address on this server, with the name from the settings. The same things are listed
under *Needs your attention* at the top of the account's certificate list. cPanel's notification bell does not
accept messages from plugins, so there is nothing there.

Each customer can send their alerts to another address or switch them off for their account (*E-mail alerts* on
the certificate list). The copy address from the settings still gets every alert, also for an account whose
owner switched them off. With alerts off in WHM the customer's choice has no effect.

## Working beside cPanel's own SSL tools

- **AutoSSL**: certificates of this plugin are replaced well before they end, so AutoSSL leaves them alone. If
  *Manage AutoSSL > Options > "Allow AutoSSL to replace invalid or expiring non-AutoSSL certificates"* is on,
  AutoSSL steps in only when one is broken or in its last 3 days, for example after an order ended. Switch the
  option off if AutoSSL should never touch them.
- A name taken off a certificate on a replacement is given back to AutoSSL when the account has AutoSSL and
  the domain is not excluded from it.
- A website that got another valid certificate after ours (an upload, AutoSSL) keeps it. Ours is shown as
  **Not in use** and the customer can put it back.
- **HTTPS redirect**: the certificate page offers cPanel's own *Force HTTPS Redirect* per website. HSTS is not
  offered: cPanel has no setting for it, and the plugin does not change the website's `.htaccess`.

## When accounts and domains change

cPanel hooks tell the plugin at once when an account is removed, renamed, restored or transferred, and when a
domain is removed; the scheduler catches anything else within ten minutes.

- A certificate replaced somewhere else (another server, the provider's client area) is noticed within a day.
  The customer chooses on the page: take it over again, or leave it to the other system.
- After a server move the plugin pauses for an account until the customer confirms the move on the page.

## Where the data is

- Program: `/usr/local/cpanel/3rdparty/sslplugin/`.
- Updates: `/usr/local/cpanel/3rdparty/sslplugin-update/` (root only: the kept previous version) and
  `/var/cpanel/sslplugin/update.json` (what the last check and update found).
- Server settings: `/var/cpanel/sslplugin/` (readable by every account, never holds secrets).
- Each account's list and log: `~/.sslplugin/` in the account's home folder (only the account can read it).
- Private keys and certificates: the account's cPanel SSL storage.

## Command line

As root, for one account (`<user>`):

    sudo -u <user> /usr/local/cpanel/3rdparty/bin/php /usr/local/cpanel/3rdparty/sslplugin/bin/sslplugin.php <command>

Commands: `version`, `store:list` (the account's certificates), `job:run` (run the account's check now),
`reissue:run <id>`, `key:cleanup`, `store:remove <id>`.

## Known limits

- No signed release is published yet: the Updates page says the update server cannot be reached until the
  first one is.
- Under the Meridian theme the page opens on its own, in Meridian's fonts with a *Back to cPanel* link: cPanel 138
  gives no Meridian frame to any third-party page (its extensions can only add cards). When a later cPanel offers
  one, the plugin uses it without an update.
- Organisation and extended validation (OV / EV) are not built.
- A reseller has no overview of their accounts' certificates.
- English only.
