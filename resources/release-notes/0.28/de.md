# Versionshinweise 0.28.0 „Šeboj“

Stand: fertig am 26.12.2026, veröffentlicht im Release 0.29.0 vom 28.12.2026.

In 0.28 geht es darum, was Ihre Firma verlässt und wer darüber entscheidet: Dokumente werden geprüft und angesehen, bevor sie hinausgehen, und die Arbeit geht weiter, wenn jemand fehlt. Benannt nach dem Goldlack, bekannt aus den alten bosnischen Liebesliedern.

## Neu in 0.28

| Bereich       | Inhalt                                                                                                                                                                   |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| E-Rechnungen  | Vor dem Ausstellen nach den amtlichen Regeln von EN 16931 und XRechnung geprüft, wo der Dienst dafür eingerichtet ist. Eine Ablehnung steht in Worten da                 |
| Rechnungen    | Ein zweiter Blick, bevor eine Rechnung oder Mahnung an eine neue Adresse geht. Texte und Zusatzdateien von E-Mails lassen sich nach einer Frist löschen                  |
| Berichte      | Sie wählen, was in einem Leistungsnachweis steht, die Reihenfolge und die Sprache. Freigegebene Nachweise eines Zeitraums gehen nach Durchsicht per E-Mail an die Kunden |
| Angebote      | Sie lesen eine geänderte Kalkulation (XLSX) in das Angebot zurück. Jede Änderung und die neue Summe sehen Sie, bevor sie zählt                                           |
| Verträge      | Geplante Stunden einer Rolle je Monat, je Quartal oder für den ganzen Vertrag, mit dem, was verbraucht und übrig ist                                                     |
| Projekte      | Sie ziehen ein Arbeitspaket an seinen Platz und können das zurücknehmen. Der Entwurf eines Statusberichts nennt Zeit, die nach dem Zeitraum dazukam oder wegfiel         |
| Zeit          | Aufgaben als Zeilen in der Woche. Mit Strg+K buchen Sie Zeit von jeder Seite aus                                                                                         |
| Freigaben     | Eine Vertretung gibt Zeit und Auslagen frei, solange jemand fehlt, wenn Sie es erlauben                                                                                  |
| Abwesenheiten | Der Teamkalender für ein Projekt und für ein ganzes Jahr. Die Übernahme von Urlaub nennt Tage in offenen Anträgen. Projektleiter können über Abwesenheiten entscheiden   |
| Listen        | Filter und gespeicherte Ansichten für Auslagen zur Freigabe, Leistungsnachweise und den Teamkalender, mit einem letzten Monat, der mitwandert                            |

## Vor dem Update

- Machen Sie zuerst eine Sicherung. Ausgestellte Dokumente und freigegebene Zeit bleiben, wie sie sind.
- **Amtliche Prüfung von E-Rechnungen:** Sie braucht einen KoSIT-Dienst, den der Betreiber Ihres Servers neben dem Programm einrichtet. In der Voreinstellung ist sie aus. Früher ausgestellte E-Rechnungen wurden nie nach den amtlichen Regeln geprüft.
- **Sprache eines Leistungsnachweises:** Sie können sie jetzt wählen. Eine Rechnung ist in der Sprache des Kunden, deshalb lässt sich ein Nachweis mit Beträgen in einer anderen Sprache nicht in Rechnung stellen. Erstellen Sie eine neue Version: Sie ist wieder in der Sprache des Kunden.
- **Versand von Leistungsnachweisen:** Er braucht das neue Recht „Leistungsnachweise versenden“. Administratoren, Controller und Projektleiter, die Nachweise freigeben dürfen, erhalten es mit dem Update, selbst angelegte Rollen nicht. Prüfen Sie, wer diese Rollen hat.
- **Vertretungen:** Zeit und Auslagen geben sie erst frei, wenn Sie das in den Einstellungen der Abwesenheiten einschalten. Bis dahin entscheiden sie nur über Abwesenheiten.
- **Neue Adressen:** Eine Rechnung oder Mahnung verlangt einen zweiten Blick und bei Bedarf das Passwort, wenn die Adresse für den Kunden neu ist oder in den letzten 24 Stunden hinzukam. Das gilt also auch für die erste Rechnung an einen eben angelegten Kunden. Programme, die die REST-API nutzen, senden solche Adressen in `confirmed_recipients`; ohne das werden sie abgelehnt.
- **Übernommener Urlaub:** Vor 0.28 bekamen Personen, die erst im neuen Jahr kamen, die Tage eines ganzen Vorjahres. Prüfen Sie die Übernahme vom Januar und berichtigen Sie solche Zahlen von Hand. Ändern sich Tage nach einer Übernahme aus der Zeit vor 0.28, bietet die Seite die Änderung erst an, wenn Sie noch einmal übernommen haben. Das ersetzt von Hand eingetragene Zahlen; das Fenster nennt sie vorher.
- **E-Mails von Rechnungen:** Texte und Zusatzdateien werden nur gelöscht, wenn Sie eine Frist setzen: 72 bis 96 Monate in Deutschland, sonst 120, gezählt ab dem Ende des Jahres. Ohne Frist bleibt alles.
- Kommen Sie von 0.16, lesen Sie auch die Hinweise zu 0.17 bis 0.27 weiter unten: Dieses Update enthält sie alle.
