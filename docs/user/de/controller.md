# Schnellstart: Controlling

Vom Kunden zur bezahlten Rechnung. Ihre Rolle verlangt die Zwei-Faktor-Anmeldung: siehe Schnellstart für Mitarbeiter.

Die Bezeichnungen in der Oberfläche können leicht abweichen.

<!-- help: Crm::Companies Crm::Company -->
## Kunde und Vertrag

1. Öffnen Sie **Kunden**, wählen Sie **Neuer Kunde** und erfassen Sie **Name** und **Rechnungsadresse**.
2. Wählen Sie unter **Steuer** den **Steuerstatus**. Geben Sie **USt-IdNr.** oder **Steuernummer** ein.
3. Legen Sie unter **Rechnungsstellung** **Dokumentsprache**, **Währung**, **Zahlungsziel (Tage)** und **Rechnungsformat** fest.
4. Ergänzen Sie einen Kontakt mit E-Mail und schalten Sie **Erhält Rechnungen** ein. Wählen Sie **Speichern**.
5. Öffnen Sie das Projekt unter **Projekte** und wählen Sie **Neuer Vertrag**.
6. Erfassen Sie **Nummer**, **Vertragsart**, **Budget (Stunden)** und **Aufrunden auf (Minuten)**. Wählen Sie **Speichern**.

<!-- help: Rates::Rates Rates::Surcharges -->
## Stundensätze

1. Öffnen Sie **Stundensätze** und wählen Sie **Neuer Satz**.
2. Wählen Sie **Gilt für**, dann **Satz pro Stunde**, **Währung** und **Ab**. Wählen Sie **Speichern**.
3. Der genaueste Satz gilt. Legen Sie Sätze fest, bevor Zeit genehmigt wird.
4. Mit **Beenden** schließen Sie einen Satz. Bereits bewertete Zeit behält ihren Wert.

Ein Satz kann auch für einen **Vertrag** gelten und bei Projekt, Kunde oder Vertrag nur für eine Rolle (**Nur für Rolle**). Ein Vertragssatz bewertet die Arbeitspakete, die mit dem Vertrag verknüpft sind; ein auf dem Arbeitspaket vereinbarter Preis, etwa aus einem Angebot, bleibt.

Satz in anderer Währung als das Projekt? Wählen Sie unter **Wechselkurse** **Neuer Wechselkurs**. Ein Kurs darf höchstens 31 Tage älter als der Arbeitstag sein. BAM und EUR sind fest.

Zuschläge für Samstag, Sonntag, Feiertage, Nacht- und Bereitschaftsarbeit: Öffnen Sie **Stundensätze** > **Zuschläge** und wählen Sie **Neuer Zuschlag**. Geben Sie Prozent des Satzes oder einen Betrag pro Stunde ein und für wen er gilt. Ein Feiertag ersetzt das Wochenende; Nacht und Bereitschaft kommen dazu. Zeit hat keine Uhrzeit, verwenden Sie daher für Nacht- oder Bereitschaftsarbeit ein eigenes Arbeitspaket. Geben Sie 0 ein, wenn ein Kunde keinen zahlt. Der Kunde sieht den Zuschlag im Bericht und auf der Rechnung. Feiertage kommen aus dem Modul **Abwesenheiten**, nach der Region der Person, die gearbeitet hat.

<!-- help: Signoff::Signoffs -->
## Bestätigung durch den Kunden

Ist das Modul **Kundenabnahme** eingeschaltet, steht **Kundenabnahme** mit allen genehmigten Leistungsnachweisen im Menü.

1. Wählen Sie **An Kunden senden**, haken Sie die Kontakte an und senden Sie, oder wählen Sie **Link erstellen** und übergeben Sie den Link selbst.
2. Der Kunde liest den Nachweis ohne Konto, schreibt einen Kommentar oder bestätigt ihn mit seinem Namen. Sie erhalten eine Mitteilung.
3. **Verlauf** zeigt, wer wann was getan hat. IP-Adresse und Fingerabdruck des Nachweises sehen Personen mit dem Recht `signoff.view_evidence`.
4. **Zurückziehen** beendet alle Links. Ändert sich die Zeit des Nachweises, kann er nicht mehr bestätigt werden: Erstellen Sie eine neue Version und fragen Sie erneut an.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Eingangsrechnungen

Ist das Modul **Eingehende E-Rechnungen** eingeschaltet, steht **Eingangsrechnungen** im Menü. Es liest XRechnung als XML und ZUGFeRD oder Factur-X als PDF. Ein PDF ohne Rechnungsdaten wird abgelehnt.

1. Wählen Sie die Datei und **Hochladen**, oder lassen Sie Ihre Lieferanten an Ihr Postfach für E-Rechnungen senden.
2. Lesen Sie die Rechnung. **Bitte prüfen** nennt, was nicht aufgeht, einen Käufer, der nicht Sie sind, und eine zweite Rechnung mit derselben Nummer. Es hält Sie nie auf.
3. Prüfen Sie den Vorschlag für Projekt, Arbeitspaket und Kostenart, ändern Sie ihn oder fügen Sie Zeilen hinzu, dann wählen Sie **Kosten bestätigen**. Was Sie weglassen, gehört zu keinem Projekt.
4. Nicht für Sie? Wählen Sie **Ablehnen** und nennen Sie einen Grund. Die Datei bleibt erhalten, und bei einem Irrtum können Sie die Kosten auch später bestätigen.

Das Projekt zeigt bestätigte Kosten als **Kosten von Lieferanten** neben den Kosten der Stunden, für alle, die Kosten sehen dürfen. Die Übersicht **Deckungsbeitrag** zählt nur Stunden. Firmen ohne Vorsteuerabzug buchen den Betrag mit Steuer, bei ausländischer Steuer tun das alle.

Ein Administrator richtet das Postfach unter **Postfach für E-Rechnungen** ein: Mailserver, Benutzername und Passwort eines Postfachs nur für Rechnungen. Neue Nachrichten werden alle 15 Minuten gelesen. An diese Adresse kann jeder schreiben: Vergleichen Sie vor dem Bezahlen die Bankverbindung.

<!-- help: Timesheets::Periods -->
## Monatsabschluss und Korrekturen

1. Öffnen Sie **Monatsabschluss** und gehen Sie zum Monat. Prüfen Sie, wie viele Einträge nicht genehmigt sind.
2. Genehmigte Zeit falsch? Wählen Sie **Korrigieren**, geben Sie **Richtige Zeit** und **Grund** ein, dann **Speichern**. Eigene Zeit können Sie nicht korrigieren.
3. Wählen Sie **Monat sperren**. Er nimmt keine Buchungen, Änderungen oder Korrekturen mehr an.
4. Doch etwas zu ändern? Wählen Sie **Monat wieder öffnen** und nennen Sie einen **Grund**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Rechnung aus Zeit

1. Öffnen Sie **Rechnungen**, klicken Sie auf **Neue Rechnung** und wählen Sie **Aus Zeiten**.
2. Wählen Sie **Projekt**, **Leistung von** und **Leistung bis**, dann **Entwurf erstellen**.
3. Prüfen Sie die Positionen. Mit **Bearbeiten** fügen Sie eigene hinzu.
4. Erledigen Sie alles unter **Bevor die Rechnung ausgestellt werden kann:**.
5. Wählen Sie **Rechnung ausstellen**. Bestätigen Sie mit einem Code aus Ihrer Authenticator-App; Sie kommen zum Entwurf zurück.
6. Wählen Sie erneut **Rechnung ausstellen** und bestätigen Sie. Die Rechnung erhält ihre Nummer und ändert sich nie mehr.

Vor dem Ausstellen können Sie die **Vorschau** öffnen: der Entwurf als PDF mit dem Vermerk „Entwurf“ quer über der Seite und ohne Nummer. Nichts wird gespeichert und keine Nummer verbraucht; es ist keine gültige Rechnung.

Keine Projektzeit? Wählen Sie unter **Neue Rechnung** die **Freie Rechnung**. Ein angenommenes Angebot ohne Rechnung steht unter **Aus einem Angebot**. Entwurf nicht nötig: **Mehr**, dann **Entwurf verwerfen**.

<!-- help: Invoices::Recurring -->
## Wiederkehrende Rechnungen

Für Pauschalen, Wartung und Abonnements öffnen Sie **Rechnungen** > **Wiederkehrende Rechnungen** und klicken auf **Neue wiederkehrende Rechnung**.

1. Geben Sie Titel, Kunde, den ersten Tag des ersten Zeitraums, den Rhythmus und die Positionen ein. Der erste Tag darf in der Vergangenheit liegen: Jeder Zeitraum seither erhält einen Entwurf.
2. Wählen Sie, ob der Entwurf am Anfang des Zeitraums oder danach entsteht.
3. Entsteht ein Entwurf, erhalten Sie eine Mitteilung. Prüfen Sie ihn und stellen Sie ihn wie gewohnt aus; nichts wird von selbst ausgestellt.

Neue Preise gelten ab dem nächsten Entwurf. Zum Beenden geben Sie den letzten Tag eines Zeitraums als **Letzter Tag** ein. Konnte kein Entwurf entstehen, steht der Grund in der Liste, und Projektrack versucht es stündlich erneut. Ein Entwurf, den Sie löschen, entsteht nicht erneut.

Entsteht der Entwurf am Anfang des Zeitraums, rechnen Sie im Voraus ab. Die Vorschau sagt das, und die Rechnung lässt sich sofort ausstellen. Ob die Steuer mit der Rechnung oder mit der Zahlung entsteht, hängt vom Land ab: Fragen Sie einmal Ihre Steuerberatung.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Versand, E-Rechnung, Zahlung

1. Laden Sie das **PDF** herunter. Bei **ZUGFeRD** steckt das XML darin. **XRechnung** ergänzt die Schaltfläche **XML**. **Vorschau** öffnet dasselbe Dokument in einem Fenster über der Seite; wo der Browser es nicht anzeigen kann (viele Telefone), bietet das Fenster den Download an. Es gibt sie auch bei Angeboten, Statusberichten, Leistungsnachweisen und Mahnungen.
2. Wählen Sie **Per E-Mail senden**. Die Rechnungsempfänger sind angehakt; ergänzen Sie bei Bedarf weitere Adressen, Kopien, Betreff, Nachricht oder eine zusätzliche Datei (bis 10 MB). Jede Adresse erhält eine eigene Mail. **Per E-Mail gesendet** zeigt den Stand, **Erneut senden** wiederholt eine fehlgeschlagene Mail. Bei XRechnung wird auch das XML angehängt.
3. Wählen Sie **Zahlung erfassen** und geben Sie **Betrag** und **Datum** ein. Teilzahlungen sind möglich.
4. **Offene Posten** zeigt, was unbezahlt ist, mit Tagen Verzug.

XRechnung braucht **Leitweg-ID** und E-Mail-Kontakt des Kunden sowie Ihre Kontaktdaten und **IBAN** in den Einstellungen. E-Rechnungen sind noch nicht mit den offiziellen Validatoren geprüft: Prüfen Sie sie vor der Verwendung.

Der Editor des Entwurfs (**Bearbeiten**) ändert alles auf einmal und speichert es in einem Zug: Zeitraum, Positionen, Einleitung und Schlusstext (Vorgabe ist das Rechnungsdesign), einen Rabatt auf den ganzen Entwurf, Bestellnummer und Lieferadresse sowie Ihre eigenen Felder. Ein Rabatt kann auch je Position stehen (**Rabatt %**). Die **Interne Notiz** ist nur für Ihr Team und auch später änderbar. Über der Liste können Sie suchen, filtern, sortieren und **CSV exportieren**.

<!-- help: Dunning::Dunning -->
## An überfällige Rechnungen erinnern

Ist das Modul **Mahnwesen** aktiv, zeigt das Menü **Mahnungen**.

1. **Überfällige Rechnungen** zeigt zu jeder die letzte und die nächste Mahnung. Auswählen können Sie die, deren nächste Mahnung fällig ist.
2. Klicken Sie auf **Erstellen und senden**: Die Kontakte, die Rechnungen erhalten, bekommen das Schreiben und die Rechnung. Mit **Nur erstellen** laden Sie das PDF unter **Erstellte Mahnungen** herunter und versenden es selbst.
3. Strittig? Klicken Sie auf **Anhalten** und geben Sie einen Grund ein. Bis zu diesem Tag, oder bis Sie auf **Wieder freigeben** klicken, geht keine Mahnung hinaus.

Tragen Sie zuerst Zahlungen ein: Die Mahnung verlangt, was in diesem Moment offen ist. Eine erstellte Mahnung ändert sich nie.

Gebühr und Zinsen verlangt nur das Schreiben, die Rechnung ändert sich nicht: **Offene Posten** zeigt daher nur den Rechnungsbetrag. Was dafür eingeht, buchen Sie in Ihrer Buchhaltung. Zinsen laufen nach dem letzten Zahlungstag; fällt er auf ein Wochenende oder einen Feiertag, gilt der nächste Werktag. Privatkunden haben in den Mahnstufen einen eigenen Zinssatz: ohne ihn werden von ihnen keine Zinsen verlangt.

<!-- help: Invoices::Invoice -->
## Stornieren

1. Öffnen Sie die ausgestellte Rechnung und wählen Sie **Rechnung stornieren**. Bestätigen Sie mit einem Code aus Ihrer Authenticator-App.
2. Ein Storno mit eigener Nummer wird ausgestellt. Die Zeit ist wieder abrechenbar.
3. Zahlung erfasst? Gleichen Sie sie zuerst mit einer negativen Zahlung aus. **Zahlung erfassen** erscheint nur, solange ein Betrag offen ist.

<!-- help: Invoices::Invoice -->
## Korrigieren, kopieren und Währung

1. Eine ausgestellte Rechnung wird nie geändert. Wählen Sie **Korrigieren** und bestätigen Sie mit einem Code aus Ihrer Authenticator-App: Die Rechnung wird durch ein Storno mit eigener Nummer storniert, und ein neuer Entwurf mit ihren Positionen öffnet sich. Korrigieren Sie den Entwurf und stellen Sie ihn aus. Zeiten und Leistungsnachweis bleiben beim neuen Entwurf, der die ersetzte Rechnung nennt; verwerfen Sie den Entwurf, sind sie wieder abrechenbar.
2. **Kopieren** erstellt aus jeder Rechnung einen neuen Entwurf mit demselben Kunden und denselben Positionen, als Vorlage. Der Entwurf ist bis zur Ausstellung änderbar.
3. Wählen Sie auf einem Entwurf mit manuellen Positionen die **Währung** (BAM, EUR oder USD): Jeder Preis wird zum heutigen Wechselkurs umgerechnet. BAM und EUR haben den festen Kurs 1,95583; für USD erfassen Sie den Kurs zuerst unter **Sätze**. Der Kurs steht mit seinem Tag auf der Rechnung. Ein Entwurf aus Zeiten oder einem Leistungsnachweis behält die Währung seines Projekts; kopieren Sie ihn, um die Währung zu ändern.

<!-- help: Rates::Rates Rates::Margin -->
## Sätze einer Rolle und einer Buchung

1. Ein Projektsatz kann nur für eine Rolle gelten: unter **Nur für Rolle** die Rolle wählen. Personen in dieser Rolle erhalten ihn vor dem Satz für alle derselben Ebene.
2. Eine Rolle endet an einem Tag: Zeit danach nimmt die Sätze ohne die Rolle.
3. Mit dem Recht für Buchungssätze erhält eine Zeitbuchung vor der Freigabe einen eigenen Satz. Nach der Freigabe ist ihr Wert eingefroren.
4. **Deckungsbeitrag** zeigt Wert, Kosten und Marge jeder Buchung unter **Je Buchung**.

<!-- help: Rates::Rates -->
## Mehrere Rollen einer Person in einem Projekt

1. Öffnen Sie **Stundensätze**, suchen Sie **Rollen in Projekten** und wählen Sie **Zu Projekt hinzufügen**. Wählen Sie Person, Projekt und Rolle. Wiederholen Sie das für jede Rolle, in der die Person in diesem Projekt arbeitet.
2. Geben Sie jeder Rolle ihren Preis mit **Neuer Stundensatz**: Wählen Sie unter **Gilt für** das Projekt und unter **Nur für Rolle** die Rolle. Eine Rolle ohne Satz zeigt **Kein Satz für diese Rolle: es gelten die übrigen Sätze**.
3. Die Person bucht nun in einer Zeile je Rolle. Die Rolle bleibt an der Buchung, wer genehmigt, sieht sie, und der Leistungsnachweis und die Zeile einer Rechnung aus Zeit tragen sie.
4. Die erste Rolle in der Liste ist die Hauptrolle. Sie gilt, wo keine Rolle gewählt ist: bei Zeit aus einem Vorgang, bei wiederkehrenden Buchungen, bei Zeit ohne Netz und bei Zeit, die gebucht wurde, bevor die Rollen vergeben waren.
5. **Entfernen** nimmt eine Rolle weg. Gebuchte Zeit behält sie, aber neue Zeit lässt sich darin nicht mehr buchen.

Rundung und Mindestabrechnung zählen einmal je Person, Arbeitspaket, Rolle, Tag und Vertrag, weil jede Rolle eine Zeile mit eigenem Preis ist.

<!-- help: Invoices::Invoice -->
## Vor dem Ausstellen, Nummern und Rechnungskorrekturen

1. Der Entwurf zeigt **Bitte vor dem Ausstellen prüfen:**, wenn das Steuerland von der Rechnungsadresse abweicht oder Zeit auf dem Entwurf nach dem Erstellen korrigiert wurde. Für eine Korrektur den Entwurf neu erstellen.
2. **Rechnung ausstellen** stellt genau das aus, was Sie gesehen haben. Hat sich inzwischen etwas geändert, bittet der Entwurf um einen neuen Blick.
3. Ein Entwurf wird in der Dokumentsprache ausgestellt, die der Kunde in diesem Moment hat.
4. In den Einstellungen der Rechnungsstellung **Präfix der Rechnungsnummer** und **Erste Rechnungsnummer** (ohne eigenes Jahr nur vor der ersten Rechnung) setzen, ebenso für Stornos. Ohne eigenes Format müssen sich die beiden Präfixe unterscheiden, und ein Präfix, das die andere Reihe in diesem Jahr schon genutzt hat, wird abgelehnt. Um eine Reihe aus einem anderen System fortzusetzen, das **Jahr der ersten Nummern** (dieses oder das nächste) zu den ersten Nummern eintragen: Sie gelten nur für dieses Jahr, für Rechnungen und Stornos gleich, und lassen sich nicht mehr ändern, sobald eine Nummer dieses Jahres vergeben ist. Sind Nummern vergeben, wird eine neue erste Nummer ohne Jahr abgelehnt, weil sie nichts bewirken würde. Das **Format der Rechnungsnummern** (und der Stornos) besteht aus `{prefix}`, `{year}` oder `{yy}` und `{number}` oder `{number:3}` (mindestens drei Ziffern), verbunden durch `-`, `/` oder nichts, zum Beispiel ergibt `{prefix}-{year}-{number:3}` RE-2026-003. Das Jahr ist Pflicht, die Nummern beginnen jedes Jahr neu. Ein neues Format gilt für später ausgestellte Dokumente; ausgestellte behalten ihre Nummer. Angebote haben eigenes Präfix, Format und erste Nummer in den Einstellungen der Angebote. Ein `/` in einer Nummer wird im Dateinamen zu `-`. Projektrack stellt sicher, dass innerhalb eines Jahres keine Nummer doppelt vergeben und keine übersprungen wird; die Nummern Ihres früheren Systems kann es nicht prüfen. Fragen Sie vor einer Formatänderung mitten im Jahr Ihre Buchhaltung.
5. Eine falsche Rechnungskorrektur: öffnen, **Rechnungskorrektur zurücknehmen** wählen und den Grund angeben. Eine Stornierung mit eigener Nummer nimmt sie zurück; nichts wird gelöscht. Die Rechnung ist wieder offen. Eine vollständig gutgeschriebene Rechnung zeigt **Vollständig gutgeschrieben**.
6. Jedes ausgestellte Dokument lässt sich als **Word** herunterladen. Die Word-Datei ist eine Kopie und sagt das unter ihrem Titel; das PDF oder die E-Rechnung bleibt das maßgebliche Dokument.
7. Aussteller aus Bosnien und Herzegowina: die **Nummer des Fiskalbelegs** vor dem Ausstellen auf dem Entwurf eintragen. Eine später eingetragene Nummer wird zum Dokument gespeichert, aber nicht darauf gedruckt.
8. Eine Rechnung in EUR zeigt auch den Betrag in KM zum Kurs 1,95583. Bei einer anderen Dokumentsprache stehen die gesetzlichen Hinweise auch auf Bosnisch.
9. In den Einstellungen der Rechnungsstellung **Registernummer**, **Registergericht** und **Geschäftsführer** eintragen, wenn Ihre Dokumente sie zeigen müssen. Jedes Feld wird auf Rechnungen, Angeboten und der Word-Datei gedruckt, wenn es ausgefüllt ist; die Registernummer geht in die E-Rechnung, Gericht und Geschäftsführer als zusätzliche rechtliche Angabe. **IBAN**, **BIC** und **E-Mail** des Kontakts werden geprüft, wenn Sie sie ändern: die IBAN nach Land, Länge und Prüfziffern, der BIC nach seiner Form. Eine inländische Kontonummer ist keine IBAN: tragen Sie sie in das Feld für die Bank ein.
9. Ohne MwSt.-Registrierung nennt eine Rechnung an eine Firma im Ausland, dass die Leistung in BiH nicht steuerbar ist, bei Firmen in der EU auch die Steuerschuldnerschaft des Leistungsempfängers. Den Wortlaut der Hinweise mit der Buchhaltung bestätigen.
10. Ohne MwSt.-Registrierung warnt der Entwurf, sobald die im Jahr ausgestellten Rechnungen 90.000 KM erreichen (die Grenze ist 100.000 KM). Es zählen nur in Projektrack ausgestellte Rechnungen; ein Storno einer Vorjahresrechnung mindert das laufende Jahr nicht. Er warnt auch, wenn erst das Ausstellen dieses Entwurfs 100.000 KM erreicht.

<!-- help: Invoices::SalesTax -->
## Sales Tax in den USA

Für Firmen in den Vereinigten Staaten. Öffnen Sie **Rechnungen** > **Sales Tax**.

1. Wählen Sie **Satz hinzufügen**: zuerst den Bundesstaat, dann Countys, Städte und Bezirke, jeweils mit den ersten Ziffern ihrer ZIP-Codes. Nehmen Sie die Sätze von der Steuerbehörde des Staates.
2. Schalten Sie **Dienstleistungen sind hier steuerpflichtig** nur ein, wo der Staat Dienstleistungen besteuert.
3. Geben Sie nur Staaten ein, in denen Sie die Steuer erheben müssen. Überall sonst wird keine berechnet.
4. Ein Satz ändert sich? Fügen Sie den neuen mit seinem ersten Tag hinzu. Ausgestellte Rechnungen behalten ihren.

**Sales Tax nach Ort** liefert die Zahlen für Ihre Meldungen. Projektrack kennt das Gesetz nicht und gibt keine Meldungen ab: Fragen Sie Ihre Steuerberatung, wo Sie die Steuer erheben müssen.

<!-- help: Invoices::Accounting -->
## Export für die Buchhaltung

Öffnen Sie **Rechnungen** > **Buchhaltung** und wählen Sie den Zeitraum.

- **CSV** und **XLSX** enthalten alle ausgestellten Belege und Zahlungen für eine Tabelle. **IIF** ist für Buchhaltungsprogramme auf dem Rechner und enthält nur Ihre eigene Währung.
- Der **Kontoauszug** gibt einem Kunden ein PDF mit dem, was berechnet, bezahlt und offen ist.

Bei einem angenommenen Angebot erzeugt **Rechnung erstellen** einen Entwurf mit denselben Positionen und Rabatten; mit Projekt werden Stunden aus gebuchter Zeit abgerechnet.

## Bankkonten und Kontoauszüge

Öffnen Sie **Bank** (schalten Sie das Modul zuvor ein).

1. Wählen Sie **Neues Konto**, geben Sie Name und Währung sowie die IBAN ein (oder die inländische Kontonummer, wenn es keine IBAN gibt). Die IBAN wird an ihren Ziffern geprüft und verschlüsselt gespeichert.
2. Öffnen Sie das Konto und wählen Sie **Kontoauszug importieren**. Nehmen Sie die Auszugsdatei aus Ihrem Online-Banking im Format CAMT.053 (XML), bis 10 MB.
3. Die Umsätze erscheinen so, wie die Bank sie gemeldet hat. Sie können danach nicht geändert oder gelöscht werden. Eine zweimal importierte Datei fügt nichts hinzu; zwei gleiche Zahlungen desselben Tages bleiben zwei.
4. Eine Datei wird mit Begründung abgelehnt, wenn sie kein Kontoauszug ist, zu einem anderen Konto oder einer anderen Währung gehört, einen schon importierten Auszug überschneidet oder nicht an den Saldo des vorherigen oder nächsten Auszugs anschließt. Importieren Sie zuerst den fehlenden Auszug.

Nur Administratoren und Controller sehen diese Seite: Kontoauszüge zeigen private Zahlungen. Zuordnung: Zu jeder eingegangenen Zahlung schlägt die Seite die Rechnung vor, die sie am wahrscheinlichsten bezahlt: **Eindeutig**, wenn die Rechnungsnummer im Verwendungszweck steht und der Betrag dem offenen entspricht, **Nummer stimmt**, wenn der Betrag abweicht (Teilzahlung), **Nur der Betrag stimmt**, wenn genau eine offene Rechnung diesen Betrag hat. Nichts wird gebucht, bevor Sie **Bestätigen** drücken; die Zahlung wird dann mit dem Bankdatum auf der Rechnung erfasst. Eine Zahlung über dem offenen Betrag lässt den Rest nicht zugeordnet. **Zurücknehmen** bucht eine negative Zahlung; beide bleiben in der Historie. Nötig sind das Recht zur Zuordnung und das Recht, Zahlungen auf Rechnungen zu erfassen. Zahlungen in einer anderen Währung als die Rechnung werden nicht zugeordnet.
