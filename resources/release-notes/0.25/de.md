# Versionshinweise 0.25.0 „Ljubičica“

Stand: fertig am 25.12.2026, veröffentlicht im Release 0.29.0 vom 28.12.2026.

0.25 hilft einer Firma in den ersten Tagen: Rollen, Personen, der erste Kunde und die erste Rechnung. Benannt nach dem Veilchen, einer der ersten Blumen auf bosnischen Wiesen im Frühling.

## Neu in 0.25

| Bereich       | Inhalt                                                                                                                                                                                                                                                                                                       |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Rollen        | **Verwaltung > Rollen und Rechte** sagt in einfachen Worten, was jede Rolle darf und wo ein Recht heikel ist. Sie geben und nehmen Rechte, kopieren eine Rolle unter neuem Namen und sehen das Programm wie eine Rolle oder eine Person, ohne etwas zu ändern. Neu sind Serviceagent und Product Owner       |
| Einrichtung   | Die Grunddaten der Firma stehen auf einer Seite: Land, Währung, Sprache, Zeitzone und USt-Status. Eine zweite enthält Feiertage und übliche Arbeitswoche. Eine leere Firma kann mit Beispieldaten beginnen und sie wieder entfernen                                                                          |
| Personen      | Eine Einladung nennt die Projekte der neuen Person. Aus einer Liste laden Sie bis zu 200 Personen ein; sie wird vor dem Senden geprüft. Die neue Person prüft einmal Name, Sprache und Zeitzone                                                                                                              |
| Kunden        | Während Sie einen Kunden eingeben, sagt ein Satz, welche Steuer eine Rechnung haben wird und warum. Die USt-IdNr. eines Kunden in der EU prüfen Sie mit einem Klick beim öffentlichen Register, wenn die Firma das eingeschaltet hat; die Antwort bleibt als Nachweis. Der Import liest auch Tabellen (XLSX) |
| Rechnungen    | Netto, Rabatt, Steuer und Summe sehen Sie, während Sie die Positionen eines Entwurfs eingeben                                                                                                                                                                                                                |
| USt-Status    | Der USt-Status der Firma zählt ab einem Tag. Eine Leistung davor behält die alte Steuer, auch auf einer später geschriebenen Rechnung                                                                                                                                                                        |
| Suche         | Die Suche findet auch Kontakte, Angebote und Rechnungen, für jede Person nur, was sie sehen darf                                                                                                                                                                                                             |
| Aufgaben      | Eine gelöschte Aufgabe holen Sie mit **Rückgängig** zurück, oder innerhalb von 90 Tagen aus der Liste der gelöschten Aufgaben des Projekts                                                                                                                                                                   |
| Eigene Felder | Beim Speichern der Felder von Projekten gehen Felder, die Sie nicht sehen dürfen, nicht mehr verloren, und der Verlauf nennt sie nicht mehr                                                                                                                                                                  |
| Passwörter    | Ein neues Passwort aus einem oder zwei sehr häufigen Wörtern wird abgelehnt                                                                                                                                                                                                                                  |
| API           | Personen, Rollen, Grunddaten der Firma, Feiertage, übliche Arbeitswoche und Beispieldaten verwalten Sie auch über die API                                                                                                                                                                                    |

## Vor der Aktualisierung

- Erstellen Sie zuerst eine Sicherung. Ausgestellte Dokumente bleiben unverändert.
- Ist Ihre Firma in Bosnien und Herzegowina umsatzsteuerlich registriert? Dann braucht eine Rechnung ohne Steuer an ein Unternehmen in der EU die USt-IdNr. des Kunden. Ohne sie lässt sich die Rechnung nicht ausstellen. Tragen Sie fehlende Nummern rechtzeitig ein; das Formular des Kunden sagt, wenn eine fehlt.
- Die Kundenliste zeigt, bei wem der Steuerstatus nicht zum Land passt. Bis das berichtigt ist, wird diesen Kunden keine Rechnung ausgestellt.
- Hat sich der USt-Status Ihrer Firma geändert, während Leistungen von davor noch abzurechnen waren? Versionen bis 0.24 konnten auf eine solche Rechnung eine falsche Steuer setzen, und die Korrektur einer älteren Rechnung konnte eine Auslage doppelt besteuern. Prüfen Sie diese Rechnungen mit Ihrer Steuerberatung.
- Bis 0.24 verschob die Wahl einer anderen Region der Feiertage auch die Sollstunden vergangener Monate. Jetzt zählt die Änderung ab einem Tag.
- Tokens für die API: Rollen und Personen brauchen den Bereich `core:people`; ein solches Token gilt höchstens 30 Tage. Um die übliche Arbeitswoche und die Feiertage zu setzen, ist `core:admin` nötig.
- Sehr häufige Wörter werden als neue Passwörter abgelehnt. Bestehende Passwörter funktionieren weiter.
- Wenn Sie von 0.16 kommen, lesen Sie auch die Hinweise zu 0.17 bis 0.24 weiter unten: Diese Aktualisierung enthält alle.
