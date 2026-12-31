# Projektrack auf einfachem Hosting installieren

Für Betreiber von geteiltem oder einfachem AMP-Hosting (S-0925): Apache, PHP, MySQL oder MariaDB und ein Cron-Eintrag. Auf dem Server gibt es kein Docker, Redis, Composer oder Node. CI installiert dasselbe ZIP vor jedem Release auf diese Weise (`tests/amp/install.sh`).

## Voraussetzungen

- PHP 8.4 oder neuer, für Web und Kommandozeile, mit den Erweiterungen bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, pdo_mysql, session, sodium, tokenizer, xml, xmlreader, xmlwriter und zip. Die Installation nennt eine fehlende. `intl` braucht seine Daten für alle Sprachen (manche kleinen Images von Alpine Linux lassen sie weg, das Paket heißt `icu-data-full`): Ohne sie stehen Beträge und Daten in englischer Schreibweise da, und die Systemprüfung sagt es.
- MySQL 8.4 oder MariaDB 11.4 mit leerer Datenbank und einem Konto, das darin Tabellen anlegen darf. Eine Datenbank auf einem anderen Server wird über TLS erreicht: Setzen Sie `MYSQL_ATTR_SSL_CA` in `.env` auf die CA-Datei des Datenbankservers (PostgreSQL: `DB_SSLMODE=verify-full`). Die Systemprüfung warnt, wenn das fehlt.
- Apache mit `mod_rewrite` und `AllowOverride`. Die Domain muss auf einen Unterordner (`public/`) zeigen.
- Ein Cron-Eintrag jede Minute, angelegt im Hosting-Panel. Zum Installieren ist kein Zugang zur Kommandozeile (SSH) nötig; Aktualisierungen und manche Aufgaben weiter unten brauchen sie noch.
- Ein eigener Hostname (kein Unterordner einer Website) mit Zertifikat. Beginnt `APP_URL` mit `https://`, leitet die Anwendung einfaches HTTP selbst auf HTTPS um; "force HTTPS" im Hosting-Panel schadet nicht. Hinter einem TLS-Proxy des Hosters tragen Sie ihn in `TRUSTED_PROXIES` ein, sonst weiß die Anwendung nicht, dass die Verbindung sicher ist. Die Systemprüfung warnt, wenn einfaches HTTP nicht auf HTTPS umgeleitet wird und wenn die Seiten auf `http://` verlinken, weil der Proxy nicht in `TRUSTED_PROXIES` steht.
- Ein Konto auf einem Mailserver. Der erste Administrator erhält den Einrichtungslink per E-Mail.

## ZIP holen

## Auf der Seite installieren

Eine Kommandozeile ist nicht nötig. Halten Sie die Angaben der Datenbank und eines Mailkontos aus dem Hosting-Panel bereit.

1. Entpacken Sie das ZIP in einen Ordner außerhalb jedes anderen Web-Roots. Richten Sie die Domain auf dessen Ordner `public`, nie auf den Ordner selbst. Schalten Sie zuerst ein Zertifikat für die Domain ein: Über `http://` fragt die Seite nichts ab.
2. Öffnen Sie die Adresse. Die Seite fragt nach einem Code. Er steht in der Datei `storage/app/install-code.txt`; öffnen Sie sie im Dateimanager des Hostings oder über FTP. So kann nur installieren, wer an die Dateien kommt. Der Code gilt einen Tag. Nach fünf falschen Codes wartet die Seite 15 Minuten; löschen Sie die Datei, dann gibt es sofort einen neuen Code. Dürfen Sie die Datei nicht lesen, sind Webserver und FTP-Konto verschiedene Benutzer: Fragen Sie das Hosting oder nehmen Sie den Befehl weiter unten.
3. Die Seite nennt, was dem Server fehlt. Schalten Sie es im Panel ein und wählen Sie "Erneut prüfen".
4. Geben Sie Datenbank und Mailserver ein. Beide werden ausprobiert, bevor `.env` mit einem neuen Schlüssel geschrieben wird, nur für den Eigentümer lesbar. Enthält die Datenbank schon eine Firma, wird nichts geändert: Legen Sie deren alte Datei `.env` zurück. Eine Datenbank auf einem anderen Server, die TLS verlangt: Nehmen Sie den Befehl oder ergänzen Sie `MYSQL_ATTR_SSL_CA` danach in `.env`.
5. Die Tabellen entstehen in mehreren kurzen Schritten. Lassen Sie die Seite offen. Sie können sie jederzeit schließen und später mit dem Code weitermachen.
6. Legen Sie die Schlüssel für Sicherungen an und bewahren Sie die heruntergeladene Datei im Passwort-Tresor auf, nie auf dem Server, zusammen mit einer Kopie von `.env`: Ohne `APP_KEY` sind verschlüsselte Daten verloren.
7. Kopieren Sie die Zeile für Cron in das Panel. Die Seite sagt, wann sie zum ersten Mal gelaufen ist.
8. Geben Sie Ihre Firma und sich selbst ein. Die Seite zeigt den Link für Ihr Passwort einmal; derselbe Link kommt per E-Mail, sobald Cron läuft. Geht er verloren, wählen Sie auf der Anmeldeseite "Passwort vergessen?".
9. Melden Sie sich an, schalten Sie die Zwei-Faktor-Anmeldung ein (Pflicht für Administratoren), öffnen Sie dann "Systemprüfung" und starten Sie sie.

Von da an ist die Seite für immer geschlossen und ihre Adresse unbekannt wie jede andere, auch wenn `.env` verloren geht: Das sagt die Datei `storage/app/installed`. Sie geht mit `storage/app` in den Ordner einer neueren Ausgabe und in jede Sicherung. Löschen Sie sie nur, um mit einer leeren Datenbank neu zu beginnen.

Hinter einem TLS-Proxy des Hosters setzen Sie danach `TRUSTED_PROXIES` in `.env` (siehe Voraussetzungen). Die 30 Tage von Business starten Sie auf der Seite Lizenz.

Prüfen Sie, dass `https://<host>/.env` und `https://<host>/composer.json` mit 403 oder 404 antworten.

## Mit dem Befehl installieren

Der andere Weg, mit Zugang zur Kommandozeile (SSH). Beide tun dasselbe, und einer verweigert, solange der andere läuft. Die Befehle laufen im Ordner mit der Datei `artisan`. Heißt PHP 8.4 beim Hosting anders (zum Beispiel `php8.4`), verwenden Sie überall diesen Namen. Eine Einschränkung nach IP oder Passwort gehört in das Hosting-Panel; `public/.htaccess` öffnet seinen Ordner und wird bei Aktualisierungen ersetzt.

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
| Timer, XLSX, DOCX, Rechnungen per E-Mail, ZUGFeRD und XRechnung (CII, UBL) | fertig; Muster werden vor jeder Ausgabe mit den amtlichen Validatoren (KoSIT, veraPDF) geprüft |
| Abwesenheiten mit Genehmigung, Feiertage und Teamkalender | fertig |
| Angebote mit Versionen, Kalkulation (XLSX), PDF, Word, Online-Annahme und das Projekt aus einem angenommenen Angebot | fertig |
| Spesen mit Belegen, Genehmigung und Weiterberechnung an den Kunden | fertig |
| Abschlagszahlungen | noch nicht gebaut |
| Verschlüsselte Sicherung und Wiederherstellung auf einfachem Hosting | fertig |
| Installieren auf einer Seite, ohne Kommandozeile | fertig |
| Nginx-Beispiel | noch nicht gebaut |

## Sicherung

1. `php artisan projektrack:backup:key`. Tragen Sie die Zeilen `BACKUP_PUBLIC_KEY` und `BACKUP_SIGNING_KEY` in `.env` ein. Legen Sie den geheimen Schlüssel und den Prüfschlüssel in den Passwort-Tresor, nie auf den Server.
2. Ab dann schreibt Cron jede Nacht eine verschlüsselte, signierte Sicherung nach `storage/backups` (14 Tage aufbewahrt). `php artisan projektrack:backup` schreibt sofort eine. Ohne `BACKUP_SIGNING_KEY` ist die Sicherung nicht signiert; der Befehl und die Systemprüfung warnen davor.
3. Kopieren Sie die Sicherungen regelmäßig vom Server, zusammen mit einer Kopie von `.env`: Eine Sicherung enthält sie nicht, und ohne `APP_KEY` sind verschlüsselte Werte verloren.

### Niemand kommt hinein, weil das Büro eine neue Adresse hat

Eine Firma kann Personen nur aus ihren eigenen Netzen hineinlassen (**Verwaltung** > **Netze für die Anmeldung**). Ändert sich ihre Adresse, setzen Sie `SIGN_IN_ADDRESSES=off` in `.env`. Dann kommen alle wieder hinein, in jeder Firma dieser Installation. Berichtigen Sie die Liste und nehmen Sie die Zeile wieder heraus, dann gelten die Listen wie zuvor; bis dahin warnt die Systemprüfung. Hinter einem Proxy funktionieren die Listen nur, wenn genau dieser Proxy in `TRUSTED_PROXIES` steht.

### Wenn jemand anderes `APP_KEY` kennt

Machen Sie eine Sicherung und führen Sie dann `php artisan projektrack:key:rotate` als der Benutzer aus, dem die Dateien gehören. Der Befehl schreibt einen neuen Schlüssel in `.env`, behält den alten in `APP_PREVIOUS_KEYS` und schreibt jeden verschlüsselten Wert und die Hashes der Bankkonten neu, während gearbeitet wird.

- Führen Sie ihn zehn Minuten später noch einmal mit `--values-only` aus. So erfasst er auch, was im Moment des Wechsels gerade gespeichert wurde.
- Wird er abgebrochen, starten Sie ihn erneut: Er macht ohne weiteren neuen Schlüssel weiter. Alles bleibt jederzeit lesbar.
- Mit `--sign-out` melden sich alle neu an, offene Einladungen und Links für ein neues Passwort enden. Nutzen Sie das, wenn `.env` in falsche Hände kam.
- Lassen Sie den alten Schlüssel in `APP_PREVIOUS_KEYS`. Das frühere Prüfprotokoll und freigegebene Statusberichte werden damit geprüft.
- Legen Sie eine Kopie der neuen `.env` in den Passwort-Tresor und behalten Sie ältere Kopien so lange wie die Sicherungen dieser Tage: Jede Sicherung braucht die `.env` ihres Tages.
- Der Befehl zählt fehlgeschlagene Aufträge mit Texten, die der alte Schlüssel noch öffnet, zum Beispiel eine E-Mail, die nicht gesendet werden konnte. Versuchen Sie sie erneut mit `php artisan queue:retry all`, oder entfernen Sie alle fehlgeschlagenen mit `php artisan queue:flush`.
- Sagt er, dass gemerkte Zahler bleiben, wie sie sind, fehlt in `APP_PREVIOUS_KEYS` ein früherer Schlüssel. Ergänzen Sie ihn und führen Sie den Befehl noch einmal mit `--values-only` aus.
- Der Befehl nennt Tabellen mit Werten, die kein Schlüssel öffnet. Geben Sie diese neu ein, zum Beispiel das Passwort eines Postfachs.
- Ein mit `projektrack:data-reset:grant` gegebenes Recht, die Daten der Firma zu löschen, endet. Geben Sie es bei Bedarf neu.
- Die Passwörter für Datenbank und E-Mail in `.env` ändert der Befehl nicht. Ändern Sie sie beim Hoster, wenn jemand anderes die Datei kannte.

Ohne Kommandozeile tragen Sie den Befehl für einen einzigen Zeitpunkt heute in die Zeitplanung des Hosters ein, zum Beispiel `php /path/to/projektrack/artisan projektrack:key:rotate`, und löschen den Eintrag, sobald er gelaufen ist: Jeder Lauf macht einen neuen Schlüssel.

Haben Sie `APP_KEY` früher von Hand geändert, tragen Sie den alten in `APP_PREVIOUS_KEYS` ein (durch Komma getrennt) und führen den Befehl mit `--values-only` aus. Vor 0.31 wurden Bankkonten und gemerkte Zahler nach einem solchen Wechsel nicht mehr gefunden; das behebt es.

Die Systemprüfung warnt, wenn die neueste Sicherung älter als 26 Stunden oder nicht signiert ist, und auf MySQL oder MariaDB, wenn eine Tabelle keine Transaktionen unterstützt (MyISAM): Dort lässt sich eine gescheiterte Wiederherstellung oder Aktualisierung nicht zurücknehmen.

Wiederherstellen, in eine leere Installation derselben Version (`.env` der alten, `php artisan migrate --force`, nicht `projektrack:install`): `php artisan projektrack:restore <file> --key-file=<file with the secret key> --verify-key=<verify key>` (Sicherungsdatei, Datei mit dem geheimen Schlüssel und Prüfschlüssel), dann löschen Sie die Schlüsseldatei. Die Wiederherstellung prüft die Signatur, bevor sie etwas liest; eine Sicherung, die jemand anderes mit Ihrem öffentlichen Schlüssel geschrieben hat, wird abgelehnt. Eine Sicherung von vor den Signaturschlüsseln braucht `--unsigned` statt `--verify-key`; solange `BACKUP_SIGNING_KEY` gesetzt ist, zusätzlich `--accept-unsigned`. Das Auditprotokoll hält fest, ob eine Wiederherstellung signiert war. Die Signatur hilft nur, wenn der öffentliche Schlüssel ohne `.env` nach außen gelangt ist: Wer `.env` (oder den Server) hat, hat auch den Signaturschlüssel. Sicherungen des Docker-Stacks sind noch nicht signiert. Mails, die beim Erstellen der Sicherung in der Warteschlange lagen, werden als fehlgeschlagen markiert; senden Sie sie aus der Rechnung erneut. Nicht auf PostgreSQL. Probieren Sie eine Wiederherstellung einmal aus, bevor Sie sich darauf verlassen.

## Archiv ausgestellter Rechnungen

Wird eine Rechnung, ein Storno oder eine Gutschrift ausgestellt, wird ihr PDF (und das XML einer E-Rechnung) unverändert in `storage/app/private/invoices/<tenant id>/` gespeichert, mit SHA-256-Hash und dem letzten Tag, bis zu dem sie aufzubewahren ist. Jeder Download und jede Mail verwendet genau diese Datei. Die Frist beginnt mit dem Ende des Kalenderjahres der Ausstellung: 8 Jahre für einen Verkäufer in Deutschland (§14b UStG, §147 AO), 10 Jahre in Bosnien und Herzegowina (vorläufig, bis der Steuerberater es bestätigt, BL-034), 10 Jahre sonst.

- `php artisan projektrack:archive:verify` prüft jede gespeicherte Datei gegen ihren Hash und nennt jede geänderte oder fehlende Datei; der Exit-Code ist dann nicht 0. `--tenant=<slug>` prüft einen Mandanten. Führen Sie die Prüfung nach einer Wiederherstellung oder einem Umzug in einen neuen Ordner aus.
- Rechnungen, die vor dieser Version ausgestellt wurden, haben noch keine gespeicherte Datei. Die Prüfung listet sie als "noch kein Original", ohne fehlzuschlagen; die Datei wird beim nächsten Download gespeichert.
- Projektrack löscht diese Dateien nie und verweigert das Löschen eines Eintrags vor seinem letzten Tag. Ein Mandant mit gespeicherten Originalen kann nicht aus der Datenbank gelöscht werden. Löschen nach dem letzten Tag ist ein dokumentierter, protokollierter Schritt des Betreibers, nie automatisch.
- Halten Sie `storage/app` in der Sicherung und kopieren Sie es bei jedem Umzug mit (siehe oben).

## Neueres ZIP

Ab Version 0.31 mit MySQL oder MariaDB: **Verwaltung** > **Updates** > **Jetzt aktualisieren**, ohne Kommandozeile. Schlägt es fehl, läuft von selbst wieder die vorige Version mit den Daten von vorher. Zurück innerhalb von 24 Stunden: `php artisan projektrack:update:back`; dann geht alles verloren, was seit dem Update eingegeben wurde. Die Schritte, der Rückweg ohne Kommandozeile und was zu tun ist, wenn auch er scheitert: [Anleitung auf Englisch](../plain-hosting.md#update).

Von Hand, zum Beispiel mit PostgreSQL oder einer älteren Version als 0.31:

1. Prüfen Sie ein signiertes Release aus dem alten Ordner (`docs/admin/releases.md`), dann `php artisan projektrack:backup`, und kopieren Sie die Datei vom Server.
2. `php artisan down`
3. Entpacken Sie das neue ZIP in einen neuen Ordner. Kopieren Sie `.env` (`cp -p`, damit sie nur für Sie lesbar bleibt) und `storage/app` aus dem alten.
4. Im neuen Ordner: `php artisan projektrack:install`. Der Befehl migriert und behält die Daten. Er läuft nur einmal zur selben Zeit und lehnt eine Datenbank eines neueren Release ab. Für den Weg zurück auf eine ältere Version stellen Sie die Sicherung wieder her; machen Sie Migrationen nie von Hand rückgängig, die der Spesen zum Beispiel vergisst, was schon abgerechnet wurde, und es könnte doppelt abgerechnet werden. Vor der Migration schreibt er eine Sicherung mit `projektrack:backup` nach `storage/backups` und bricht ab, wenn `BACKUP_PUBLIC_KEY` leer ist oder die Sicherung scheitert. Nach einer eigenen Sicherung (auf PostgreSQL, oder ein Dump im Hosting-Panel) überspringt `--without-backup` sie; das Auditprotokoll jeder Firma hält das fest. Während er sichert und migriert, setzt die nächtliche Sicherung aus. Ein `php artisan migrate --force` von Hand hat dieselbe Sperre und lehnt eine neuere Datenbank ab; eine bestehende Datenbank mit offenen Migrationen lehnt er ab und verweist auf `projektrack:install`, damit keine Aktualisierung ohne Sicherung läuft. Für eine Firma, die vor den Modulen bestand: `php artisan projektrack:modules:enable <slug> service_reports` und dasselbe mit `invoices` (beide bringen mit, was sie brauchen).
5. Richten Sie Domain und Cron auf den neuen Ordner.

Scheitert Schritt 4: Stellen Sie die Datenbank wieder her, führen Sie `php artisan up` im alten Ordner aus und lassen Sie die Domain darauf.

### Bevor Sie auf 0.24 aktualisieren

- **Gelöschte Vorgänge und Kommentare gehen endgültig.** Ab 0.24 werden sie 90 Tage nach dem Löschen entfernt. Der erste Lauf, in der Nacht nach der Aktualisierung, entfernt alles, was vor mehr als 90 Tagen gelöscht wurde, egal wie alt es ist. Das lässt sich nicht rückgängig machen. Braucht noch jemand einen gelöschten Vorgang oder Kommentar? Behalten Sie die Sicherung von vor der Aktualisierung; nur dort gibt es ihn noch. Vorgänge mit gebuchter Zeit behalten Nummer und Titel, verlieren aber Beschreibung, Kommentare und Dateien.
- **Ein neues Recht bestimmt, wer Regeln nach außen senden lassen darf.** Es heißt `automation_pro.send` und gilt für die Schritte "E-Mail senden" und "An ein anderes System senden" der Erweiterten Automatisierung. Die Aktualisierung gibt es einmal jeder Rolle, die Regeln verwalten darf, damit alles weiterläuft. Standardmäßig sind das Administratoren und Projektleitungen: Prüfen Sie, dass nur Personen diese Rollen haben, die für die Firma nach außen schreiben dürfen. Eine Rolle, der es später entzogen wird, bekommt es nicht zurück.

## Nächtliche Prüfung der Rechnungen

Jede Nacht sucht `php artisan projektrack:invoices:check` nach Lücken und Doppeln in den Nummern ausgestellter Rechnungen, Stornos und Gutschriften, gezählt ab der ersten Nummer jeder Serie und jedes Jahres, und nach Nummern über der zuletzt gezogenen. Er findet auch ausgestellte Dokumente, deren Inhalt nicht mehr zum Hash passt, deren Nummer oder Beträge vom versiegelten Inhalt abweichen, und Dokumente, die das Auditprotokoll nennt, die aber fehlen oder einen anderen Hash tragen. Das Ergebnis wird in der Datenbank gehalten (Tabelle `check_results`), geht also beim Leeren des Caches nicht verloren, und erscheint im Doktor. Ein Befund ist kritisch: füllen Sie eine Lücke nie von Hand; stellen Sie das Dokument aus einer Sicherung wieder her oder dokumentieren Sie den Grund. Lief die Prüfung mehr als einen Tag nicht, zeigt der Doktor auch das als kritisch: Prüfen Sie, ob der Scheduler (Cron) läuft.

Wo das Modul Bank genutzt wird, prüft `php artisan projektrack:cash:check` jede Nacht auch das Kassenbuch: Keine Nummer des Buchs fehlt und jeder abgeschlossene Monat sagt noch, was abgeschlossen wurde. Derselbe Befehl startet die Prüfung von Hand. Ein Befund ist kritisch und erscheint im Doctor; füllen Sie eine Lücke nie von Hand, stellen Sie aus einer Sicherung wieder her.

## E-Rechnungen nach den amtlichen Regeln

Vor dem Ausstellen prüft Projektrack eine E-Rechnung gegen das Schema und eigene Regeln. Die amtlichen Regeln von EN 16931 und XRechnung brauchen ein Programm, das einfacher Webspace nicht hat. Auf einem eigenen Server können Sie es neben Projektrack betreiben; jede Rechnung, die als E-Rechnung ausgestellt wird, wird dann auch dort geprüft, und eine, die gegen eine amtliche Regel verstößt, wird nicht ausgestellt.

1. Installieren Sie Java 11 oder neuer und laden Sie den KoSIT-Validator 1.6.3 (`validator-1.6.3-standalone.jar`) und die Konfiguration für XRechnung vom 31.08.2026 von deren Veröffentlichungen auf GitHub (`itplr-kosit/validator` und `itplr-kosit/validator-configuration-xrechnung`). Entpacken Sie die Konfiguration in den Ordner `rules`.

Vergleichen Sie beide Dateien vor dem Einsatz mit diesen SHA-256-Summen (`sha256sum <Datei>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Starten Sie ihn unter einem eigenen Benutzer ohne weitere Rechte, als Dienst, der nach einem Neustart des Servers wiederkommt:

```bash
java -jar validator-1.6.3-standalone.jar -s rules/scenarios.xml -r rules -D -H 127.0.0.1 -P 8081 --disable-gui
```

3. Setzen Sie `KOSIT_VALIDATOR_URL=http://127.0.0.1:8081` in `.env`. Ohne die Einstellung ändert sich nichts, und die Seite des Entwurfs sagt, dass die amtlichen Regeln nicht geprüft werden.

Die ganze Rechnung geht an diese Adresse und an keine andere. Der Dienst verlangt kein Passwort: Lassen Sie ihn nur auf diesem Server lauschen oder in einem eigenen Netz, das sonst niemand erreicht. Tragen Sie nie die Adresse eines Dienstes im Internet ein. Die Systemprüfung (**Administration** > **Systemprüfung**) sagt, ob er antwortet. Kommt innerhalb von 10 Sekunden keine Antwort, wird er eine halbe Minute lang nicht mehr gefragt, und die Rechnung kann nach den eigenen Prüfungen trotzdem ausgestellt werden; ihre Seite sagt dann, nur für Ihre Firma, dass die amtliche Prüfung fehlt. Stornos und Gutschriften werden dort nicht geprüft, damit sich Ausgestelltes immer zurücknehmen lässt. Eine XRechnung in der Form UBL wird in der Form CII, aus der sie entsteht, gegen das Schema geprüft; das UBL selbst prüft nur dieser Dienst. Neue Regeln erscheinen etwa zweimal im Jahr; der neue Ordner muss die Fassung der XRechnung, die Projektrack schreibt (3.0), weiter kennen, sonst wird nichts geprüft, und die Rechnungen sagen es: Ersetzen Sie den Ordner und starten Sie den Dienst neu.

## Meldung von Sicherheitsproblemen

Setzen Sie `SECURITY_CONTACT` in `.env` auf eine E-Mail-Adresse oder eine eigene https-Seite. Dann sagt `/.well-known/security.txt` jedem, der ein Sicherheitsproblem findet, wo es zu melden ist und bis wann die Adresse gilt (immer die nächsten 30 Tage). Weder Produkt noch Version werden genannt. Ohne die Einstellung wird die Adresse nicht gefunden, wie jede andere unbekannte.

## Eigene Adressen von Organisationen

Administratoren können den Arbeitsbereich unter einer Adresse der eigenen Domain öffnen, unter Verwaltung > Adresse: Sie tragen sie ein, legen beim Domainanbieter zwei Einträge an (TXT als Nachweis, CNAME auf diesen Server) und wählen Jetzt prüfen. Erst dann öffnet die Adresse den Arbeitsbereich.

Auf einfachem Webspace fügen Sie die Domain in der Verwaltung Ihres Anbieters als weitere Domain desselben Ordners hinzu, mit Zertifikat, vor oder nach der Prüfung. In `.env` ist nichts zu setzen. Mit einem eigenen Webserver, der Zertifikate bei Bedarf holt, setzen Sie `CERTIFICATE_KEY` auf ein Geheimnis und lassen ihn `/certificate?key=<Geheimnis>&domain=<Adresse>` fragen: 200 heißt Ja, 404 heißt Nein.

Hat die Domain einer Adresse den Besitzer gewechselt, kann der neue Besitzer sie nicht eintragen. Geben Sie sie mit `php artisan projektrack:tenant:release-address projects.example.com` frei.

Jeden Montag prüft `php artisan projektrack:addresses:look`, wohin die eigenen Adressen führen. Führt eine zweimal hintereinander woandershin, bekommen die Administratoren dieser Organisation einmal eine Nachricht. Von selbst wird nichts entfernt. Ein Schutzdienst vor der Adresse sieht genauso aus; dann ist nichts zu tun.

## Firmen registrieren sich selbst (optional)

Standardmäßig aus. Ist es an, öffnet eine Firma ihren Arbeitsbereich unter `https://<Domain>/signup`. Sie bekommt eine E-Mail mit einem Link, und erst der Link öffnet den Arbeitsbereich, unter einer zufälligen Adresse unterhalb der Domain. Was niemand bestätigt, wird nach 24 Stunden gelöscht.

1. Setzen Sie `DOCTOR_OPERATOR_TENANT` auf den Slug Ihres eigenen Arbeitsbereichs, damit Systemprüfung und Lizenz bei Ihnen bleiben, wenn es andere gibt.
2. Wählen Sie eine eigene Domain, zum Beispiel `start.example.com`, nie die Adresse eines Arbeitsbereichs. Lassen Sie `start.example.com` und `*.start.example.com` auf diesen Server zeigen.
3. Besorgen Sie ein Wildcard-Zertifikat für `*.start.example.com` und `start.example.com` und lassen Sie beide auf den Ordner `public` der Anwendung zeigen. Bietet Ihr Anbieter kein Wildcard an, ist die Registrierung dort nicht möglich.
4. Veröffentlichen Sie Ihre Nutzungsbedingungen und Ihren Vertrag zur Auftragsverarbeitung und setzen Sie `SIGNUP_TERMS_URL` und `SIGNUP_PROCESSING_URL` auf deren Adressen. Wer sich registriert, muss sie akzeptieren; das Auditprotokoll des Arbeitsbereichs hält fest, welche Adressen akzeptiert wurden. Bis dahin warnt die Systemprüfung.
5. Setzen Sie `SIGNUP_DOMAIN=start.example.com`.

Ein so geöffneter Arbeitsbereich hat Platz für drei aktive Personen (`SIGNUP_PEOPLE` für neue) und die Module der Community-Edition, auch wenn Ihre Installation eine Lizenz hat. Für einen Arbeitsbereich ändern Sie das so:

```
php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` statt einer Zahl hebt die Grenze auf und gibt dem Arbeitsbereich die Module Ihrer Lizenz.

Solange ein solcher Arbeitsbereich eine Grenze für Personen hat, ist darin Platz für 1 GB Dateien. Für eine andere Größe setzen Sie `UPLOAD_QUOTA_FREE_MB` in `.env`, in MB (Vorgabe 1024). Jeder andere Arbeitsbereich hat Platz für 10 GB (`UPLOAD_QUOTA_TENANT_MB`, Vorgabe 10240); mehr als das bekommt auch der kleinere nie.

Er schreibt an höchstens 50 Adressen am Tag, im Namen Ihrer Installation, damit kein Fremder über Ihren Mailserver Spam versendet. Am Tag öffnen höchstens 20 Arbeitsbereiche (`SIGNUP_PER_DAY`); die Systemprüfung meldet, wenn die Grenze erreicht ist.

## Virenprüfung von Uploads (optional)

Uploads werden nicht geprüft, bis Sie einen ClamAV-Daemon nennen. Einfaches Hosting erlaubt selten einen Daemon auf derselben Maschine; nutzen Sie einen Daemon, den Sie selbst betreiben, auf diesem Host oder auf einem anderen, dem Sie vertrauen.

1. Setzen Sie in `.env` `UPLOAD_CLAMD` auf `tcp://host:3310` oder, für einen Daemon auf derselben Maschine, auf `unix:///path/to/clamd.ctl`. `UPLOAD_CLAMD_TIMEOUT` (Sekunden, Vorgabe 10) ist die Zeitgrenze für den gesamten Austausch mit dem Daemon. `UPLOAD_SCAN_BUDGET` (Sekunden, Vorgabe 120) ist die Zeit, die eine Prüfung des Postfachs für E-Rechnungen oder ein Nachprüflauf einer Firma insgesamt brauchen darf: Der Rest wartet auf den nächsten Lauf (eine begonnene Mail oder Datei wird zuerst beendet).
2. Setzen Sie in der `clamd.conf` des Daemons `AlertExceedsMax yes` und `StreamMaxLength 26M` (mindestens der größte Upload, 25 MB). Ohne das meldet clamd eine Datei über seinen Grenzen als sauber, was die Anwendung nicht sehen kann.
3. Halten Sie den Daemon nur für die Anwendung erreichbar: clamd hat keine eigene Anmeldung. Öffnen Sie seinen Port nicht zum Internet.
4. Öffnen Sie "Systemprüfung" und starten Sie sie. Ist `UPLOAD_CLAMD` gesetzt, schickt sie dem Daemon PING und den EICAR-Teststring und warnt, wenn er nicht antwortet oder ihn nicht findet.

Von da an wird eine Datei, die infiziert ist, und eine, die der Scanner nicht beurteilen oder erreichen kann, vor dem Speichern abgelehnt. Früher gespeicherte Dateien werden nachträglich mit `php artisan projektrack:files:rescan` geprüft. Er nimmt je Firma 200 Dateien in einem Lauf (`--limit=200`) und schreibt für jede Firma, wie viele sauber, infiziert, fehlend oder nicht beurteilt waren und wie viele Dateien insgesamt ungeprüft bleiben (eine Datei, die der Scanner nicht beurteilen konnte, wird nicht erneut genommen und lässt sich weiter herunterladen; die Systemprüfung warnt mit ihrer Zahl); führen Sie ihn erneut aus, solange er Dateien meldet, und später noch einmal, wenn er stoppte, weil der Daemon nicht antwortete. Eine infizierte Datei wird gesperrt, nicht gelöscht: Sie lässt sich nicht mehr herunterladen oder mailen, und das Auditprotokoll hat einen Eintrag. Ohne `UPLOAD_CLAMD` verweigert der Befehl die Arbeit. Er ist nicht geplant. `php artisan projektrack:files:locked` listet die gesperrten Dateien (Kennung, Ort und Art, ohne Namen). Wurde eine Datei irrtümlich gesperrt, aktualisieren Sie die Signaturen oder die Grenzen des Daemons und führen Sie `php artisan projektrack:files:locked --release=<id>` aus: Die Datei wird erneut geprüft und nur entsperrt, wenn sie sauber ist; das Auditprotokoll hält es fest. Anders lässt sie sich nicht entsperren. Behalten Sie `AlertExceedsMax yes` bei und senken Sie nie Grenzen oder schalten diese Warnung ab, nur um eine Datei zu entsperren. Solange `UPLOAD_CLAMD` nicht gesetzt ist, warnt die Systemprüfung, dass Uploads ungeprüft gespeichert werden. Der Docker-Stack hat den Daemon als optionales Profil: `docs/admin/docker.md`.

## Dateien ohne Datensatz

Ein Absturz zwischen dem Schreiben eines Uploads und dem Speichern seines Datensatzes hinterlässt eine Datei, die kein Datensatz kennt. `php artisan projektrack:files:orphans` listet sie auf; mit `--delete` entfernt er sie. Er betrachtet nur Dateien im Upload-Ordner `tenants/`, die älter als einen Tag sind, sodass ein Upload, der noch gespeichert wird, nie für einen Rest gehalten wird. Hat mehr als die Hälfte dieser Dateien keinen Datensatz, ist die Datenbank womöglich alt, leer oder die falsche: Der Befehl löscht dann nichts und sagt das, außer Sie fügen `--force` hinzu. Nach einer Wiederherstellung aus einer Sicherung haben auch Dateien, die nach der Sicherung hochgeladen wurden, keinen Datensatz: Lesen Sie die Liste, bevor Sie löschen. Der Befehl ist nicht geplant.

## Geplante Befehle, neu in 0.16

Cron führt jede Minute `schedule:run` aus, und der Scheduler startet diese beiden einmal am Tag; jeder lässt sich auch von Hand ausführen. Andere geplante Befehle, etwa die nächtliche Sicherung und die Prüfung der Rechnungen, sind dort beschrieben, wo sie hingehören. Eine Firma mit abgeschaltetem Modul wird übersprungen, und eine, die scheitert, hält die anderen nicht auf.

| Befehl | Zeit | Wirkung |
|---|---|---|
| `php artisan projektrack:status-reports:prune` | 04:50 | Leert die Notizen versandter Statusberichte nach 90 Tagen und ersetzt die Adressen, an die sie gingen, nach 365 Tagen. |
| `php artisan projektrack:invoices:clear-mails` | 04:55 | Löscht Texte und Zusatzdateien versandter Rechnungen nach der Zeit, die jede Firma gewählt hat; ohne gewählte Zeit nichts. |
| `php artisan projektrack:service-reports:prune` | 04:55 | Ersetzt die Adressen, an die Leistungsnachweise gingen, nach 365 Tagen. |
| `php artisan projektrack:quotes:reminders` | 04:40 | Fünf Tage bevor ein gesendetes Angebot ohne Entscheidung abläuft, benachrichtigt er die Person, die es erstellt hat, und die, die es gesendet hat, einmal je Version. Ein erneuter Lauf sendet nichts doppelt. |

## Geplante Befehle, neu in 0.24

Auch diese beiden startet der Scheduler; jeder lässt sich auch von Hand ausführen.

| Befehl | Zeit | Wirkung |
|---|---|---|
| `php artisan projektrack:work:prune` | täglich, 04:20 | Entfernt Vorgänge und Kommentare, die vor mehr als 90 Tagen gelöscht wurden, endgültig und mit ihren Dateien. Vorgänge mit gebuchter Zeit behalten Nummer und Titel. Läuft auch, wo das Modul Vorgänge ausgeschaltet ist. |
| `php artisan projektrack:addresses:look` | montags, 05:10 | Prüft, ob eigene Adressen noch auf diesen Server führen, und benachrichtigt die Administratoren, wenn eine zweimal hintereinander woandershin führt. |
| `php artisan projektrack:servicedesk:clocks` (neu in 0.32) | jede Minute | Benachrichtigt, wer eine Anfrage des Service-Desk hat, wenn ihre Zielzeit abläuft oder abgelaufen ist, je einmal. War der Server aus, zählt der Moment, in dem die Zeit abgelaufen ist. |
