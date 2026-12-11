# Projektrack auf einfachem Hosting installieren

Für Betreiber von geteiltem oder einfachem AMP-Hosting (S-0925): Apache, PHP, MySQL oder MariaDB und ein Cron-Eintrag. Auf dem Server gibt es kein Docker, Redis, Composer oder Node. CI installiert dasselbe ZIP bei jeder Änderung auf diese Weise (`tests/amp/install.sh`).

## Voraussetzungen

- PHP 8.4 oder neuer, für Web und Kommandozeile, mit den Erweiterungen bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, pdo_mysql, session, sodium, tokenizer, xml, xmlreader, xmlwriter und zip. Die Installation nennt eine fehlende.
- MySQL 8.4 oder MariaDB 11.4 mit leerer Datenbank und einem Konto, das darin Tabellen anlegen darf. Eine Datenbank auf einem anderen Server wird über TLS erreicht: Setzen Sie `MYSQL_ATTR_SSL_CA` in `.env` auf die CA-Datei des Datenbankservers (PostgreSQL: `DB_SSLMODE=verify-full`). Die Systemprüfung warnt, wenn das fehlt.
- Apache mit `mod_rewrite` und `AllowOverride`. Die Domain muss auf einen Unterordner (`public/`) zeigen.
- Zugang zur Kommandozeile (SSH) und ein Cron-Eintrag jede Minute. Einen Web-Installer gibt es noch nicht.
- Ein eigener Hostname (kein Unterordner einer Website) mit Zertifikat. Beginnt `APP_URL` mit `https://`, leitet die Anwendung einfaches HTTP selbst auf HTTPS um; "force HTTPS" im Hosting-Panel schadet nicht. Hinter einem TLS-Proxy des Hosters tragen Sie ihn in `TRUSTED_PROXIES` ein, sonst weiß die Anwendung nicht, dass die Verbindung sicher ist. Die Systemprüfung warnt, wenn einfaches HTTP nicht auf HTTPS umgeleitet wird und wenn die Seiten auf `http://` verlinken, weil der Proxy nicht in `TRUSTED_PROXIES` steht.
- Ein Konto auf einem Mailserver. Der erste Administrator erhält den Einrichtungslink per E-Mail.

## ZIP holen

Bis es das erste signierte Release gibt, steht ein **Test-ZIP** bereit (nur für Testinstallationen mit synthetischen Daten, nicht signiert): Öffnen Sie in GitHub den letzten erfolgreichen Lauf des Workflows `ci` auf dem Branch `main` (Ereignis push, nie ein Pull Request), Abschnitt Artifacts, `test-zip` (14 Tage aufbewahrt). GitHub verpackt es noch einmal; entpacken Sie zuerst die äußere Datei. Signierte Releases: `docs/admin/releases.md`.

## Installieren

Die Befehle laufen im Ordner mit der Datei `artisan`. Heißt PHP 8.4 beim Hosting anders (zum Beispiel `php8.4`), verwenden Sie überall diesen Namen. Eine Einschränkung nach IP oder Passwort gehört in das Hosting-Panel; `public/.htaccess` öffnet seinen Ordner und wird bei Aktualisierungen ersetzt.

1. Entpacken Sie das ZIP in einen Ordner außerhalb jedes anderen Web-Roots. Richten Sie die Domain auf dessen Ordner `public`, nie auf den Ordner selbst.
2. Erster Lauf. Er schreibt `.env`, nur für Sie lesbar, mit einem erzeugten Schlüssel:

   ```
   php artisan projektrack:install
   ```

3. Bearbeiten Sie `.env`: Ersetzen Sie jedes `CHANGE-ME`. Legen Sie eine Kopie von `.env` in den Passwort-Tresor: Ohne `APP_KEY` sind verschlüsselte Daten verloren.
4. Zweiter Lauf, mit Ihren eigenen Werten:

   ```
   php artisan projektrack:install --slug=acme --name="Acme d.o.o." --admin-email=admin@example.com --admin-name="First Last"
   ```

Mit `--trial` probieren Sie die Funktionen von Business 30 Tage lang aus (einmal pro Installation, nichts wird gesendet).

   Vorgaben: Bosnisch, BA, BAM, Europe/Sarajevo (`--locale`, `--country`, `--currency`, `--timezone`). Fehlt etwas, sagt der Befehl, was, und ändert nichts.
5. Cron, jede Minute. Er führt alle Hintergrundaufgaben aus, ohne ihn wird also keine E-Mail versendet:

   ```
   * * * * * php /path/to/projektrack/artisan schedule:run >/dev/null 2>&1
   ```

6. Öffnen Sie den Link in der E-Mail, setzen Sie das Passwort, melden Sie sich an und schalten Sie die Zwei-Faktor-Anmeldung ein (Pflicht für Administratoren).
7. Öffnen Sie "Systemprüfung" und starten Sie sie.

Die Protokolldateien in `storage/logs` sind nur für ihren Eigentümer lesbar; `projektrack:install` entzieht auch älteren Protokolldateien den Zugriff anderer Konten. Webserver und Cron müssen deshalb als derselbe Benutzer laufen. Laufen sie als verschiedene Benutzer einer Gruppe, setzen Sie `LOG_PERMISSION=0660` in `.env` (Werte, die anderen Konten das Lesen erlauben, gelten als 0600). Eine neue Datei erhält die Hauptgruppe des Benutzers, der zuerst hineinschreibt; `storage/logs` muss deshalb der gemeinsamen Gruppe gehören und sie an neue Dateien weitergeben (`chgrp <Gruppe> storage/logs; chmod g+s storage/logs`). Die Systemprüfung meldet eine Protokolldatei, in die der Webserver nicht schreiben kann.

Prüfen Sie, dass `https://<host>/.env` und `https://<host>/composer.json` mit 403 oder 404 antworten.

## Testrechner ohne HTTPS und Mailserver

Nur für einen Rechner, der aus dem Internet nicht erreichbar ist. In `.env`:

```
APP_ENV=staging
APP_URL=http://test.localhost
MAIL_MAILER=log
LOG_LEVEL=debug
```

Verbleibende Werte `CHANGE-ME` des Mailservers sind dann unwichtig. Nachdem Cron einmal lief (`php artisan schedule:run`), steht der Einrichtungslink in der neuesten Datei von `storage/logs/`. Dieses Log enthält Anmeldelinks: Verwenden Sie diese Werte nie auf einem erreichbaren Server.

## Beispieldaten

Auf einer Testinstallation (`APP_ENV=staging`), für eine leere Firma:

```
php artisan projektrack:demo <slug>
```

Alles darin ist synthetisch; niemand kann sich als Beispielperson anmelden, und keine Rechnung wird ausgestellt.

## Was sich heute testen lässt

| Bereich | Stand |
|---|---|
| Passwort setzen, Anmeldung, Zwei-Faktor, Sitzungen, Profil | fertig |
| Sprachen und eigene Formulierungen (bs, en, de), von rechts nach links | fertig |
| Marke, Einstellungen, heller und dunkler Modus | fertig |
| Lizenzseite (läuft ohne Lizenz als Community) | fertig |
| Systemprüfung, Prüfprotokoll, Benachrichtigungen, API-Token | fertig |
| Benutzer und Rollen, Übersicht | fertig |
| Kunden, Projekte, Verträge, Arbeitspakete | fertig |
| Wochenerfassung, Genehmigung, Korrekturen, Monatsabschluss | fertig |
| Stundensätze, Leistungsnachweise (PDF, CSV) | fertig |
| Rechnungen für Aussteller in DE und BA, Storno, Zahlungen (PDF) | fertig; rechtliche Hinweise muss ein Steuerberater bestätigen |
| Timer, XLSX, DOCX, Rechnungen per E-Mail, ZUGFeRD und XRechnung (CII, UBL) | fertig; noch nicht mit den offiziellen Validatoren (KoSIT, veraPDF) geprüft |
| Angebote, Spesen, Abwesenheiten, Abschlagszahlungen | noch nicht gebaut |
| Verschlüsselte Sicherung und Wiederherstellung auf einfachem Hosting | fertig |
| Web-Installer, Nginx-Beispiel | noch nicht gebaut |

## Sicherung

1. `php artisan projektrack:backup:key`. Tragen Sie die Zeilen `BACKUP_PUBLIC_KEY` und `BACKUP_SIGNING_KEY` in `.env` ein. Legen Sie den geheimen Schlüssel und den Prüfschlüssel in den Passwort-Tresor, nie auf den Server.
2. Ab dann schreibt Cron jede Nacht eine verschlüsselte, signierte Sicherung nach `storage/backups` (14 Tage aufbewahrt). `php artisan projektrack:backup` schreibt sofort eine. Ohne `BACKUP_SIGNING_KEY` ist die Sicherung nicht signiert; der Befehl und die Systemprüfung warnen davor.
3. Kopieren Sie die Sicherungen regelmäßig vom Server, zusammen mit einer Kopie von `.env`: Eine Sicherung enthält sie nicht, und ohne `APP_KEY` sind verschlüsselte Werte verloren.

Die Systemprüfung warnt, wenn die neueste Sicherung älter als 26 Stunden oder nicht signiert ist, und auf MySQL oder MariaDB, wenn eine Tabelle keine Transaktionen unterstützt (MyISAM): Dort lässt sich eine gescheiterte Wiederherstellung oder Aktualisierung nicht zurücknehmen.

Wiederherstellen, in eine leere Installation derselben Version (`.env` der alten, `php artisan migrate --force`, nicht `projektrack:install`): `php artisan projektrack:restore <file> --key-file=<file with the secret key> --verify-key=<verify key>` (Sicherungsdatei, Datei mit dem geheimen Schlüssel und Prüfschlüssel), dann löschen Sie die Schlüsseldatei. Die Wiederherstellung prüft die Signatur, bevor sie etwas liest; eine Sicherung, die jemand anderes mit Ihrem öffentlichen Schlüssel geschrieben hat, wird abgelehnt. Eine Sicherung von vor den Signaturschlüsseln braucht `--unsigned` statt `--verify-key`; solange `BACKUP_SIGNING_KEY` gesetzt ist, zusätzlich `--accept-unsigned`. Das Auditprotokoll hält fest, ob eine Wiederherstellung signiert war. Die Signatur hilft nur, wenn der öffentliche Schlüssel ohne `.env` nach außen gelangt ist: Wer `.env` (oder den Server) hat, hat auch den Signaturschlüssel. Sicherungen des Docker-Stacks sind noch nicht signiert. Mails, die beim Erstellen der Sicherung in der Warteschlange lagen, werden als fehlgeschlagen markiert; senden Sie sie aus der Rechnung erneut. Nicht auf PostgreSQL. Probieren Sie eine Wiederherstellung einmal aus, bevor Sie sich darauf verlassen.

## Archiv ausgestellter Rechnungen

Wird eine Rechnung, ein Storno oder eine Gutschrift ausgestellt, wird ihr PDF (und das XML einer E-Rechnung) unverändert in `storage/app/private/invoices/<tenant id>/` gespeichert, mit SHA-256-Hash und dem letzten Tag, bis zu dem sie aufzubewahren ist. Jeder Download und jede Mail verwendet genau diese Datei. Die Frist beginnt mit dem Ende des Kalenderjahres der Ausstellung: 8 Jahre für einen Verkäufer in Deutschland (§14b UStG, §147 AO), 10 Jahre in Bosnien und Herzegowina (vorläufig, bis der Steuerberater es bestätigt, BL-034), 10 Jahre sonst.

- `php artisan projektrack:archive:verify` prüft jede gespeicherte Datei gegen ihren Hash und nennt jede geänderte oder fehlende Datei; der Exit-Code ist dann nicht 0. `--tenant=<slug>` prüft einen Mandanten. Führen Sie die Prüfung nach einer Wiederherstellung oder einem Umzug in einen neuen Ordner aus.
- Rechnungen, die vor dieser Version ausgestellt wurden, haben noch keine gespeicherte Datei. Die Prüfung listet sie als "noch kein Original", ohne fehlzuschlagen; die Datei wird beim nächsten Download gespeichert.
- Projektrack löscht diese Dateien nie und verweigert das Löschen eines Eintrags vor seinem letzten Tag. Ein Mandant mit gespeicherten Originalen kann nicht aus der Datenbank gelöscht werden. Löschen nach dem letzten Tag ist ein dokumentierter, protokollierter Schritt des Betreibers, nie automatisch.
- Halten Sie `storage/app` in der Sicherung und kopieren Sie es bei jedem Umzug mit (siehe oben).

## Neueres ZIP

Auf einfachem Hosting gibt es noch keine automatische Aktualisierung.

1. Prüfen Sie ein signiertes Release aus dem alten Ordner (`docs/admin/releases.md`), dann `php artisan projektrack:backup`, und kopieren Sie die Datei vom Server.
2. `php artisan down`
3. Entpacken Sie das neue ZIP in einen neuen Ordner. Kopieren Sie `.env` (`cp -p`, damit sie nur für Sie lesbar bleibt) und `storage/app` aus dem alten.
4. Im neuen Ordner: `php artisan projektrack:install`. Der Befehl migriert und behält die Daten. Er läuft nur einmal zur selben Zeit und lehnt eine Datenbank eines neueren Release ab. Vor der Migration schreibt er eine Sicherung mit `projektrack:backup` nach `storage/backups` und bricht ab, wenn `BACKUP_PUBLIC_KEY` leer ist oder die Sicherung scheitert. Nach einer eigenen Sicherung (auf PostgreSQL, oder ein Dump im Hosting-Panel) überspringt `--without-backup` sie; das Auditprotokoll jeder Firma hält das fest. Während er sichert und migriert, setzt die nächtliche Sicherung aus. Ein `php artisan migrate --force` von Hand hat dieselbe Sperre und lehnt eine neuere Datenbank ab; eine bestehende Datenbank mit offenen Migrationen lehnt er ab und verweist auf `projektrack:install`, damit keine Aktualisierung ohne Sicherung läuft. Für eine Firma, die vor den Modulen bestand: `php artisan projektrack:modules:enable <slug> service_reports` und dasselbe mit `invoices` (beide bringen mit, was sie brauchen).
5. Richten Sie Domain und Cron auf den neuen Ordner.

Scheitert Schritt 4: Stellen Sie die Datenbank wieder her, führen Sie `php artisan up` im alten Ordner aus und lassen Sie die Domain darauf.

## Nächtliche Prüfung der Rechnungen

Jede Nacht sucht `php artisan projektrack:invoices:check` nach Lücken und Doppeln in den Nummern ausgestellter Rechnungen, Stornos und Rechnungskorrekturen sowie nach ausgestellten Dokumenten, deren Inhalt nicht mehr zum Hash passt. Das Ergebnis erscheint im Doktor. Ein Befund ist kritisch: füllen Sie eine Lücke nie von Hand; stellen Sie das Dokument aus einer Sicherung wieder her oder dokumentieren Sie den Grund.
