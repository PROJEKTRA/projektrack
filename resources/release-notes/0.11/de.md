# Versionshinweise 0.11.3

Stand: 09.12.2026, freigegeben, noch nicht veröffentlicht.

0.11.3 ist das erste Release nach 0.9. Es bringt alles, was seitdem gebaut wurde: die Reparaturen aus 0.9.3, Release 0.10 und Release 0.11. 0.9.3 und 0.10 wurden nicht einzeln veröffentlicht. 0.11.0, 0.11.1 und 0.11.2 wurden gebaut, aber nie veröffentlicht; 0.11.3 ist 0.11.0 mit sieben Reparaturen.

## Neu in 0.11

| Bereich           | Inhalt                                                                                                                                                                                                                          |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Verträge          | Zeit zählt bei dem Vertrag, den ihr Arbeitspaket bei der Buchung hatte. Ein Paket, das den Vertrag wechselt, nimmt seine Historie nicht mehr mit. Sätze, Rundung, Budgetwarnungen und Leistungsnachweise folgen derselben Regel |
| Arbeitspakete     | Ein Paket mit Unterpaketen zeigt seine eigenen Zahlen und die Zahlen einschließlich aller Pakete darunter                                                                                                                       |
| Prüfprotokoll     | Neue Seite: ansehen, nach Zeitraum, Person und Aktion filtern, als CSV oder XLSX exportieren, die Kette mit "Jetzt prüfen" prüfen. Auch über die API                                                                            |
| Benutzer          | Die Seite Benutzer zeigt eine Anmeldesperre mit den verbleibenden Minuten. Ein Administrator kann sie aufheben; das Prüfprotokoll hält fest, wer es war                                                                         |
| Sitzungen         | Einstellungen > Sicherheit listet Ihre Sitzungen mit Browser, System und letzter Aktivität. Melden Sie sie einzeln ab                                                                                                           |
| API-Token         | Token, die vor mehr als 30 Tagen abgelaufen sind, werden täglich gelöscht                                                                                                                                                       |
| Marke             | Die Authenticator-App führt den Code unter der Marke Ihrer Firma. Mails zum Zurücksetzen des Passworts und zur Bestätigung der E-Mail-Adresse tragen Ihre Marke                                                                 |
| Rechts nach links | In den Einstellungen liegt der Abstand zwischen Menü und Inhalt auf der richtigen Seite                                                                                                                                         |
| Releases          | Releases sind signiert. Release-Schlüssel und Lizenzschlüssel sind enthalten, Updates lassen sich also prüfen und Lizenzen installieren                                                                                         |
| Betrieb           | Serveranleitung auf `bs`, `en`, `de`: einen gemieteten Server für den Betrieb vorbereiten, mit Live- und Testinstanz, Mail über Port 587 und Updates                                                                            |

## Neu in 0.10

| Bereich            | Inhalt                                                                                                                                                                                                                            |
| ------------------ | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Erste Schritte     | Schritte der Liste "Erste Schritte" lassen sich überspringen                                                                                                                                                                      |
| Arbeitspakete      | Verantwortliche Person und Zuständige. Geplante Kosten mit Plan gegen genehmigte Zeit, Wert und Kosten                                                                                                                            |
| Summen je Vertrag  | Auf der Projektseite und über die API: genehmigte Zeit gegen das Stundenbudget, abrechenbare Zeit, Verkaufswert, Kosten, abgerechnet und noch nicht abgerechnet. Beträge nur für Personen, die Sätze oder Rechnungen sehen dürfen |
| Zeit               | Tagesansicht mit Timer                                                                                                                                                                                                            |
| Sätze              | Seiten für den Satz eines einzelnen Eintrags und für das Ende einer Rolle. Der Deckungsbeitrag je Eintrag zeigt, woher jeder Satz kommt                                                                                           |
| Leistungsnachweise | Vorauswahl je Arbeitspaket, Vertrag und Person eines Projekts. Zeiträume Woche und Quartal. Vertrag und Stundenbudget im Kopf. Arabische Texte. Erstellung über die API                                                           |
| Währung            | Die Währung eines Projekts ist gesperrt, sobald es genehmigte Zeit, geplante Kosten, einen Budgetbetrag oder eine Rechnung hat                                                                                                    |
| Betrieb            | Docker-Edge-Modus: mehrere Anwendungen auf einem Server hinter einem gemeinsamen Proxy                                                                                                                                            |

## Neu aus 0.9.3

| Bereich              | Inhalt                                                                                                                                                                                                                                                                                                                          |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Benutzer             | Benutzer deaktivieren. Ihre Sitzungen, API-Token und geteilten Links enden sofort                                                                                                                                                                                                                                               |
| Zeit                 | Das Ende eines vergessenen Timers korrigieren. Rundung und Abrechenbarkeit werden bei der Genehmigung festgeschrieben. Ein Monat im Abschluss sperrt Genehmigungen                                                                                                                                                              |
| Sätze                | Rollensätze innerhalb eines Vertrags- oder Projektsatzes, Satz je Eintrag, Ende einer Rolle, Deckungsbeitrag je Eintrag                                                                                                                                                                                                         |
| Rechnungen           | Eigenes Nummernpräfix und eigene Startnummer. Nächtliche Prüfung auf Lücken und geänderte Dokumente. Word-Kopie einer ausgestellten Rechnung, als Kopie gekennzeichnet. Warnungen, wenn das Steuerland von der Rechnungsadresse abweicht oder Zeit auf der Rechnung korrigiert wurde. Die Sprache des Entwurfs folgt dem Kunden |
| Rechnungskorrekturen | E-Rechnung mit Typ 381, eine falsche Korrektur mit eigenem Grund zurücknehmen, Status "Vollständig gutgeschrieben"                                                                                                                                                                                                              |
| Sicherung            | Sicherungen auf einfachem Hosting sind signiert. Die Systemprüfung warnt bei einer ausgefallenen oder unsignierten Sicherung und bei Tabellen ohne Transaktionen                                                                                                                                                                |
| Updates              | Kein Update läuft ohne Sicherung. Eine Datenbank eines neueren Release wird abgelehnt                                                                                                                                                                                                                                           |

## Reparaturen

- **Erster Administrator.** Ein neuer Administrator konnte die Zwei-Faktor-Anmeldung nicht einrichten, die Installation war also nicht nutzbar. Behoben.
- **Beträge in einigen Währungen.** Bei einigen Währungen zeigte der Browser Beträge hundertfach zu groß und speicherte eingegebene Beträge falsch. Behoben: Der Browser nutzt die Nachkommastellen, die der Server speichert.
- **Werte passen zur Rechnung.** Verkaufswerte werden einmal je Arbeitspaket und Satz gerundet, wie die Rechnungsposition.
- **Freigegebene Leistungsnachweise.** Ein Nachweis wird als veraltet markiert, wenn eine Korrektur Zeit ändert, die er enthält, auch nachdem sein Arbeitspaket verschoben wurde. Nachweise einer Person, die das Projekt verlassen hat, lassen sich weiter freigeben und neu versionieren.
- **Vertragsanteile gehen auf.** Wird die Zeit eines Pakets oder einer Rechnungsposition auf mehrere Verträge verteilt, ergeben die Anteile immer das Ganze.
- **Systemprüfung.** Keine falsche Warnung mehr über eine unverschlüsselte Datenbankverbindung im Docker-Stack.
- **Schnelle Buchungen mit SQLite.** Auf einfachem Hosting mit SQLite konnten zwei direkt nacheinander gespeicherte Einträge im Stundenzettel mit einem Serverfehler enden. Der zweite wartet jetzt auf den ersten.
- **Saubere Protokolle.** Die Container des Docker-Stacks schreiben beim Start keine Warnungen zu Dateirechten mehr ins Protokoll.
- **Mail.** Mit `MAIL_REQUIRE_TLS=true` lehnt Mail über Port 587 einen Server ohne Verschlüsselung ab, Passwörter und Einrichtungslinks gehen also nie lesbar hinaus.

## Sicherheit

- Eine Anmeldesperre lässt sich nur bei Benutzern aufheben, die nicht mehr Rechte haben als Sie, und nie beim eigenen Konto. Wiederholte Sperren werden auch nach dem Aufheben länger.
- "Jetzt prüfen" meldet keine unterbrochene Kette mehr, während neue Einträge geschrieben werden.
- Prüfung und Export des Prüfprotokolls sind begrenzt: eine Prüfung je Firma zur gleichen Zeit, höchstens eine pro Minute, und Exportgrenzen je Person.
- Der Export des Prüfprotokolls im Web startet nur von der Seite selbst. Jede manuelle Prüfung steht im Prüfprotokoll.
- Sitzungen in der Liste werden mit einem Schlüssel benannt, der nur diesem Zweck dient.
- Keine Antwort nennt vor der Anmeldung die Software des Proxys.
- Über die API brauchen Verkaufswerte und Kosten den Scope `rates:read`, abgerechnete Zahlen `invoices:read`, das Setzen geplanter Kosten `rates:write`.
- Ein Link zum Zurücksetzen des Passworts gilt 60 Minuten und nur einmal. Ein abgelaufener oder benutzter Link sagt das sofort und bietet einen neuen an, statt ein Formular zu zeigen, das dann scheitert. Das Abtasten der Seiten nach Konten wird gebremst und begrenzt.

## Vor dem Update

- **Sicherung.** Das Update legt eine verschlüsselte Sicherung an, bevor es die Datenbank ändert: `./projektrack update` unter Docker, `php artisan projektrack:install` auf einfachem Hosting. Kopieren Sie die Sicherung zusätzlich vom Server.
- **Vertrag bestehender Zeit.** Jeder Zeiteintrag merkt sich jetzt seinen Vertrag. Das Update füllt ihn für alle bestehenden Einträge, auch genehmigte, mit dem Vertrag, den ihr Arbeitspaket am Tag des Updates hat. Sonst ändert sich an den Einträgen nichts. Freigegebene Leistungsnachweise bleiben genau, wie sie sind. Summen je Vertrag und neue Versionen eines Nachweises zählen alte Zeit ab dann bei diesem Vertrag. Hat ein Paket vor dem Update den Vertrag gewechselt, können sie von einem früher freigegebenen Nachweis abweichen.
- **Zeit ohne Vertrag** bleibt ohne Vertrag, auch wenn ihr Arbeitspaket später einen bekommt. Budgets und Warnungen springen nicht.
- **Authenticator-Apps.** Bereits eingerichtete Codes behalten ihre alte Bezeichnung in der App. Benennen Sie den Eintrag in der App um, oder richten Sie die Zwei-Faktor-Anmeldung neu ein.
- **API-Token.** Ein Token nur mit `projects:read` erhält keine Verkaufswerte, Kosten oder abgerechneten Zahlen mehr. Legen Sie bei Bedarf ein Token mit `rates:read` oder `invoices:read` an.
- **Docker.** Das Update ändert die Dateien in `deploy/docker/` nicht. Übernehmen Sie sie aus dem geprüften Release-ZIP: Proxy-Header, Datenbankeinstellung und `MAIL_REQUIRE_TLS=true` sind neu.
- **Einfaches Hosting.** Ergänzen Sie `MAIL_REQUIRE_TLS=true` in der `.env`.

## Bekannte Einschränkungen

### Vor echten Rechnungen

- **Rechtliche Hinweise muss ein Steuerberater prüfen.** Rechnungen mit Hinweis bleiben gesperrt, bis Sie in den Einstellungen die Prüfung bestätigen. Das gilt auch für den Wortlaut der Word-Kopie und der Rücknahme einer Korrektur.
- Die offenen Fragen an den Steuerberater aus 0.9 sind weiter offen.
- Die Fiskalisierung in der Föderation BiH ist nicht geklärt. Eine externe Fiskalreferenz lässt sich erfassen.
- **E-Rechnungen werden im Betrieb nicht geprüft.** Die Testbeispiele bestehen KoSIT und veraPDF in jedem Build. Prüfen Sie Ihre eigenen mit den offiziellen Validatoren, bevor Sie sie senden.
- Eine Korrektur nach einer Rechnung wird noch nicht aus der Zeit gutgeschrieben. Die Projektseite zeigt "Zu viel abgerechnet, gutzuschreiben"; legen Sie die Rechnungskorrektur selbst an.

### Noch nicht getestet

- Gleichzeitige Änderungen derselben Daten durch zwei Personen wurden nur mit einer Datenbankverbindung getestet.
- Installation bei einem echten Hoster, Wiederherstellung beim Kunden und der Edge-Proxy mit einem öffentlichen Zertifikat.
- Die arabischen Texte der Leistungsnachweise warten auf die Prüfung durch Muttersprachler.
- Ein Usability-Test fand noch nicht statt.

### Funktionen

- Einfaches Hosting: kein Web-Installer und keine automatische Aktualisierung.
- Wer Sätze von Einträgen überschreiben darf, kann das auch bei eigenen Einträgen. Die Genehmigungsliste zeigt das noch nicht.
- Die Sitzungsliste funktioniert mit Sitzungen in der Datenbank, der Voreinstellung. Andere Treiber behalten "Andere Sitzungen abmelden".
- Der XLSX-Export des Prüfprotokolls enthält höchstens 10.000 Einträge. Für mehr nutzen Sie CSV.
- Abschlags- und Schlussrechnungen sind nicht gebaut.
- Wechselkurse dürfen höchstens 31 Tage alt sein. Diese Grenze ist nicht bestätigt.
- Leistungsnachweise haben nur eingebaute Vorlagen.

## Weiter geplant

Die Ziele stehen noch nicht fest.

| Geplant                                                                             | Ziel                             |
| ----------------------------------------------------------------------------------- | -------------------------------- |
| Aktualisierung per Klick im Browser, Web-Installer                                  | offen                            |
| Hochladen von Berichtsvorlagen                                                      | offen                            |
| Abschlags- und Schlussrechnungen                                                    | offen, braucht den Steuerberater |
| Rechnungskorrekturen aus korrigierter Zeit                                          | offen, braucht den Steuerberater |
| Rollenkontingente, Vorschau des Steuerfalls, Beispieldaten aus der Oberfläche       | offen                            |
| Kopie der Docker-Sicherungen außerhalb des Servers, als Option bei der Installation | offen                            |

Nicht in 0.11: Service Desk, Automatisierung, Gantt, Roadmaps, Wiki, optionale KI-Funktionen, Selbstregistrierung, eingehende E-Rechnungen.

## Installation und Update

`docs/admin/de/plain-hosting.md`, `docs/admin/de/docker.md` oder `docs/admin/de/server.md`. Prüfen Sie ein Release zuerst: `docs/admin/releases.md` (Englisch). Erste Schritte: `docs/user/de/`.
