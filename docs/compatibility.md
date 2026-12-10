# Compatibility

What the plugin has been tried on. "Tried" means walked through on the development server with test (sandbox)
certificates; no production server has run it yet.

## Platform

| | Status |
| --- | --- |
| cPanel & WHM 138, AlmaLinux 9, cPanel's PHP 8.4 | Tried |
| Older cPanel & WHM versions | Not tried |
| CloudLinux, other operating systems cPanel supports | Not tried |
| Jupiter theme | Tried |
| Meridian theme | Tried: icon and pages work, in a page of their own with Meridian's fonts and a way back to cPanel. cPanel 138 gives third-party pages no Meridian frame (its extensions are cards only) |
| Apache | Tried |
| LiteSpeed / OpenLiteSpeed | Validation file self-check adjusted; not tried end to end |

## Certificates

| | Status |
| --- | --- |
| Single name (with `www.`) | Tried |
| Several names, `www.` as an extra name on multi-domain orders | Tried |
| Wildcard (DNS proof, installed on subdomains one level below) | Built and unit-tested, not tried end to end |
| RSA 2048 key | Tried |
| RSA 4096 and ECDSA keys | Offered on the form, not tried end to end |
| Organisation and extended validation (OV / EV) | Not built |
| Tokens of both sellers | Tried with test tokens of both |

## Proving the domain

| | Status |
| --- | --- |
| File | Tried |
| DNS record, DNS on this server | Tried |
| DNS record, DNS elsewhere (record shown to the customer) | Tried |
| Changing the way for a waiting name | Tried |
| Approval e-mail as fallback for a DNS record, sending it again | Tried |
| File with cPanel's HTTPS redirect on | Tried |

## Life of a certificate

| | Status |
| --- | --- |
| Order, issue, install | Tried |
| Replace now, with and without changed names | Tried with one seller; the other waits for a fix in the certificate service |
| Automatic replacement before the end | Tried with shortened dates |
| Renewal with a new token | Tried |
| A certificate replaced somewhere else (take over, leave to the other system) | Tried |
| Server move | Built and unit-tested, not tried end to end |
| AutoSSL next to the plugin, names given back to AutoSSL | Tried |
| Subdomain removed, account renamed or removed, backup restored on the same server (hooks) | Tried |
| Account transferred from another server | Not tried |
| Downloads (certificate, intermediates, key, PFX), also of an issued certificate not installed here | Tried |
| HTTPS redirect per website | Tried |
| Update from inside WHM: install, refusals, automatic undo, going back | Tried with a test release and test key |

## Not there yet

- A published signed release (the update itself is built; the first release waits for its signature).
- The Meridian frame around the page, once cPanel offers one to plugins (used automatically then).
- Migration from AutoInstall SSL 3.x.
- A reseller's overview of their accounts.
- Languages other than English.
