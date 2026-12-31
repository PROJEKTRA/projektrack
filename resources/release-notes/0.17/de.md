# Versionshinweise 0.17.0 „Stećak“

Fertiggestellt am 24.12.2026, veröffentlicht im Release 0.29.0 vom 28.12.2026.

0.17 bringt die Bank ins Programm und verkürzt den Weg zur Rechnung. Der Name kommt von den Stećci, den mittelalterlichen Steindenkmälern Bosniens und der Herzegowina.

## Was neu ist in 0.17

| Bereich          | Inhalt                                                                             |
| ---------------- | ---------------------------------------------------------------------------------- |
| Bank             | Bankkonten und Import von Auszügen aus CAMT.053-, MT940- oder CSV-Dateien          |
| Bank             | Zahlungen werden Rechnungen und Auslagen vorgeschlagen; nichts ohne Zustimmung     |
| Bank             | Überweisungsdatei für Auslagen und Belege zu Bankumsätzen                          |
| Bank             | Mehrere eindeutige Vorschläge auf einmal bestätigen, Zahlungen von Hand aufteilen  |
| Bank             | Zahler lassen sich als Kunde merken; es bleibt ein Vorschlag zum Bestätigen        |
| Kassenbuch       | Buchungen werden nur ergänzt, Monate abgeschlossen, Export als CSV und PDF         |
| Rechnungen       | Ein Knopf Neue Rechnung, auch aus einem angenommenen Angebot; Statusreiter         |
| Rechnungen       | Eigene Nummernformate, QR-Code zur Zahlung, Bankspesen, Firmendaten je Seite       |
| Rechnungen       | Gespeicherte Texte, Katalog für Produkte und Leistungen, Bestand auf Wunsch        |
| Katalog          | CSV-Export und -Import; Katalogpositionen auch in Angeboten                        |
| Gestaltung       | Verlauf des Aussehens mit Wiederherstellen; je eine Kopf- und Fußzeile             |
| Gestaltung       | Rechnungen, Angebote und Leistungsnachweise auf Wunsch mit eigenem Aussehen        |
| Editor           | Rechnungs- und Angebotsentwurf auf eigener Seite, mit der Vorschau daneben         |
| Befehlsfenster   | Business, mit eingerichteter KI: ein Befehl, ein Vorschlag, den Sie bestätigen     |
| Zahlungsziel     | Ziel je Rechnungsentwurf in Tagen oder als Datum; Vorgabe für neue Kunden          |
| Bank             | Eine Zahlung in BAM oder EUR wird bestätigt der Rechnung in der anderen zugeordnet |
| Gestaltung       | Kopf- und Fußzeile mit bis zu vier Zeilen, auf Wunsch eigene für Angebote          |
| Rollen           | Rolle Steuerberatung: liest Rechnungen und Bank und ändert nichts                  |
| Menü             | Suchfeld oben mit Tastenkürzel; eine feine Linie markiert die aktuelle Seite       |
| Angebote         | Auftragsbestätigung und Lieferschein; Zusage und Rechnungsentwurf in einem Schritt |
| Angebote         | PDF von Angebot und Auftragsbestätigung folgt der Gestaltung der Rechnung          |
| Sätze und Rollen | Sätze je Vertrag, Rollensätze je Kunde, Rollen an Arbeitspaketen                   |
| Sätze und Rollen | Seite Arbeitsrollen: wer welche Rolle wo hat; umbenennen, stilllegen, löschen      |
| Dokumente        | Vorschau in einem Fenster; Live-Vorschau, während Sie einen Entwurf bearbeiten     |
| Dashboard        | Schnellaktionen und Ergebnis des Zeitraums je Monat                                |
| Einrichtung      | Geführte Einrichtung und eine kurze Tour durch das Programm                        |
| Sicherheit       | Eine Bestätigung gilt für eine Zeit; heikle Schritte fragen jedes Mal              |
| Marke            | Ein eigenes Symbol für den Browser-Tab, getrennt vom Logo                          |
| Projekte         | Zustand und Stundenbudget sieht nur, wer das Budget sehen darf                     |
| Teilen           | Bei aktiver Freigaberegel nennt ein kopierter Link die Person, für die er ist      |

- Wiederkehrende Rechnungen lassen sich aus einem Retainer- oder Wartungsvertrag einrichten.
- Die Währung eines Rechnungsentwurfs steht bei den Beträgen, mit Hinweis, wenn der Kunde inzwischen eine andere hat.
- Führen Sie für einen Artikel Bestand, senkt ein Lieferschein ihn. Nehmen Sie den Schein zurück, steigt er wieder.

## Vor dem Update

- Erstellen Sie zuerst eine Sicherung. Ausgestellte Dokumente bleiben, wie sie sind.
- Der Einrichtungsassistent öffnet sich nur für neu angelegte Firmen von selbst; bestehende werden nicht umgeleitet.
- Die neue Rolle Steuerberatung hat niemand, bis Sie sie vergeben.
- Schalten Sie das Modul Bank unter Administration > Module ein. Seine Rechte erhalten Administratoren und Controlling; eigene Rollen erhalten keine.
- Aussteller in Bosnien und Herzegowina: Eine Rechnung lässt sich nur mit der Nummer des Fiskalbelegs ausstellen.
- Ausstellen und Stornieren einer Rechnung sowie Änderungen an Personen, Rollen, Geheimnissen oder Bankdaten verlangen jedes Mal eine Bestätigung. Für andere geschützte Bereiche gilt eine Bestätigung so lange, wie Sie einstellen (5 bis 60 Minuten, Vorgabe 15).
- Alle sehen die kurze Tour einmal, auch wer das Programm schon nutzt.
- Zustand und Stundenbudget sind für Personen ohne Recht auf das Budget verborgen, auch über die API.
- Neue Leistungsnachweise und PDFs von Statusberichten zeigen keine Stundenbudgets mehr.
- Solange eine Freigaberegel gilt, fragt das Kopieren eines Links nach einer Adresse.
- Auf einem Arbeitspaket mit Rollen buchen nur Personen, die eine davon haben oder dort genannt sind.
- Prüfen Sie den Satz zu den Bankspesen mit Ihrer Buchhaltung, bevor Sie ihn verwenden.
