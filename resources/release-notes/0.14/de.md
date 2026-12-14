# Versionshinweise 0.14.0

Stand: 14.12.2026, noch nicht freigegeben.

Mit 0.14 gestalten Sie Ihre Rechnungen selbst und hinterlegen das Logo jedes Kunden.

## Neu in 0.14

| Bereich                      | Inhalt                                                                                                                                                                                                                                                                                           |
| ---------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Rechnungsdesign              | Rechnungen > Design: Farbe, Schrift, Schriftgröße, Position und Größe des Logos, Seite der Anschrift, Reihenfolge der Spalten, ein Text über und unter den Positionen, mit Vorschau. Ändern darf ein Administrator nach erneuter Passworteingabe. Eine ausgestellte Rechnung behält ihr Aussehen |
| Eigene Felder auf Rechnungen | Bis zu 10 eigene Felder (Text, Zahl, Datum, Auswahl), ausgefüllt im Entwurf. Gedruckte Felder stehen im PDF, in der Word-Datei und in der E-Rechnung                                                                                                                                             |
| Kundenlogo                   | Logo auf der Seite eines Kunden hochladen, ersetzen und entfernen                                                                                                                                                                                                                                |
| REST API                     | `/api/v1/invoices/design` und `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                                                |

## Vor dem Update zu beachten

- Das Update ändert die Datenbank und kommt deshalb als signierte Version.
- Stornorechnungen und Gutschriften übernehmen die Texte über und unter den Positionen nicht.
- Die E-Rechnung mit diesen Texten und Feldern wurde gegen das XML-Schema geprüft, nicht mit dem offiziellen XRechnung-Prüfwerkzeug.
