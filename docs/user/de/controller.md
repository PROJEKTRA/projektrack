# Schnellstart: Controlling

Vom Kunden zur bezahlten Rechnung. Ihre Rolle verlangt die Zwei-Faktor-Anmeldung: siehe Schnellstart für Mitarbeiter.

Die Bezeichnungen in der Oberfläche können leicht abweichen.

<!-- help: Crm::Companies Crm::Company Crm::History -->
## Kunde und Vertrag

1. Öffnen Sie **Kunden**, wählen Sie **Neuer Kunde** und erfassen Sie **Name** und **Rechnungsadresse**.
2. Wählen Sie unter **Steuer** den **Steuerstatus**. Geben Sie **USt-IdNr.** oder **Steuernummer** ein.
3. Legen Sie unter **Rechnungsstellung** **Dokumentsprache**, **Währung**, **Zahlungsziel (Tage)** und **Rechnungsformat** fest.
4. Ergänzen Sie einen Kontakt mit E-Mail und schalten Sie **Erhält Rechnungen** ein. Wählen Sie **Speichern**.
5. Öffnen Sie das Projekt unter **Projekte** und wählen Sie **Neuer Vertrag**.
6. Erfassen Sie **Nummer**, **Vertragsart**, **Budget (Stunden)** und **Aufrunden auf (Minuten)**. Wählen Sie **Speichern**.

Die Telefonnummer eines Kontakts geben Sie ein, wie Sie möchten: Sie bleibt so gespeichert. Für Bosnien und Herzegowina, Deutschland, Österreich und die USA zeigt die Seite sie in der Form des Landes, für Leser aus anderen Ländern mit der Landesvorwahl, und ein Tippen darauf ruft an. Eine Nummer ohne Orts- oder Landesvorwahl, oder eine, die das Programm nicht zuordnen kann, erscheint wie eingegeben. Hinter der Nummer kann eine Bemerkung stehen. Von zwei Nummern mit einem Schrägstrich dazwischen wird die erste angerufen: Legen Sie besser einen zweiten Kontakt an oder schreiben Sie die zweite Nummer als Bemerkung in Klammern.

Rundung und Mindestbuchung werden beim Freigeben berechnet, für alles, was eine Person an einem Tag für dieselbe Arbeit bucht. Es gilt die nächste Regel: Vertrag, sonst Kunde, sonst Firma, für beides getrennt. Beispiel: Die Firma rundet auf 15 Minuten auf, ein Kunde auf 30 und ein Vertrag auf 6. Von 35 Minuten werden 45 berechnet, bei diesem Kunden 60 und auf diesem Vertrag 36. Das gilt auch für Zeit auf Anfragen des Service-Desks: Drei Anfragen von je 10 Minuten bei Rundung auf 15 sind an einem Tag 30 berechnete Minuten, an drei Tagen 45. Der Leistungsnachweis nennt die Anfragen eines Tages in einer Zeile, ohne die Minuten jeder einzelnen.

Die Regel der Firma setzt die Administration in den Einstellungen unter **Projekte**. Die Regel eines Kunden steht auf seiner Seite unter **Rundung der berechneten Zeit**, mit dem Recht auf Verträge der ganzen Firma. Ein neuer Vertrag sagt **Wie der Kunde** und zeigt den Wert, der gilt; Sie können einen anderen wählen. Das gilt auch für einen Vertrag aus einem Angebot. Zahlt der Kunde gerundete Zeit, schreiben Sie es in das Angebot: Von selbst sagt es das nicht. Verträge von früher behalten ihre Regel. Freigegebene Zeit ändert sich nie, auch wenn für denselben Tag später mehr freigegeben wird.

Ein Vertrag kann auch ein **Budget (Betrag)** haben, ohne Steuer und in der Währung des Projekts. Sie sehen es mit den Rechten für Budgets und Stundensätze. Dagegen zählen die freigegebene abrechenbare Zeit zu ihren Sätzen und die freigegebenen Auslagen, die der Kunde zahlt. Eine Auslage gehört zum Projekt: Sie zählt beim Vertrag nur, wenn das Projekt keinen anderen hat. Was nicht gezählt werden kann, steht bei den Zahlen, etwa Zeit ohne Satz oder ein Betrag in anderer Währung.

**Warnungen (Prozent)** sagen, ab welchem Anteil eines Budgets die Projektleitung und die Vertragsverwaltung benachrichtigt werden, für Stunden und Betrag getrennt: bis zu fünf Zahlen, zum Beispiel 50, 80. Ohne Zahl wird niemand benachrichtigt. Ein Budget stoppt nie Arbeit.

**Geplante Stunden** unter einem Vertrag sagen, wie viele Stunden er hat: **Ganzer Vertrag** jeden Monat oder jedes Quartal, zum Beispiel zehn Stunden Support im Monat, oder eine Rolle jeden Monat, jedes Quartal oder für die ganze Laufzeit (beim ganzen Vertrag ist das sein Stundenbudget). Für den ganzen Vertrag zeigt die Seite auch, was gebucht und noch nicht freigegeben ist; dasselbe steht auf jeder Anfrage des Service-Desks, deren Aufgabe auf diesem Vertrag liegt. Freigegebene Zeit zählt für den Monat ihres Tages, auch wenn sie später korrigiert wird; ein neuer Monat beginnt um Mitternacht in der Zeitzone der Firma. Auf einer Anfrage liest diese Stunden, wer Budgets sehen darf und wer das Projekt leitet; alle anderen lesen nur, wen sie fragen sollen, wenn sie aufgebraucht sind. Ein Vertrag, der beendet oder geschlossen ist oder noch nicht begonnen hat, bietet keine Stunden: Anfrage und Projektseite sagen es, und die Projektseite zeigt weiter, was verbraucht wurde. Eine Regel kann beginnen, wenn sie zur Neige gehen, zum Beispiel um eine Freigabe zu holen. Die Projektseite zeigt dann verbrauchte und übrige Stunden dieses Monats, dieses Quartals oder des Vertrags. Es zählt die freigegebene Arbeitszeit vor der Rundung; Zeit ohne Rolle zählt für die erste Rolle, die die Person im Projekt bekommen hat, und eine Person ohne Rolle zählt für keine. Übrige Stunden werden nicht übertragen, und ein Vertrag, der mitten im Monat beginnt, hat die vollen Stunden dieses Monats. Die Warnungen des Vertrags gelten auch für diese Stunden, einmal je Zeitraum. Das ist Planung in Ihrer Firma: Es steht auf keinem Dokument und hält niemanden davon ab, Zeit zu buchen. Eine Rolle mit Stunden in einem Vertrag kann nicht gelöscht werden.

Während Sie die Steuerdaten erfassen, sagt ein Satz unter **Steuer**, wie eine Rechnung an diesen Kunden heute besteuert würde und warum. Fehlt etwas, etwa die USt-IdNr., steht es dort; speichern können Sie trotzdem. Passt ein anderer Steuerstatus besser zum Land, trägt **Übernehmen** ihn ein. Das ist eine Vorschau: Die Rechnung entscheidet an ihrem Tag neu. Sie sehen sie mit dem Recht, Steuerdaten zu ändern, wenn Angebote oder Rechnungen eingeschaltet sind. Eine Leistung ohne Steuer aus Bosnien und Herzegowina an ein Unternehmen in der EU braucht die USt-IdNr. des Kunden.

Sagt die Kundenliste, dass bei einigen der Steuerstatus nicht zum Land passt, wählen Sie **Anzeigen**, öffnen jeden Kunden und berichtigen den Steuerstatus. Bis dahin wird ihnen keine Rechnung ausgestellt. **Alle anzeigen** bringt die ganze Liste zurück.

Stimmt die USt-IdNr. eines Unternehmens aus einem anderen EU-Land? Fragen Sie das öffentliche Register. Ein Administrator schaltet das in den Einstellungen ein.

1. Öffnen Sie den Kunden und suchen Sie **USt-IdNr. beim öffentlichen Register**.
2. Wählen Sie **Jetzt prüfen**. Der Text bei der Schaltfläche sagt, was wohin gesendet wird.
3. Lesen Sie den Stand: **Gültig**, **Gültig, aber unter anderem Namen**, **Nicht gültig** oder **Nicht geprüft**. Bei einem anderen Namen klären Sie Name und Anschrift mit dem Kunden. Nennt das Register die Tage, an denen die Nummer gültig ist, stehen sie in der Antwort, und für eine Rechnung zählt der Tag der Leistung. Gibt das Register keine Antwort, ist über die Nummer nichts bekannt: Fragen Sie später noch einmal.

Die Antwort bleibt als Nachweis: wann, durch wen, bei welchem Register, mit ihrer **Referenz**, wenn es eine gibt, und unter **Antwort im Original** im Wortlaut. Eine Firma in Bosnien und Herzegowina erhält eine Antwort ohne Referenz. Ändern sich Nummer, Name oder Anschrift des Kunden oder Ihre eigene Nummer, gilt der Kunde wieder als nicht geprüft; der alte Nachweis bleibt. Die Antwort ändert nie die Steuer und hält nie eine Rechnung auf. Von selbst wird nichts gefragt, auch nicht beim Speichern, Importieren oder Ausstellen.

Viele Kunden auf einmal: Wählen Sie unter **Kunden** **CSV importieren**. Möglich sind eine CSV-Datei und eine Tabelle (XLSX), höchstens 2 MB, 500 Zeilen und 60 Spalten groß, mit Überschriften in der ersten Zeile. Eine CSV-Datei ist in UTF-8. Von einer Tabelle wird das erste Blatt gelesen, ohne Kennwortschutz; Zahlen gelten so, wie Sie sie sehen, eine Postleitzahl wie 01067 behält also ihre Null. **Datei prüfen** zeigt neue, schon vorhandene und fehlerhafte Zeilen mit dem Grund; gespeichert wird noch nichts. Unter **Spalten** wählen Sie, welche Spalte was enthält; nötig sind Name, Straße und Ort. **Neue Kunden importieren** legt danach nur die neuen an. Ein Kunde mit demselben Namen oder derselben USt-IdNr. wird nie geändert, auch kein archivierter. Teilen Sie eine längere Liste auf mehrere Dateien auf. Gespeichert wird in Schritten von 50 Kunden: Bricht der Import ab, nennt die Meldung die Zahl der angelegten; senden Sie dieselbe Datei erneut, und er geht weiter.

Vergleichen Sie **Gelesene Zeilen** mit Ihrer Liste. Eine CSV-Datei mit einem nicht geschlossenen Anführungszeichen (") wird abgelehnt, mit der Zeile, in der es öffnet. Was die Datei auslässt, beginnt mit den Werten eines neuen Kunden: Ihr Land, Ihre Währung, Ihr Zahlungsziel. Hat die Datei eine Spalte für das Land, braucht jede Zeile eines. Eine Firma im Ausland wird an ihrer USt-IdNr. erkannt; ohne sie ist die Zeile fehlerhaft, bis die Spalte **Steuerstatus** sagt, was der Kunde ist. Die Prüfung zeigt, wie viele neue Kunden welchen Steuerstatus haben. Diese Spalten enthalten die Kürzel: Land mit zwei Buchstaben (BA, DE), Steuerstatus `domestic`, `eu_business`, `non_eu_business`, `private`, `exempt` oder `public_sector`, Art `customer`, `prospect`, `partner` oder `supplier`, Rechnungsformat `pdf`, `zugferd`, `xrechnung_cii` oder `xrechnung_ubl`. Ohne die Spalte **Steuerstatus** wird eine Privatperson im eigenen Land als Inlandskunde erfasst. Ein importierter Kontakt erhält Rechnungen; eine E-Mail ohne Person steht unter dem Namen des Kunden.

Ein Fragezeichen neben einem Feld sagt, wozu das Feld da ist, mit einem Beispiel.

**Weg der Rechnungen** sagt, wie dieser Kunde Rechnungen möchte: **Per E-Mail**, **Im Portal des Kunden** oder **Auf Papier**. Ohne Wahl ist es E-Mail.

**Verlauf** auf der Seite eines Kunden zeigt in einer Liste, was mit ihm geschah: gesendete und angenommene oder abgelehnte Angebote, Beginn und Abschluss von Projekten, freigegebene Leistungsnachweise, ausgestellte, gesendete, bezahlte und stornierte Rechnungen, Mahnungen sowie eröffnete, geschlossene und wieder eröffnete Anfragen, das Neueste zuerst. Wählen Sie eine Art oder ein Jahr; die Adresse der Seite behält die Auswahl. Sie sehen nur, was Ihre Rechte erlauben. Eine Anfrage steht dort mit Nummer und Titel, nie mit Nachrichten oder Notizen; eine, die nur die anfragende Person sehen darf, hat nur ihre Nummer. Lesen Sie die Anfragen, bevor Sie wegen einer Rechnung anrufen. Sie gehören zur Edition Business. Bei Projekten, die vor dieser Version abgeschlossen wurden, steht das geplante Ende als Tag, wenn es vorbei ist.

<!-- help: Rates::Rates Rates::Surcharges Rates::WorkRoles -->
## Stundensätze

1. Öffnen Sie **Stundensätze** und wählen Sie **Neuer Satz**.
2. Wählen Sie **Gilt für**, dann **Satz pro Stunde**, **Währung** und **Ab**. Wählen Sie **Speichern**.
3. Zuerst gilt der Satz für eine einzelne Zeitbuchung, danach der genaueste Satz. Legen Sie Sätze fest, bevor Zeit freigegeben wird. Solange kein Satz für ein Projekt gilt, steht das auf seiner Seite.
4. Mit **Beenden** schließen Sie einen Satz. Bereits bewertete Zeit behält ihren Wert.
5. Ein Verkaufssatz muss über 0 liegen: Markieren Sie Arbeit, die Sie nicht berechnen, im Arbeitspaket als nicht abrechenbar. Ein Kostensatz darf 0 sein.

Eine Person kann in einem Projekt in einer anderen Rolle arbeiten als in der Firma. Der Wert der Zeit folgt dann der Rolle im Projekt, die Kosten der Rolle in der Firma.

Ein Satz kann auch für einen **Vertrag** gelten und bei Projekt, Kunde oder Vertrag nur für eine Rolle (**Nur für Rolle**). Ein Vertragssatz bewertet die Arbeitspakete, die mit dem Vertrag verknüpft sind; ein auf dem Arbeitspaket vereinbarter Preis, etwa aus einem Angebot, bleibt.

Satz in anderer Währung als das Projekt? Wählen Sie unter **Wechselkurse** **Neuer Wechselkurs**. Ein Kurs darf höchstens 31 Tage älter als der Arbeitstag sein. BAM und EUR sind fest.

Zuschläge für Samstag, Sonntag, Feiertage, Nacht- und Bereitschaftsarbeit: Öffnen Sie **Stundensätze** > **Zuschläge** und wählen Sie **Neuer Zuschlag**. Geben Sie Prozent des Satzes oder einen Betrag pro Stunde ein und für wen er gilt. Ein Feiertag ersetzt das Wochenende; Nacht und Bereitschaft kommen dazu. Zeit hat keine Uhrzeit, verwenden Sie daher für Nacht- oder Bereitschaftsarbeit ein eigenes Arbeitspaket. Geben Sie 0 ein, wenn ein Kunde keinen zahlt. Der Kunde sieht den Zuschlag im Bericht und auf der Rechnung. Feiertage kommen aus dem Modul **Abwesenheiten**, nach der Region der Person, die gearbeitet hat.

Arbeitsrollen: Öffnen Sie **Arbeitsrollen** (im Menü neben **Stundensätze** oder der gleichnamige Reiter). Jede Rolle zeigt, wer sie seit wann hat, in welchen Projekten jemand in ihr arbeitet, wie viele Arbeitspakete ihr zugewiesen sind und wo sie sonst genannt wird. Gesucht wird nach Rolle, Person oder Projekt. Wer die Rolle hat, ändern Sie mit **Neue Rolle**, **Einer Person zuweisen**, **Zu Projekt hinzufügen**, **Beenden** und **Entfernen**.

Mit **Umbenennen** ändern Sie einen Namen, mit **Stilllegen** legen Sie eine Rolle still. Eine stillgelegte Rolle kann keiner Person oder keinem Paket zugewiesen und für keinen neuen Satz genutzt werden; bereits gebuchte Zeit, Sätze und ausgestellte Rechnungen behalten sie. **Zurückholen** macht sie wieder verfügbar.

**Löschen** geht nur bei einer Rolle ohne Vergangenheit: kein Satz, keine Zeit und kein Timer, keine wiederkehrende Buchung, keine Angebotsposition und keine freigegebene Zeit einer Person, solange sie die Rolle hatte. Ihre Zuweisungen an Personen, Projekte und Arbeitspakete werden mit entfernt, nachdem Sie die Liste bestätigt haben. Ein Arbeitspaket ohne weitere Rolle steht dann allen im Projekt offen. Eine Rolle mit Vergangenheit zeigt, wo sie genannt wird; legen Sie sie stattdessen still.

Sätze beim Kunden und im Vertrag: Die Kundenseite und der Vertragsdialog zeigen je Rolle den heute gültigen Stundensatz und seine Herkunft; **Satz hinzufügen** öffnet den Dialog mit dieser Ebene. Nur wer Verkaufssätze verwaltet, sieht sie. Sätze einer einzelnen Person oder eines Arbeitspakets stehen nicht in dieser Liste.

<!-- help: Quotes::Quote -->
## Anhänge zu einem Angebot

Wählen Sie auf dem Entwurf eines Angebots unter **Anhänge** **Datei anfügen**: PDF, Bilder, Word, Excel, Text oder CSV, je bis 25 MB und höchstens 10 Dateien. Die Pfeile ändern die Reihenfolge. Das PDF des Angebots nennt ihre Namen, die E-Mail nimmt sie mit, und die Seite hinter dem Link bietet sie zum Herunterladen an. Sind sie zusammen größer als 10 MB, enthält die E-Mail nur den Link und sagt das; eine Kopie (CC, BCC) sagt dann, dass die Anlagen nicht dabei sind. Nach dem Senden sind die Anhänge nicht mehr änderbar; eine neue Version übernimmt sie, und dort können Sie sie ändern. Eine Kopie des Angebots übernimmt die Anhänge nicht, weil sie für einen anderen Kunden sein kann. Eine Datei, die der Virenscan gesperrt hat, wird weder versendet noch angeboten.

<!-- help: Quotes::Quote -->
## Auftragsbestätigung und Lieferschein

Auftragsbestätigung: Bei einem angenommenen Angebot gibt **Auftragsbestätigung erstellen** den angenommenen Positionen und der Summe eine eigene Nummer (OC-...). Sie entsteht einmal und ändert sich danach nicht; **Vorschau der Auftragsbestätigung** zeigt sie vorher. Das Nummernformat stellen Sie unter Einstellungen > Angebote ein. Der Kunde muss ein aktiver Kunde sein, kein Interessent. Der Rechnungsentwurf aus dem Angebot nennt die Bestätigung.

Lieferschein: Bei einem angenommenen Angebot übernimmt **Lieferschein erstellen** die gelieferten Mengen (vorausgefüllt ist das Offene; 0 lässt eine Position weg). Ein falscher Schein wird mit **Zurücknehmen** und Grund zurückgenommen. Er zeigt keine Preise, erhält eine eigene Nummer (DN-...) und wird auf der Rechnung aus dem Angebot genannt. Nennt ihn schon ein Rechnungsentwurf, verwerfen Sie den Entwurf, bevor Sie den Schein zurücknehmen.

<!-- help: Signoff::Signoffs -->
## Bestätigung durch den Kunden

Ist das Modul **Kundenabnahme** eingeschaltet, steht **Kundenabnahme** mit allen genehmigten Leistungsnachweisen im Menü.

1. Wählen Sie **An Kunden senden**, haken Sie die Kontakte an und senden Sie, oder wählen Sie **Link erstellen** und übergeben Sie den Link selbst.
2. Der Kunde liest den Nachweis ohne Konto, schreibt einen Kommentar oder bestätigt ihn mit seinem Namen. Sie erhalten eine Mitteilung.
3. **Verlauf** zeigt, wer wann was getan hat. IP-Adresse und Fingerabdruck des Nachweises sehen Personen mit dem Recht `signoff.view_evidence`.
4. **Zurückziehen** beendet alle Links. Ändert sich die Zeit des Nachweises, kann er nicht mehr bestätigt werden: Erstellen Sie eine neue Version und fragen Sie erneut an.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Eingangsrechnungen

Ist das Modul **Eingehende E-Rechnungen** eingeschaltet, steht **Eingangsrechnungen** im Menü. Es liest XRechnung als XML und ZUGFeRD oder Factur-X als PDF. Ein PDF ohne Rechnungsdaten wird dort abgelehnt: Erfassen Sie diese Rechnung von Hand.

1. Wählen Sie die Datei und **Hochladen**, oder lassen Sie Ihre Lieferanten an Ihr Postfach für E-Rechnungen senden.
2. Lesen Sie die Rechnung. **Bitte prüfen** nennt, was nicht aufgeht, einen Käufer, der nicht Sie sind, und eine zweite Rechnung mit derselben Nummer. Es hält Sie nie auf.
3. Prüfen Sie den Vorschlag für Projekt, Arbeitspaket und Kostenart, ändern Sie ihn oder fügen Sie Zeilen hinzu, dann wählen Sie **Kosten bestätigen**. Was Sie weglassen, gehört zu keinem Projekt.
4. Nicht für Sie? Wählen Sie **Ablehnen** und nennen Sie einen Grund. Die Datei bleibt erhalten, und bei einem Irrtum können Sie die Kosten auch später bestätigen.
5. Wurde derselbe Kauf schon als Auslage erfasst? Die Seite fragt danach. **Dieselben Kosten** heißt, im Ergebnis zählt nur die Rechnung, **Zwei Kosten**, beide zählen.

Das Projekt zeigt bestätigte Kosten als **Kosten von Lieferanten** neben den Kosten der Stunden, für alle, die Kosten sehen dürfen. Die Übersicht **Deckungsbeitrag** zählt nur Stunden. Firmen ohne Vorsteuerabzug buchen den Betrag mit Steuer, bei ausländischer Steuer tun das alle. Die Verkaufssteuer der Vereinigten Staaten gehört immer zu den Kosten.

Eine Rechnung auf Papier oder in einem einfachen PDF: Wählen Sie **Von Hand erfassen**, geben Sie Lieferant, Nummer, Datum, Fälligkeit, Währung, Gesamt ohne Steuer, Steuer (0, wenn keine anfällt) und Gesamt mit Steuer ein und fügen Sie das PDF oder ein Foto hinzu, wenn Sie es haben. Gesamt ohne Steuer plus Steuer muss Gesamt mit Steuer ergeben, sonst wird nichts gespeichert. Hat der Lieferant schon eine Rechnung mit dieser Nummer, werden Sie gewarnt und nichts wird gespeichert, bis Sie **Trotzdem speichern** drücken; im Ergebnis zählt sie weiterhin als eine Ausgabe. Das **Land des Lieferanten** entscheidet mit Ihrem Steuerstatus, ob die Steuer zu den Kosten zählt: Lassen Sie es wie in der Firmenliste, oder wählen Sie für einen ausländischen Lieferanten, der nicht in der Liste ist, dessen Land. Die Rechnung ist mit **Von Hand** gekennzeichnet und arbeitet danach wie eine empfangene. Sie lässt sich nicht ändern: Lehnen Sie eine falsche Erfassung ab und erfassen Sie sie neu. Eine Gutschrift lässt sich nicht von Hand erfassen.

Eine Rechnung zeigt **Zahlung offen** oder **Bezahlt** mit dem Tag. Eine auf der Seite des Bankkontos bestätigte Zahlung macht sie bezahlt (siehe **Bankkonten und Kontoauszüge**). Für eine Rechnung, die bar, mit Karte, von einem anderen Konto oder vor langer Zeit bezahlt wurde, wählen Sie auf der Rechnung **Als bezahlt markieren**, oder kreuzen Sie vorher mehrere in der Liste an (**Nur offene Rechnungen** zeigt, was übrig ist, das Kästchen im Kopf wählt alle). Geben Sie den **Tag der Zahlung** und bei Bedarf eine **Notiz** ein: Der ganze offene Betrag gilt als bezahlt, für alle gewählten Rechnungen oder für keine. Es wird kein Geld überwiesen, und das Ergebnis ändert sich nicht. **Zahlung zurücknehmen** auf der Rechnung öffnet sie wieder; eine Zahlung der Bank nehmen Sie auf der Seite des Bankkontos zurück. Eine bezahlte Rechnung lässt sich erst ablehnen, wenn die Zahlung zurückgenommen ist.

Eine Rechnung zählt im Ergebnis einmal: derselbe Lieferant, dieselbe Nummer (Großschreibung und Leerzeichen spielen keine Rolle), dieselbe Art und dasselbe Ausstellungsjahr. Eine Gutschrift oder eine Rechnung aus einem anderen Jahr mit dieser Nummer zählt für sich.

Ein Administrator richtet das Postfach unter **Postfach für E-Rechnungen** ein: Mailserver, Benutzername und Passwort eines Postfachs nur für Rechnungen. Neue Nachrichten werden alle 15 Minuten gelesen. An diese Adresse kann jeder schreiben: Vergleichen Sie vor dem Bezahlen die Bankverbindung.

<!-- help: Timesheets::Periods -->
## Monatsabschluss und Korrekturen

1. Öffnen Sie **Monatsabschluss** und gehen Sie zum Monat. Prüfen Sie, wie viele Einträge nicht genehmigt sind.
2. Genehmigte Zeit falsch? Wählen Sie **Korrigieren**, geben Sie **Richtige Zeit** und **Grund** ein, dann **Speichern**. Eigene Zeit können Sie nicht korrigieren. Ausnahme: Sie arbeiten allein, und in den Einstellungen ist **Ich genehmige meine Zeiten und Spesen selbst** eingeschaltet.
3. Wählen Sie **Monat sperren**. Er nimmt keine Buchungen, Änderungen oder Korrekturen mehr an.
4. Doch etwas zu ändern? Wählen Sie **Monat wieder öffnen** und nennen Sie einen **Grund**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Schnellaktionen und Statusreiter

1. Auf dem **Dashboard** öffnen die großen Schaltflächen oben (**Rechnung schreiben**, **Beleg hochladen**, **Zahlungen zuordnen**) mit einem Klick den echten Dialog oder die Seite. Sie sehen nur, was Sie nutzen dürfen. **Beleg hochladen** öffnet eine neue Auslage.
2. In **Rechnungen** zeigen die Reiter **Alle**, **Entwurf**, **Offen**, **Überfällig** und **Bezahlt**, wie viele Rechnungen sie enthalten. Ein Reiter behält Ihre Suche und die anderen Filter; **Offen** zählt auch die überfälligen.

<!-- help: Invoices::Invoices Quotes::Quotes Projects::Portfolio Work::Board -->
## Ansicht einer Liste speichern

1. Stellen Sie Filter und Reihenfolge der Rechnungen, der Angebote, des Portfolios, der Spesen zur Freigabe, der Leistungsnachweise, des Teamkalenders oder eines Boards ein, wie Sie sie brauchen.
2. Wählen Sie unter **Gespeicherte Ansichten** **Diese Ansicht speichern** und geben Sie einen Namen ein.
3. Wählen Sie, wer sie sieht: **Nur ich** oder **Alle, die diese Liste öffnen dürfen**.

Wählen Sie **Letzter Monat** oder **Dieser Monat** statt eines Monats mit Namen, dann wandert die Ansicht mit dem Kalender: Im August geöffnet, ist **Letzter Monat** der Juli. Auch ein Leistungsnachweis, dessen Zeitraum den Monat nur berührt, wird gezeigt.

Wer eine geteilte Ansicht öffnet, sieht nur, was die eigenen Rechte erlauben. **Auf die Startseite** zeigt auf der Startseite, wie viele Einträge die Ansicht heute hat, für höchstens zwölf Ansichten; Boards haben keine solche Zahl. Passt ein Filter nicht mehr, etwa weil der Kunde entfernt wurde, öffnet sich die Ansicht ohne ihn und sagt es. Ändern oder entfernen kann eine Ansicht nur, wer sie angelegt hat.

<!-- help: Dashboard -->
## Ergebnis des Zeitraums

Die Karte **Ergebnis des Zeitraums** auf dem **Dashboard** zeigt Einnahmen, Ausgaben und Ergebnis je Monat für die letzten 12 Monate, netto, in der Währung Ihrer Firma. **Als Tabelle zeigen** listet die Zahlen auf.

- **Einnahmen**: ausgestellte Rechnungen nach Ausstellungsdatum, bezahlt oder nicht. Rechnungskorrekturen und Stornos mindern den Monat, in dem sie ausgestellt wurden.
- **Ausgaben**: genehmigte Auslagen nach dem Ausgabetag, ohne die Steuer, die Sie zurückbekommen. Mit **Eingehende E-Rechnungen** auch nicht abgelehnte Lieferantenrechnungen nach ihrem Ausstellungsdatum.
- **Nicht gezählt**: Entwürfe, noch nicht genehmigte Auslagen, Beträge in anderen Währungen ohne Kurs auf dem Dokument und hier nicht erfasste Kosten wie Gehälter oder Miete. Es ist nicht der Gewinn Ihrer Buchhaltung.
- **Dieselben Kosten zweimal**: Ein Kauf, der als Auslage erfasst und als Lieferantenrechnung empfangen wurde, zählt doppelt, bis Sie die Frage auf der Seite dieser Rechnung beantworten. Gefragt wird bei einer freigegebenen Auslage mit gleichem Betrag und gleicher Währung, höchstens 10 Tage vom Rechnungstag entfernt. **Dieselben Kosten** heißt, nur die Rechnung zählt, **Zwei Kosten**, beide zählen. Die Belege ändern sich nicht, und Sie können die Antwort zurücknehmen. Nötig sind die Rechte, Eingangsrechnungen zu bearbeiten und Auslagen freizugeben.
- **Euro bei einer Firma in KM**: Eine Rechnung in Euro, die ihren Wert in KM nennt, zählt zu diesem festen Kurs, und die Karte sagt das.
- **Wer sie sieht**: nur wer Rechnungen sehen und Auslagen für die ganze Firma genehmigen darf und bei eingeschaltetem Modul auch Eingangsrechnungen sieht. Standardmäßig sind das Administratoren und Controller. Nötig sind **Rechnungen** sowie **Auslagen** oder **Eingehende E-Rechnungen**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Rechnung erstellen

1. Öffnen Sie **Rechnungen**, klicken Sie auf **Neue Rechnung** und wählen Sie **Aus Zeiten**.
2. Wählen Sie **Projekt**, **Leistung von** und **Leistung bis**, dann **Entwurf erstellen**.
3. Prüfen Sie die Positionen. Mit **Bearbeiten** fügen Sie eigene hinzu. Stunden zu einem Vertrag mit vereinbartem Preis (Festpreis, Pauschale, Wartung, Stundenpaket) bleiben weg, und der Entwurf nennt ihre Zahl: Das Vereinbarte wird mit dem Vertrag abgerechnet. Ein Leistungsnachweis ist, was der Kunde freigegeben hat, daraus bleibt nichts weg: Enthält er solche Stunden, wird der Entwurf abgelehnt und nennt den Vertrag. Erstellen Sie einen Leistungsnachweis nur für den Vertrag oder das Arbeitspaket nach Stunden.
4. Erledigen Sie alles unter **Bevor die Rechnung ausgestellt werden kann:**.
5. Wählen Sie **Rechnung ausstellen**. Bestätigen Sie mit einem Code aus Ihrer Authenticator-App; Sie kommen zum Entwurf zurück. Für weitere Rechnungen in den nächsten 5 Minuten brauchen Sie keinen neuen Code.
6. Wählen Sie erneut **Rechnung ausstellen** und bestätigen Sie. Die Rechnung erhält ihre Nummer und ändert sich nie mehr.

Vor dem Ausstellen können Sie die **Vorschau** öffnen: der Entwurf als PDF mit dem Vermerk „Entwurf“ quer über der Seite und ohne Nummer. Nichts wird gespeichert und keine Nummer verbraucht; es ist keine gültige Rechnung.

Keine Projektzeit? Wählen Sie unter **Neue Rechnung** die **Freie Rechnung**. Ein angenommenes Angebot ohne Rechnung steht unter **Aus einem Angebot**. Entwurf nicht nötig: **Mehr**, dann **Entwurf verwerfen**.

Die **Vertragsnummer** steht auf der Rechnung und in der E-Rechnung. Sie wird eingetragen, wenn alle Zeiten des Entwurfs auf einen Vertrag gebucht sind; sonst tragen Sie sie unter **Bearbeiten** ein, falls der Kunde sie braucht.

<!-- help: Invoices::Invoices Invoices::Invoice Quotes::Quote -->
## Anzahlung und Schlussrechnung

Mit einer Anzahlung verlangen Sie einen Teil, bevor die Arbeit getan ist. Vorerst können das nur Unternehmen in Bosnien und Herzegowina außerhalb des Mehrwertsteuersystems. Anderen wird sie nicht angeboten, weil die Regeln für sie noch nicht geklärt sind.

1. Wählen Sie **Neue Rechnung**, dann **Anzahlung**. Wählen Sie ein Projekt oder einen Kunden.
2. Geben Sie die vereinbarte Summe und einen Prozentsatz ein, oder nur einen Betrag. Unter **Vertrag oder Auftrag, zu dem sie gehört** nennen Sie, worum es geht.
3. Stellen Sie sie aus wie jede Rechnung: Sie erhält eine Nummer aus derselben Reihe. Erfassen Sie die Zahlung, wenn das Geld da ist.
4. Ist die Arbeit getan, schreiben Sie eine Rechnung über das Ganze. Haken Sie unter **Bearbeiten** bei **Anzahlungen abziehen** die Anzahlung an. Die Rechnung zeigt das Ganze, jede Anzahlung mit Nummer und Tag, und was noch zu zahlen ist.

Aus einem angenommenen Angebot: Wählen Sie im Angebot **Anzahlung**. Das Angebot bleibt für die Schlussrechnung offen.

- Jede Anzahlung wird einmal abgezogen, und erst, wenn sie bezahlt ist. Stornieren oder korrigieren Sie zuerst, was nicht bezahlt ist.
- Eine Anzahlung lässt sich nicht auf mehrere Rechnungen verteilen. Rechnen Sie monatlich ab, verlangen Sie höchstens so viel, wie eine Rechnung aufnimmt.
- Sie haben eine Schlussrechnung ganz gutgeschrieben und schreiben eine neue? Die alte Rechnung hält die Anzahlung noch; der Entwurf warnt Sie und sagt, wie Sie sie frei bekommen.
- Die Anzahlungen sind höher als die Schlussrechnung? Geben Sie den Unterschied zuerst mit einer Rechnungskorrektur zur Anzahlung zurück.
- Eine Anzahlung, die eine ausgestellte Rechnung abzieht, lässt sich erst nach dieser Rechnung stornieren. Danach ist die Anzahlung wieder frei.

<!-- help: Invoices::Recurring -->
## Wiederkehrende Rechnungen

Für Pauschalen, Wartung und Abonnements öffnen Sie **Rechnungen** > **Wiederkehrende Rechnungen** und klicken auf **Neue wiederkehrende Rechnung**.

1. Geben Sie Titel, Kunde, den ersten Tag des ersten Zeitraums, den Rhythmus und die Positionen ein. Der erste Tag darf in der Vergangenheit liegen: Jeder Zeitraum seither erhält einen Entwurf.
2. Wählen Sie, ob der Entwurf am Anfang des Zeitraums oder danach entsteht.
3. Entsteht ein Entwurf, erhalten Sie eine Mitteilung. Prüfen Sie ihn und stellen Sie ihn wie gewohnt aus; nichts wird von selbst ausgestellt.

Neue Preise gelten ab dem nächsten Entwurf. Zum Beenden geben Sie den letzten Tag eines Zeitraums als **Letzter Tag** ein. Konnte kein Entwurf entstehen, steht der Grund in der Liste, und Projektrack versucht es stündlich erneut. Ein Entwurf, den Sie löschen, entsteht nicht erneut.

Entsteht der Entwurf am Anfang des Zeitraums, rechnen Sie im Voraus ab. Die Vorschau sagt das, und die Rechnung lässt sich sofort ausstellen. Ob die Steuer mit der Rechnung oder mit der Zahlung entsteht, hängt vom Land ab: Fragen Sie einmal Ihre Steuerberatung.

**Retainer- und Wartungsverträge:** Am Projekt füllt **Monatsrechnung einrichten** neben dem Vertrag den Dialog mit Kunde, Vertragsnummer und Daten aus; den Betrag tragen Sie ein. Unter **Wiederkehrende Rechnungen** sehen Sie auch, welche aktiven Verträge noch keine haben. Für einen Zeitraum, der vor dem Vertrag beginnt oder über sein Ende hinausgeht, entsteht kein Entwurf. Ein geschlossener Vertrag erhält nur Entwürfe für Zeiträume bis zu seinem Enddatum, ohne Enddatum keine. Der Grund steht an der wiederkehrenden Rechnung. Ein Entwurf aus Zeit weist darauf hin, wenn sein Vertrag schon so abgerechnet wird.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Versand, E-Rechnung, Zahlung

1. Laden Sie das **PDF** herunter. Bei **ZUGFeRD** steckt das XML darin. **XRechnung** ergänzt die Schaltfläche **XML**. **Vorschau** öffnet dasselbe Dokument in einem Fenster über der Seite; wo der Browser es nicht anzeigen kann (viele Telefone), bietet das Fenster den Download an. Es gibt sie auch bei Angeboten, Statusberichten, Leistungsnachweisen und Mahnungen.
2. Wählen Sie **Per E-Mail senden**. Die Rechnungsempfänger sind angehakt; ergänzen Sie bei Bedarf weitere Adressen, Kopien, Betreff, Nachricht oder eine zusätzliche Datei (bis 10 MB). Jede Adresse erhält eine eigene Mail. **Per E-Mail gesendet** zeigt den Stand, **Erneut senden** wiederholt eine fehlgeschlagene Mail. Bei XRechnung wird auch das XML angehängt. Eine Adresse, die kein Kontakt des Kunden ist und noch nie eine Rechnung von ihm erhalten hat, wird genannt, bevor etwas hinausgeht: Prüfen Sie sie, haken Sie **Die Adressen stimmen** an und senden Sie erneut; Projektrack kann auch nach Ihrem Passwort oder Code fragen.
3. Wählen Sie **Zahlung erfassen** und geben Sie **Betrag** und **Datum** ein. Teilzahlungen sind möglich.
4. **Offene Posten** zeigt, was unbezahlt ist, mit Tagen Verzug.

Unter **Einstellungen**, **Rechnungen** legt die Firma fest, nach wie vielen Monaten Text und Zusatzdatei versendeter Rechnungen gelöscht werden. Ohne Angabe wird nichts gelöscht; die Rechnung und wann sie an wen ging bleiben immer.

XRechnung braucht **Leitweg-ID** und E-Mail-Kontakt des Kunden sowie Ihre Kontaktdaten und **IBAN** in den Einstellungen. Vor dem Ausstellen prüft Projektrack Summen, Steuer, Einheiten und Adressen der E-Rechnung nach den Regeln des Formats. Was nicht stimmt, steht in Worten unter **Bevor die Rechnung ausgestellt werden kann:**, und **Beheben** führt an die richtige Stelle. **Prüfungen der E-Rechnung** nennt, was geprüft wird; hat Ihr Server auch die amtlichen Regeln, fragt **Jetzt prüfen** sie sofort, und eine Rechnung, die sie ablehnen, wird nicht ausgestellt. Hat die amtliche Prüfung nicht geantwortet, sagt das die ausgestellte Rechnung, nur für Ihre Firma. Ein einfaches PDF wird so nicht geprüft.

Der Editor des Entwurfs (**Bearbeiten**) ist eine eigene Seite. Er ändert alles auf einmal, zeigt daneben schon beim Tippen, wie die Rechnung gedruckt aussieht (auf schmalen Bildschirmen als zweiten Schritt), ohne etwas zu speichern, und speichert es in einem Zug: Zeitraum, Positionen, Einleitung und Schlusstext (Vorgabe ist das Rechnungsdesign), einen Rabatt auf den ganzen Entwurf, Bestellnummer und Lieferadresse sowie Ihre eigenen Felder. **Entwurf speichern** behält die Änderungen, **Abschließen** speichert sie und führt weiter zum Ausstellen der Rechnung, und beim Verlassen mit nicht gespeicherten Änderungen wird zuerst gefragt. Ein Rabatt kann auch je Position stehen (**Rabatt %**). Die **Interne Notiz** ist nur für Ihr Team und auch später änderbar. Über der Liste können Sie suchen, filtern, sortieren und **CSV exportieren**. **Zahlungsziel (Tage)** bleibt leer, wenn das des Kunden gilt; geben Sie eine Zahl ein oder wählen Sie den Tag unter **Fällig am, wenn heute ausgestellt**, beide Felder bleiben im Gleichschritt. Die Fälligkeit der Rechnung zählt in Kalendertagen ab dem Ausstellungstag. Entwürfe aus Zeiten, einem Bericht, einem Angebot oder einer wiederkehrenden Rechnung beginnen mit dem Zahlungsziel des Kunden.

Unter den Positionen zeigt der Editor **Netto**, die Steuer je Satz und **Brutto**, mit dem **Rabatt**, wenn es einen gibt, kurz nachdem Sie aufhören zu tippen. Solange eine Position unvollständig ist, bleibt die letzte Summe grau stehen. Gespeichert wird dabei nichts, und über die Steuer wird beim Ausstellen entschieden. Lässt sich die Steuer noch nicht bestimmen, steht dort der Grund statt Steuer und Summe.

Bei einem Kunden, der Rechnungen in einem Portal oder auf Papier erhält, steht neben der E-Mail **Als im Portal übergeben vermerken** oder **Als auf Papier versandt vermerken**. Laden Sie die Datei herunter, übergeben Sie sie selbst und vermerken Sie den Tag und die Nummer des Belegs. Verschickt wird dadurch nichts. Bei XRechnung übergeben Sie die XML-Datei: Sie ist die Rechnung. Die Mahnungen sagen, wenn keine Zustellung vermerkt ist: Mit einem Nachweis beginnen Sie sicherer.

<!-- help: Dunning::Dunning -->
## An überfällige Rechnungen erinnern

Ist das Modul **Mahnwesen** aktiv, zeigt das Menü **Mahnungen**.

1. **Überfällige Rechnungen** zeigt zu jeder die letzte und die nächste Mahnung. Auswählen können Sie die, deren nächste Mahnung fällig ist.
2. Klicken Sie auf **Erstellen und senden**: Die Kontakte, die Rechnungen erhalten, bekommen das Schreiben und die Rechnung. Mit **Nur erstellen** laden Sie das PDF unter **Erstellte Mahnungen** herunter und versenden es selbst. Ist eine Adresse für den Kunden neu, nennt die Seite sie: prüfen, anhaken und noch einmal senden.
3. Strittig? Klicken Sie auf **Anhalten** und geben Sie einen Grund ein. Bis zu diesem Tag, oder bis Sie auf **Wieder freigeben** klicken, geht keine Mahnung hinaus.

Tragen Sie zuerst Zahlungen ein: Die Mahnung verlangt, was in diesem Moment offen ist. Eine erstellte Mahnung ändert sich nie.

Gebühr und Zinsen verlangt nur das Schreiben, die Rechnung ändert sich nicht: **Offene Posten** zeigt daher nur den Rechnungsbetrag. Was dafür eingeht, buchen Sie in Ihrer Buchhaltung. Zinsen laufen nach dem letzten Zahlungstag; fällt er auf ein Wochenende oder einen Feiertag, gilt der nächste Werktag. Privatkunden haben in den Mahnstufen einen eigenen Zinssatz: ohne ihn werden von ihnen keine Zinsen verlangt.

<!-- help: Invoices::Invoice -->
## Stornieren

1. Öffnen Sie die ausgestellte Rechnung und wählen Sie **Rechnung stornieren**. Bestätigen Sie mit einem Code aus Ihrer Authenticator-App.
2. Ein Storno mit eigener Nummer wird ausgestellt. Die Zeit ist wieder abrechenbar.
3. Zahlung erfasst? Gleichen Sie sie zuerst mit einer negativen Zahlung aus: **Zahlung erfassen** steht auch an einer bezahlten Rechnung.

<!-- help: Invoices::Invoice -->
## Korrigieren, kopieren und Währung

1. Eine ausgestellte Rechnung wird nie geändert. Wählen Sie **Korrigieren** und bestätigen Sie mit einem Code aus Ihrer Authenticator-App: Die Rechnung wird durch ein Storno mit eigener Nummer storniert, und ein neuer Entwurf mit ihren Positionen öffnet sich. Korrigieren Sie den Entwurf und stellen Sie ihn aus. Zeiten und Leistungsnachweis bleiben beim neuen Entwurf, der die ersetzte Rechnung nennt; verwerfen Sie den Entwurf, sind sie wieder abrechenbar.
2. **Kopieren** erstellt aus jeder Rechnung einen neuen Entwurf mit demselben Kunden und denselben Positionen, als Vorlage. Der Entwurf ist bis zur Ausstellung änderbar. Zeitpositionen behalten ihren Betrag auf den Cent, bis Sie Stunden, Preis oder Rabatt ändern.
3. Wählen Sie auf einem Entwurf mit manuellen Positionen die **Währung** (BAM, EUR oder USD): Jeder Preis wird zum heutigen Wechselkurs umgerechnet. BAM und EUR haben den festen Kurs 1,95583; für USD erfassen Sie den Kurs zuerst unter **Sätze** > **Wechselkurse**. Die Frage zeigt den Kurs, seinen Tag und die Summe vorher und nachher. Der Kurs steht mit seinem Tag auf der Rechnung. Eine Position, deren Preis Sie seither nicht geändert haben, bekommt genau ihren früheren Preis zurück, wenn Sie zur ersten Währung zurückkehren; gilt das für alle, steht kein Kurs auf der Rechnung. Ein Entwurf aus Zeiten oder einem Leistungsnachweis behält die Währung seines Projekts; kopieren Sie ihn, um die Währung zu ändern. Auch ein Entwurf mit Auslagen, einer Anzahlung oder aus einer Bestellung behält seine Währung, und die Seite sagt, warum. Einen Preis, der in einem Angebot oder einer wiederkehrenden Rechnung vereinbart wurde, können Sie umrechnen, die Seite schlägt es aber nicht vor.

<!-- help: Rates::Rates Rates::Margin -->
## Sätze einer Rolle und einer Buchung

1. Ein Projektsatz kann nur für eine Rolle gelten: unter **Nur für Rolle** die Rolle wählen. Personen in dieser Rolle erhalten ihn vor dem Satz für alle derselben Ebene.
2. Eine Rolle endet an einem Tag: Zeit danach nimmt die Sätze ohne die Rolle.
3. Mit dem Recht für Buchungssätze erhält eine Zeitbuchung vor der Freigabe einen eigenen Satz. Nach der Freigabe ist ihr Wert eingefroren. Der Satz gilt für die Minuten, die Sie gesehen haben. Kommen später Minuten zur Buchung hinzu, endet er, und der übliche Satz gilt wieder; weniger Minuten oder ein anderer Text ändern ihn nicht. Prüfen Sie die Buchung vor der Freigabe und setzen Sie den Satz neu, wenn er für alle Minuten gelten soll. Wer den Satz gesetzt hat, bekommt eine Nachricht, und das Prüfprotokoll behält den alten. Bei genehmigter Zeit ist es anders: Wird sie später korrigiert, behalten alle ihre Minuten den Satz, mit dem sie genehmigt wurde, auch einen von Hand gesetzten.
4. **Deckungsbeitrag** zeigt Wert, Kosten und Marge jeder Buchung unter **Je Buchung**.
5. Die Seite eines Projekts zeigt die **Marge** jedes Vertrags und Arbeitspakets, als Betrag und in Prozent, für alle, die Stundensätze und Kosten sehen dürfen: Verkaufswert abzüglich Kosten und Rechnungen von Lieferanten. Bei Festpreis, Pauschale, Wartung und Stundenpaket zählt stattdessen, was bisher berechnet wurde. Eine frei geschriebene Rechnung ohne Projekt zählt, wenn auf ihr die Vertragsnummer steht. Solange Zeit ohne Wert oder ohne Kosten vorliegt, ist die Marge "nicht bekannt", und die Seite sagt, wie viele Einträge fehlen. **Plan und Ist** oben auf der Seite zählt alles für das Projekt zusammen.
6. Auslagen, die der Kunde nicht zahlt, stehen neben den Kosten des Projekts, nicht darin. Sollen sie zählen, tragen Sie unter **Verwaltung** > **Einstellungen** > **Projekte** den ersten Tag ein, zum Beispiel 2027-01-01: Frühere bleiben daneben, Margen von vor diesem Tag ändern sich also nicht.

<!-- help: Rates::Rates -->
## Mehrere Rollen einer Person in einem Projekt

1. Öffnen Sie **Stundensätze**, suchen Sie **Rollen in Projekten** und wählen Sie **Zu Projekt hinzufügen**. Wählen Sie Person, Projekt und Rolle. Wiederholen Sie das für jede Rolle, in der die Person in diesem Projekt arbeitet.
2. Geben Sie jeder Rolle ihren Preis mit **Neuer Stundensatz**: Wählen Sie unter **Gilt für** das Projekt und unter **Nur für Rolle** die Rolle. Eine Rolle ohne Satz zeigt **Kein Satz für diese Rolle: es gelten die übrigen Sätze**.
3. Die Person bucht nun in einer Zeile je Rolle. Die Rolle bleibt an der Buchung, wer genehmigt, sieht sie, und der Leistungsnachweis und die Zeile einer Rechnung aus Zeit tragen sie.
4. Die erste Rolle in der Liste ist die Hauptrolle. Sie gilt, wo keine Rolle gewählt ist: bei Zeit aus einem Vorgang, bei wiederkehrenden Buchungen, bei Zeit ohne Netz und bei Zeit, die gebucht wurde, bevor die Rollen vergeben waren.
5. **Entfernen** nimmt eine Rolle weg. Gebuchte Zeit behält sie, aber neue Zeit lässt sich darin nicht mehr buchen.

Rundung und Mindestabrechnung zählen einmal je Person, Arbeitspaket, Rolle, Tag und Vertrag, weil jede Rolle eine Zeile mit eigenem Preis ist.

## Vier-Augen-Prüfung: eine zweite Person gibt frei

Hat Ihre Firma einen Betrag festgelegt, geht ein Angebot oder eine Rechnung ab diesem Betrag erst hinaus, wenn eine zweite Person sie freigegeben hat. Darunter ändert sich nichts.

1. Wählen Sie am Entwurf unter **Vier-Augen-Prüfung** **Um Freigabe bitten**. Alle, die freigeben dürfen, bekommen einen Hinweis und sehen es auf ihrer Startseite.
2. Die andere Person öffnet den Entwurf und wählt **Freigeben**, oder **Ablehnen** mit einem Grund. Niemand gibt frei, was er geschrieben, geändert oder wofür er um Freigabe gebeten hat; bei einem Angebot gilt das für alle seine Versionen. Haben alle mit diesem Recht am Entwurf gearbeitet, gibt ein Administrator einer weiteren Person das Recht.
3. Nach der Freigabe senden Sie das Angebot oder stellen die Rechnung aus wie immer. Erst dann bekommt die Rechnung ihre Nummer.

Eine Freigabe gilt genau für das, was gezeigt wurde. Ändert sich ein Preis, ein Text, der Steuerfall oder die Fälligkeit, bitten Sie noch einmal. Nur die Nummer des Fiskalbelegs darf danach ergänzt werden. Jede Freigabe gilt einmal. Sie läuft nicht ab und lässt sich nicht zurücknehmen: Überlegen Sie es sich anders, sagen Sie es der Person, die sendet, oder ändern Sie den Entwurf. Nach einer Ablehnung kann für denselben Entwurf erneut gefragt werden, auch jemand anderes; der Verlauf zeigt beide Antworten.

Die Freigabe sagt, dass eine zweite Person das Dokument angesehen hat. Sie ist keine rechtliche oder steuerliche Prüfung.

Bei einem Angebot zählt alles, was der Kunde wählen könnte, ohne Steuer. Bei einer Rechnung zählt der Betrag mit Steuer vor dem Abzug von Anzahlungen. In einer Währung ohne Kurs aus den letzten 31 Tagen ist die Freigabe immer nötig. Vor dem Vergleich wird der Betrag gerundet wie auf dem Dokument.

**Rabatte sieht der Betrag nicht.** Es zählt der Betrag nach allen Rabatten. Eine Rechnung über 10.000,00 mit 100 % Rabatt ergibt 0,00 und braucht keine Freigabe, ebenso eine mit einer Position von 10.000,00 und einer von -9.500,00. Will Ihre Firma bei großen Rabatten eine Vier-Augen-Prüfung, vereinbaren Sie das: Die Software fragt nicht danach.

Die Beträge in einer Regel und in der Vier-Augen-Prüfung sind nicht immer dieselben:

| Dokument | In der Bedingung einer Regel | In der Vier-Augen-Prüfung |
|---|---|---|
| Schlussrechnung über 2.340,00, Anzahlung von 1.170,00 abgezogen | 1.170,00 | 2.340,00 |
| Gesendetes Angebot über 3.000,00 mit einer Option von 2.000,00 | 3.000,00 | 5.000,00 |

Ein Angebot wird ohne Steuer gemessen, eine Rechnung mit Steuer. Gilt für beide der Betrag 1.000,00, braucht ein Angebot über 900,00 keine Freigabe, seine Rechnung über 1.053,00 aber schon.

Ab dem Betrag brauchen sie auch Stornos, Korrekturen und Rechnungskorrekturen: Das Fenster sagt es und bietet **Um Freigabe bitten** an. Nach der Freigabe wiederholen Sie es mit demselben Grund und denselben Beträgen. Die Rechnungskorrekturen einer Rechnung zählen zusammen: Ab der, die mit den früheren den Betrag erreicht, braucht jede eine Freigabe.

Eine wiederkehrende Rechnung wartet als Entwurf, und wer freigeben darf, wird sofort gefragt. Was vor dem Einschalten ausgestellt wurde, bleibt, wie es ist.

<!-- help: Invoices::Invoice -->
## Vor dem Ausstellen, Nummern und Rechnungskorrekturen

1. Der Entwurf zeigt **Bitte vor dem Ausstellen prüfen:**, wenn das Steuerland von der Rechnungsadresse abweicht oder Zeit auf dem Entwurf nach dem Erstellen korrigiert wurde. Für eine Korrektur den Entwurf neu erstellen. Er sagt auch, wenn das Register die USt-IdNr. auf dieser Rechnung als nicht gültig gemeldet hat oder unter einem anderen Namen führt oder, solange die Prüfung eingeschaltet ist, wenn ein Unternehmen aus einem anderen EU-Land in den letzten 30 Tagen nicht geprüft wurde. Ausstellen können Sie trotzdem.
2. **Rechnung ausstellen** stellt genau das aus, was Sie gesehen haben. Hat sich inzwischen etwas geändert, bittet der Entwurf um einen neuen Blick.
3. Ein Entwurf wird in der Dokumentsprache ausgestellt, die der Kunde in diesem Moment hat.
4. In den Einstellungen der Rechnungsstellung **Präfix der Rechnungsnummer** und **Erste Rechnungsnummer** (ohne eigenes Jahr nur vor der ersten Rechnung) setzen, ebenso für Stornos. Ohne eigenes Format müssen sich die beiden Präfixe unterscheiden, und ein Präfix, das die andere Reihe in diesem Jahr schon genutzt hat, wird abgelehnt. Um eine Reihe aus einem anderen System fortzusetzen, das **Jahr der ersten Nummern** (dieses oder das nächste) zu den ersten Nummern eintragen: Sie gelten nur für dieses Jahr, für Rechnungen und Stornos gleich, und lassen sich nicht mehr ändern, sobald eine Nummer dieses Jahres vergeben ist. Sind Nummern vergeben, wird eine neue erste Nummer ohne Jahr abgelehnt, weil sie nichts bewirken würde. Das **Format der Rechnungsnummern** (und der Stornos) besteht aus `{prefix}`, `{year}` oder `{yy}` und `{number}` oder `{number:3}` (mindestens drei Ziffern), verbunden durch `-`, `/` oder nichts, zum Beispiel ergibt `{prefix}-{year}-{number:3}` RE-2026-003. Das Jahr ist Pflicht, die Nummern beginnen jedes Jahr neu. Ein neues Format gilt für später ausgestellte Dokumente; ausgestellte behalten ihre Nummer. Angebote haben eigenes Präfix, Format und erste Nummer in den Einstellungen der Angebote. Ein `/` in einer Nummer wird im Dateinamen zu `-`. Projektrack stellt sicher, dass innerhalb eines Jahres keine Nummer doppelt vergeben und keine übersprungen wird; die Nummern Ihres früheren Systems kann es nicht prüfen. Fragen Sie vor einer Formatänderung mitten im Jahr Ihre Buchhaltung.
5. Eine falsche Rechnungskorrektur: öffnen, **Rechnungskorrektur zurücknehmen** wählen und den Grund angeben. Eine Stornierung mit eigener Nummer nimmt sie zurück; nichts wird gelöscht. Die Rechnung ist wieder offen. Eine vollständig gutgeschriebene Rechnung zeigt **Vollständig gutgeschrieben**.
6. Jedes ausgestellte Dokument lässt sich als **Word** herunterladen. Die Word-Datei ist eine Kopie und sagt das unter ihrem Titel; das PDF oder die E-Rechnung bleibt das maßgebliche Dokument.
7. Aussteller aus Bosnien und Herzegowina: ohne die **Nummer des Fiskalbelegs** (BF) kann keine Rechnung ausgestellt werden. Tragen Sie sie mit der gleichnamigen Schaltfläche auf dem Entwurf ein. Die rechtlichen Hinweise erscheinen auf Englisch und Bosnisch, auf einem deutschen Dokument auf Deutsch und Bosnisch.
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

Bei einem angenommenen Angebot erzeugt **Rechnung erstellen** einen Entwurf mit denselben Positionen und Rabatten; mit Projekt werden Stunden aus gebuchter Zeit abgerechnet. Wenn Sie die Zusage eines versendeten Angebots eintragen, erledigt **Rechnungsentwurf gleich mit anlegen** beides in einem Schritt: Sie nennen die zusagende Person und den Tag, der Entwurf öffnet sich, und ein Interessent wird zum Kunden. Lässt sich der Entwurf nicht anlegen, wird nichts gespeichert und der Grund angezeigt.

<!-- help: Bank::Accounts Bank::Account -->
## Bankkonten und Kontoauszüge

Öffnen Sie **Bank** (schalten Sie das Modul zuvor ein).

1. Wählen Sie **Neues Konto**, geben Sie Name und Währung sowie die IBAN ein (oder die inländische Kontonummer, wenn es keine IBAN gibt). Die IBAN wird an ihren Ziffern geprüft und verschlüsselt gespeichert.
2. Öffnen Sie das Konto und wählen Sie **Kontoauszug importieren**. Nehmen Sie die Auszugsdatei aus Ihrem Online-Banking im Format CAMT.053 (XML) oder MT940, bis 10 MB.
3. Die Umsätze erscheinen so, wie die Bank sie gemeldet hat. Sie können danach nicht geändert oder gelöscht werden. Eine zweimal importierte Datei fügt nichts hinzu; zwei gleiche Zahlungen desselben Tages bleiben zwei.
4. Eine Datei wird mit Begründung abgelehnt, wenn sie kein Kontoauszug ist, zu einem anderen Konto oder einer anderen Währung gehört, einen schon importierten Auszug überschneidet oder nicht an den Saldo des vorherigen oder nächsten Auszugs anschließt. Importieren Sie zuerst den fehlenden Auszug.

Nur Administratoren und Controller sehen diese Seite: Kontoauszüge zeigen private Zahlungen. CSV-Dateien: Bietet Ihre Bank weder CAMT.053 noch MT940, importieren Sie deren CSV-Datei. Wählen Sie die Datei und dann einmal, welche Spalte das Datum, den Betrag (oder Eingang und Ausgang in zwei Spalten), den Verwendungszweck und den Namen der Gegenseite enthält, dazu das Datumsformat und das Dezimalzeichen. Die Wahl wird für das Konto gemerkt. Eine CSV-Datei hat keine Salden und gilt daher als ungeprüft; ein Eintrag, der in zwei überlappenden CSV-Dateien steht, wird einmal übernommen. Eine CSV-Datei darf einen Auszug mit Salden nicht überlappen.

Zuordnung: Zu jeder eingegangenen Zahlung schlägt die Seite die Rechnung vor, die sie am wahrscheinlichsten bezahlt: **Eindeutig**, wenn die Rechnungsnummer im Verwendungszweck steht und der Betrag dem offenen entspricht, **Nummer stimmt**, wenn der Betrag abweicht (Teilzahlung), **Nur der Betrag stimmt**, wenn genau eine offene Rechnung diesen Betrag hat. Der Vorschlag steht direkt unter seiner Zahlung. Nichts wird gebucht, bevor Sie **Bestätigen** drücken; die Zahlung wird dann mit dem Bankdatum auf der Rechnung erfasst. Eine Zahlung über dem offenen Betrag lässt den Rest nicht zugeordnet. **Zurücknehmen** bucht eine negative Zahlung; beide bleiben in der Historie. Nötig sind das Recht zur Zuordnung und das Recht, Zahlungen auf Rechnungen zu erfassen. Zahlungen in einer anderen Währung als die Rechnung werden nicht zugeordnet. **Von Hand aufteilen** bei einer offenen oder teilweise zugeordneten eingegangenen Zahlung lässt Sie nach Nummer oder Kunde eine oder mehrere offene Rechnungen in der Kontowährung wählen und je einen Betrag eingeben; die Seite zeigt, was von der Zahlung übrig bleibt, und **Bestätigen** bucht alles oder nichts.

BAM und EUR: Eine Zahlung in einer der beiden Währungen kann eine Rechnung in der anderen zum festen Kurs 1 EUR = 1,95583 BAM bezahlen. Vorgeschlagen wird sie nur, wenn der Verwendungszweck die Rechnungsnummer nennt (sonst **Von Hand aufteilen**), mit Kurs und Buchungstag angezeigt und einzeln bestätigt, nie zusammen mit anderen. Entspricht die Zahlung dem umgerechneten offenen Betrag, ist die Rechnung bezahlt; ist sie höher, ist die Rechnung bezahlt und der Rest der Zahlung bleibt nicht zugeordnet; ist sie niedriger, wird sie umgerechnet und lässt immer mindestens 0,01 offen. Nichts wird ausgebucht, und weder Kursdifferenzen noch Bankgebühren werden gebucht. Andere Währungen werden nicht zugeordnet.

Sind zwei oder mehr Vorschläge **Eindeutig**, zeigt **Mehrere bestätigen** sie als Liste mit der Summe; **Buchen** erfasst dann jede Zahlung für sich. Was sich inzwischen geändert hat, wird nicht gebucht, und die Meldung nennt die Anzahl; zwei Zahlungen für eine Rechnung stehen nie in der Liste. Nennt die Bank das Konto des Zahlers, setzen Sie vor dem Bestätigen den Haken bei **Diesen Zahler als diesen Kunden merken**: eine spätere Zahlung von diesem Konto wird dann für die einzige offene Rechnung dieses Kunden mit demselben Betrag vorgeschlagen (**Gemerkter Zahler**), auch wenn ein anderer Kunde eine Rechnung über diesen Betrag hat. Es bleibt ein Vorschlag: prüfen und bestätigen. **Gemerkten Zahler vergessen** an einer solchen Zahlung oder **Zurücknehmen** der Zuordnung, aus der er gelernt wurde, entfernt ihn. CSV-Dateien nennen kein Zahlerkonto.

Auslagen erstatten: Jede Person speichert ihr Konto für die Erstattung (Auslagen, **Konto für die Erstattung**; das Passwort wird verlangt, die IBAN wird verschlüsselt gespeichert und nur mit den letzten vier Zeichen gezeigt). Auf der Seite des Bankkontos listet der Bereich **Überweisungsdatei für Auslagen** die Personen mit genehmigten, noch nicht erstatteten Auslagen. Wählen Sie sie und den Tag und erstellen Sie die Datei: eine SEPA-Überweisungsdatei für ein EUR-Konto (nur für Konten im SEPA-Raum), eine einfache Liste für eine andere Währung. Es wird nichts gesendet und nichts als bezahlt markiert: Die Auslagen bleiben offen, bis die Zahlung im Kontoauszug zu sehen ist; erstellen Sie deshalb keine zweite Datei für dieselben Personen. Ein in den letzten 7 Tagen geändertes Konto ist markiert: Prüfen Sie es mit der Person, bevor Sie zahlen. Eine Person, deren offene Auslagen schon in einer früheren Datei stehen, ist mit deren Datum markiert, und beim Auswählen erscheint eine Warnung; die Datei kann trotzdem erstellt werden.

Vom Konto bezahlte Auslagen: Für abgeflossenes Geld schlägt die Seite die genehmigten Auslagen einer Person vor, die es erstattet: alles Offene, das beim Erstellen der Überweisungsdatei Offene oder eine einzelne Auslage mit genau diesem Betrag. Die Summe muss auf den Cent stimmen und in der Währung des Kontos sein. **Eindeutig** heißt, das Geld ging auf das Konto, das die Person gespeichert hat; **Name und Betrag stimmen** und **Nur der Betrag stimmt** sind zu prüfen. Nichts wird markiert, bevor Sie **Als erstattet markieren** drücken; die Auslagen erhalten dann den Buchungstag der Bank. **Zurücknehmen** öffnet sie wieder, beides bleibt in der Historie. Nötig sind das Recht zum Zuordnen und das Recht, Auslagen für die ganze Firma zu genehmigen; eigene Auslagen werden Ihnen nie vorgeschlagen. Bucht Ihre Bank mehrere Überweisungen als eine Summe, markieren Sie diese Auslagen unter **Genehmigungen** als erstattet.

Vom Konto bezahlte Lieferantenrechnungen (nötig ist **Eingehende E-Rechnungen**): Nennt eine abgeflossene Zahlung die Nummer einer unbezahlten Lieferantenrechnung und ist sie genau deren offener Betrag in der Währung des Kontos, schlägt die Seite diese Rechnung vor. Der Betrag allein schlägt nichts vor, und passen zwei Rechnungen oder ist dieselbe Rechnung über eine andere Erfassung schon bezahlt, wird keine vorgeschlagen. **Als bezahlt markieren** setzt die Rechnung mit dem Buchungstag der Bank auf bezahlt; **Zurücknehmen** öffnet sie wieder, beide Einträge bleiben. Nötig sind das Recht zum Zuordnen und das Recht, Eingangsrechnungen zuzuordnen. Teilzahlungen, eine Zahlung für mehrere Rechnungen und Zahlungen in einer anderen Währung werden noch nicht zugeordnet.

Die Originaldatei eines Kontoauszugs kann in der Liste der Auszüge geladen werden (**Originaldatei**); das Passwort wird verlangt, der Abruf wird im Protokoll vermerkt.

Belege: Auf dem Konto hängt **Beleg hinzufügen** ein PDF oder Foto (bis 10 MB) an einen Umsatz; er wird aufbewahrt und kann nicht entfernt werden. **Nur Zahlungen ohne Beleg** zeigt die Ausgänge, die noch keinen haben. Zum Öffnen eines Belegs wird Ihr Passwort verlangt.

<!-- help: Bank::Cash -->
## Kassenbuch

1. Öffnen Sie **Kassenbuch** im Menü oder den Reiter **Kassenbuch** auf der Seite Bank. **Aktueller Bestand** ist das, was in der Kasse liegen sollte.
2. **Neue Buchung**: Tag, **Einnahme** oder **Ausgabe**, Betrag, Belegnummer und Verwendungszweck eingeben. Der Tag darf nicht in der Zukunft liegen.
3. Der Bestand steht nach jeder Buchung und fällt nie unter null: Eine Buchung, die ihn darunter brächte, auch eine rückdatierte, wird abgelehnt. Innerhalb eines Tages zählen die Buchungen in der Reihenfolge der Erfassung.
4. Ein Fehler wird weder geändert noch gelöscht. **Korrigieren** fragt nach dem Grund, schreibt eine Stornobuchung und auf Wunsch die richtige Buchung. Alle bleiben stehen. Die Stornobuchung trägt den Tag der ersten Buchung, oder heute, wenn dieser Monat abgeschlossen ist.
5. Ist ein Monat vorbei, bewahrt **Monat abschließen** seinen Bericht (Anfangsbestand, Buchungen, Endbestand) mit einem Prüfwert auf. Danach kann nichts mehr in diesen Monat oder davor datiert werden, und das lässt sich nicht rückgängig machen. Monate mit Buchungen werden der Reihe nach abgeschlossen.
6. **CSV exportieren** und **PDF exportieren** liefern den gezeigten Monat; Ihr Passwort wird abgefragt. Ein nicht abgeschlossener Monat ist im PDF so gekennzeichnet.

Es gibt ein Kassenbuch, in der Währung des Unternehmens. Zum Schreiben braucht es das Recht, das Kassenbuch zu führen (Administrator und Controlling); wer die Bank sehen darf, darf es lesen.

<!-- help: Invoices::Catalog Invoices::Invoice -->
## Gespeicherte Texte und Produkte

Gespeicherte Texte: Im Editor eines Entwurfs speichert **Als Baustein speichern** den Einleitungs- oder Schlusstext unter einem Namen für die Sprache der Rechnung, **Gespeicherten Text einfügen** kopiert ihn ins Feld. Der Text ist eine Kopie: Ein geänderter oder entfernter Baustein ändert nie ein Dokument. Dieselben gespeicherten Texte stehen im Editor eines Angebots zur Verfügung, in der Sprache des Kunden, für Personen, die auch Rechnungen anlegen dürfen. Der Stift neben einem Baustein benennt ihn um oder ändert seinen Text. Bausteine gibt es auch für die interne Notiz eines Entwurfs; die Notiz wird nie gedruckt.

Produkte und Leistungen: Unter **Rechnungen › Produkte und Leistungen** pflegen Sie Positionen mit Text, Einheit, Nettopreis, Währung, Sprache und Steuerklasse. Im Editor eines Entwurfs fügt **Zeile aus dem Katalog hinzufügen** eine Zeile mit diesen Werten ein. Die Zeile ist eine Kopie: Eine spätere Änderung oder Entfernung im Katalog ändert nie einen Entwurf oder ein ausgestelltes Dokument.

Der Editor eines Angebots bietet dieselbe Auswahl **Zeile aus dem Katalog hinzufügen**, mit den Einträgen in der Währung des Angebots und der Sprache des Kunden, für Personen, die auch Rechnungen anlegen dürfen. Die Position ist eine Kopie und merkt sich, aus welchem Eintrag sie stammt; Einträge mit negativem Preis werden dort nicht angeboten.

Auf der Seite des Katalogs liefert **CSV exportieren** alle Einträge als Datei (UTF-8, Semikolon). **CSV importieren** fügt Einträge aus einer solchen Datei mit den Spalten name, description, unit (piece, hour, day, flat), unit_price, currency, locale und rate_class hinzu, höchstens 2 MB und 1.000 Zeilen. **Datei prüfen** zeigt zuerst die Fehler je Zeile. Es werden alle Zeilen importiert oder keine. Ein Import fügt nur hinzu: Eine Zeile, deren Name, Sprache und Währung schon im Katalog stehen, ist ein Fehler; bestehende Einträge ändern Sie auf der Seite.

Lagerbestand: Haken Sie im Dialog eines Eintrags **Bestand dieses Eintrags führen** an. Der Bestand steht in der Liste; wählen Sie die Zahl, um die Bewegungen zu sehen und **Wareneingang** oder **Korrektur** zu buchen (eine Korrektur darf negativ sein und braucht einen Grund). Eine Bewegung wird nie geändert oder gelöscht: Einen Fehler nehmen Sie mit einer Korrektur zurück.

Ein Lieferschein senkt den Bestand seiner Positionen, die aus einem solchen Eintrag übernommen wurden, und das Zurücknehmen des Lieferscheins bucht die Ware zurück. Ein Lieferschein oder eine Korrektur, die den Bestand unter null bringen würde, wird abgelehnt, außer beim Eintrag ist **Der Bestand darf unter null gehen** angehakt (standardmäßig aus). Die Menge einer Position wird so gebucht, wie sie dasteht; behalten Sie dort deshalb die Einheit des Eintrags. Ein Eintrag mit Bewegungen kann nicht entfernt werden; schalten Sie seinen Bestand aus, wenn Sie ihn nicht mehr zählen.

<!-- help: Timesheets::TeamUtilization -->
## Die Auslastung der Teams ansehen

Öffnen Sie **Stundenzettel** > **Auslastung** > **Auslastung der Teams**. Jede Zeile ist eine Abteilung oder die ganze Firma, jede Spalte einer der letzten zwölf abgeschlossenen Monate. Der Anteil ist die Summe der Stunden für Kunden geteilt durch die Summe der verfügbaren Stunden, in ganzen Prozent, nicht der Durchschnitt der Personen. Personen zählen in der Abteilung, in der sie am letzten Tag des Monats waren. Noch nicht freigegebene Stunden sind getrennt gezeichnet, wo genug Personen welche haben.

Am Anfang sieht jeder nur die eigene Auslastung; die Firma muss dies also erst unter **Wer Zahlen von Personen sieht** einschalten. Sie brauchen außerdem das Recht **Auslastung anderer sehen**, das am Anfang keine Rolle hat. Wer eine Abteilung leitet, sieht diese auch ohne es. Wo außer Ihnen weniger als 3 Personen Stunden für Kunden haben, steht **zu wenige Personen**, ebenso bei einer anderen Abteilung, wenn sich die verborgene daraus berechnen ließe. Wer die Einstellungen verwaltet, trägt hier ein **Ziel in Prozent** für die Firma oder eine Abteilung ein und legt unter **Wer Zahlen von Personen sieht** fest, ob einzelne Personen gezeigt werden.

<!-- help: Controlling::Dashboard Controlling::Arrange -->
## Eigene Übersicht zusammenstellen

Die **Startseite** ist für alle gleich und zeigt, was heute auf Sie wartet. Eine **Übersicht** ist eine eigene Seite daneben mit den Zahlen, die Sie am häufigsten ansehen: was ein Projekt eingebracht hat, wie viele Stunden erfasst wurden, wie ausgelastet das Team war. Sie zeigt nur Zahlen, die es in Projektrack schon gibt, und ändert keine davon. Sie ist keine Buchhaltung: Zahlen aus Rechnungen finden Sie unter **Ergebnis des Zeitraums**, ein einzelnes Projekt auf seiner Seite.

1. Wählen Sie auf der Startseite **Eigene Übersicht zusammenstellen** (braucht das Modul Controlling).
2. Geben Sie ihr einen Namen und fügen Sie Karten hinzu. Angeboten werden nur Zahlen, die Sie sehen dürfen. Das Fragezeichen auf der Karte sagt, was die Zahl zählt.
3. Wählen Sie je Karte die Darstellung (Zahl, Diagramm nach Monaten oder kleine Tabelle), den Zeitraum, ob sie für alles oder für ein Projekt oder einen Kunden gilt, und die Breite. **Dieser Monat** wandert von selbst weiter.
4. Verschieben Sie eine Karte mit den Pfeilen oder, wenn die Karte ausgewählt ist, mit den Pfeiltasten. Eine Übersicht hat höchstens 12 Karten, und Sie können 10 Übersichten haben.
5. **Anstelle der Startseite öffnen** macht sie zur ersten Seite. Die Startseite bleibt einen Reiter entfernt. **Wie am Anfang** entfernt alle eigenen Übersichten wieder.

Jede Karte wird für den, der hinsieht, neu gerechnet, mit den Rechten in diesem Moment. Verlieren Sie ein Recht, ist die Karte einfach weg; mit dem Recht kommt sie zurück. **Nicht bekannt** heißt, dass etwas fehlt, zum Beispiel ein Eintrag ohne Satz, und nie null. Beträge in zwei Währungen werden nie addiert. Der Blick auf Zahlen einzelner Personen wird festgehalten, wie auf jeder anderen Seite.

<!-- help: Controlling::Share Controlling::Offered -->
## Eine Übersicht teilen

Teilen Sie eine Übersicht, wenn mehrere auf dieselbe Seite sehen sollen, zum Beispiel die Leitungen am Montag. Sie brauchen das Recht **Übersichten und Berichte teilen**.

1. Öffnen Sie Ihre Übersicht und wählen Sie **Teilen**.
2. Wählen Sie **Alle in der Firma**, Abteilungen oder Personen und speichern Sie. Darunter steht, wie viele sie erhalten und welche Karten einige davon wegen ihrer Rechte nicht sehen. Ihnen wird das nicht gesagt, und Sie erfahren nicht, wer es ist.
3. **Freigabe beenden** nimmt sie allen anderen sofort weg. Beenden und Entfernen gehen auch, wenn Sie das Recht zum Teilen nicht mehr haben oder keine gültige Lizenz da ist.

**Was geteilt wird und was nicht:** nur, welche Karten wo stehen. Nie eine Zahl. Jede Karte wird für den gerechnet, der hinsieht: Amra sieht vielleicht die Marge aller Projekte, Selma nur die erfassten Stunden ihrer eigenen. Niemand außerhalb der Firma, kein Kunde und kein Link kann sie öffnen.

Wer eine Übersicht erhält, findet sie unter **Mit Ihnen geteilt** auf der Startseite, kann sie **neben die Startseite** legen, zuerst öffnen oder **kopieren**. Was Sie später ändern, ändert sich bei allen; eine Kopie bleibt, wie sie war. Hat der Besitzer die Firma verlassen, findet sie, wer die Einstellungen verwaltet, am selben Ort unter **Besitzer nicht mehr da** und übernimmt oder entfernt sie.

<!-- help: Controlling::Reports -->
## Einen Bericht als Tabelle oder PDF mitnehmen

Öffnen Sie **Controlling-Berichte** im Menü. Eine Übersicht ist zum Ansehen, ein Bericht zum Mitnehmen: zur Steuerberatung, in eine Besprechung oder in die Ablage. Es ist kein Servicebericht für einen Kunden. Es gibt vier:

| Bericht | Was er sagt | Was er nicht sagt |
|---|---|---|
| **Stunden nach Projekten** | erfasste, genehmigte und abrechenbare Stunden | ob sie auf einer Rechnung stehen |
| **Marge nach Kunden** | was die Arbeit gebracht hat, minus was sie gekostet hat | den Gewinn: Miete und andere Kosten der Firma fehlen darin |
| **Auslastung nach Monaten** | Ihre Stunden für Kunden von Ihren verfügbaren Stunden; für Abteilungen mit dem Recht, sie zu sehen | etwas über eine einzelne andere Person |
| **Wert der Arbeit nach Monaten** | was genehmigte Arbeit in dem Monat wert ist, in dem sie getan wurde | die Rechnungen dieses Monats oder das erhaltene Geld; seine beiden Spalten werden nie addiert |

1. Wählen Sie den Bericht, den Zeitraum und, wo es angeboten wird, einen Kunden oder ein Projekt, dann **Anzeigen**.
2. Wählen Sie **Tabelle (XLSX)** oder **PDF**. Die Datei enthält, was die Seite zeigt, für alles, was Sie sehen dürfen.

In der Tabelle sind Beträge, Stunden und Prozente Zahlen, mit denen Sie weiterrechnen können. Ein Betrag hat seine Währung in der Spalte daneben, Stunden stehen zweimal da: als Zahl (1,50) und als Stunden und Minuten (1:30). Jede Währung hat ihre eigene Summe. Ein Feld, das nicht bekannt ist, ist **leer**, nie 0, und eine Zeile unter der Tabelle sagt, wie viele es sind. Spalten, die Sie nicht sehen dürfen, fehlen in der Datei. Jede Datei wird mit Ihrem Namen, dem Bericht und dem Zeitraum im Protokoll festgehalten.

**Drei Beträge, die man leicht verwechselt:** **Einnahmen** auf der Startseite sind die Summe der ausgestellten Rechnungen. **Wert der Zeit** ist, was genehmigte Stunden wert sind, abgerechnet oder nicht. **Ertrag der Arbeit, für die Marge** ist dieser Wert bei Verträgen nach Stunden und bei einem vereinbarten Preis das, was abgerechnet wurde, im Monat der Rechnung. Darum ist die Marge eines vereinbarten Preises in einem Monat mit Kosten und ohne Rechnung negativ und im Monat der Rechnung hoch. Jede Datei sagt in ihren Hinweisen zuerst, was der Bericht nicht ist.

Beispiel: Demo d.o.o. hat im ersten Quartal 10.000,00 BAM gebracht und 4.460,00 BAM gekostet, also steht in der Marge 5.540,00 und daneben BAM.

<!-- help: Controlling::Schedules -->
## Berichte per E-Mail

Ein Bericht kann von selbst kommen, zum Beispiel die Stunden der letzten Woche jeden Montag um 7:00.

1. Öffnen Sie **Controlling-Berichte**, wählen Sie **Per E-Mail senden** und dann **Neuer Zeitplan**.
2. Wählen Sie den Bericht, den Zeitraum, wann er kommt und wer ihn erhält. **Am dritten Arbeitstag des Monats** zählt Montag bis Freitag ohne Feiertage, damit späte Einträge dabei sind. Es gilt die Zeit der Firma.
3. Speichern Sie. Die Liste zeigt das nächste Mal, das letzte Mal und wie viele zurzeit nichts erhalten, weil das Recht fehlt.

**Wer was erhält:** Jeder erhält einen eigenen Bericht, in diesem Moment mit den eigenen Rechten erstellt. Derselbe Zeitplan kann Amra also 40 Projekte bringen und Selma drei. Wer das Recht verloren hat, erhält nichts und erfährt es nicht. Wählbar sind nur Konten der Firma; einen Bericht für einen Kunden senden Sie selbst.

**Was in der E-Mail ist:** Stunden nach Projekten und Wert der Arbeit nach Monaten kommen als Datei. **Marge nach Kunden** und **Auslastung nach Monaten** kommen nur als Link, weil es um Kosten und Personen geht. Im Text der E-Mail steht nie ein Betrag. Wer seine E-Mail-Adresse geändert und noch nicht bestätigt hat, erhält den Link, nicht die Datei.

War der Server zu dieser Zeit aus, folgt eine E-Mail, für den Tag, für den sie gedacht war. Verlässt der Besitzer eines Zeitplans die Firma, wird nichts mehr gesendet: Wer die Einstellungen verwaltet und diese Berichte öffnen darf, wird benachrichtigt und übernimmt oder entfernt ihn. Verliert der Besitzer das Recht, diese Berichte zu sehen oder zu teilen, erhalten die anderen nichts. Für andere brauchen Sie das Recht **Übersichten und Berichte teilen**; an sich selbst dürfen Sie ohne es senden.

<!-- help: Controlling::Revenue -->
## Sehen, was abgerechnet ist und was abgerechnet werden kann

Dies gehört zur Business-Edition; das Modul **Controlling** muss eingeschaltet sein. Sie brauchen außerdem die Rechte, Rechnungen und den Wert der Zeit zu sehen.

Öffnen Sie **Umsatz** und wählen Sie die Monate und ob die Zeilen Kunden, Projekte oder Monate sind. Alle Beträge sind netto.

- **Abgerechnet** zählt jedes ausgestellte Dokument im Monat seines Datums. Eine Gutschrift oder ein Storno mindert den Monat, in dem es ausgestellt wurde; ein alter Monat ändert sich also nie. Eine Anzahlung und ihre Schlussrechnung zählen zusammen einmal. Weiterberechnete Auslagen stehen darunter in einer eigenen Zeile.
- **Genehmigt, nicht abgerechnet** ist Arbeit, die Sie heute abrechnen können, zum Satz bei der Genehmigung. Stunden auf einem Entwurf sind noch enthalten und gekennzeichnet. Ein Vertrag mit vereinbartem Preis hat hier nur seine genehmigten Stunden, ohne Wert: Er bringt, was Sie abrechnen, nicht was gearbeitet wurde.
- **Eingereicht, nicht genehmigt, ungefähr** ist eine Schätzung zum Satz des Arbeitstags nach den heutigen Regeln. Zeit, die nicht eingereicht oder zurückgegeben wurde, zählt nicht.

Gut zu wissen:

- Die beiden Spalten für Stunden zeigen den heutigen Stand, nicht den am Ende des Zeitraums, und enthalten nur Stunden: Auslagen, die noch weiterzuberechnen sind, stehen nicht darin. Ältere genehmigte Stunden, die auf keiner Rechnung stehen, werden unter der Tabelle genannt.
- Eine von Hand geschriebene Rechnung und eine Anzahlung nehmen keine Stunden weg, daher kann dieselbe Arbeit in zwei Spalten stehen. Eine Anzahlung zählt, wenn sie ausgestellt wird.
- Eine ganz gutgeschriebene Rechnung behält ihre Stunden: Sie werden nicht erneut angeboten. Soll die Arbeit neu abgerechnet werden, stornieren Sie die Rechnung stattdessen.
- Stunden folgen der heutigen Art des Vertrags, auch in alten Monaten. Stunden eines internen Projekts ohne Vertrag werden nicht gezeigt. Ein Vertrag nach Aufwand in einem Projekt mit Festpreis steht hier, aber eine Rechnung aus Zeiten lässt sich dafür nicht entwerfen: Schreiben Sie sie von Hand.
- Beträge werden je Monat, Arbeitspaket und Satz gerundet und können daher um einen Cent von einer Rechnung oder dem Dashboard abweichen.

Wählen Sie einen Kunden, um seine Projekte zu sehen, und ein Projekt, um seine Arbeitspakete zu sehen. **Rechnung schreiben** beginnt einen Entwurf. Beispiel: Von 100:00 genehmigten Stunden zu 100,00 sind 70:00 abgerechnet, 5:00 warten auf die Genehmigung. Die Zeile sagt 7.000,00, 3.000,00 und 500,00.

Ob eine Rechnung **bezahlt** ist, ist eine andere Frage: siehe den Status unter **Rechnungen**. Dürfen Sie Rechnungen nur in einem Projekt sehen, enthalten die Seite und ihre Summen nur dieses Projekt.

<!-- help: Controlling::RevenueForecast -->
## Sehen, was voraussichtlich abgerechnet wird

Öffnen Sie **Umsatz** > **Erwarteter Umsatz**. Gezeigt werden die nächsten sechs Monate, jeder Teil in einer eigenen Spalte:

- **Genehmigt, nicht abgerechnet, minus Anzahlungen**: Stunden, die Sie heute abrechnen können, alle im ersten Monat. Eine Anzahlung, die noch keine Rechnung abgezogen hat, wird hier abgezogen, daher kann der Betrag unter null liegen.
- **Wiederkehrende Rechnungen**: im Monat ihres Tages, bis zum Ende des Vertrags. Ein wartender Entwurf zählt, bis er ausgestellt ist.
- **Verbleibende geplante Stunden**: geplante minus genehmigte Stunden offener Arbeitspakete nach Aufwand, verteilt auf die verbleibenden Arbeitstage, zum Satz des Tages. Es zählt der Satz der für das Arbeitspaket verantwortlichen Person, sonst einer, der für alle gilt.
- **Rest vereinbarter Preise**: das Budget des Vertrags minus das Abgerechnete, im Monat des Vertragsendes. Ein Vertrag mit wiederkehrender Rechnung steht nur in deren Spalte.

Was früher hätte kommen sollen, steht im ersten Monat als **überfällig**. Beispiel: 3.000,00 genehmigt, eine wiederkehrende Rechnung über 500,00 und 60:00 geplante Stunden zu 100,00 ergeben 9.500,00 im April.

**Nicht in der Summe** nennt, was keinen Monat oder keinen Wert hat: Stunden ohne Satz, Arbeitspakete ohne Ende, Verträge ohne Ende. Dort stehen auch offene und angenommene Angebote: Ein offenes Angebot ist kein Auftrag. Erwarteter Umsatz ist auch kein erhaltenes Geld; er sagt, was Sie abrechnen werden, nicht wann es bezahlt wird.
