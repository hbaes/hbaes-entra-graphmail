# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Kontext

Eigenes WordPress-Plugin „Graph Mail for Microsoft Entra ID“: verschickt `wp_mail()` über Microsoft Graph. Herausgelöst aus
`hbaes-entrasync` 2.0.0, eigenständig nutzbar (kein Members nötig). Allgemeine Studio-/WP-CLI- und Datenbankregeln stehen in
der Root-`CLAUDE.md` → `AGENTS.md` → `STUDIO.md` sowie `.claude/rules/`.

## Befehle

`studio` gibt es nur in **PowerShell**. Lint ohne PHP/Composer im PATH: siehe `CLAUDE.md` von `hbaes-entrasync`.

```powershell
.\tests\alle-tests.ps1 [-Muster 'test_mail*']
studio wp graphmail status
studio wp graphmail testmail <an> [--smtp]      # echte Mail, nur auf Auftrag
studio wp graphmail protokoll [--anzahl=20] [--format=table|csv|json]
```

## Architektur

- PSR-4 unter `src/` (Namespace `Hbaes\EntraGraphmail\`) mit eigenem Autoloader. Dienste entstehen in
  `Plugin::__construct()`, Hooks in `Plugin::starten()`, Admin-Code nur bei `is_admin()`.
- Zugangsdaten nur über `Einstellungen::mandant_id()`, `client_id()`, `client_secret()` lesen, nie aus der Option: eigene
  vollständige Zugangsdaten, sonst alle drei von Sync for Microsoft Entra ID, **nie gemischt**. Client-Secret und
  SMTP-Passwort werden nur über `Tresor` verschlüsselt gespeichert und nie ausgegeben.
- Solange Sync for Microsoft Entra ID vor 3.0.0 aktiv ist (`Plugin::entrasync_sendet()`), wird der Versand nicht eingehängt
  und nichts übernommen.
- Übernahme (`Uebernahme`): erst Protokoll kopieren und alte Tabelle löschen, dann Einstellungen, zuletzt die alten Schlüssel
  entfernen. Alte Daten nur löschen, wenn die neuen nachweislich gespeichert sind. Tests nur mit eigenen Optionen und Tabelle.
- `Tresor` leitet den Schlüssel aus `hbaes-azuresync-tresor` ab, **nicht ändern**, sonst sind gespeicherte Mails,
  SMTP-Passwort und Client-Secret unlesbar.
- Mailversand (`Mailversand`, `GraphMailer`): `pre_wp_mail` tauscht nur die globale `$phpmailer` aus und gibt den Wert
  unverändert zurück, damit `wp_mail()` und `phpmailer_init` normal laufen. Absender ist immer `mail_absender`, eine
  fremde From-Adresse wird nur Reply-To. Jede Mail (gesendet oder Fehler) kommt ins Mail-Protokoll (`MailProtokoll`,
  eigene Tabelle) **ohne Mailinhalt**, nie ins Abgleichsprotokoll. Einzige Ausnahme: Scheitert `senden()`, landet die
  Mail in der Spalte `inhalt`, nur über `Tresor` verschlüsselt (nie Klartext), höchstens 30 Tage
  (`MailProtokoll::ABLAGE_TAGE`, Aufräum-Cron), nach erneutem Senden oder Verwerfen wieder `NULL`. Listen lesen nie
  `inhalt` (`letzte()`, `nicht_zugestellt()`, `Bericht` mit fester Spaltenliste). Die Ansicht (`Admin\NichtZugestellt`)
  zeigt HTML nur im iframe mit `sandbox=""` unter strenger CSP. Wiederholt werden nur vorübergehende Fehler
  (`Mailversand::voruebergehend()`), SMTP (`SmtpVersand`) erst nach allen Versuchen bzw. sofort bei dauerhaften Fehlern
  (mit `smtp_sofort` auch bei vorübergehenden).
  Das SMTP-Passwort nur verschlüsselt speichern, nie ausgeben. Tests: `bootstrap.php` schaltet Wiederholung und SMTP
  aus und stellt den Cron `hbaes_entra_graphmail_wiederholen` am Ende wieder her, SMTP nur über den Filter
  `hbaes_entra_graphmail_smtp_versand` (nie echte Verbindung).
- Fehler führen zu `false`, nie zum Rückfall auf
  `mail()`. Über 3 MB Anhänge: Entwurf + Upload-Session (`mail_mit_upload_senden()`), bei Fehlern den Entwurf löschen.
  Tests: `sendMail` und gesendete Entwürfe landen im Mock in `$GLOBALS['az_mails']`, Entwürfe und Uploads in
  `az_entwuerfe`/`az_uploads`. Ohne aktiven `GraphMailer` blockiert `test_mail.php` jeden Versand, es gehen also keine
  echten Mails raus.
- Ablauf des Client-Secrets (`SecretAblauf`, wie in `hbaes-entrasync`): Die Warnung liest nur den Transient
  (`ablauf( false )`), nie Graph bei jedem Seitenaufruf. Das verwendete Secret wird nur über die ersten drei Zeichen
  (`hint`) erkannt, nie ausgeben oder speichern. Warnung und Erinnerung nur bei eigenen Zugangsdaten (`zustaendig()`),
  sonst kämen sie doppelt. `test_secret.php` sichert den Merker `hbaes_entra_graphmail_secret_erinnert`.
- Der Tab *Entra ID* hat den Schlüssel `verbindung` (alte Bezeichnung, steht in Links und `Einstellungen::TABS`).
- Drosselung: Wiederholungen nur in `GraphClient::roh_anfrage()`. POST bei 504 nie wiederholen (doppelte Mails).
- Schnittstelle zu Sync for Microsoft Entra ID: Filter `hbaes_entrasync_bericht_mails`, Action
  `hbaes_entra_graphmail_ausloeser`, Dienst `\Hbaes\EntraSync\Plugin::instanz()->einstellungen`.
- **Bei jeder Schemaänderung `MailProtokoll::SCHEMA_VERSION` erhöhen.** Zeitpunkte in UTC.
- Bei Änderungen an Schema, Schnittstellen oder Umfang `docs/`, `README.md` und `readme.txt` mitpflegen.

Dokumente: @docs/architecture.md, @docs/api-spec.md, @docs/roadmap.md

## Tests

Integrationstests gegen die laufende Studio-Seite, nur `local` bzw. `development`. Jedes Skript beginnt mit
`require __DIR__ . '/bootstrap.php';`. Die Einstellungen kommen per `pre_option`-Filter aus `$GLOBALS['az_einstellungen']`
(Geheimnisse mit `Tresor::verschluesseln()`), **die echte Option nie speichern**. Absender ist immer
`aztest-postfach@example.test`, Empfänger `aztest_…@example.test`, nur diese Protokolleinträge werden gelöscht.
