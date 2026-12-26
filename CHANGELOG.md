# Changelog

Short public list. The full notes of every version are in [release_notes.txt](release_notes.txt).
Versions up to 4.1.1 were development versions.

## 4.1.4 – 2026-12-26
Texts and layout only.
- Pages said the background job runs every ten minutes; it runs every five since 4.1.2.
- Move from 3.x: while nothing can be moved yet (the earlier version worked in the other mode, or the reseller
  API credentials are missing) the page no longer counts orders as "ready to move".
- Certificate page: the "HTTPS for visitors" card has the same spacing as the other cards.

## 4.1.3 – 2026-12-22
Fixes from a full code review. Update recommended for every server with more than one customer.
- Validation files: Plesk's Sectigo extension shows `/.well-known/pki-validation/` of every website from one
  server folder. A file is no longer put there when it would also prove another customer's website on this
  server; the customer is asked for a DNS record instead. Only plain `.txt` files with a short text are written,
  and a file in the server folder is only removed while it still holds this order's content.
- DNS validation records: a CNAME only on a `_` host, never a TXT record with a mail policy (`v=spf1`...).
- The administrator's own certificate list reaches the same websites in the background job as on its page.
- An order or replacement without a clear answer is checked before a new try, and its key is kept for a week.
- A long install on many websites is not started twice; one certificate with an error no longer stops the
  background run for the others; an unknown order status no longer resets the validation timers.
- Moving 3.x orders: an unexpected error stops only that order, and the order is put back as it was.

## 4.1.2 – 2026-12-21
Two fixes from the security scan of 4.1.0 (both rated low):
- Moving an order from 3.x: one move at a time on the server. The button on the page, the command and the
  background job could take the same order at the same moment.
- Restoring a backup made on another server into an empty list: the orders and the mark "from another server"
  are saved in one write. Before, the mark was written in a second step that could fail unnoticed, and
  automatic work would then not have waited for the customer's confirmation.

## 4.1.1 – 2026-12-21
- The background job runs every 5 minutes instead of every 10, so an order that waits for its certificate is
  picked up sooner. A certificate that is issued and installed is still looked at once a day. The update
  puts the new schedule in place by itself.

## 4.1.0 – 2026-12-21
- GoGetSSL tokens: the rules of the product (validation type, wildcard or not, allowed proofs) are now read
  from the order by its token, once per certificate. Until now only TheSSLStore orders had them.
- Shared code 4.1.0-dev: the same warning or error is written to a customer's activity once in six hours.

## 4.0.2 – 2026-12-20
- Lowest Plesk is now Obsidian 18.0.53 (was 18.0.60): the first release whose own PHP is 8.2.

## 4.0.1 – 2026-12-20
- Shared code 4.0.0-dev: the owner is told once when an order is cancelled before its certificate was installed;
  the note about a name missing from the certificate now comes from the shared pages (same text).
- Guide: uploading the package in the Plesk interface needs `extensionUpload = true` in Plesk's `panel.ini`.

## 4.0.0 – 2026-12-20
- Version numbers continue from AutoInstall SSL 3.x: this is the version a server with 3.x is updated to.
- Update from 3.x: an order whose replacement 3.x had asked for and not installed yet is looked at every hour;
  the new certificate is installed when it is issued, and the order is moved.
- Certificate page: the note about a name missing from the certificate says the address does not point to any
  server (instead of "no DNS record").

## 0.37.0 – 2026-12-20
- The extension is now **AutoInstall SSL**: name, logo, menu entry and icons. Its extension ID is `autoinstallssl`,
  the ID of the earlier version 3.x, so it is installed in place of 3.x and moves the 3.x orders over by itself.
- Development builds up to 0.36 (`sslautomation`) are taken over and removed by the install.

## 0.36.0 – 2026-12-20
- The certificate page says when an ordered name (usually a www address without a DNS record) is not in the
  installed certificate.

## 0.35.1 – 2026-12-20
- Reissue page: the help line about a removed name no longer names another panel's feature.

## 0.35.0 – 2026-12-20
- The administrator can open a customer's certificate list and order there in the customer's name; the
  administrator's own list offers only the administrator's own websites.

## 0.34.0 – 2026-12-20
- Overview: search by customer or domain, 50 rows per page, a note when a newer version is waiting.
- The administrator is told in Plesk's notification list when a customer without a contact address could
  not be sent an alert.
- The certificate page says which certificate the domain's mail and webmail use.

## 0.33.0 – 2026-12-20
- Languages: customer pages and mails in the customer's Plesk language. French is the first translation;
  other languages show English.

## 0.32.0 – 2026-12-20
- Alert e-mails are designed (HTML, with the plain text beside it) on Plesk for Linux. Plesk for Windows keeps
  plain text.
- Shared core moved to its main line: prices are left out of every log, smaller fixes.

## 0.31.1 – 2026-12-19
- Fix: after a removed customer or website is restored from a backup, the orders find their private keys again
  (Plesk gives the restored storage entries new numbers).

## 0.31.0 – 2026-12-19
- Plesk backups now carry the extension's data: the customer's certificate list (with a customer's or a
  subscription's backup) and the hosting provider's settings and API credentials (with a server backup). A
  restore never overwrites what is there.

## 0.30.0 – 2026-12-19
- OV / EV orders: the certificate page says whether the certificate authority still checks the organisation or
  has confirmed it (DigiCert brands; other brands keep the general note).

## 0.29.3 – 2026-12-19
- Security hardening: the certificate storage checks once more, on its own, that a website belongs to the
  signed-in customer before it adds, changes, removes or assigns anything. No way to reach it for another
  customer's website was found; this is a second lock behind the first.

## 0.29.2 – 2026-12-19
- Fix: an extra name that is proven with a DNS record (its test file cannot be seen from outside, or a webmail
  name) no longer waits for a file when the order comes back with a file for it; the DNS record is asked for
  again and added.

## 0.29.1 – 2026-12-19
- Move from 3.x: the copy of the private key the earlier extension keeps in its own table is removed when the
  order is moved.

## 0.29.0 – 2026-12-19
- Move from 3.x: the reseller Partner Code and API key saved in the earlier extension (3.7.0 or later) are taken
  over, so the administrator does not enter them a second time.

## 0.28.0 – 2026-12-18
- Move from 3.x: orders the earlier extension keeps without a token are moved too. The token is read from the
  order by its number with the reseller API credentials; the customer is not asked.

## 0.27.1 – 2026-12-18
- Move from 3.x: an order is moved only when the website uses that order's certificate now, so an older order
  of a domain cannot put itself back over a newer one. The private key is found also for customers with many
  certificates. The storage entry 3.x made is cleaned up after the next replacement.

## 0.27.0 – 2026-12-18
- Move from AutoInstall SSL 3.x: an administrator page that moves the earlier extension's orders over, one by
  one or all at once, keeping the installed certificates. Customers are not asked for a token.

## 0.26.0 – 2026-12-18
- The 54-character (TheSSLStore) tokens work again: the administrator enters the reseller Partner Code and API
  key once on Settings.
- OV / EV orders ask for the organisation; an order's wildcard extra names can be chosen; a DNS proof is looked
  up before the certificate authority is asked.

## 0.25.0 – 2026-12-15
- Updates from inside Plesk: the administrator's Updates page, a daily look for a new version, optional
  automatic install. Every release is checked against the publisher's signature before Plesk installs it.

## 0.24.0 – 0.24.1 – 2026-12-14
- Runs on Plesk for Windows.
- A certificate validated by a DNS record no longer waits an hour for a check that was asked too early.

## 0.23.0 – 2026-12-12
- Resellers get a read-only overview of their own and their customers' certificates.

## 0.22.0 – 2026-12-10
- The extension's ID is now `sslautomation`.

## 0.21.0 – 0.21.1 – 2026-12-10
- The DNS record is also added to the Plesk zone when other name servers answer for the domain.
- Fix: a certificate that lost all its websites no longer puts itself back on a website.

## 0.20.1 – 2026-12-10
- Documentation: administrator guide, user guide, compatibility page, this changelog.

## 0.20.0 – 2026-12-09
- "HTTPS for visitors" on a certificate's page: redirect from HTTP to HTTPS and HSTS, per website.

## 0.19.0 – 2026-12-09
- The administrator gets a message in Plesk's notification list for each alert sent to a customer.

## 0.18.0 – 2026-12-09
- Overview: check one customer now, "Needs attention" filter, link to the customer's logs.

## 0.17.0 – 0.17.2 – 2026-12-09
- Administrator's Logs page: calls to the certificate service per customer with trace IDs, filter, download.
- The warning before an order says that a recent DNS change can take a while to be seen.
- Access rules checked for resellers, their customers and additional users.

## 0.16.0 – 2026-12-09
- Logo upload in the settings.

## 0.14.0 – 0.15.0 – 2026-12-09
- A DNS record that is not confirmed in time is changed to an approval e-mail; the waiting times are settings.
- Advice by e-mail when a validation file is not accepted.

## 0.13.0 – 0.13.1 – 2026-12-09
- A waiting name can be proven another way; the approval e-mail can be sent again.
- Choices for a certificate that was replaced somewhere else.

## 0.12.0 – 0.12.1 – 2026-12-08 / 09
- Changes in Plesk are followed: domain removed, renamed, moved, owner changed, customer removed.
- An order stays with the customer who added the token when its domain changes owner.

## 0.11.0 – 2026-12-08
- Reissue and renewal with a new token; alert e-mails come from the server administrator's address.

## 0.10.0 – 2026-12-08
- Works beside SSL It! and Let's Encrypt: another valid certificate on a website is left alone.
- Checks before an order is sent (CAA record, where the domain points).

## 0.9.0 – 0.9.1 – 2026-12-08
- Subdomains, aliases, `mail.` and `webmail.` names; mail and webmail follow the website's certificate.

## 0.8.0 – 2026-12-08
- Download of the certificate, chain and private key.

## 0.7.0 – 0.7.1 – 2026-12-06 / 08
- DNS validation, wildcard certificates.
- Fixed: two certificates of one customer for the same website took turns.

## 0.6.0 – 2026-12-06
- Pages for the hosting provider: overview, settings, log.

## 0.5.0 – 2026-12-06
- Menu entries and the service plan permission.

## 0.4.0 – 2026-12-06
- First package: token, order, file validation, install, background job every ten minutes.
