# Versionshinweise 0.14.0 „Povelja Kulina bana“

Stand: 14.12.2026, veröffentlicht am 15.12.2026.

Mit 0.14 gestalten Sie Ihre Rechnungen selbst und hinterlegen das Logo jedes Kunden, und der Weg vom Angebot zur Rechnung ist vollständig. Der Name erinnert an die Urkunde von 1189 über den freien Handel in Bosnien.

## Neu in 0.14

| Bereich                      | Inhalt                                                                                                                                                                                                                                                                                           |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Rechnungsdesign              | Rechnungen > Design: Farbe, Schrift, Schriftgröße, Position und Größe des Logos, Seite der Anschrift, Reihenfolge der Spalten, ein Text über und unter den Positionen, mit Vorschau. Ändern darf ein Administrator nach erneuter Passworteingabe. Eine ausgestellte Rechnung behält ihr Aussehen |
| Eigene Felder auf Rechnungen | Bis zu 10 eigene Felder (Text, Zahl, Datum, Auswahl), ausgefüllt im Entwurf. Gedruckte Felder stehen im PDF, in der Word-Datei und in der E-Rechnung                                                                                                                                             |
| Kundenlogo                   | Logo auf der Seite eines Kunden hochladen, ersetzen und entfernen                                                                                                                                                                                                                                |
| Angebot an neue Empfänger    | Ein Angebot an jemanden, der noch kein Kunde ist: **Neuer Empfänger** im Dialog des neuen Angebots. Mit der Annahme wird daraus ein Kunde. Daten ohne Auftrag werden nach der eingestellten Frist (12 Monate) gelöscht, mit Hinweis 30 Tage vorher                                               |
| Rechnung aus Angebot         | **Rechnung erstellen** beim angenommenen Angebot: ein Entwurf mit denselben Positionen und Rabatten, für den gewählten Leistungszeitraum                                                                                                                                                         |
| Rabatte und Texte            | Rabatt je Position und auf die ganze Rechnung; Einleitung, Schlusstext und interne Notiz je Rechnung                                                                                                                                                                                             |
| Versand per E-Mail           | Angebote und Rechnungen an eingegebene Adressen, mit Kopien, eigenem Betreff und Text; zur Rechnung eine zusätzliche Datei                                                                                                                                                                       |
| Listen                       | Suche, Filter, Sortierung und Export als CSV oder Excel für Angebote und Rechnungen, auch über die REST API. **Duplizieren** erzeugt ein neues Angebot aus einem vorhandenen                                                                                                                     |
| REST API                     | `/api/v1/invoices/design` und `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                                                |

## Vor dem Update zu beachten

- Das Update ändert die Datenbank und kommt deshalb als signierte Version.
- Stornorechnungen und Gutschriften übernehmen die Texte über und unter den Positionen nicht.
- Die E-Rechnung mit diesen Texten und Feldern wurde gegen das XML-Schema geprüft, nicht mit dem offiziellen XRechnung-Prüfwerkzeug.
- Beim neuen Angebot ist kein Kunde mehr vorausgewählt.
- Die Rollen Administrator, Controller und Projektleitung mit Sicht auf Kunden erhalten das Recht, neue Empfänger anzulegen (`crm.prospects.create`).
