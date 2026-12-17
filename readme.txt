=== Graph Mail for Microsoft Entra ID ===
Contributors: hbaes
Tags: microsoft-graph, exchange-online, wp-mail, smtp, mail-log
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends all WordPress e-mail through Microsoft Graph (Exchange Online), with mail log, automatic retries and SMTP fallback.

== Description ==

Graph Mail for Microsoft Entra ID replaces the mail transport of WordPress: every `wp_mail()` message, including those of other plugins, is sent through Microsoft Graph from one Exchange Online mailbox.

* All `wp_mail()` messages go out through Graph from one Exchange Online mailbox, including CC, BCC, HTML and attachments up to 150 MB.
* Mail log for every message (recipients, subject, attachments, duration, error, never the content).
* Undelivered mail is kept encrypted (AES-256-GCM) for 30 days and can be viewed, resent or discarded.
* Automatic retries for temporary Graph errors and an SMTP fallback.
* Always CC / always BCC addresses, different senders become Reply-To.
* Works on its own or together with Sync for Microsoft Entra ID: without its own credentials it uses those of the sister plugin, and the summary e-mail of the sister plugin covers e-mail delivery.

= WP-CLI =

`wp graphmail status`, `testmail <address> [--smtp]`, `protokoll`.

= Languages =

The source language of the plugin is German. English translations (en_US, en_GB) are included.

== External services ==

This plugin connects to Microsoft services. Connections are made from your server, only after credentials are available and sending is enabled.

**Microsoft identity platform (login.microsoftonline.com)**

* Purpose: obtaining access tokens for Microsoft Graph.
* Data sent: tenant ID, client ID, client secret, requested scope.
* When: when e-mail is sent and no valid token is cached.

**Microsoft Graph (graph.microsoft.com)**

* Purpose: sending e-mail. Large attachments are uploaded to the upload address returned by Microsoft Graph.
* Data sent: the access token and the complete message (sender mailbox, recipients, subject, content, attachments).
* When: whenever WordPress sends e-mail.

Microsoft terms of use: https://www.microsoft.com/legal/terms-of-use
Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

If you enable the SMTP fallback, e-mail that Graph does not deliver is sent to the SMTP server you configure.

== Installation ==

1. Install and activate the plugin.
2. Create an app registration in the Microsoft Entra admin center with a client secret and enter tenant ID, client ID and secret on the *Connection* tab. Skip this if Sync for Microsoft Entra ID is active and configured.
3. Grant `Mail.Send` (and `Mail.ReadWrite` for attachments over 3 MB) with RBAC for Applications in Exchange Online, scoped to the sender mailbox only, not as an Entra ID permission.
4. Enter the sender mailbox on the *E-mail* tab, enable sending, save and send a test mail.

== Frequently Asked Questions ==

= What happens if Graph does not accept a message? =

Temporary errors are retried automatically, permanent errors go to the SMTP fallback if it is enabled. Otherwise `wp_mail()` returns false and the message stays under *Undelivered* for 30 days. There is no fallback to the server's `mail()`.

= I used the mail features of Sync for Microsoft Entra ID 2.x =

Update it to 3.0.0 and activate this plugin. Settings, SMTP password, mail log and undelivered mail are taken over automatically.

= Is the expiry of the client secret monitored? =

Not by this plugin. If you use the credentials of Sync for Microsoft Entra ID, that plugin warns you before the secret expires.

== Screenshots ==

1. Sending through Microsoft Graph, automatic retries and SMTP fallback.
2. Mail log with recipients, subject, method, duration and errors, never the content.
3. Undelivered mail: view, resend or discard.
4. Content of an undelivered mail.
5. Credentials of the app registration.

== Changelog ==

= 1.0.0 =
* First release as a separate plugin, previously part of Sync for Microsoft Entra ID 2.x.
