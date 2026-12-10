# Versionshinweise 0.12.0

Stand: 10.12.2026, vom Product Owner freigegeben. Der Wortlaut der Hinweise für BiH kann sich nach den Antworten der Buchhaltung in einem Korrekturrelease ändern.

0.12 ermöglicht den ersten echten Einsatz: der erste Mitarbeiter, der erste Kunde und die erste Rechnung von PROJEKTRA in Projektrack.

## Neu in 0.12.2

- Rechnungen: eine ausgestellte Rechnung in einem Schritt **korrigieren** (Storno und neuer Entwurf mit ihren Positionen) und jede Rechnung als Vorlage **kopieren**.
- Rechnungen: **Währung** eines Entwurfs (BAM, EUR, USD) mit automatischer Umrechnung der Preise zum Tageskurs; der Kurs steht auf der Rechnung.
- Währung (BAM, EUR, USD), Land und Region werden aus einer Liste gewählt: bei Kunden, Projekten und Sätzen. Regionen für Bosnien und Herzegowina, Kroatien, Serbien, Deutschland, Österreich und die Schweiz. Palästina und Kosovo sind als Staaten aufgeführt.
- Einstellungen > Sicherheit: **Neues Telefon**. Stellen Sie die Zwei-Faktor-Anmeldung mit einem Code der alten App oder einem Wiederherstellungscode auf ein neues Telefon um, ohne anderen Administrator.

## Neu in 0.12.1 (10.12.2026)

- Admin > Benutzer: **Passwort setzen**. Ein Administrator setzt ein vorläufiges Passwort für eine Person, deren Einladung nicht ankam. Das Konto ist sofort aktiv, die Person wird per Mail informiert und wählt bei der ersten Anmeldung ein eigenes Passwort.
- Admin > Benutzer: **Zwei-Faktor zurücksetzen** für eine Person, die ihr Telefon verloren oder gewechselt hat.
- Über: **Neu** zeigt die Hinweise aller Versionen, die neueste zuerst.

## Neu in 0.12

| Bereich            | Inhalt                                                                                                                                                                                                           |
| ------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Rechnungen         | Projektnummer und Projektname auf PDF, Word-Kopie und E-Rechnung (BT-11), auch auf Stornos und Gutschriften                                                                                                      |
| Rechnungsdesigns   | Einstellungen > Rechnungsstellung > Rechnungsdesign: Classic, Modern oder Business, mit Firmenlogo und Markenfarbe. Jede ausgestellte Rechnung behält ihr Design                                                 |
| Rechnungsmuster    | Vor der ersten Rechnung ein Muster des gewählten Designs mit den eigenen Verkäuferdaten und einem erfundenen Kunden; nichts wird nummeriert oder gespeichert                                                     |
| Reverse Charge     | Rechnungen aus Bosnien und Herzegowina an Unternehmen in der EU tragen den Reverse-Charge-Hinweis neben dem Exporthinweis. Kunden in Deutschland behalten ihre deutsche Zeile                                    |
| Einladungen        | Neue Benutzer erhalten eine eigene Einladung: wer einlädt, die Rollen, ein Link mit 7 Tagen Gültigkeit. Admin > Benutzer kann sie erneut senden                                                                  |
| Benutzer           | Name, E-Mail und Rollen einer Person bearbeiten. Link für ein neues Passwort senden; niemand sieht das Passwort. Eine Person ohne gebuchte Daten löschen. Eine abgelaufene Einladung kann erneut gesendet werden |
| Benutzer           | Stundensatz und Jobrolle direkt aus Admin > Benutzer. Die letzte Anmeldung jeder Person, mit Link zu ihren Anmeldungen im Audit-Log                                                                              |
| Module             | Admin > Module schaltet Module für die Organisation ein und aus, mit ihren Voraussetzungen. Auch über die API                                                                                                    |
| Dashboard          | Diagramme der Stunden pro Woche (abrechenbar und nicht abrechenbar, eigene oder des Teams) und des netto Fakturierten pro Monat, jeweils mit Tabellenansicht                                                     |
| Leistungsnachweise | "Diagramm" zeigt die abgerechnete Zeit eines Nachweises pro Person und Arbeitspaket. Auch über die API                                                                                                           |
| Systemprüfung      | Warnt, wenn Mails den Server nicht verlassen oder die Warteschlange steht, und sendet eine Testmail                                                                                                              |
| Erste Schritte     | Fragt die Verkäuferdaten vor der ersten Rechnung ab. Leistungsnachweise entstehen standardmäßig mit Beträgen                                                                                                     |
| Projekte           | Eine deaktivierte Person wird nicht mehr als Projektmitglied angeboten oder hinzugefügt                                                                                                                          |

## Korrekturen

- Offene Einladungen und Passwortlinks enden mit einem neuen Passwort, einer neuen Adresse oder einer Deaktivierung; höchstens eine Einladung pro Minute und Person.
- Ein spät antwortendes Textpaket verdeckt die Texte der Module auf der ersten Seite nach der Anmeldung nicht mehr.
- Das Dashboard bleibt auch mit vielen Zeiteinträgen schnell.
- Aktualisierte Datumsbibliothek (nesbot/carbon 3.15.2) wegen zweier veröffentlichter Sicherheitshinweise.

## Hinweise zum Update

- Das Update ändert die Datenbank (Einladungen, Vertrag der Zeiteinträge). Als signiertes Release installieren: `./projektrack update`.
- Ein vor dem Update angesehener Rechnungsentwurf wird einmal als geändert abgelehnt; Vorschau erneut öffnen und ausstellen.

## Bekannte Grenzen

- Der Wortlaut der Hinweise für BiH und die E-Rechnungskategorie für Exporte in die EU warten auf die Buchhaltung.
- Anzahlungs- und Schlussrechnungen sind nicht gebaut.
- Benutzer einladen ist noch nicht in der API (die API kann einen Benutzer entsperren).

## Geplant

| Geplant                                                                             | Ziel                           |
| ----------------------------------------------------------------------------------- | ------------------------------ |
| Lizenzpreise pro Modul und Pakete                                                   | 0.13                           |
| Buchhaltungspaket (zuerst Lohnabrechnung) und Lagerverwaltung, als optionale Module | nach 1.0                       |
| Anzahlungs- und Schlussrechnungen                                                   | offen, braucht die Buchhaltung |

## Installation und Update

`docs/admin/server.md`, `docs/admin/docker.md` oder `docs/admin/plain-hosting.md`. Ein Release zuerst prüfen: `docs/admin/releases.md`.
