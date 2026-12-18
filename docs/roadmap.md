# Roadmap

Alle Aufgaben des Plugins „Graph Mail for Microsoft Entra“. Stand: Version 1.2.0. Die Vorgeschichte (1.3.0 bis 2.0.0) steht in der
Roadmap von `hbaes-entrasync`.

## Erledigt

### 1.0.0 – Eigenständiges Plugin

- [x] Versand, Mail-Protokoll, nicht zugestellte Mails, Wiederholung und SMTP aus `hbaes-entrasync` 2.0.0 herausgelöst
- [x] Eigene Zugangsdaten (Secret verschlüsselt), sonst die von Sync for Microsoft Entra ID
- [x] Übernahme von Einstellungen und Protokoll aus 1.x und 2.x, Warten auf Version 3.0.0
- [x] Mails für die Zusammenfassung von Sync for Microsoft Entra ID
- [x] Deutsch, Englisch (`en_US`, `en_GB`)
- [x] Tests (`tests/`)
- [x] Screenshots für wordpress.org (`.wordpress-org/`, Demo-Daten)

### 1.1.0 – Tab „Entra ID“, Ablauf des Client-Secrets

- [x] Tab *Verbindung* in *Entra ID* umbenannt und an die erste Stelle gesetzt
- [x] Ablauf des Client-Secrets: Anzeige aus Entra ID, Datum von Hand, „Jetzt prüfen“, Warnung, Erinnerungsmail, WP-CLI `status`
- [x] Tests (`test_secret.php`)

### 1.1.1 – Neuer Name

- [x] Umbenannt in „Graph Mail for Microsoft Entra“ (Slug und Textdomain unverändert)
- [x] Links zum Unterstützen (Ko-fi, Buy Me a Coffee) in `README.md` und `readme.txt`
- [x] Prompts in `docs/prompts.md`

### 1.2.0 – Auswahl des Absenderpostfachs

- [x] Absenderpostfach frei eingeben oder aus einer filterbaren Liste aller Adressen des Mandanten wählen
      (`User.ReadBasic.All`, optional), „Liste aktualisieren“
- [x] Tests (`test_postfaecher.php`)

## Offen

- [ ] (keine offenen Wünsche)

### Bekannte Einschränkungen

- [ ] Nach dem Ablauf des Secrets kommt die Erinnerungsmail nur noch über den SMTP-Ausweichweg an
- [ ] Automatische Wiederholung: `wp_mail()` meldet die ursprüngliche Mail als gescheitert, auch wenn sie später zugestellt
      wird. Abhilfe: „SMTP sofort“
- [ ] Anhänge zusammen höchstens 150 MB (über 3 MB nur mit `Mail.ReadWrite`, dann immer in „Gesendete Elemente“), eigene
      Header nur mit Präfix `X-`, der Anzeigename des Absenders kann von Exchange ersetzt werden
- [ ] Wird `HBAES_ENTRA_GRAPHMAIL_SCHLUESSEL` gesetzt oder geändert, sind gespeicherte Mails, SMTP-Passwort und Client-Secret
      unlesbar
