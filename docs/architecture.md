# Architektur

Technische Übersicht über das Plugin „Graph Mail for Microsoft Entra“ mit dem vollständigen Datenbankschema.
Stand: Version 1.2.0, Schema-Version 1. Die Schnittstellen stehen in [api-spec.md](api-spec.md).

## Klassen

PSR-4 unter `src/`, Namespace `Hbaes\EntraGraphmail\`, eigener Autoloader in `src/autoload.php`.

| Klasse | Aufgabe |
|---|---|
| `Plugin` | Singleton. Erzeugt die Dienste (`einstellungen`, `graph`, `mailprotokoll`, `smtp`, `mailversand`, `secretablauf`, `postfaecher`, `uebernahme`), registriert die Hooks, Aktivierung, Deaktivierung, Deinstallation. `entrasync_sendet()`: Sync for Microsoft Entra ID vor 3.0.0 ist aktiv |
| `Einstellungen` | Option `hbaes_entra_graphmail_einstellungen` mit Standardwerten, `bereinigen()`, Zugangsdaten samt Herkunft (`herkunft()`) |
| `GraphClient` | Client-Credentials-Flow, Token-Cache, `mail_senden()`, `mail_mit_upload_senden()`, `secrets_abrufen()`, Wiederholung bei Drosselung |
| `GraphFehler` | `RuntimeException` für Anmelde-, Verbindungs- und API-Fehler, `wiederholen_nach()` |
| `Uebernahme` | Einmalige Übernahme der Maildaten aus Sync for Microsoft Entra ID 1.x und 2.x |
| `SecretAblauf` | Ablauf des Client-Secrets: Secrets der App über Graph, das verwendete erkannt am `hint` (erste drei Zeichen), sonst Datum von Hand. Warnung im Backend, Erinnerungsmail |
| `Postfaecher` | E-Mail-Adressen des Mandanten (`GET /users`, `User.ReadBasic.All`) für die Auswahlliste des Absenderpostfachs, ein Tag im Transient |
| `Admin\Einstellungsseite` | *Einstellungen → Graph Mail for Microsoft Entra* mit Statusübersicht und Tabs |
| `Admin\Hinweise` | Hinweis, wenn der Versand eingeschaltet, aber unvollständig ist oder auf das Update von Sync for Microsoft Entra ID wartet |
| `Admin\Ueber` | Tab *Über* |
| `Cli` | WP-CLI-Befehl `graphmail` |
| `Mailversand` | E-Mail-Versand über Graph: setzt bei `pre_wp_mail` die globale PHPMailer-Instanz auf `GraphMailer`, baut die Graph-Nachricht, wählt `sendMail` oder Upload-Session, schreibt jede Mail ins Mail-Protokoll, Testmail |
| `MailProtokoll` | Tabelle `hbaes_entra_graphmail_protokoll`: Einträge schreiben, lesen und aufräumen |
| `GraphMailer` | Unterklasse von `WP_PHPMailer` (ab WordPress 6.8). `postSend()` ruft `Mailversand::senden()` statt `mail()`/SMTP |
| `Tresor` | Verschlüsselung gespeicherter Daten mit AES-256-GCM (OpenSSL), vorher komprimiert. Schlüssel aus `HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL`, sonst aus den Salts (`wp_salt( 'auth' )`, `wp_salt( 'secure_auth' )`) abgeleitet. Format `v1:` + Base64 (IV, Tag, Chiffre) |
| `SmtpVersand` | SMTP als Ausweichweg: eigene PHPMailer-Instanz (ohne `phpmailer_init`) aus dem gespeicherten Inhalt, Server, Port, STARTTLS/SSL/keine, Anmeldung. Passwort aus `HBAES_ENTRA_GRAPHMAIL_SMTP_PASSWORT` oder verschlüsselt (`Tresor`) aus der Option. Filter `hbaes_entra_graphmail_smtp_versand` vor dem Verbindungsaufbau |
| `Admin\NichtZugestellt` | Tab *Nicht zugestellt*: Liste, Popup (`<dialog>`) mit der Ansicht (`admin-post.php`, iframe), Erneut senden, Verwerfen |

## Zugangsdaten

`Einstellungen` liefert Mandant, Client-ID und Secret immer aus **einer** Quelle: eigene (Tab *Entra ID*, Secret aus
`HBAES_ENTRA_GRAPHMAIL_CLIENT_SECRET` oder verschlüsselt aus der Option), wenn alle drei vorhanden sind, sonst die von Sync for
Microsoft Entra ID, wenn es aktiv und eingerichtet ist (Filter `hbaes_entra_graphmail_entrasync_zugangsdaten`).

### Ablauf des Client-Secrets

`SecretAblauf` fragt die Secrets der App (`Application.Read.All`) täglich im Aufräum-Cron ab, auf dem Tab *Entra ID* nur,
wenn der Stand fehlt oder älter als ein Tag ist, und über „Jetzt prüfen“. Der Stand liegt im Transient, Speichern der
Einstellungen verwirft ihn. Passen mehrere Secrets zum `hint`, zählt das, das zuerst abläuft. Ohne Datum aus Entra ID gilt
`secret_ablauf`. Die Statuskachel *Verbindung* zeigt die Restlaufzeit.

Nur bei eigenen Zugangsdaten (`zustaendig()`), sonst übernimmt das Sync for Microsoft Entra ID:

- Warnung (`admin_notices`) ab 30 Tagen (`WARNTAGE`), liest nur den gespeicherten Stand.
- Erinnerungsmail (`erinnern()`, im Aufräum-Cron) ab 14 Tagen an `secret_erinnerung_an` bzw. `admin_email`, ab 7 Tagen auch
  an alle Administratoren, nach dem Ablauf weiter, höchstens eine je Tag. Nach dem Ablauf lehnt Entra ID die Anmeldung ab,
  die Mail geht dann nur über den SMTP-Ausweichweg.

### Auswahlliste des Absenderpostfachs

Das Feld *Absenderpostfach* (Tab *E-Mail*) bleibt eine freie Eingabe (`type="email"`) mit einer `<datalist>` als
Vorschlag, die Eingabe filtert die Liste im Browser. `Postfaecher` liest dafür `GET /users?$select=displayName,mail&$top=999`
samt Folgeseiten (`@odata.nextLink`, nur von `graph.microsoft.com`), behält nur gültige Adressen (klein, ohne Duplikate,
sortiert), höchstens 5000 (`MAX_ADRESSEN`). Abgefragt wird nur bei vollständigen Zugangsdaten, auf dem Tab nur, wenn der
Stand fehlt oder älter als ein Tag ist, und über „Liste aktualisieren“. Ohne `User.ReadBasic.All` steht der Fehler unter
dem Feld, die Eingabe bleibt frei. Die Liste schränkt nichts ein: Senden darf die App nur als die Postfächer, die die
Exchange-Rolle erlaubt.

## E-Mail-Versand über Graph

Nur wenn `mail_aktiv` an ist, die Zugangsdaten vollständig sind und `mail_absender` eine gültige Adresse ist
(`Mailversand::aktiv()`). Benötigt `Mail.Send`, für Anhänge über 3 MB zusätzlich `Mail.ReadWrite`, beide per RBAC for
Applications als Exchange-Rolle nur für das Absenderpostfach (nicht in Entra ID erteilt).

1. **Einhängen:** Bei `pre_wp_mail` ersetzt `Mailversand::installieren()` die globale `$phpmailer` durch einen
   `GraphMailer` (bzw. setzt sie auf `null` zurück, wenn der Versand aus ist). Der Rückgabewert bleibt unverändert,
   `wp_mail()` läuft also normal weiter: Header, Empfänger, Inhalt, Zeichensatz, Anhänge, eingebettete Bilder und
   `phpmailer_init` anderer Plugins wie gewohnt.
2. **Versand:** `PHPMailer::send()` prüft die Nachricht (`preSend()`), dann ruft `GraphMailer::postSend()`
   `Mailversand::senden()` auf. Die Nachricht wird aus den Eigenschaften der Instanz gebaut und mit
   `POST /users/{mail_absender}/sendMail` verschickt (`saveToSentItems` = `mail_gesendete_speichern`).
3. **Absender:** `from` ist immer das Postfach. Name: `FromName`, aus „WordPress“ wird der Seitentitel (Exchange kann den
   Anzeigenamen des Postfachs verwenden). Weicht die From-Adresse vom Postfach ab und ist nicht der Standard
   `wordpress@…`, wird sie zum `replyTo`, sofern keins gesetzt ist.
4. **Immer CC/BCC:** Vor dem Bau der Nachricht ergänzt `Mailversand::immer_kopie()` die Adressen aus `mail_immer_cc`
   bzw. `mail_immer_bcc` über `addCC()`/`addBCC()`. PHPMailer überspringt Adressen, die schon Empfänger sind (To, Cc,
   Bcc). Die Kopien gelten für beide Verfahren und stehen im Mail-Protokoll.
5. **Inhalt:** `contentType` `HTML` bei `text/html`, sonst `Text`. To, Cc, Bcc und Reply-To aus PHPMailer. Eigene Header
   nur mit Präfix `X-` (`internetMessageHeaders`, Vorgabe von Graph). Anhänge als `fileAttachment`, eingebettete Bilder
   mit `isInline` und `contentId`. Bis 3 MB zusammen (`MAX_ANHAENGE_BYTES`, Graph lehnt Anfragen über 4 MB ab) in einer
   `sendMail`-Anfrage.
6. **Große Anhänge** (über 3 MB, zusammen höchstens 150 MB, `MAX_GESAMT_BYTES`), `GraphClient::mail_mit_upload_senden()`:
   Entwurf `POST /users/{postfach}/messages` ohne Anhänge, Anhänge unter 3 MB direkt
   (`POST /messages/{id}/attachments`), größere per `POST …/attachments/createUploadSession` und `PUT` in Teilen zu
   3,2 MB (`UPLOAD_TEIL`, Vielfaches von 320 KiB, mit `Content-Range`, ohne Token an die vorab berechtigte `uploadUrl`),
   dann `POST /messages/{id}/send`. Scheitert ein Schritt, wird der Entwurf gelöscht (`DELETE /messages/{id}`). Diese
   Mails liegen immer in *Gesendete Elemente*.
7. **Fehler:** `GraphFehler` oder zu große bzw. unlesbare Anhänge werden zu einer `PHPMailer\Exception`. `wp_mail()`
   liefert dann `false` und löst `wp_mail_failed` aus. Kein Rückfall auf `mail()`.
8. **Mail-Protokoll:** Jede Mail bekommt einen Eintrag in `hbaes_entra_graphmail_protokoll` (Status `gesendet` oder
   `fehler`, Verfahren `sendMail` oder `upload`, Empfänger, Betreff, Zahl und Größe der Anhänge, Dauer, Fehlertext), nie
   den Inhalt. Fehler vor dem Versand (z. B. ungültige Adresse) kommen über `wp_mail_failed` dazu („Vor dem Versand: …“),
   wenn der Versand über Graph aktiv ist. Die Testmail hat den Auslöser `test`, sonst `wp_mail`.
9. **Nicht zugestellt:** Scheitert `senden()`, speichert `Mailversand::ablage_packen()` die Mail im selben Eintrag (Spalte
   `inhalt`, verschlüsselt mit `Tresor`): die Graph-Nachricht ohne Anhänge, die Anhänge (zusammen bis 5 MB,
   `MAX_ABLAGE_BYTES`, sonst nur ihre Namen, dann nicht erneut sendbar) und `saveToSentItems`. Fehler vor dem Versand
   (`wp_mail_failed`) werden nicht gespeichert. Der Tab *Nicht zugestellt* listet die Einträge mit Inhalt. Die Ansicht
   (`admin-post.php?action=hbaes_entra_graphmail_mail_ansehen`, Nonce, `manage_options`) ist ein eigenes Dokument im iframe
   des Popups mit strenger Content-Security-Policy, der HTML-Inhalt steht darin in einem iframe mit `sandbox=""`
   (keine Skripte, keine Formulare), eingebettete Bilder werden zu `data:`-URLs, externe Bilder nicht geladen.
   `erneut_senden()` schickt die gespeicherte Nachricht vom aktuellen Postfach (`sendMail` bzw. Upload-Session, scheitert
   Graph oder ist er aus, per SMTP, wenn eingerichtet), schreibt
   einen Eintrag mit Auslöser `erneut` und löscht bei Erfolg den Inhalt (Vermerk in der Meldung des alten Eintrags).
   `verwerfen()` löscht nur den Inhalt. Der tägliche Aufräum-Cron löscht Inhalte älter als 30 Tage
   (`MailProtokoll::ABLAGE_TAGE`), die Einträge bleiben 3 Monate.
10. **Automatische Wiederholung** (`mail_wiederholen`, Standard an): Ist der Fehler vorübergehend
    (`Mailversand::voruebergehend()`: 0 = Verbindung, 429, 500, 502, 503, 504 oder Abbruch wegen Drosselung) und der
    Inhalt vollständig gespeichert, setzt `senden()` `naechster_versuch` = jetzt + Abstand (`mail_wiederholen_minuten`,
    1–60, Standard 5) und plant den einmaligen Cron `hbaes_entra_graphmail_wiederholen` zum frühesten fälligen Versuch
    (`wiederholung_planen()`, auch nach jedem Lauf und im Aufräum-Cron). `wiederholen()` sendet fällige Mails über
    Graph (`gespeichert_senden()`), schreibt den ursprünglichen Eintrag fort (`versuche`, Meldung „Wiederholung n am …“,
    bei Erfolg Status `gesendet`, Inhalt `NULL`) und plant bei erneutem vorübergehendem Fehler den nächsten Versuch,
    bis `mail_wiederholungen` (1–5, Standard 3) erreicht ist. `wp_mail()` liefert für die ursprüngliche Mail trotzdem
    `false`.
11. **SMTP als Ausweichweg** (`smtp_aktiv`, `SmtpVersand`): Ohne geplante Wiederholung (dauerhafter Fehler, z. B.
    abgelaufenes Secret, oder Wiederholung aus) versucht `senden()` sofort SMTP, mit `smtp_sofort` auch bei
    vorübergehenden Fehlern (scheitert SMTP, bleibt die Wiederholung über Graph geplant). Klappt es, steht die Mail als
    `gesendet` mit Verfahren `smtp` und SMTP-Absender im Protokoll, `wp_mail()` liefert `true`. Sonst nach dem letzten
    gescheiterten Versuch in `wiederholen()`. Scheitert auch SMTP, bleibt die Mail im Tab *Nicht zugestellt* (Meldung
    mit beiden Fehlern). Ohne gespeicherte Anhänge (über 5 MB) gibt es keinen SMTP-Versand. Zertifikate werden
    geprüft, außer `smtp_alle_zertifikate` ist an (`verify_peer` und `verify_peer_name` aus). Die SMTP-Testmail
    (`Mailversand::smtp_testmail()`) geht direkt über `SmtpVersand`, ohne Graph, Auslöser `test`, Verfahren `smtp`.

`Mail.Send` als Anwendungsberechtigung erlaubt das Senden als jedes Postfach des Mandanten. Einschränken lässt sich das
nur in Exchange Online (RBAC for Applications bzw. Application Access Policy), nicht im Plugin.

## Übernahme aus Sync for Microsoft Entra ID

`Uebernahme::bei_bedarf()` läuft bei der Aktivierung und bei `plugins_loaded` (Priorität 20), nicht solange eine Version vor
3.0.0 aktiv ist:

1. Sperre `hbaes_entra_graphmail_uebernahme_sperre` setzen (nach 5 Minuten verwaist).
2. `hbaes_entrasync_mail_protokoll` bzw. `hbaes_azuresync_mail_protokoll` (gemeinsame Spalten) in die neue Tabelle kopieren,
   Anzahl prüfen, erst dann die alte Tabelle löschen.
3. `mail_*`- und `smtp_*`-Einstellungen kopieren und prüfen, außer hier steht schon ein Absenderpostfach.
4. Diese Schlüssel aus `hbaes_entrasync_einstellungen` entfernen, alten Cron entfernen, Merker
   `hbaes_entra_graphmail_uebernommen` setzen, fällige Wiederholungen planen.

Bei einem Fehler bleiben die alten Daten stehen, der nächste Aufruf versucht es erneut. Verschlüsselte Werte bleiben lesbar,
weil `Tresor` denselben Schlüssel ableitet.

## Schutzmechanismen

| Risiko | Schutz |
|---|---|
| Mail-Versand als beliebiges Postfach | Absender ist immer das eingestellte Postfach, fremde From-Adressen werden nur Reply-To. `Mail.Send` zusätzlich in Exchange Online auf das Postfach beschränken |
| SMTP-Passwort in der Datenbank | Nur verschlüsselt (`Tresor`), nie angezeigt oder protokolliert, Konstante `HBAES_ENTRA_GRAPHMAIL_SMTP_PASSWORT` hat Vorrang |
| Doppelte Mails durch Wiederholung | Wiederholt werden nur Mails, die Graph abgelehnt hat (kein POST-Retry bei 504 im Client), je Eintrag höchstens `mail_wiederholungen` Versuche, nach Erfolg wird der Inhalt gelöscht |
| Mails gehen still verloren | Graph-Fehler machen `wp_mail()` zu `false` (`wp_mail_failed`), jede Mail steht im Mail-Protokoll (Empfänger, Betreff, kein Inhalt) |
| Halbe Mails bei großen Anhängen | Der Entwurf wird erst nach allen Anhängen gesendet und bei jedem Fehler gelöscht |
| Gespeicherte Mailinhalte in der Datenbank | Nur nicht zugestellte Mails, höchstens 30 Tage, verschlüsselt (AES-256-GCM, Schlüssel nicht in der Datenbank). Ansicht nur mit `manage_options` und Nonce, Inhalt ohne Skripte, Formulare und externe Bilder |
| Zwei Plugins hängen sich an `wp_mail()` | Solange Sync for Microsoft Entra ID vor 3.0.0 aktiv ist, hängt sich dieses Plugin nicht ein |
| Client-Secret in der Datenbank | Nur verschlüsselt (`Tresor`), nie angezeigt, Konstante hat Vorrang, Option ohne Autoload |
| Gemischte Zugangsdaten | Eigene nur vollständig, sonst alle drei vom Schwester-Plugin |
| Datenverlust bei der Übernahme | Alte Daten werden erst gelöscht, wenn die neuen gezählt bzw. verglichen sind |

## Datenbank

Ganzzahlen als `INT`, keine `UNSIGNED`-Attribute, deutsche Feldnamen, Zeitpunkte in UTC, Schema über `dbDelta()`.

### hbaes_entra_graphmail_protokoll

Ein Eintrag je Mail (Klasse `MailProtokoll`).

| Feld | Typ | Bedeutung |
|---|---|---|
| `id` | `INT NOT NULL AUTO_INCREMENT` | Primärschlüssel |
| `zeitpunkt` | `DATETIME NOT NULL` | Ende des Versands (UTC) |
| `ausloeser` | `VARCHAR(20) NOT NULL DEFAULT ''` | `wp_mail`, `test` (Testmail), `bericht` (Zusammenfassung) oder `erneut` (erneut gesendete Mail) |
| `status` | `VARCHAR(20) NOT NULL DEFAULT ''` | `gesendet`, `fehler` |
| `verfahren` | `VARCHAR(20) NOT NULL DEFAULT ''` | `sendMail`, `upload` (Entwurf mit Upload-Session), `smtp` (Ausweichweg) bzw. leer bei Fehlern vor dem Versand |
| `absender` | `VARCHAR(190) NOT NULL DEFAULT ''` | Absenderpostfach |
| `empfaenger` | `TEXT NULL` | Empfänger, dazu `Cc: …` und `Bcc: …` |
| `betreff` | `VARCHAR(255) NOT NULL DEFAULT ''` | Betreff (gekürzt) |
| `anhaenge` | `INT NOT NULL DEFAULT 0` | Anzahl der Anhänge (inkl. eingebetteter Bilder) |
| `groesse` | `INT NOT NULL DEFAULT 0` | Größe aller Anhänge in Bytes |
| `dauer_ms` | `INT NOT NULL DEFAULT 0` | Dauer des Versands in Millisekunden |
| `meldung` | `TEXT NULL` | Fehlertext bzw. Hinweis, nie der Inhalt |
| `versuche` | `INT NOT NULL DEFAULT 0` | Anzahl automatischer Wiederholungen |
| `naechster_versuch` | `DATETIME NULL` | Nächste automatische Wiederholung (UTC), `NULL` = keine |
| `inhalt` | `LONGTEXT NULL` | Nur bei nicht zugestellten Mails: Nachricht und Anhänge als JSON, komprimiert und verschlüsselt (`Tresor`). Nach 30 Tagen, nach erneutem Senden oder Verwerfen `NULL` |

Indizes: `PRIMARY KEY (id)`, `KEY zeitpunkt (zeitpunkt)`, `KEY naechster_versuch (naechster_versuch)`. Aufbewahrung 3 Monate (`MailProtokoll::AUFBEWAHRUNG_MONATE`,
täglicher Cron `hbaes_entra_graphmail_aufraeumen`).

### Optionen, Transients und Crons

| Name | Art | Inhalt |
|---|---|---|
| `hbaes_entra_graphmail_einstellungen` | Option (Autoload aus) | Einstellungen, siehe [api-spec.md](api-spec.md#optionen) |
| `hbaes_entra_graphmail_schema_version` | Option | Installierte Schema-Version |
| `hbaes_entra_graphmail_uebernommen` | Option (Autoload aus) | Version, mit der die Übernahme lief |
| `hbaes_entra_graphmail_uebernahme_sperre` | Option (Autoload aus) | Beginn einer laufenden Übernahme |
| Token-Transient (`GraphClient::token_schluessel()`) | Transient | Graph-Zugriffstoken |
| `hbaes_entra_graphmail_secret_<md5(mandant\|client)>` | Transient (2 Tage, nach 1 Tag neu abgefragt) | Secrets der App (`name`, `hinweis`, `start`, `ende`), Fehlertext, Zeitpunkt |
| `hbaes_entra_graphmail_postfaecher_<md5(mandant\|client)>` | Transient (2 Tage, nach 1 Tag neu abgefragt) | Adressen des Mandanten (`mail`, `name`), `vollstaendig`, Fehlertext, Zeitpunkt |
| `hbaes_entra_graphmail_secret_erinnert` | Option (Autoload aus) | Datum der letzten Erinnerungsmail, nur nach erfolgreichem Versand |
| `hbaes_entra_graphmail_testmail_<user_id>` | Transient (60 s) | Ergebnis der Testmail |
| `hbaes_entra_graphmail_wiederholen` | Cron (einmalig) | Nächste fällige Wiederholung |
| `hbaes_entra_graphmail_aufraeumen` | Cron (täglich) | Alte Einträge (3 Monate) und Inhalte (30 Tage) löschen, Wiederholung nachplanen, Ablauf des Secrets abfragen und ggf. erinnern |

## Lebenszyklus

| Ereignis | Wirkung |
|---|---|
| Aktivierung | Tabelle anlegen, Übernahme, Option anlegen, Crons planen |
| Deaktivierung | Crons entfernen, Daten bleiben |
| Deinstallation | Crons, Token, Stand der Secrets, Adressliste, Tabelle und Optionen löschen |
