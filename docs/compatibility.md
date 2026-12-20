# Compatibility

What the extension has been tried on. "Tried" means walked through by hand on the development server with
test (sandbox) certificates; no production server has run it yet.

## Platform

| | Status |
| --- | --- |
| Plesk Obsidian 18.0.82, AlmaLinux 9, panel PHP 8.4 | Tried |
| Plesk Obsidian 18.0.53 – 18.0.81 | Minimum is 18.0.53 (decided 2026-12-20: the lowest release the code can run on). 18.0.53 is the first release whose own PHP is 8.2; 18.0.52 and older run PHP 8.0, the code needs 8.1. Not walked on these releases; the code passes a syntax check and the core tests on panel PHP 8.2 and 8.3, which they ship |
| Other Linux distributions Plesk supports | Not tried |
| Plesk Obsidian 18.0.83, Windows Server 2022, IIS, MailEnable, panel PHP 8.4 | Tried: order with file proof, install, reissue, HTTPS redirect, HSTS, downloads, alert mail, overviews. DNS proof, wildcard, mail names and migration from 3.x not tried on Windows |
| nginx in front of Apache (Plesk default) | Tried |

## Certificates

| | Status |
| --- | --- |
| Single name (with `www.`) | Tried |
| Wildcard | Tried (DNS proof, installed on subdomains one level below) |
| Several names (alias, `mail.`, `webmail.`, subdomains) | Tried |
| RSA 2048 key | Tried |
| RSA 4096 and ECDSA keys | Offered on the form, not tried on Plesk |
| Organisation and extended validation (OV / EV) | Not built |
| Tokens of both sellers | Tried with test tokens of one seller; the other not yet |

## Proving the domain

| | Status |
| --- | --- |
| File | Tried |
| DNS record, DNS on this server | Tried |
| DNS record, DNS elsewhere (record shown to the customer) | Tried |
| Approval e-mail as fallback for a DNS record | Tried |
| Advice e-mail for a file that is not accepted | Tried |
| Plesk as hidden primary, zones synced to other name servers | Not supported yet (record is shown) |

## Life of a certificate

| | Status |
| --- | --- |
| Order, issue, install | Tried |
| Reissue with changed names | Tried |
| Renewal with a new token | Tried |
| Automatic replacement before the end | Built; not seen with a real certificate close to its end |
| Mail and webmail follow the website | Tried |
| Another certificate put on the website (SSL It!, Let's Encrypt) | Tried: left alone |
| Domain removed, renamed, moved to another subscription or owner | Tried |
| Customer removed | Tried |
| Reseller removed together with customers | Not tried |

## Who sees what

| | Status |
| --- | --- |
| Customer: own websites only | Tried |
| Reseller: own websites only | Tried |
| Reseller's customer: own websites only | Tried |
| Additional users | Refused by Plesk; not supported |
| Service plan permission off | Tried |

## Not there yet

- Extension data moved with Plesk Migrator (backups carry it since 0.31.0; a migration was not tried).
- Update from inside Plesk with a signed package.
- Migration from AutoInstall SSL 3.x.
- A reseller's overview of their customers.
- Languages other than English.
