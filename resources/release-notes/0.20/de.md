# Versionshinweise 0.20.0 „Zumbul“

Stand: fertig am 25.12.2026, veröffentlicht im Release 0.29.0 vom 28.12.2026.

Mit 0.20 achtet die Software auf die Arbeitsweise: Regeln sehen auf Beträge und Stunden, und ein Schritt im Workflow sagt, wer ihn machen darf, was er braucht und wer davon erfährt. Benannt ist die Version nach der Hyazinthe, einer der ersten Blumen im bosnischen Garten.

## Neu in 0.20

| Bereich         | Inhalt                                                                                                                                                                     |
| --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Workflows       | Ein Schritt kann nur für die meldende Person, für Personen mit einer Rolle oder für jemand anderen als beim Schritt davor sein                                             |
| Workflows       | Ein Schritt kann eine Beschreibung, ein Startdatum, einen Sprint, ein Label, gebuchte Zeit oder ein eigenes Feld verlangen                                                 |
| Workflows       | Ein Schritt kann die meldende oder zugewiesene Person, die Projektleitung oder Personen mit einer Rolle benachrichtigen                                                    |
| Workflows       | Frühere Versionen öffnen und wiederherstellen; Status im Diagramm verschieben und Übergänge zeichnen                                                                       |
| Automatisierung | Regeln zu Rechnungen, Abwesenheiten und Zeit haben Bedingungen, zum Beispiel "Betrag ist mindestens 5.000 BAM"                                                             |
| Automatisierung | Der Schritt, der einen Vorgang ändert, setzt Termine, Schätzung, Punkte, Sprint, Arbeitspaket, Labels und eigene Felder und leert die meisten; der Verlauf nennt die Regel |
| KI              | Grenzen für die Kosten im Monat, je Person und je Verwendung                                                                                                               |

## Vor der Aktualisierung

- Legen Sie zuerst eine Sicherung an. Ausgestellte Dokumente bleiben, wie sie sind.
- Wenn Sie von 0.16 kommen, lesen Sie auch die Hinweise zu 0.17, 0.18 und 0.19 darunter: Diese Aktualisierung enthält alle vier.
- Ihre Workflows und Regeln arbeiten wie bisher. Die neuen Bedingungen sind leer, bis Sie sie setzen.
- Regeln eines Projekts zu Abwesenheiten oder Zeit liefen bisher nie, obwohl sie sich speichern ließen. Nach der Aktualisierung laufen sie. Öffnen Sie **Automatisierung** im Projekt und prüfen Sie, ob Sie sie noch wollen.
