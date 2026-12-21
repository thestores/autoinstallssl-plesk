<p align="center">
  <img src="assets/autoinstall-ssl-plesk.png" alt="AutoInstall SSL for Plesk" width="460">
</p>

<p align="center"><b>Paid SSL certificates in Plesk, set up by pasting one token.</b></p>

<p align="center">Works with certificates from</p>
<p align="center">
  <a href="https://www.thesslstore.com/"><img src="assets/thesslstore.png" alt="The SSL Store" height="52"></a>
  &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
  <a href="https://www.gogetssl.com/"><img src="assets/gogetssl.png" alt="GoGetSSL" height="52"></a>
</p>

AutoInstall SSL is a Plesk extension for hosting providers who sell SSL certificates through a **TheSSLStore** or
**GoGetSSL** partner account (or both). The customer pastes a certificate token in Plesk and picks the website; the
extension creates the key, places the order, proves the domain, installs the certificate and replaces it before it ends.

- **Sell SSL without support work:** no CSR, key or certificate is copied by hand.
- **Your brand:** your name or logo, colour, support and renewal links on the customer pages.
- **Safe:** every customer sees only the own websites and certificates, keys stay on the server, updates are signed.
- **Linux and Windows:** one package for Plesk on both.

**Latest release:** [download](https://github.com/thestores/autoinstallssl-plesk/releases) ·
**Requires:** Plesk Obsidian 18.0.53 or newer · **Continues:** AutoInstall SSL 3.x (installs over it and moves its orders)

## Documentation

- [Wiki](https://github.com/thestores/autoinstallssl-plesk/wiki): quick start, settings, customer guide, troubleshooting.
- [Installation](https://github.com/thestores/autoinstallssl-plesk/wiki/Installation) and
  [Updating from 3.x](https://github.com/thestores/autoinstallssl-plesk/wiki/Updating-from-3.x).
- [Release notes](https://github.com/thestores/autoinstallssl-plesk/wiki/Release-Notes), [Changelog](CHANGELOG.md).

## Install

As root, with the release ZIP on the server: `plesk bin extension --install autoinstallssl_X.Y.Z.zip`.
Details: [Installation](https://github.com/thestores/autoinstallssl-plesk/wiki/Installation).

## Development

[Development notes](docs/development.md): layout of the code, the shared code it is built on, how to build and test.
