# User guide

For the owner of a website in Plesk. Your hosting provider's guide is [admin-guide.md](admin-guide.md).

You need a **certificate token** from your hosting provider. The token says which certificate you bought.

## Add a certificate

1. In Plesk open **AutoInstall SSL** (left menu, or the button of your website).
2. Choose **Add certificate** and paste your token.
3. Choose the website the certificate should protect. If your certificate can cover more names, tick the
   ones you want: `www.`, an alias, `mail.` and `webmail.` of the domain.
4. Fill in the contact and send the form.

That is all. The private key is created on the server, the order is placed, the domain is proven and the
certificate is installed, usually within a few minutes. You can close the page; the work goes on without you.

Only the main login of the account can do this. Additional users of the account cannot open the page.

## If the form warns you first

Before anything is ordered the form looks at your domain the way the certificate authority will. It may say:

- **The CAA record allows only …**: your domain's DNS names the authorities that may issue for it, and the
  one of your certificate is missing. Add it to the CAA record or remove the record.
- **… does not point to any server yet** or **a test file could not be seen from outside**: the domain
  points somewhere else, or something in front of the website hides the file. Point the domain to this
  server, or choose a DNS record as the proof.

Fix it and send the form again, or tick **Place the order anyway**. A DNS change you made a moment ago can
take a while to be seen.

## How your domain is proven

Left to itself, the extension picks the way that works:

- **File**: a small file is placed on your website. Nothing to do.
- **DNS record**: when your domain's DNS is on this server, the record is added for you. When your DNS is
  somewhere else, the page shows the record; add it at your DNS provider and choose **Check again**.
  Wildcard certificates are always proven this way.
- **Approval e-mail**: only when a DNS record is not confirmed in time. An e-mail goes to `admin@` your
  domain; open it and approve. The page tells you when this happened.

On the page of a waiting certificate you can change the way for a name, or have the approval e-mail sent again.

## What the statuses mean

| Status | Meaning |
| --- | --- |
| Not set up | The token is accepted. Choose the website. |
| In progress | The certificate authority is checking the request. |
| Ready to install | Issued, not installed yet. It is installed with the next run. |
| Active | Installed and protecting your website. |
| Renew soon | The order behind the certificate ends soon. Get a new token and choose **Renew**. |
| Renewing / Replacing | A new version is on its way. |
| Not in use | The website uses another certificate now. You can put this one back. |
| Replaced | A newer order took over the website. Kept for your records. |
| Needs your decision | The certificate was replaced somewhere else. The page asks what to do. |
| Needs attention | Something went wrong. The page says what. |
| Order ended / Ended | The order has ended. Ask your hosting provider for a new token. |

## Things you can do on a certificate's page

- **Download** the certificate and its chain, also with the private key or as a PFX file.
- **Replace certificate** (a reissue), for example to add or remove a name.
- **Renew** with a new token before the order ends. The form is filled from the old certificate.
- **HTTPS for visitors**: per website, switch the redirect from HTTP to HTTPS and HSTS on or off.
  - *Redirect*: a visitor who opens `http://` is sent to `https://`.
  - *HSTS*: browsers remember for six months to use HTTPS only and refuse anything else, also when the
    certificate has run out. Switch it on only when every page of your website works over HTTPS.
- **Activity**: what was done for your certificates, newest first, with a code that helps support.

## E-mails you may get

You are told by e-mail when validation is stuck, something failed, a DNS proof was changed to an approval
e-mail, or the order behind a certificate ends soon. They go to the contact address of your Plesk account.

## Good to know

- The certificate is replaced by itself before it ends, as long as the order behind it runs.
- If you install another certificate on the website yourself (Let's Encrypt, an upload), it is left alone.
- If a domain moves to another customer, your order stays in your list; the new owner adds their own token.
- An ACME subscription has no token. Open your website's **SSL/TLS Certificates** page in Plesk, choose
  **Request** under *ACME CA Certificate* and paste the ACME server URL, EAB Key ID and EAB HMAC Key from
  your subscription. Plesk then gets and renews the certificate itself. If you do not see that choice, ask
  your hosting provider: it needs Plesk's ACME SSL extension.

## A name is missing from the certificate

When the page of a certificate says **Not in this certificate**, the certificate authority issued the
certificate without that address. The usual reason is a `www.` address that does not point to any server (it
has no A, AAAA or CNAME record), so the certificate authority could not check it. If you use the address, point
it to this server and press **Replace now** on the same page.
