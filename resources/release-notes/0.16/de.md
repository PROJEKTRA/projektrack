# Versionshinweise 0.16.0 „Ris“

Stand 16.12.2026, noch nicht freigegeben.

0.16 macht Rechnungen leichter schreibbar und die Bildschirme ruhiger. Der Name erinnert an den Luchs, die scheue Katze der bosnischen Wälder.

## Was neu ist in 0.16

| Bereich             | Inhalt                                                                                                                                                                                                                                       |
| ------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Rechnungsentwurf    | Ein Editor für Zeitraum, Positionen, Texte, Rabatt, Referenzen und eigene Felder, in einem Schritt gespeichert oder gar nicht                                                                                                                |
| Rechnungsentwurf    | Die Summe steht oben; Rechnung ausstellen, Bearbeiten und Kosten hinzufügen sind sichtbar, der Rest unter Mehr                                                                                                                               |
| Rechnungen am Handy | Menge und Preis einer Position stehen unter der Beschreibung                                                                                                                                                                                 |
| Listen              | Rechnungen und Angebote: zuerst Suche, Status und Kunde; Reihenfolge und Daten unter Weitere Filter                                                                                                                                          |
| Aussehen            | Symbole in der Strichstärke der Marke, kurzes Druckfeedback und ein heller Rand am Hauptknopf                                                                                                                                                |
| Aufgabenboard       | Bei Zeilen nach Person, Priorität oder übergeordnetem Vorgang übernimmt eine in eine andere Zeile gezogene Karte deren Person, Priorität oder Vorgang                                                                                        |
| Rechnungsentwurf    | Vorschau als PDF mit der Marke „Entwurf“, ohne Nummer und ohne etwas zu speichern                                                                                                                                                            |
| Projekte            | Verlauf eines Projekts: wer wann was geändert hat, aus dem Änderungsprotokoll                                                                                                                                                                |
| Projekte            | Arbeitspakete aus einer Tabelle einfügen, mit Vorschau und Rückgängig für 24 Stunden                                                                                                                                                         |
| Verwaltung          | Regel für externes Teilen: Angebote, Freigabeanfragen, Rechnungen, Mahnungen und Automatisierungsmails gehen nur an erlaubte Domänen                                                                                                         |
| Aussehen            | Neue Felder, Karten, Tabellen und Übersicht; in Dialogen bleiben Titel und Schaltflächen stehen                                                                                                                                              |
| Übersicht           | Meine Aufgaben mit den nächsten sieben Tagen und die eigenen letzten Benachrichtigungen                                                                                                                                                      |
| Aufgaben            | Ein Klick auf eine Aufgabe in der Liste oder im Board öffnet sie seitlich, mit Status und Kommentaren                                                                                                                                        |
| Projekte            | Portfolio: eine Tabelle aller Projekte mit Gruppen, Sortierung und Filtern                                                                                                                                                                   |
| Projekte            | Eigene Felder für Projekte, auf Wunsch nur für Personen mit Budgetsicht                                                                                                                                                                      |
| Automatisierung     | Eine Regel kann eine kurze Nachricht an das Chatwerkzeug der Firma senden (aus, bis eine Adresse eingetragen ist)                                                                                                                            |
| Rechnungen, BiH     | Ausstellungsort und Nummer des Fiskalbelegs auf der Rechnung; Betrag in KM bei Rechnungen in EUR; Hinweise auch auf Bosnisch                                                                                                                 |
| Rechnungen, BiH     | Aussteller ohne MwSt.-Registrierung: Hinweise für Firmen im Ausland; bei Firmen in der EU auch die Steuerschuldnerschaft                                                                                                                     |
| Aufgaben            | Bearbeiter, Priorität und Termin lassen sich direkt im seitlichen Bereich ändern                                                                                                                                                             |
| Aufgaben am Tablet  | Board und Kalender lassen sich mit dem Finger bedienen, hoch und quer; Tabellen brauchen weniger Platz                                                                                                                                       |
| Angebote            | Fünf Tage vor Ablauf eines offenen Angebots werden Ersteller und Absender benachrichtigt                                                                                                                                                     |
| Benachrichtigungen  | Daten stehen so da, wie der Leser sie schreibt                                                                                                                                                                                               |
| Abwesenheiten       | Wer genehmigt, sieht, an wie vielen Tagen schon Arbeitszeit erfasst ist                                                                                                                                                                      |
| Aufgaben            | Bei der Auswahl sieht man, wer heute abwesend ist und bis wann                                                                                                                                                                               |
| Aufgabenliste       | Filter nach Priorität, Fälligkeit und Melder, Gruppentitel, Drucken, Zeitraum, Feldauswahl, Tasten am Board, Daten verschieben, Link mit Filtern kopieren, Schnelleingabe, Sortieren nach Spalte, Beginn und Arbeitspaket für viele Aufgaben; Filter nach Erstellungs- und Änderungstag, Gruppen nach Projekt auch am Board, Tasten im Backlog |
| Zeitfreigabe        | Ein von Hand eingetragener Stundensatz ist gekennzeichnet                                                                                                                                                                                    |
| Board               | Aufgabe per Titel anlegen, Zeilen einklappen                                                                                                                                                                                                 |

- Die Nummer des Fiskalbelegs lässt sich auch unter **Bearbeiten** im Entwurf eintragen (wer Rechnungen ausstellen darf).
- Aussteller aus BiH ohne Registrierung: Ab 90.000 KM ausgestellter Rechnungen im Jahr weist der Entwurf auf die Grenze von 100.000 KM hin, ebenso wenn erst dieser Entwurf sie erreicht.
- Formularfelder haben unten eine sichtbare Linie.

## Vor dem Update

- Das Update ändert keine Daten Ihrer Rechnungen. Ausgestellte Rechnungen bleiben, wie sie sind.
- Das Update fügt den Arbeitspaketen eine leere Spalte hinzu (woher sie eingefügt wurden); es werden keine Daten geändert.
- Eine in eine andere Zeile gezogene Karte wird nur geändert, wenn Sie in diesem Projekt zuweisen oder bearbeiten dürfen; sonst leuchtet das Feld nicht auf.
- Ein Board für Tickets des Service Desks gibt es noch nicht, da es das Modul noch nicht gibt.
- Aussteller aus Bosnien und Herzegowina: Die zehn Jahre Aufbewahrung zählen ab dem Ende des Geschäftsjahres; bereits abgelegte Dokumente behalten ihr Datum.
- Aussteller aus BiH ohne Registrierung: Eine E-Rechnung an eine Firma in der EU verlangt deren USt-IdNr.
- Das Update legt außerdem neue Tabellen für eigene Projektfelder und die Chat-Adresse an.
- Das Update fügt den Angebotsversionen außerdem eine leere Spalte hinzu (Tag der Erinnerung); Daten werden nicht geändert.
