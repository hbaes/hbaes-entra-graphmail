# Graph Mail for Microsoft Entra

Verschickt alle E-Mails von WordPress (`wp_mail()`) über Microsoft Graph aus einem Exchange-Online-Postfach statt über den
Server, mit Mail-Protokoll, automatischer Wiederholung und SMTP als Ausweichweg. Läuft eigenständig oder zusammen mit
*Sync for Microsoft Entra ID* (bis dessen Version 2.x war der Versand dort enthalten).

| | |
|---|---|
| Version | 1.2.0 |
| Schema-Version | 1 |
| WordPress | ab 6.8 |
| PHP | ab 8.2 mit OpenSSL |
| Entra ID | App-Registrierung mit Client-Secret, `Mail.Send` und für Anhänge über 3 MB `Mail.ReadWrite`, beide als Exchange-Rolle auf das Absenderpostfach beschränkt (siehe [Installation](#installation), Schritt 3), optional `Application.Read.All` für den Ablauf des Secrets und `User.ReadBasic.All` für die Auswahlliste des Absenderpostfachs |
| Datenbank | MariaDB/MySQL (lokal SQLite über WordPress Studio) |
| Sprache | Deutsch, Englisch (`en_US`, `en_GB`) |
| Dokumentation | [Architektur und DB-Schema](docs/architecture.md), [Schnittstellen](docs/api-spec.md), [Roadmap](docs/roadmap.md) |
| Lizenz | [GPL-2.0-or-later](https://www.gnu.org/licenses/gpl-2.0.html) |
| Unterstützen | [Ko-fi](https://ko-fi.com/hbaes71900), [Buy Me a Coffee](https://buymeacoffee.com/hbaes) |

## Funktionen

- **E-Mail über Microsoft Graph:** Alle Mails von WordPress und Plugins (`wp_mail()`) gehen über Graph aus einem
  Exchange-Online-Postfach statt über den Server, mit Empfängern, Cc, Bcc, HTML und Anhängen (bis 3 MB direkt, bis
  150 MB als Entwurf mit Upload-Session).
  Absender ist immer das Postfach, eine abweichende Absenderadresse (z. B. aus einem Kontaktformular) wird zur
  Antwortadresse. Optional landen die Mails in *Gesendete Elemente*, feste Adressen bekommen auf Wunsch jede Mail als
  Kopie (*Immer CC*) bzw. Blindkopie (*Immer BCC*). Scheitert der Versand, gibt es keinen Rückfall auf
  den Server. Jede Mail steht im eigenen *Mail-Protokoll* (Empfänger, Betreff, Anhänge, Verfahren, Dauer, Fehler, nie
  der Inhalt). Mit Button *Testmail senden*. Das Absenderpostfach lässt sich frei eintragen oder aus einer filterbaren
  Liste aller E-Mail-Adressen des Mandanten wählen (optional, `User.ReadBasic.All`).
- **Nicht zugestellte Mails:** Scheitert der Versand über Graph, bleibt die Mail samt Inhalt und Anhängen (zusammen bis
  5 MB) 30 Tage verschlüsselt gespeichert (AES-256-GCM). Der Tab *Nicht zugestellt* zeigt sie in einer Liste, *Ansehen*
  öffnet sie in einem Popup im Stil eines Mailprogramms (Betreff, Absender, Empfänger, Fehler, Anhänge, Inhalt ohne
  Skripte und externe Bilder). *Erneut senden* schickt sie vom aktuellen Absenderpostfach, *Verwerfen* löscht den
  Inhalt. Der Eintrag im Mail-Protokoll bleibt.
- **Automatische Wiederholung:** Bei vorübergehenden Fehlern von Graph (429, 500, 502, 503, 504, Verbindung) wird eine
  nicht zugestellte Mail bis zu 5-mal (einstellbar, Standard 3) im festen Abstand von 1–60 Minuten (Standard 5) per
  WP-Cron erneut gesendet. Dauerhafte Fehler werden nicht wiederholt.
- **SMTP als Ausweichweg:** Frei einstellbarer SMTP-Server (STARTTLS, SSL/TLS oder ohne, mit oder ohne Anmeldung). Er
  springt ein, wenn Graph eine Mail auch nach allen Wiederholungen nicht zustellt, bei dauerhaften Fehlern (z. B.
  abgelaufenes Client-Secret) sofort, auf Wunsch (`smtp_sofort`) auch bei vorübergehenden Fehlern sofort. Das Passwort wird verschlüsselt gespeichert oder kommt aus
  `HBAES_ENTRA_GRAPHMAIL_SMTP_PASSWORT` in `wp-config.php`. Für Server mit selbstsigniertem oder nicht zum Namen passendem
  Zertifikat gibt es „Alle Zertifikate akzeptieren“. Der Knopf „SMTP-Testmail senden“ (bzw.
  `studio wp graphmail testmail <an> --smtp`) prüft den Ausweichweg direkt, ohne Graph.
- **Drosselung:** Bei 429 und 503 wartet das Plugin die verlangte Zeit (`Retry-After`, sonst 2, 4, 8 Sekunden) und
  versucht es bis zu dreimal erneut, bei 504 nie (die Mail könnte schon verschickt sein). Verlangt Graph mehr als 30
  Sekunden oder wurde für eine Mail schon 60 Sekunden gewartet, bricht es ab, danach greift die Wiederholung per Cron.
- **Ablauf des Client-Secrets:** Der Tab *Entra ID* zeigt, wann das verwendete Secret abläuft (aus Entra ID mit
  `Application.Read.All`, sonst ein von Hand eingetragenes Datum). Ab 30 Tagen vorher warnt das Backend, ab 14 Tagen kommt
  täglich eine Erinnerung per E-Mail (Empfänger einstellbar, abschaltbar), ab 7 Tagen auch an alle Administratoren. Nach
  dem Ablauf kommt sie nur noch über den SMTP-Ausweichweg an. Gelten die Zugangsdaten von *Sync for Microsoft Entra ID*,
  wird der Ablauf nur angezeigt, es warnt und erinnert dann jenes Plugin.
- **Zusammen mit Sync for Microsoft Entra ID** (ab 3.0.0): Ohne eigene Angaben gelten dessen Zugangsdaten, und dessen
  Zusammenfassung per E-Mail enthält auch gesendete und gescheiterte Mails.

**Datenschutz:** Das Mail-Protokoll speichert Empfänger und Betreff 3 Monate, nie den Inhalt. Inhalte liegen nur bei nicht
zugestellten Mails vor, verschlüsselt und höchstens 30 Tage.

## Installation

1. Plugin-Ordner nach `wp-content/plugins/hbaes-entra-graphmail` kopieren und aktivieren.
2. **Zugangsdaten:** Auf dem Tab *Entra ID* Mandanten-ID, Client-ID und Client-Secret einer App-Registrierung eintragen.
   Das Secret wird verschlüsselt gespeichert, besser steht es in `wp-config.php`. Ist *Sync for Microsoft Entra ID* aktiv
   und eingerichtet, kann der Tab leer bleiben. Alle Konstanten sind optional:

   ```php
   define( 'HBAES_ENTRA_GRAPHMAIL_CLIENT_SECRET', '…' );
   define( 'HBAES_ENTRA_GRAPHMAIL_SMTP_PASSWORT', '…' );
   define( 'HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL', '…langer Zufallstext…' ); // Verschlüsselung, sonst aus den Salts abgeleitet
   ```

   Ändern sich Schlüssel bzw. Salts, sind gespeicherte Mails, SMTP-Passwort und Client-Secret nicht mehr lesbar und müssen
   neu eingetragen werden.
3. **Berechtigungen:** Die App braucht `Mail.Send` (Senden) und für Anhänge über 3 MB `Mail.ReadWrite`
   (Entwurf und Upload-Session). Als Anwendungsberechtigung in Entra ID gelten beide für **jedes** Postfach des
   Mandanten. Deshalb vergibt man sie mit *RBAC for Applications* in Exchange Online nur für das Absenderpostfach und
   **nicht** in Entra ID: Entra ID und Exchange addieren ihre Rechte, eine Erteilung in Entra ID hebt die Beschränkung
   also auf. Fehlt `Mail.ReadWrite`, scheitern nur Mails mit großen Anhängen (Eintrag im Mail-Protokoll, Verfahren
   `upload`). Ablauf in PowerShell mit dem Modul `ExchangeOnlineManagement`, als Exchange-Administrator:

   ```powershell
   Connect-ExchangeOnline

   # Einmalig: Service Principal der App in Exchange anlegen.
   # AppId = Client-ID, ObjectId = Objekt-ID der Unternehmensanwendung (nicht der App-Registrierung).
   New-ServicePrincipal -AppId <Client-ID> -ObjectId <Objekt-ID der Unternehmensanwendung> -DisplayName "Graph Mail for Microsoft Entra"

   # Einmalig: Bereich, der nur das Absenderpostfach umfasst.
   New-ManagementScope -Name "Graph Mail for Microsoft Entra Absender" -RecipientRestrictionFilter "PrimarySmtpAddress -eq 'absender@firma.de'"

   # Rollen auf diesen Bereich beschränkt zuweisen.
   New-ManagementRoleAssignment -App <Client-ID> -Role "Application Mail.Send"      -CustomResourceScope "Graph Mail for Microsoft Entra Absender"
   New-ManagementRoleAssignment -App <Client-ID> -Role "Application Mail.ReadWrite" -CustomResourceScope "Graph Mail for Microsoft Entra Absender"

   # Prüfen: beim Absenderpostfach InScope = True, bei jedem anderen Postfach False.
   Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource absender@firma.de
   Test-ServicePrincipalAuthorization -Identity <Client-ID> -Resource anderes-postfach@firma.de
   ```

   Gibt es Service Principal und Bereich schon (z. B. von `Mail.Send`), reicht die Zeile mit `Application
   Mail.ReadWrite`. Den Namen des Bereichs zeigt `Get-ManagementRoleAssignment -RoleAssignee <Client-ID> | Format-Table
   Name, Role, CustomResourceScope`. In der App-Registrierung unter *API-Berechtigungen* dürfen danach weder `Mail.Send`
   noch `Mail.ReadWrite` als Anwendungsberechtigung stehen. Neue Zuweisungen wirken nach 30 Minuten bis 2 Stunden.

   Optional: `Application.Read.All` als Anwendungsberechtigung in Entra ID (mit Administratorzustimmung), damit das Plugin
   das Ablaufdatum des Client-Secrets selbst liest. Sie liest nur Metadaten, gilt aber für alle App-Registrierungen des
   Mandanten. Ohne sie das Datum auf dem Tab *Entra ID* von Hand eintragen.

   Optional: `User.ReadBasic.All` als Anwendungsberechtigung in Entra ID (mit Administratorzustimmung), damit das Feld
   *Absenderpostfach* die E-Mail-Adressen der Benutzer und freigegebenen Postfächer zur Auswahl anbietet (nur Name und
   Adresse, Stand je Tag, Link *Liste aktualisieren*). Ohne sie bleibt das Feld eine freie Eingabe. Senden kann die App
   trotzdem nur als die Postfächer, die die Exchange-Rolle erlaubt.

   Dann auf dem Tab *E-Mail* den Versand einschalten, das Postfach eintragen, speichern und eine Testmail senden. Die
   Testmail hat keinen Anhang, sie prüft nur `Mail.Send`.

### Umstieg von Sync for Microsoft Entra ID 2.x

1. *Sync for Microsoft Entra ID* auf 3.0.0 aktualisieren.
2. Dieses Plugin aktivieren. Es übernimmt Mail-Einstellungen, SMTP-Passwort, Mail-Protokoll und nicht zugestellte Mails und
   entfernt sie aus dem alten Plugin. Steht hier schon ein Absenderpostfach, gelten die eigenen Einstellungen.

Die Reihenfolge ist egal: Solange Version 2.x aktiv ist, sendet sie selbst, und dieses Plugin wartet (Hinweis im Backend).
Die Konstanten `HBAES_ENTRASYNC_SCHLUESSEL` und `HBAES_ENTRASYNC_SMTP_PASSWORT` gelten weiter, solange es keine neuen gibt.

## Bedienung

**Backend:** *Einstellungen → Graph Mail for Microsoft Entra* mit Statusübersicht und den Tabs *Entra ID*
(Zugangsdaten, Ablauf des Client-Secrets, Erinnerung), *E-Mail* (Versand, Wiederholung, SMTP, Testmails), *Mail-Protokoll* (die letzten 50 Mails), *Nicht zugestellt* (ansehen, erneut
senden, verwerfen) und *Über*. Zugriff nur mit `manage_options`.

**WP-CLI** (in WordPress Studio mit `studio wp`, auf einem Server mit `wp`):

```powershell
studio wp graphmail status                         # Zugangsdaten, Ablauf des Secrets, Versand, Wiederholung, SMTP, nicht zugestellte Mails
studio wp graphmail testmail ich@firma.de [--smtp] # Testmail über Graph bzw. direkt per SMTP
studio wp graphmail protokoll --anzahl=50          # gesendete und gescheiterte Mails (ohne Inhalt)
```

## Deinstallation

Beim Löschen über das Backend entfernt das Plugin Tabelle, Optionen, Crons und Token. Danach verschickt WordPress Mails
wieder über den Server. Ein reines Deaktivieren lässt alle Daten stehen.

## Entwicklung

Tests laufen gegen die lokale Studio-Seite, Microsoft Graph und SMTP sind nachgebildet (keine echten Mails):

```powershell
.\tests\alle-tests.ps1                      # alle Tests, Exit-Code 1 bei Fehlern
.\tests\alle-tests.ps1 -Muster 'test_mail*' # einzelne Tests
composer install; composer lint               # WordPress Coding Standards (phpcs.xml.dist)
```

**Übersetzungen** (aus dem Site-Ordner, neue Texte in der `.po` von Hand übersetzen):

```powershell
studio wp i18n make-pot wp-content\plugins\hbaes-entra-graphmail wp-content\plugins\hbaes-entra-graphmail\languages\hbaes-entra-graphmail.pot --exclude=tests,docs,vendor
studio wp i18n update-po wp-content\plugins\hbaes-entra-graphmail\languages\hbaes-entra-graphmail.pot wp-content\plugins\hbaes-entra-graphmail\languages\hbaes-entra-graphmail-en_US.po
studio wp eval-file wp-content\plugins\hbaes-entra-graphmail\tests\en_gb_erzeugen.php   # en_GB aus en_US
studio wp i18n make-mo wp-content\plugins\hbaes-entra-graphmail\languages
```

## Unterstützen

Wenn dir das Plugin nützt, kannst du die Weiterentwicklung mit einem Kaffee unterstützen:

- [Ko-fi](https://ko-fi.com/hbaes71900)
- [Buy Me a Coffee](https://buymeacoffee.com/hbaes)

## Changelog

### 1.2.0

- Neu: Absenderpostfach frei eingeben oder aus einer filterbaren Liste aller E-Mail-Adressen des Mandanten wählen
  (optional, `User.ReadBasic.All`).

### 1.1.1

- Neuer Name: *Graph Mail for Microsoft Entra* (vorher *Graph Mail for Microsoft Entra ID*), Slug und Textdomain bleiben.
- Links zum Unterstützen (Ko-fi, Buy Me a Coffee), Prompts in `docs/prompts.md`.

### 1.1.0

- Tab *Verbindung* heißt jetzt *Entra ID* und steht an erster Stelle.
- Neu: Ablauf des Client-Secrets mit Anzeige, Datum von Hand, Warnung im Backend und Erinnerung per E-Mail.

### 1.0.0

- Erste eigenständige Version. Umfang wie in *Sync for Microsoft Entra ID* 2.0.0: Versand über Graph, große Anhänge, Immer
  CC/BCC, Mail-Protokoll, nicht zugestellte Mails, automatische Wiederholung, SMTP als Ausweichweg.
- Neu: eigene Zugangsdaten (oder die von *Sync for Microsoft Entra ID*), Übernahme der Daten aus 2.x, ohne Members nutzbar.
