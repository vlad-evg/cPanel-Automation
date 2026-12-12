# Changelog

Short public list. All versions so far are development versions; there is no release package yet.

## 0.29.1 – 2026-12-12
- A name that was given a way to be proven but nothing to place (no file, no DNS value) for ten minutes is asked
  for the same way once more by the background job. Seen on names added by "Replace now": the certificate no
  longer waits for the customer to pick the way again by hand.

## 0.29.0 – 2026-12-10
- Certificate page: the period the order was bought for ("Order period: 1 year"), from the certificate service.

## 0.28.0 – 2026-12-10
- Signed self-update. The module looks for a new version once a day; WHM shows it with its notes and installs it
  on request (or by itself, if set in WHM > Settings). Every version is checked against the publisher's
  signature and every file against the signed list before anything changes; the installed version is kept and
  put back when the new one does not start. One step back is possible from the new Updates page.

## 0.27.0 – 2026-12-10
- cPanel: "E-mail alerts" page. The customer can send alerts to another address or switch them off for the
  account; the hosting provider's copy address still gets them.

## 0.26.0 – 2026-12-10
- Downloads also for an issued certificate that no website here uses (not installed yet, not in use, managed
  elsewhere): the files come from the certificate service, the key from cPanel when it is there.
- Intermediates cPanel does not keep for a website are taken from the order when they belong to that certificate.
- Fix: cPanel's "no bundle" sentence was taken for intermediate certificates (download with intermediates,
  putting a previous certificate back).

## 0.25.0 – 2026-12-10
- WHM overview: "Download diagnostics", one text file for support with versions, scheduler state, settings,
  certificates and recent problems with trace IDs.

## 0.24.2 – 2026-12-10
- Meridian theme: the page uses Meridian's fonts and a lighter top bar with the way back to cPanel.

## 0.24.1 – 2026-12-10
- Documentation: administrator guide, user guide, compatibility page, this changelog.

## 0.24.0 – 2026-12-09
- "HTTPS for visitors" on a certificate's page: cPanel's redirect from HTTP to HTTPS, per website.

## 0.23.0 – 0.23.2 – 2026-12-09
- "Needs your attention" at the top of the certificate list.
- A server error from the certificate service after an order or replacement no longer counts as refused: the
  order is checked first and nothing is sent twice.
- A replacement asked for by hand no longer promises an automatic retry when it is refused.

## 0.22.0 – 2026-12-09
- Signature check for future updates, without the sodium extension.

## 0.21.0 – 2026-12-09
- Activity screen for the account; the `www.` address can be added on multi-domain orders.

## 0.19.0 – 0.20.0 – 2026-12-09
- Prove a waiting name another way; send the approval e-mail again.
- WHM Logs page with trace IDs.

## 0.16.0 – 0.18.0 – 2026-12-08
- Checks before an order is sent (CAA, where the name points, the validation file seen from outside).
- Change the extra names on a replacement.
- Names taken off a certificate are given back to AutoSSL.

## 0.14.0 – 0.15.0 – 2026-12-08
- Order limits from the token: how many extra names and wildcards.
- A wildcard also goes on the subdomains one level below that have no certificate of their own.

## 0.10.0 – 0.13.0 – 2026-12-06
- E-mail alerts, cPanel hooks, branding with logo, downloads.

## 0.9.0 – 2026-12-06
- Renewal: warnings before the order ends, Renew with a new token.

## 0.1.0 – 0.8.0 – 2026-12-05
- Token, order, domain validation, install, background job, WHM overview and settings, automatic and manual
  replacement, take over a certificate replaced elsewhere, server move.
