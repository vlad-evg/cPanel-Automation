# SSL certificates for cPanel

A cPanel & WHM plugin: an account owner pastes a certificate token, and the plugin creates the key, places the
order, proves the domain, installs the certificate and replaces it before it ends.

> Development version. Not for production servers yet.

- [Administrator guide](docs/admin-guide.md): install, WHM pages, settings, how domains are proven, data, limits.
- [User guide](docs/user-guide.md): for the account owner in cPanel.
- [Compatibility](docs/compatibility.md): what has been tried.
- [Changelog](CHANGELOG.md)

Install from this folder, as root: `bash packaging/install.sh`.
