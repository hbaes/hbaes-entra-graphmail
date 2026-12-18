# Schnittstellen (API-Spezifikation)

Alle Schnittstellen des Plugins „Graph Mail for Microsoft Entra“. Stand: Version 1.2.0. Das Datenbankschema steht in
[architecture.md](architecture.md). Keine REST-Routen, keine AJAX-Endpunkte, nichts im Frontend.

## Seite im Backend

*Einstellungen → Graph Mail for Microsoft Entra* (`options-general.php?page=hbaes-entra-graphmail&tab=<tab>`, `manage_options`) mit
Statusübersicht. Formulare schicken `_tab` mit, `Einstellungen::bereinigen()` übernimmt nur die Felder dieses Tabs.

| Tab | Inhalt |
|---|---|
| `verbindung` | „Entra ID“: Mandanten-ID, Client-ID, Client-Secret mit Ablauf (Entra ID bzw. Datum von Hand, weitere Secrets der App, „Jetzt prüfen“), Erinnerung per E-Mail, Herkunft der verwendeten Zugangsdaten. Standard-Tab, solange die Zugangsdaten unvollständig sind |
| `mail` | Versand an/aus, Absenderpostfach (frei oder aus der Liste der Adressen des Mandanten), Gesendete Elemente, Immer CC/BCC, Wiederholung, SMTP, Testmails. Sonst der Standard-Tab |
| `protokoll` | Die letzten 50 Mails |
| `nichtzugestellt` | Gespeicherte Mails: *Ansehen* (Popup), *Erneut senden*, *Verwerfen* |
| `ueber` | Version, Autor, Voraussetzungen, Lizenz, Funktionen |

## Aktionen über admin-post.php

### `hbaes_entra_graphmail_mail_ansehen`, `hbaes_entra_graphmail_mail_erneut`, `hbaes_entra_graphmail_mail_verwerfen`

| Parameter | Pflicht | Bedeutung |
|---|---|---|
| `action` | ja | Aktion (ansehen per GET, die anderen per POST) |
| `_wpnonce` | ja | Nonce zur jeweiligen Aktion |
| `id` | ja | ID im Mail-Protokoll |

Rechteprüfung (`manage_options`, sonst 403), `check_admin_referer()`. *Ansehen* gibt ein eigenständiges HTML-Dokument aus
(`NichtZugestellt::html()`, Header `Content-Security-Policy` ohne Skripte und externe Quellen, `X-Frame-Options:
SAMEORIGIN`). *Erneut senden* ruft `Mailversand::erneut_senden()`, *Verwerfen* `Mailversand::verwerfen()`, danach
Redirect auf den Tab `nichtzugestellt` mit einem Hinweis (Transient `hbaes_entra_graphmail_ablage_<user_id>`, 60 s).

### `hbaes_entra_graphmail_testmail`, `hbaes_entra_graphmail_smtp_testmail`

| Parameter | Pflicht | Bedeutung |
|---|---|---|
| `action` | ja | `hbaes_entra_graphmail_testmail` bzw. `hbaes_entra_graphmail_smtp_testmail` |
| `_wpnonce` | ja | Nonce zur jeweiligen Aktion |
| `empfaenger` | ja | E-Mail-Adresse (`sanitize_email()`) |

Ablauf: Rechteprüfung (`manage_options`, sonst 403), `check_admin_referer()`, dann `Mailversand::testmail()` bzw.
`Mailversand::smtp_testmail()`. Das
Ergebnis wird 60 s im Transient `hbaes_entra_graphmail_testmail_<user_id>` gehalten, danach folgt der Redirect auf den Tab
`mail`.

### `hbaes_entra_graphmail_secret_pruefen`

GET mit `_wpnonce` (Link „Jetzt prüfen“ auf dem Tab *Entra ID*). Rechteprüfung (`manage_options`, sonst 403),
`check_admin_referer()`, dann `SecretAblauf::aktualisieren()` und Redirect auf den Tab `verbindung`.

### `hbaes_entra_graphmail_postfaecher`

GET mit `_wpnonce` (Link „Liste aktualisieren“ unter dem Absenderpostfach auf dem Tab *E-Mail*). Rechteprüfung
(`manage_options`, sonst 403), `check_admin_referer()`, dann `Postfaecher::aktualisieren()` und Redirect auf den Tab `mail`.

## WP-CLI

| Befehl | Wirkung |
|---|---|
| `studio wp graphmail status` | Herkunft der Zugangsdaten (nie das Secret), Ablauf des Secrets, Versand, Wiederholung, SMTP, Zahl nicht zugestellter Mails |
| `studio wp graphmail testmail <an> [--smtp]` | Testmail über Graph bzw. direkt per SMTP. Exit-Code 1 bei Fehlern |
| `studio wp graphmail protokoll [--anzahl=<n>] [--format=table\|csv\|json]` | Mail-Protokoll ohne Inhalt (Standard 20) |

## WordPress-Hooks

### Vom Plugin ausgelöst

| Hook | Art | Parameter | Wann |
|---|---|---|---|
| `hbaes_entra_graphmail_entrasync_zugangsdaten` | Filter | `array\|null` (`mandant_id`, `client_id`, `client_secret`) | Ohne vollständige eigene Zugangsdaten. `null` = keine |
| `hbaes_entra_graphmail_smtp_versand` | Filter | `true\|string\|null $ergebnis`, `PHPMailer $mailer` | Vor dem SMTP-Verbindungsaufbau. `null` = normal senden, `true` = erledigt, Text = Fehler |
| `hbaes_entra_graphmail_drosselung_wartezeit` | Filter | `int $sekunden`, `int $code`, `int $versuch`, `string $url` | Vor jeder Wiederholung nach 429/503. 0 = sofort (Tests) |
| `hbaes_entra_graphmail_drosselung_budget` | Filter | `int $sekunden` (Standard 60) | Höchste Wartezeit je Mail |
| `hbaes_entra_graphmail_secret_warntage` | Filter | `int $tage` (Standard 30) | Ab wie vielen Tagen vor Ablauf des Client-Secrets gewarnt wird |
| `hbaes_entra_graphmail_wiederholen` | Cron-Action (einmalig) | – | Fällige nicht zugestellte Mails erneut senden |
| `hbaes_entra_graphmail_aufraeumen` | Cron-Action (täglich) | – | Protokoll aufräumen, Wiederholung nachplanen, Ablauf des Secrets abfragen, ggf. Erinnerungsmail |

### Vom Plugin genutzt

| Hook | Priorität | Zweck |
|---|---|---|
| `plugins_loaded` | 0, 10, 20 | Versand einhängen, Schema prüfen, Übernahme |
| `pre_wp_mail` | 10 | PHPMailer-Instanz durch `GraphMailer` ersetzen bzw. zurücksetzen (Rückgabewert unverändert) |
| `wp_mail_failed` | 10 | Fehler vor dem Versand ins Mail-Protokoll |
| `hbaes_entra_graphmail_ausloeser` | 10 | Action für andere Plugins: Auslöser der folgenden Mails im Protokoll setzen, `''` setzt zurück |
| `hbaes_entrasync_bericht_mails` | 10 | Mails eines Zeitraums für die Zusammenfassung von Sync for Microsoft Entra ID |

## Optionen

Option `hbaes_entra_graphmail_einstellungen` (Array, Autoload aus), bereinigt durch `Einstellungen::bereinigen()`:

| Schlüssel | Typ | Standard | Gültige Werte / Bereinigung |
|---|---|---|---|
| `mandant_id` | string | `''` | Mandanten-GUID oder Domäne |
| `client_id` | string | `''` | GUID, sonst `''` |
| `client_secret` | string | `''` | Verschlüsselt (`Tresor`). Leeres Feld behält, `client_secret_loeschen` löscht. Die Konstante hat Vorrang |
| `secret_ablauf` | string | `''` | Ablaufdatum von Hand (`JJJJ-MM-TT`, ungültig = leer). Gilt nur, wenn Entra ID kein Datum liefert |
| `secret_erinnerung` | bool | `true` | Checkbox. Tägliche Erinnerungsmail ab 14 Tagen vor Ablauf (nur eigene Zugangsdaten) |
| `secret_erinnerung_an` | string[] | `[]` | Empfänger der Erinnerung, Bereinigung wie `mail_immer_cc`. Leer = `admin_email` |
| `mail_aktiv` | bool | `false` | Checkbox (Tab *E-Mail*). `wp_mail()` über Graph senden |
| `mail_absender` | string | `''` | Absenderpostfach (`sanitize_email()`, klein). Ohne gültige Adresse ist der Versand über Graph aus |
| `mail_gesendete_speichern` | bool | `true` | Checkbox. `saveToSentItems` beim Versand |
| `mail_immer_cc` | string[] | `[]` | Adressen, die jede Mail über Graph zusätzlich als Cc bekommen (auch die Testmail). Getrennt durch Komma, Semikolon, Leerzeichen oder Zeilenumbruch, klein, ohne Duplikate, höchstens 20 (`Einstellungen::MAX_IMMER_ADRESSEN`), ungültige werden verworfen (Hinweis). Schon vorhandene Empfänger werden nicht doppelt eingetragen |
| `mail_immer_bcc` | string[] | `[]` | Wie `mail_immer_cc`, als Bcc |
| `mail_wiederholen` | bool | `true` | Checkbox. Nicht zugestellte Mails bei vorübergehenden Graph-Fehlern automatisch erneut senden |
| `mail_wiederholungen` | int | `3` | 1–5 (`Einstellungen::MAX_WIEDERHOLUNGEN`) |
| `mail_wiederholen_minuten` | int | `5` | 1–60, fester Abstand zwischen den Versuchen |
| `smtp_aktiv` | bool | `false` | Checkbox. SMTP als Ausweichweg |
| `smtp_host` | string | `''` | Hostname (nur `A–Z a–z 0–9 . -`, klein) |
| `smtp_port` | int | `587` | 1–65535 |
| `smtp_verschluesselung` | string | `tls` | `tls` (STARTTLS), `ssl` (SSL/TLS), `keine` |
| `smtp_benutzer` | string | `''` | Leer = ohne Anmeldung |
| `smtp_passwort` | string | `''` | Verschlüsselt (`Tresor`, `v1:…`). Leeres Feld behält, `smtp_passwort_loeschen` löscht. Die Konstante hat Vorrang |
| `smtp_absender` | string | `''` | Absenderadresse für SMTP, leer = `mail_absender` |
| `smtp_sofort` | bool | `false` | Checkbox. SMTP auch bei vorübergehenden Graph-Fehlern sofort versuchen (`wp_mail()` liefert dann `true`), scheitert SMTP, folgen die Wiederholungen |
| `smtp_alle_zertifikate` | bool | `false` | Checkbox. Zertifikat und Servernamen nicht prüfen (selbstsigniert, anderer Name). Verbindung bleibt verschlüsselt |

## Konstanten

| Konstante | Bedeutung |
|---|---|
| `HBAES_ENTRA_GRAPHMAIL_CLIENT_SECRET` | Eigenes Client-Secret, Vorrang vor der Option |
| `HBAES_ENTRA_GRAPHMAIL_SMTP_PASSWORT` | Passwort für SMTP, Vorrang vor der Option. Rückfall: `HBAES_ENTRASYNC_SMTP_PASSWORT` |
| `HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL` | Schlüssel des `Tresor`, sonst aus den Salts. Rückfall: `HBAES_ENTRASYNC_SCHLUESSEL`. Wird er geändert, sind gespeicherte Werte unlesbar |

## PHP-Dienste

Zugriff über `\Hbaes\EntraGraphmail\Plugin::instanz()`:

| Aufruf | Rückgabe | Beschreibung |
|---|---|---|
| `->einstellungen->herkunft()` | `string` | `eigene`, `entrasync` oder `''` (unvollständig) |
| `->einstellungen->mandant_id()` / `->client_id()` / `->client_secret()` / `->vollstaendig()` | `string` / `bool` | Verwendete Zugangsdaten |
| `->secretablauf->ablauf( bool $abrufen = true )` / `->stand( bool $abrufen = true )` / `->aktualisieren()` / `->zuruecksetzen()` | `?array` / `?array` / `array` / `void` | Ablauf des verwendeten Secrets (`ende`, `tage`, `quelle` `graph` bzw. `manuell`, `name`), gespeicherter Stand, neu abfragen, verwerfen |
| `->secretablauf->zustaendig()` / `->erinnern()` / `->empfaenger( int $tage )` | `bool` / `string[]` / `string[]` | Ob dieses Plugin warnt und erinnert (eigene Zugangsdaten) / Erinnerungsmail senden (Empfänger zurück) / Empfänger |
| `->postfaecher->stand( bool $abrufen = true )` / `->aktualisieren()` / `->zuruecksetzen()` | `?array` / `array` / `void` | Adressen des Mandanten für das Absenderpostfach (`adressen` mit `mail` und `name`, `vollstaendig`, `fehler`, `zeit`), neu abfragen, verwerfen |
| `->graph->postfaecher_abrufen( int $hoechstens )` | `array` | `adressen` (`mail`, `name`, nach Adresse sortiert), `vollstaendig`. Wirft `GraphFehler` |
| `->graph->secrets_abrufen()` | `array[]` | Secrets der App (`name`, `hinweis`, `start`, `ende`), nach Ablauf sortiert. Wirft `GraphFehler` |
| `->mailprotokoll->zusammenfassung( mixed $vorher, int $von, int $bis )` | `array` | Gesendete (Anzahl) und gescheiterte Mails eines Zeitraums, ohne Auslöser `bericht` |
| `->mailversand->ausloeser_setzen( mixed $ausloeser = '' )` | `void` | Auslöser der folgenden Mails im Protokoll |
| `->uebernahme->ausfuehren()` | `array` | Maildaten aus Sync for Microsoft Entra ID übernehmen (`einstellungen`, `zeilen`, `fertig`) |
| `->mailversand->aktiv()` | `bool` | Versand über Graph an, Zugangsdaten vollständig und Absenderpostfach gültig |
| `->mailversand->testmail( string $an )` | `true\|string` | Testmail über `wp_mail()`, sonst die Fehlermeldung |
| `->mailversand->smtp_testmail( string $an )` | `true\|string` | Testmail direkt per SMTP (ohne Graph), Eintrag im Mail-Protokoll (Auslöser `test`, Verfahren `smtp`) |
| `->mailversand->nachricht( PHPMailer $mailer, string $postfach, bool $mit_anhaengen = true )` | `array` | Graph-Ressource `message` aus einer befüllten PHPMailer-Instanz. Wirft `RuntimeException` bei Anhängen über 3 MB (nur mit `$mit_anhaengen`) |
| `->graph->mail_mit_upload_senden( string $postfach, array $nachricht, array $anhaenge )` | `void` | Entwurf, Anhänge (direkt bzw. Upload-Session), senden, bei Fehler Entwurf löschen. `$anhaenge`: `name`, `typ`, `daten`, `inline`, `cid`. Wirft `GraphFehler` |
| `->mailprotokoll->schreiben( array $eintrag )` / `->letzte( int $anzahl = 50 )` | `int` / `object[]` | Mail-Protokoll schreiben bzw. lesen (neueste zuerst, ohne Inhalt, Feld `gespeichert`) |
| `->mailprotokoll->nicht_zugestellt( int $anzahl = 100 )` / `->anzahl_nicht_zugestellt()` / `->ablage( int $id )` / `->ablage_loeschen( int $id, string $zusatz = '' )` | `object[]` / `int` / `?object` / `bool` | Einträge mit gespeichertem Inhalt, ihre Zahl, ein Eintrag samt verschlüsseltem Inhalt, Inhalt löschen (Zusatz an die Meldung) |
| `->mailversand->ablage( int $id )` | `?array` | Entschlüsselter Inhalt: `nachricht` (Graph-Ressource ohne Anhänge), `anhaenge` (`name`, `typ`, `inline`, `cid`, `groesse`, `daten` Base64), `anhaenge_fehlen`, `anhaenge_namen`, `speichern`. `null`, wenn nicht vorhanden oder nicht lesbar |
| `->mailversand->erneut_senden( int $id )` / `->verwerfen( int $id )` | `true\|string` / `bool` | Gespeicherte Mail vom aktuellen Postfach erneut senden, bei Graph-Fehler oder Graph aus per SMTP (Fehlermeldung zurück) bzw. Inhalt verwerfen |
| `->mailversand->wiederholen()` / `->wiederholung_planen()` / `Mailversand::voruebergehend( Throwable $f )` | `int` / `int` / `bool` | Fällige Wiederholungen ausführen (zugestellte zurück) / Cron zum nächsten Versuch planen (Zeitpunkt, 0 = keiner) / ob ein Fehler vorübergehend ist |
| `->mailprotokoll->faellige( int $anzahl = 20 )` / `->naechste_wiederholung()` / `->ablage_aendern( int $id, array $felder, string $zusatz = '' )` | `int[]` / `int` / `bool` | Fällige IDs / frühester geplanter Versuch / Eintrag mit Inhalt ändern (status, verfahren, dauer_ms, inhalt, versuche, naechster_versuch) und Meldung ergänzen |
| `->smtp->aktiv()` / `->senden( array $daten )` / `->passwort()` / `->absender()` / `SmtpVersand::passwort_aus_konstante()` | `bool` / `true\|string` / `string` / `string` / `bool` | SMTP-Ausweichweg |
| `Tresor::verschluesseln( string $text )` / `::entschluesseln( string $gespeichert )` / `::verfuegbar()` / `::eigener_schluessel()` | `string` / `?string` / `bool` / `bool` | AES-256-GCM mit Schlüssel aus `HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL` bzw. den Salts. Leer bzw. `null` bei Fehlern |
| `NichtZugestellt::html( ?array $daten, ?object $zeile )` | `string` | Ansicht einer nicht zugestellten Mail als HTML-Dokument |
| `->graph->mail_senden( string $postfach, array $nachricht, bool $speichern )` | `void` | `POST /users/{postfach}/sendMail`. Wirft `GraphFehler` |

## Microsoft Graph

Token per Client-Credentials-Flow (`scope=https://graph.microsoft.com/.default`).

| Zweck | Anfrage |
|---|---|
| E-Mail senden | `POST /v1.0/users/{mail_absender}/sendMail` mit JSON `{ message, saveToSentItems }`, Antwort 202 |
| Entwurf (Anhänge über 3 MB) | `POST /v1.0/users/{mail_absender}/messages` (Antwort mit `id`) |
| Anhang bis 3 MB | `POST /v1.0/users/{mail_absender}/messages/{id}/attachments` (`fileAttachment`) |
| Upload-Session | `POST …/messages/{id}/attachments/createUploadSession` mit `AttachmentItem` (`attachmentType`, `name`, `size`, `contentType`, `isInline`, `contentId`), dann `PUT {uploadUrl}` je Teil mit `Content-Range`, ohne `Authorization` |
| Entwurf senden / löschen | `POST …/messages/{id}/send` (202) bzw. `DELETE …/messages/{id}` bei Fehlern |
| Secrets der eigenen App (Ablauf) | `GET /v1.0/applications(appId='{client_id}')?$select=passwordCredentials` (nur Metadaten) |
| Adressen für das Absenderpostfach | `GET /v1.0/users?$select=displayName,mail&$top=999`, Folgeseiten über `@odata.nextLink` |

| Berechtigung | Wann |
|---|---|
| `Mail.Send` | immer. Nicht in Entra ID erteilen (gilt dort für jedes Postfach), sondern per RBAC for Applications als Exchange-Rolle `Application Mail.Send` nur für das Absenderpostfach (Management Scope). Entra ID und Exchange addieren ihre Rechte |
| `Mail.ReadWrite` | nur für Anhänge über 3 MB (Entwurf und Upload-Session). Ebenso nur als Exchange-Rolle `Application Mail.ReadWrite` mit demselben Scope, nicht in Entra ID. Fehlt sie, scheitern nur diese Mails. Befehle im README (Installation, Schritt 3) |
| `Application.Read.All` | optional, für das Ablaufdatum des Client-Secrets. Anwendungsberechtigung in Entra ID, liest Metadaten aller App-Registrierungen. Ohne sie: Datum von Hand |
| `User.ReadBasic.All` | optional, für die Auswahlliste des Absenderpostfachs. Anwendungsberechtigung in Entra ID, liest Name und Adresse aller Benutzer. Ohne sie: Adresse von Hand |

## Fehlermeldungen

| Meldung | Ursache |
|---|---|
| `Graph-Fehler 403: … Mail.Send …` (Mail-Protokoll, Status `fehler`) | `Mail.Send` fehlt, keine Administratorzustimmung, oder eine Exchange-Zugriffsrichtlinie erlaubt das Postfach nicht |
| `Graph-Fehler 403: … Mail.ReadWrite …` (Mail-Protokoll, Verfahren `upload`) | Anhänge über 3 MB ohne `Mail.ReadWrite` bzw. ohne Freigabe für das Postfach. Der Entwurf wird gelöscht |
| `Graph-Fehler 403: … Application.Read.All …` (Tab *Entra ID*) | Ablaufdatum nicht lesbar. Berechtigung erteilen oder Datum von Hand eintragen |
| `Graph-Fehler 403: … User.ReadBasic.All …` (Tab *E-Mail*, unter dem Absenderpostfach) | Keine Auswahlliste. Berechtigung erteilen oder die Adresse von Hand eintragen |
| `Graph-Fehler 404: …` (Mail-Protokoll) | Absenderpostfach gibt es nicht bzw. es hat keine Exchange-Online-Lizenz |
| `Anhänge sind größer als 150 MB (Grenze von Exchange Online).` (Mail-Protokoll) | Anhänge zu groß, die Mail wird nicht gesendet |
| `Vor dem Versand: …` (Mail-Protokoll) | `wp_mail()` scheiterte vor Graph, z. B. an einer ungültigen Adresse |
