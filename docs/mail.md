# Sending e-mail

Invoices, credit notes, quotes and payment reminders can be sent by e-mail
from the document view ("Send by e-mail"), and recurring invoices can be
sent automatically. There are two ways out:

## Recipient

Invoices, corrections and payment reminders go to the customer's "E-mail for
invoices", if there is one, everything else to the normal e-mail address.
The address stored now counts, also for invoices issued earlier. New
e-invoices name it as electronic address of the buyer (BT-49).

## More attachments

Files from Nextcloud or from the computer can be added in the send dialog, at
most 10 files and 15 MB together (`Mail\ExtraAttachments`). They are sent but
not stored; the audit log records name and SHA-256 of every file sent. Files
shared without permission to download are refused. The MCP tools cannot add
files.

## 1. The mail server of Nextcloud (default)

Without further setup Faktura uses Nextcloud's own mailer, configured by an
admin under *Administration settings → Basic settings → Email server*.

- Sender: the address of the Nextcloud instance (`mail_from_address@mail_domain`,
  e.g. `noreply@cloud.example.org`) with the company name as display name.
- Reply-To: the e-mail address of the company (company data), so answers
  reach the company.

`Mail\MailServerStatus` reports whether this can work, with the same rules as
Nextcloud's own "Email test" setup check:

| state        | meaning                                                        | send dialog                         |
|--------------|----------------------------------------------------------------|-------------------------------------|
| `ok`         | mail domain set or test mail succeeded                         | no hint                             |
| `unverified` | settings changed, test mail failed                             | warning, sending allowed            |
| `missing`    | nothing configured (no mail domain, no test mail)              | error, "Send" disabled              |
| `disabled`   | `mail_smtpmode` = `null`                                        | error, "Send" disabled              |

Admins get a link to the mail server settings in the hint.

## 2. An own sender account of the company

*Company settings → E-mail* (owners only). Settings are stored as JSON in
`faktura_companies.mail_account`, the password encrypted with `ICrypto` in
`mail_secret`; it is never sent back to the browser.

- SMTP server, port, encryption (SSL/TLS, STARTTLS, none), user name, password.
- Sender address and name (empty: company name). Reply-To stays the company
  address when it differs.
- Optional copy in the "Sent" folder of the same mailbox by IMAP `APPEND`
  (same user name and password). A missing folder is created; the
  connection test lists the existing folders.
- "Take over from the receipt inbox" copies server, user name and the
  encrypted password of a receipt inbox mailbox (only the user who set up
  that mailbox may do this, as in the inbox itself).
- "Test and send a test e-mail" logs in to SMTP (and IMAP), sends a test
  e-mail to the company address and stores the copy, without saving.
- The stored password is only used for the server, encryption and user name
  it was saved with. When one of them changes, it has to be entered again;
  otherwise one owner could read the password another one entered.

When the account is switched on, every send (documents, reminders,
recurring invoices, MCP tools) goes through it; Nextcloud's mailer is not
used. A failure to store the copy in "Sent" is logged but does not fail the
sending.

Implementation: `Mail\Smtp\SmtpClient` (EHLO, STARTTLS, AUTH PLAIN/LOGIN,
dot-stuffing; shares the TLS socket with the IMAP client of the receipt
inbox), `Mail\MimeMessage` (UTF-8 text as quoted-printable, attachments as
base64, RFC 2047 headers, no Bcc header), `Mail\CompanyMailer`,
`Service\MailAccountService`. Servers in local networks are refused unless
`allow_local_remote_servers` is set, like all outgoing connections of
Nextcloud. This also applies to a public name that leads to a local address
(`SocketStream::addresses()`). Answers of a server and the whole connection
have limits for size and time.

Nextcloud writes the arguments of all functions on the way to the log
together with an exception. Parameters that hold a password or a key
therefore have the attribute `#[\SensitiveParameter]`.

Not supported yet: OAuth login (Gmail, Microsoft 365 need an app password),
one account per user instead of per company.
