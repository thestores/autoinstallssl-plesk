# AutoInstall SSL for Plesk (extension ID: autoinstallssl)

The new AutoInstall SSL (in development as 0.x, public as 4.0.0). It has the extension ID of the earlier
version 3.x and is installed in its place. One Plesk extension for TheSSLStore and GoGetSSL certificate tokens, talking only to the GGS Gateway.
Plan and tracker: see the "Unified Plesk extension" plan document and tracker sheet.

Guides: [administrator](docs/admin-guide.md), [user](docs/user-guide.md), [compatibility](docs/compatibility.md), [changelog](CHANGELOG.md).

## Layout

- `meta.xml`, `htdocs/`, `plib/` - the Plesk extension (controllers, views, scripts, `plib/library` = the Plesk adapter).
- `plib/vendor/core/` - the **shared core**, the same code the cPanel plugin runs. It is NOT in this repository:
  `tools/build.sh` copies it from the cPanel plugin's repository at the commit named in `core.lock`
  (without the cPanel-only folders). Move `core.lock` on purpose, after both plugins' tests pass.
- `plib/library/Guard.php` - the wall between customers. Extension code runs as Plesk's own user for
  everybody, so every domain must come from the guard.

## Working on it

    bash tools/qa.sh          # build, lint with the panel PHP, install on the dev server, run the self-check
    bash tools/qa.sh lint

`tools/qa.env` (not in git) names the dev server: `QA_HOST`, `QA_KEY`.

## Menus and plan permission

`plib/hooks/CustomButtons.php` puts "AutoInstall SSL" into the left menus and next to every website.
`plib/hooks/Permissions.php` adds the service plan permission `manage_autoinstallssl` (on by default; command line:
`plesk bin subscription_settings -u <domain> -ext_permission_autoinstallssl_manage_autoinstallssl false`). The guard
leaves out the domains of a subscription without it, so pages and buttons follow the switch. The background
job does not ask for it: certificates that exist are kept alive.

## Administrator pages

`plib/controllers/AdminController.php` (administrator only) + `plib/library/AdminApp.php`: overview, settings, log.
The numbers of the overview and the checks of the settings are the shared `SslPlugin\Whm\Overview` and
`SslPlugin\Whm\Settings` (the cPanel plugin's WHM side); the page texts are this project's own templates in
`plib/templates/plesk/`, which `tools/build.sh` puts beside the shared templates. Settings are saved to
`config.json` in the extension's var folder; the job's own log is `job.log` there (`plib/library/Log.php`).

## Subdomains, aliases, mail and webmail

- `Modules_Autoinstallssl_Domains::domainFor()` maps a certificate name to the website it belongs to: the website
  itself, `www.`, `*.`, an alias (`domain_aliases`, web on), `mail.<domain>` and `webmail.<domain>` of a main
  domain with mail. `extraNames()` offers the last three kinds on the set-up page; `provenByDnsOnly()` says
  which of them need a DNS record (webmail).
- The shared core installs a wildcard on the websites one level below it that have no certificate of their own
  (`Installer::targets()`), and never installs on a website the certificate does not name.
- `Modules_Autoinstallssl_Sites::install()` binds mail and webmail after the website (`domain_pref --update
  -mail_certificate / -webmail_certificate`) when they had none or the website's previous certificate.
  Mail stays on the previous certificate while that one names `mail.<domain>`, the new one does not and it is
  still valid; `mailCatchUp()` (every run of the job) moves mail and webmail off a certificate that has run out,
  and `Keys::cleanup()` leaves an entry mail still uses.
- Other certificates: `Sites::leavesOtherCertificates()` makes the shared installer leave a website that uses
  another valid certificate (record field `away`, status "Not in use", page action `takeback`);
  `Sites::hints()` + `Repository::keepSecured()` show SSL It!'s "Keep websites secured" (subscription property
  `urn:ext:sslit:plan-item-sdk:keep-secured`). Check: `tests/manual/walk-away.sh LOGIN RECORD [back]`.
- Reissue and renewal: `tests/manual/walk-reissue.sh LOGIN RECORD` (`MORE="..."` changes the extra names,
  `STOP=1` only shows the page) and `tests/manual/walk-renew.sh LOGIN OLD_RECORD < new-token`. Alert mails are
  sent from `Modules_Autoinstallssl_Job::sender()` (the Plesk administrator's address).
- Changes in Plesk: `plib/library/EventListener.php` (Plesk reads it from `library/`, not `hooks/`; it runs as
  Plesk's own user also for a root command) only leaves the note `sites.changed`; the next run then does
  the core's look at vanished websites and `forget()` for removed users. An order never changes hands: after a
  domain went to another customer the record stays with the customer who added the token (not installed any
  more), the certificate stays on the website, and the new owner adds a token to manage it. Event names seen on 18.0.82: `site_subdomain_update`,
  `site_subdomain_move`, `site_move`, `domain_owner_change`, `client_delete`.
- Check of a token for an order that already has its certificate: `tests/manual/walk-add.sh LOGIN < token`.
- Replaced somewhere else, managed elsewhere, server move: `tests/manual/walk-takeover.sh LOGIN RECORD
  [install|elsewhere|here|claim]`. An outside replacement for a sandbox order comes from
  `plesk bin extension --exec autoinstallssl dev-outside-reissue.php LOGIN RECORD [KEYFILE]`; Plesk takes a key only
  with its request or certificate (`plesk bin certificate --create NAME -domain D -key-file F -csr-file F.csr`).
  A server move is tried by changing `server_id` in the customer's `store.json` (load and write it as JSON,
  never with sed).
- Check on the dev server: `MORE="alias.tld webmail.example.tld" tests/manual/walk-enroll.sh LOGIN DOMAIN < token`.

## Downloads

The page of an installed certificate offers its files for use elsewhere: certificate, intermediate certificates,
both together, the private key and a password-protected PFX file. The shared page code makes the file
(`SslPlugin\Order\Downloads`, from the certificate the website uses); `IndexController::send()` sends it instead
of a page. Check on the dev server: `tests/manual/walk-download.sh LOGIN RECORD` (`STRANGER=login` also tries
another customer's session).

## DNS validation

`plib/library/ProofZones.php` places the validation record through Plesk's own zone classes (`pm_Dns_Zone`,
`pm_Dns_Record`), and only when the public DNS names this zone's name servers for the domain (system resolver;
a public resolver over HTTPS when the server resolves through itself). Plesk hands a changed zone to the name
server when the request or script has ended, so a record cannot be read back from the name server in the same run.
Check on the dev server: `plesk bin extension --exec autoinstallssl dev-dns-check.php <login> <domain> [<other customer's domain>]`.

## Background job

`plib/scripts/post-install.php` puts `plib/scripts/job.php` into Plesk's scheduler (every ten minutes, as Plesk's
own user). It goes through every Plesk user that has certificates here and runs the shared
`SslPlugin\Worker\AccountJob` with a panel limited to that user (`plib/library/Job.php`).
By hand: `plesk bin extension --exec autoinstallssl job.php [login]`.

## Releases

    python tools/package.py   # dist/autoinstallssl_<version>.zip, built from the committed files, without dev scripts

A release is built on `release/X.Y.Z`, tagged `vX.Y.Z`, then merged into `main`. `release_notes.txt` gets a new
top entry for every version.

The extension ID and name are placeholders until the product name is decided.
