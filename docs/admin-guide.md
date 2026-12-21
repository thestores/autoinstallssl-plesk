# Administrator guide

For the hosting provider who runs the Plesk server. Customers have their own guide: [user-guide.md](user-guide.md).

> Development version. Not for production servers yet. See [compatibility.md](compatibility.md) for what
> has been tried and what is still missing.

## What the extension does

A customer buys a certificate from you and gets a **token**. In Plesk they paste the token, pick the website,
and the extension does the rest: creates the private key, places the order, proves the domain to the
certificate authority, installs the certificate and replaces it before it ends. Private keys never leave the
server; they are kept in Plesk's own certificate storage of the website.

## Requirements

- Plesk Obsidian 18.0.53 or newer (the first release whose own PHP is 8.2; older ones run PHP 8.0, which the code cannot run on), on Linux or Windows (tried on 18.0.82, AlmaLinux 9, and 18.0.83, Windows Server 2022). The extension runs on the PHP built into Plesk; the PHP version of a website does not matter.
- Outgoing HTTPS from the server to the certificate service.
- Plesk's scheduler (it runs the background job every five minutes and the daily look for an update).
- For updates from inside Plesk: outgoing HTTPS to ggssl.com.
- For HSTS on the customer's page: Plesk's SSL It! extension (bundled with Plesk).

## Install, update, remove

Install or update from the package:

    plesk bin extension --install autoinstallssl_<version>.zip

Installing a newer package over an older one is the update. Settings and the customers' certificates are kept.

The package can also be uploaded in Plesk under *Extensions → My Extensions → Upload Extension*. Plesk shows that
button only when uploads are switched on in its `panel.ini`:

    [ext-catalog]
    extensionUpload = true

### Updates from inside Plesk

The administrator's **Updates** page (button on the overview) shows the installed version and a newer one
when there is one, with its release notes. Once a day the extension looks for a new version by itself.

- **Install version X** downloads the package and hands it to Plesk's own extension installer. Before that
  the release's signature is checked against the publisher's keys built into the extension, the package
  against the signed size and checksum, and every file in it against the signed list. A package that fails
  any check is not installed, and an older or equal version never is.
- **Settings → Updates → Install new versions automatically** lets the daily look install a new version by
  itself. It is off by default. A version Plesk's installer refused once is not tried again automatically.
- The result of the last update is shown on the page. If an update did not work, the installed version stays.

From the command line:

    plesk bin extension --exec autoinstallssl update.php status
    plesk bin extension --exec autoinstallssl update.php check
    plesk bin extension --exec autoinstallssl update.php install

There is no "go back" button: to return to an earlier version, install its package by hand.

Check an installation:

    plesk bin extension --exec autoinstallssl check.php

It prints the extension and Plesk versions and whether its data folder can be written.

Remove:

    plesk bin extension --uninstall autoinstallssl

Removing takes the scheduled task away. Certificates, keys and what the websites serve are **not** touched:
they live in Plesk's own storage and stay installed. They are no longer replaced before they end.

## Where things are in Plesk

- **AutoInstall SSL** in the left menu of the administrator, resellers and customers, and as a button of
  every website.
- The administrator's entry opens the **overview**. From there: *Add or manage certificates* (the customer
  pages, for any website), *Logs*, *Runs*, *Settings*.

## Who may use it

- **Service plan permission "AutoInstall SSL (certificates by token)"** (on by default). Switch it off in a plan or for one
  subscription and the menu entry and buttons go away for that customer. Command line:

      plesk bin subscription_settings -u <domain> -ext_permission_autoinstallssl_manage_autoinstallssl false

  Certificates that already exist keep being replaced and installed after the permission is switched off,
  so a website never runs into an expired certificate because of it.
- A **customer** sees only the websites of their own subscriptions. A **reseller** sees only their own
  websites, not their customers'. The **administrator** sees all.
- **Additional users** of a customer cannot open the extension. Plesk refuses them; only the account's main
  login manages certificates.

## Overview

Every customer's certificates with status, end date and last check; what needs attention comes first.

- **Counters**: certificates, active, in progress, need attention, end within 30 days, orders to renew.
- **Needs attention** filter: only certificates with a problem or that end within 30 days.
- **Check all customers now**: starts the background run at once.
- **Check this customer now** on a row: runs one customer's check at once and brings the rows up to date.
- **Logs** on a row: that customer's entries on the Logs page.
- Warnings at the top when test mode is on, when the scheduled task is missing, or when no run has finished
  for over an hour.

### Ordering for a customer

A certificate for a customer's website belongs on that customer's list. Open the list with **Open this
customer's list** on a row of the overview, or choose the customer in **Certificate list of** above the
certificate pages, and add the token there. The customer sees and manages the certificate like one they added
themselves, and alert e-mails go to the customer. The hosting plan's switch does not stop you there.

Your own list is for your own websites: only they are offered for a new order. Certificates that were put on
your list for a customer's website by an earlier version stay there and keep being renewed and installed.
Resellers do not have this way into their customers' lists.

## Logs and Runs

- **Logs**: every call to the certificate service and every noted problem, per customer, newest first. Each
  call carries a **trace ID**; give it to support when you report a problem. Filter by customer and by
  "only problems", or download the list as a text file. Entries are kept for 30 days. Tokens are shortened
  and nothing secret is kept.
- **Runs**: what the background runs did lately and whose run failed.

## Settings

| Setting | What it does |
| --- | --- |
| Name shown above the pages | Your brand name on the customer pages and in alert e-mails. |
| Logo | PNG, JPG or WebP; made smaller on upload and shown in place of the name. |
| Accent colour | Colour of buttons and links on the customer pages. |
| Support page | Link shown to customers who need help. |
| Renewal page | Where a customer can buy the renewal; shown when an order ends soon. |
| E-mail alerts / Send a copy to | Alerts to the customer on or off, and an address that gets a copy. |
| Change a DNS record to an approval e-mail after (hours) | Default 8. 0 = never. |
| The same for a wildcard name, after (minutes) | Default 65. 0 = never. |
| Test mode | Tokens are checked against the test environment; certificates are not trusted by browsers. Switch it off before customers use the extension. |

### Reseller API credentials (TheSSLStore tokens)

The 54-character certificate tokens (TheSSLStore) no longer work on their own. The server makes every call for
such a token with your reseller **Partner Code** and **API key** (from the API settings of your reseller
account). Enter them once on Settings, card "Reseller API credentials": one pair for live certificates, and a
test pair that is only used while Test mode is on. "Save and try the credentials" tells you at once whether
each pair is accepted.

- The customer's token is still checked against its order first; a customer can only reach their own orders.
- The key is kept in a file only Plesk itself can read, is never shown again and never reaches a customer.
- Until a pair is saved, a customer who adds such a token sees "Your hosting provider has not finished setting
  up this kind of certificate on the server yet", and nothing is lost: it works once the pair is there.
- The 64-character tokens (GoGetSSL) need nothing here.

## How a domain is proven

File and DNS record come first; an approval e-mail is only the fallback.

- **File**: placed in the website's folder and in the server folder Plesk answers
  `/.well-known/pki-validation/` from; removed after the certificate is issued. Plesk's Sectigo extension
  answers that address of *every* website on the server from this one folder, so a file is not put there when
  the order also names a website of another customer on this server (or a name that points to this server):
  the file would prove that website too. The customer is then asked for a DNS record. Only plain `.txt` files
  of at most 4 KB of text are ever written.
- **DNS record**: added to the domain's zone in Plesk when this server really answers for the domain (the
  public name servers are the ones of the Plesk zone). Otherwise the record is shown to the customer to add
  at their DNS provider. Wildcards are always proven by DNS. A CNAME only ever goes on a `_…` host, and a TXT
  record never carries a mail policy (`v=spf1`, DKIM, DMARC). To tell whether this server answers for a
  domain, its name servers are looked up; when the server's own resolver is this machine (it would answer
  from the very zone in question), the public resolvers of Cloudflare and Google are asked over HTTPS, so the
  domain names are sent to them.
- **Approval e-mail**: a DNS record that is not confirmed within the time set above is changed to an
  approval e-mail to `admin@` the domain, once per name. The customer is told by e-mail and on the page.
  A file that is not accepted after an hour produces an e-mail with advice; it is never changed by itself.

Before an order is sent the set-up form checks the domain the way the certificate authority will: a CAA
record that forbids the authority, a name that points nowhere or to another server. The customer gets a
warning and can fix it or order anyway.

## Alerts

Customers get an e-mail when validation is stuck, something failed, the order behind a certificate ends
soon, or a DNS proof was changed to an approval e-mail. Mails are sent from the server administrator's
address as set in Plesk.

On Plesk for Linux the mail is a designed (HTML) card with your brand name or logo, with the plain text
beside it for mail programs that show no HTML. On Plesk for Windows the mail is plain text: Plesk's own mail
tool there cannot send both forms as one message.

Each alert that went out also puts a message into **your** Plesk notification list (the bell), with a button
to the *Needs attention* list. Plesk accepts only the administrator as a reader of that list, so customers
and resellers get the e-mail and the notes on their pages only. A customer without a contact address in
Plesk gets no alert mail; you get a message in the list instead that says nobody was told by e-mail.

## Working beside Plesk's own SSL tools

- A website that got another valid certificate after ours (SSL It!, Let's Encrypt, an upload) keeps it. Ours
  is shown as **Not in use** and the customer can put it back.
- When SSL It!'s "Keep websites secured" is on for a subscription, the customer is told that Plesk may
  replace the certificate by itself.
- Mail (IMAP, POP3, SMTP) and webmail follow the website's certificate unless the customer chose another one.
- A wildcard also goes on the subdomains one level below that have no certificate of their own.

## ACME subscriptions

An ACME subscription is not added with a token. Plesk's own **ACME SSL** extension requests and renews
these certificates; this extension is not involved and does not show them in its lists or alerts.

What the server needs: Plesk 18.0.67 or newer, SSL It! 1.21 or newer, and the ACME SSL extension
(Extensions catalog, or `plesk bin extension --install acme`).

What the customer does, once per website:

1. Take three values from the subscription's page where it was bought: **ACME server URL**, **EAB Key ID**
   and **EAB HMAC Key**.
2. In Plesk open the website, then **SSL/TLS Certificates**, and under *ACME CA Certificate* choose
   **Request**.
3. Paste the server URL into *ACME Directory URL* and the two keys into their fields.
4. Tick only names that are in the subscription, keep *HTTP — a file on the website*, and choose
   **Request**.

The certificate is installed on the website and Plesk renews it by itself ("Managed by ACME renewal").

Checked on Plesk 18.0.82 for Linux with one website name and the HTTP check. Not checked yet: a renewal,
the DNS check, wildcards, the www and webmail names, Plesk for Windows.

## When domains and customers change

- A removed or renamed domain, subdomain or alias is noticed within five minutes; a certificate whose website
  is gone is no longer shown as installed.
- An order **never changes hands** with its domain. After a domain goes to another customer the order stays
  in the list of the customer who added the token; the website keeps its certificate. The new owner adds a
  token to manage it.
- The list and tokens of a removed Plesk user are deleted once Plesk confirms the user is gone.

## Moving from AutoInstall SSL 3.x

This version has the extension ID of the earlier version 3.x (`autoinstallssl`), so installing the package on a
server that runs 3.x puts this version **in its place**: Plesk treats it as an update. Version numbers continue
from 3.x, so the first version of this line is 4.0.0.

Version 3.x ran on Plesk 17.0 and later; this version needs Plesk Obsidian 18.0.53. On an older Plesk the package
is refused and 3.x stays as it is: update Plesk first.

What the install does on such a server:

- The pages, menu entries and scripts of 3.x are replaced, and its two scheduled tasks are removed. From that
  moment 3.x does nothing any more.
- What 3.x keeps in Plesk's own database (its orders with their tokens, its settings) is left as it is, and the
  certificates it installed stay on the websites.
- This version starts in the mode 3.x worked in (live or test). If 3.x (3.7.0 or later) has a Partner Code and
  API key saved, they are taken over; a pair saved in this version is never replaced. The tokens of 3.x only work
  with your reseller API credentials: on a server with an older 3.x, save them in *Settings* right after the install.
- The background job then moves the 3.x orders over by itself, a few every five minutes. **Until an order is
  moved nothing renews it.** The overview shows a button **Move from 3.x**: the page lists every 3.x order,
  says what happens to each, and lets you move one, or all that are ready (15 at a time), yourself.

Moving an order:

1. checks the saved token with the certificate service: it must be that very order and it must have a certificate;
   the website must use that certificate now (see "Website uses another certificate" below);
2. puts the token on the list of the customer who owns the domain now;
3. keeps the certificate that is installed (its private key is found in Plesk's storage), nothing is reissued;
4. marks the 3.x row as moved. The copy of the order's private key that 3.x keeps in its own table is removed:
   the key stays in Plesk's storage with its certificate.

The storage entry 3.x made for the order (`<domain>-<order>`) is removed from Plesk once a later certificate of
the order has replaced it, as 3.x did. Entries with other names are never removed.

Customers are not asked for anything. When a step does not work out, nothing is changed and the row says why.
An order that was refused is tried again once a day.

| Row says | Meaning |
| --- | --- |
| Ready to move | Will be moved as described. |
| Moved | Done; this version looks after the order now. |
| Ready to move, "read from the order" | 3.x has no usable token for the order (it was found by its sync script and never given one). The token is read from the order itself, by its order number, with your reseller API credentials, and then passes the same checks as a saved one. Only an order of your own reseller account can be read. |
| No token / Token unreadable | 3.x has neither a usable token nor an order number. The customer adds the token on the AutoInstall SSL page. |
| Domain gone | The domain is not on this server any more; skipped. |
| Waiting for its certificate (shown after a try) | The order has no certificate yet. It is tried again once a day. |
| The earlier version asked for a new certificate (shown after a try) | 3.x had asked for a replacement of this order and was waiting to install it. The order is looked at every hour; when the certificate is issued, it is installed on the website (with the private key from Plesk's storage, or the copy 3.x kept in its own table) and the order is moved. |
| Website uses another certificate (shown after a try) | The website does not use this order's current certificate: a newer order of the same domain is on it, the customer put another certificate there, or it has none. Nothing is changed, so an older order can never put itself back over a newer one. If the order should protect the website, the customer adds its token on the AutoInstall SSL page. |
| Replaced earlier / Ended | Nothing to move. |

From the command line: `plesk bin extension --exec autoinstallssl migrate.php list | run [ROW]`.

### Development builds up to 0.36 ("SSL Automation")

Up to 0.36 this extension had the ID `sslautomation`. Installing this version on such a server copies its
settings, API credentials, logo, logs and the customers' certificate lists and then removes `sslautomation`.
A plan or subscription where the permission was switched off has to be switched off again under its new name
(see "Who may use it").

## Where the data is

- Settings, overview, logs: the extension's var folder, `/usr/local/psa/var/modules/autoinstallssl/`.
- Each customer's list: `owners/<client ID>/.autoinstallssl/` in that folder.
- Private keys and certificates: Plesk's certificate storage of the website.

## Languages

The customer pages follow the language the signed-in user has chosen in Plesk; mails to a customer use the
language of that customer. French is translated; any other language shows English. Your own pages (overview,
settings, logs, updates) and the reseller's overview are in English.

A user can only choose a language your Plesk licence allows: with a licence without language packs Plesk
offers English alone, and the pages stay in English. The French pages were read on the test servers with the
language set by hand, because their licence has no language packs; a French Plesk session itself was not
seen. A note an order got earlier stays in the language it was written in.

## Known limits

- Plesk backups carry the extension's data: a customer's backup the customer's certificate list, a
  subscription's backup the orders of its websites, a server backup also your settings and API credentials.
  A restore never replaces what is already there. A list restored on another server waits until the customer
  confirms that this server looks after the certificates now. Restoring a removed customer and a whole
  server has not been tried yet.
- When Plesk is a hidden primary and other name servers answer for a domain, the DNS record is shown to the
  customer instead of placed.
- A reseller has no overview of their customers' certificates.
- English only.
