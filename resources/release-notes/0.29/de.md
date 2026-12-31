# Versionshinweise 0.29.0 „Kadifa“

Stand: fertig am 28.12.2026, veröffentlicht am 28.12.2026.

In 0.29 geht es um Dokumente, die so aussehen, wie Ihre Kunden sie wollen, und um Zeit, die so zählt, wie sie wirklich war. Benannt nach der Studentenblume vor bosnischen Häusern.

## Neu in 0.29

| Bereich            | Inhalt                                                                                                                                                   |
| ------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Leistungsnachweise | Eigene Word-Vorlagen, für einen Kunden, eine Sprache oder beides. Zeilen und Summen schreibt das Programm, die DOCX-Datei sagt also dasselbe wie das PDF |
| Dokumente          | Aussehen mit Namen: Farbe, Schrift, Logo und Texte für einzelne Kunden oder für einen Entwurf einer Rechnung oder eines Angebots                         |
| Rechnungen         | Eine kopierte oder berichtigte Rechnung behält den Betrag ihrer Zeit auf den Cent und zeigt ihn als Stunden und Minuten                                  |
| Abwesenheiten      | Abwesenheit nach Stunden für Urlaub, persönliche Gründe und Freizeitausgleich, wo Sie es erlauben. Der Resturlaub zeigt Tage und Stunden                 |
| Team               | Abteilungen mit einer Leitung, um Teamkalender, Stunden des Jahres und Benutzerliste für eine davon anzusehen                                            |
| Feiertage          | Sechs weitere Bundesstaaten der USA und Feiertage, die nur manche Orte in Bayern, Sachsen und Thüringen haben                                            |
| Kunden             | Telefonnummern von Kontakten stehen in der Form ihres Landes da, ein Tippen ruft an                                                                      |

## Vor dem Update

- Machen Sie zuerst eine Sicherung. Ausgestellte Dokumente und freigegebene Zeiten bleiben, wie sie sind.
- **Abwesenheit nach Stunden:** Sie ist ausgeschaltet. Schalten Sie sie in den Einstellungen der Abwesenheiten ein. In manchen Ländern wird der gesetzliche Urlaub in Tagen genommen, und das Programm prüft es nicht: Genehmigen Sie Stunden nur aus Tagen darüber hinaus.
- **Resturlaub:** Er bleibt, wie er ist. Ändern Sie die Arbeitszeit einer Person, zeigt das Fenster jetzt den Urlaub vorher und nachher.
- **Word-Vorlagen:** Eine Vorlage mit Makros, Kommentaren oder Bildern und Teilen von anderswo wird abgelehnt, und die Seite sagt, warum. Sehen Sie sich das Muster an, bevor ein Leistungsnachweis zum Kunden geht. Das PDF behält das Aussehen des Programms.
- **Abteilungen:** Sie dienen nur der Ansicht und geben niemandem ein Recht.
- **Feiertage in den USA:** Das Programm zählt die Tage, an denen die Ämter des Bundesstaats geschlossen sind. Ihre Firma kann andere Tage vereinbaren: Tragen Sie diese als freie Tage der Firma ein. In Kalifornien wandert der Feiertag vom 31. März ab 2027 auf den 10. April. Sehen Sie sich Abwesenheiten über den 31. März 2027 an, die vor dem Update beantragt wurden: Sie nehmen einen Tag zu wenig.
- **Überstunden in den USA:** Die Seite der Überstunden nennt die Bundesstaaten, deren eigene Regeln das Programm nicht kennt. Prüfen Sie dort von Hand.
- **Feiertage einzelner Orte in Deutschland:** Wählen Sie die Region neu, wenn Ihre Firma in Augsburg, in einem katholischen Ort Bayerns oder in einem Ort mit Fronleichnam in Sachsen oder Thüringen sitzt.
- **Warteschlange:** Kommen Sie von 0.20 bis 0.28, lassen Sie vor dem Update die Warteschlange leer laufen: Regeln für Abwesenheiten, die dort warten, zählen die Tage auf die alte Art.
- **Verbundene Apps** können über die API keine Verbindung für Regeln mehr anlegen oder entfernen und keinen Interessenten löschen: Auf der Seite bestätigt das eine Person, also ist ein eigenes Token einer Person nötig.
- **CSV für die Buchhaltung:** Negative Beträge wie -119.00 stehen als Zahl da, ohne Apostroph davor. Falls Ihr Import den Apostroph entfernt, ist das nicht mehr nötig.
- **Postfach für Eingangsrechnungen:** Das Lesen braucht je Firma höchstens 256 MB Speicher, und eine nicht lesbare Datei bleibt nicht mehr auf dem Server liegen. `php artisan projektrack:files:orphans` findet Dateien, die früher liegen geblieben sind.
- **Projektleiter, die über Abwesenheiten entscheiden:** Wo Sie für eine Person die Projektleiter wählen, zählen nur Projekte, in die ein Administrator oder Controller sie aufgenommen hat. Hat ein Projektleiter sie hinzugefügt oder war sie schon vor diesem Update im Projekt, entscheiden alle mit dem Recht. Sollen die Projektleiter entscheiden, fügen Sie die Person und den Projektleiter noch einmal zum Projekt hinzu.
- Kommen Sie von 0.16, lesen Sie auch die Hinweise zu 0.17 bis 0.28 weiter unten: Dieses Update enthält sie alle.
