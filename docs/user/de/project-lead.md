# Schnellstart: Projektleitung

Legen Sie ein Projekt an, genehmigen Sie Zeit und erstellen Sie einen Leistungsnachweis. Anmeldung: siehe Schnellstart für Mitarbeiter.

Die Bezeichnungen in der Oberfläche können leicht abweichen.

<!-- help: Projects::Projects Projects::Templates -->
## Projekt anlegen

1. Öffnen Sie **Projekte** und wählen Sie **Neues Projekt**.
2. Geben Sie den **Namen** ein und wählen Sie den **Kunden**. Kunde fehlt? Fragen Sie das Controlling.
3. Wählen Sie das **Abrechnungsmodell**. Nur **Nach Aufwand** und **Gemischt** lassen sich aus Zeit abrechnen.
4. Füllen Sie **Beginn**, **Ende** und **Budget (Stunden)** aus, wenn bekannt.
5. Legen Sie **Warnung ab (%)** fest: Ab diesem Anteil zeigt das Projekt **Budget fast verbraucht**.
6. Prüfen Sie die **Währung** und wählen Sie **Speichern**. Sie leiten nun das Projekt.

Verträge erfasst das Controlling. Fragen Sie danach, bevor Sie sie Arbeitspaketen zuordnen.

Sie können auch mit einem fertigen Plan beginnen: **Aus einer Vorlage** zeigt fertige Projekte, zum Beispiel eine Website oder eine Softwareeinführung. Wählen Sie **Verwenden** und geben Sie Name, Kunde und Beginn an. Eine Vorlage bringt auch den Arbeitsablauf der Aufgaben, die Spalten des Boards und Regeln mit. Die Regeln sind ausgeschaltet: Öffnen Sie **Automatisierung**, lesen Sie eine Regel und schalten Sie ein, was passt. Um ein eigenes Projekt wiederzuverwenden, öffnen Sie es und wählen **Als Vorlage speichern**. Personen, Kunde, gebuchte Zeit und Beträge bleiben draußen.

Das nächste Projekt gleicht dem letzten? Öffnen Sie es und wählen Sie **Kopieren**. Geben Sie Namen und Start ein. Die Kopie hat die Arbeitspakete, Meilensteine, Verknüpfungen, Vorgänge und die Liste für den Start, und alle Tage zählen ab dem neuen Start. Personen, Stunden, Beträge und Dokumente werden nicht kopiert.

Eine Vorlage kann sagen, welche Rollen das Projekt braucht. Wählen Sie bei der Verwendung für jeden Platz die Person oder **Später entscheiden**.

**Zum Projektstart**: Diese Liste auf der Seite des Projekts sagt, was vor dem Beginn der Arbeit zu klären ist, etwa der Kickoff-Termin. Haken Sie jeden Punkt ab; festgehalten wird, wer es war und wann. **Liste bearbeiten** ändert die Punkte. Sind alle geklärt, wählen Sie **Liste schließen**. Noch keine Liste? Wählen Sie **Liste für den Start anlegen**.

<!-- help: Projects::Project -->
## Arbeitspakete planen

1. Öffnen Sie das Projekt. Wählen Sie unter **Arbeitspakete** **Neues Arbeitspaket**.
2. Geben Sie den **Namen** ein. Mit **Teil von** ordnen Sie das Paket einem anderen unter.
3. Wählen Sie bei Bedarf **Vertrag** und **Leistungsart**.
4. Geben Sie **Geplante Stunden** ein. Schalten Sie **Abrechenbar** aus, wenn Sie die Arbeit nicht berechnen.
5. Wählen Sie **Speichern**.
6. Ordnen Sie Pakete mit den Pfeilen: **Nach oben**, **Nach unten**, **Unter das Paket darüber**, **Eine Ebene höher**. Oder ziehen Sie ein Paket am Griff am Anfang der Zeile, auf dem Tablet mit langem Druck: Eine Linie zeigt, wo es stehen wird, ein Rahmen, dass es unter dieses Paket kommt. Die neue Nummer steht über der Liste, und **Verschieben rückgängig machen** stellt den alten Platz wieder her.
7. Paket fertig? Wählen Sie **Arbeitspaket bearbeiten**, setzen Sie **Status** auf **Geschlossen** und wählen Sie **Speichern**.

Unter **Fertig (%)** geben Sie ein, wie weit ein Paket ist, von 0 bis 100. Der Wert steht in der Liste, auf dem Board und im Plan. Ein Paket mit weiteren darunter übernimmt ihn von diesen, gewichtet nach geplanten Stunden; ein Paket ohne geplante Stunden zählt so viel wie die anderen im Durchschnitt.

Unter **Arbeitspakete** zeigt **Board** die Pakete ohne Unterpakete in drei Spalten: nicht begonnen, in Arbeit und geschlossen. Wer die Projektstruktur ändern darf, schließt ein Paket oder öffnet es wieder durch Ziehen oder mit **Verschieben nach**.

Unter **Arbeitspakete** legt **Aus Tabelle einfügen** mehrere Pakete auf einmal an. Kopieren Sie Zeilen in Ihrer Tabelle und fügen Sie sie in das Feld ein. Spalten sind durch Tabulatoren getrennt, oder durch Semikolons, wenn der Text keinen Tabulator hat. Legen Sie unter jeder Spalte fest, was sie enthält: **Name**, **Geplante Stunden** (1:30, 1,5 oder 2) oder **Übergeordnet (PSP-Code)**, der Code eines vorhandenen Pakets wie 2.1; leer bedeutet oberste Ebene. Haken Sie **Die erste Zeile ist eine Kopfzeile und wird nicht verwendet** an, wenn Ihre Zeilen mit Spaltentiteln beginnen. Die Vorschau markiert jede Zeile als in Ordnung oder nennt den Fehler. Es passen höchstens 200 Zeilen auf einmal. Es werden alle Zeilen angelegt oder keine: Es geschieht nichts, bis jede Zeile stimmt. Nach dem Einfügen entfernt **Rückgängig** genau die neuen Pakete. Das geht nur, solange nichts an ihnen hängt: keine gebuchte Zeit, kein Timer, keine wiederkehrende Buchung, kein Meilenstein und keine Abhängigkeit, und kein Paket darunter, das woanders herkommt. Auch darf für sie kein Stundensatz, kein Zuschlag und kein Leistungsnachweis angelegt sein, keines darf seit dem Einfügen bearbeitet oder verschoben worden sein, und das Einfügen darf nicht älter als 24 Stunden sein (genau 24 Stunden gehen noch). Sonst nennt es den Grund, und nichts wird entfernt. Der Verlauf des Projekts behält die neuen Pakete, das Einfügen und das Zurücknehmen.

Arbeitsrollen: In **Arbeitspaket bearbeiten** können Sie **Arbeitsrollen** ankreuzen. Wer eine dieser Rollen im Projekt hat, darf dann auf das Paket buchen, und die Zeit wird nach dieser Rolle bewertet. Genannte Bearbeitende dürfen immer buchen, ein Paket ohne Rollen steht jedem Mitglied offen. Legen Sie die Rollen je Paket fest: Untergeordnete Pakete übernehmen sie nicht. Bereits genehmigte Zeit ändert sich nicht.

<!-- help: Projects::Project -->
## Team zusammenstellen

1. Wählen Sie unter **Team** die **Person** und die **Projektrolle**.
2. Wählen Sie **Mitglied** für Personen, die Zeit buchen. Wählen Sie **Hinzufügen**.
3. Jemand scheidet aus? Wählen Sie **Entfernen** neben dem Namen.

Personen brauchen zuerst ein Konto. Die Administration lädt sie ein.

<!-- help: Timesheets::Approvals -->
## Zeiten freigeben

1. Öffnen Sie **Zeiten freigeben**. Hier steht eingereichte Zeit Ihrer Projekte, nie die eigene.
2. Für den Monat einer Person wählen Sie **Person** und **Monat**. Die Zeile über der Tabelle nennt Zeitbuchungen und Stunden. Die Seite zeigt bis zu 500 Zeitbuchungen und sagt, wie viele es noch gibt.
3. Wählen Sie Einträge oder nutzen Sie das Kästchen im Tabellenkopf (**Alle auswählen**).
4. Alles in Ordnung? Wählen Sie **Freigeben**.
5. Etwas stimmt nicht? Wählen Sie die Einträge, geben Sie einen **Grund** ein und wählen Sie **Zurückgeben**. Die Person wird benachrichtigt.

Genehmigte Zeit ändert sich nie. Korrekturen bucht das Controlling.

<!-- help: ServiceReports::Reports -->
## Leistungsnachweis erstellen

1. Öffnen Sie **Leistungsnachweise** und wählen Sie **Neuer Leistungsnachweis**.
2. Wählen Sie **Projekt** und Zeitraum mit **Von** und **Bis**. Der letzte Monat ist vorgeschlagen.
3. Wählen Sie **Erstellen**. Der Nachweis enthält nur genehmigte Zeit. Während Sie wählen, zeigt das Fenster den Nachweis, wie er gedruckt würde, mit dem Vermerk **Entwurf** (auf schmalen Bildschirmen unter **Vorschau**); gespeichert wird erst mit **Erstellen**.
4. Eine Meldung nennt nicht genehmigte Einträge des Zeitraums. Genehmigen Sie sie und erstellen Sie einen neuen Nachweis.
5. Laden Sie ihn als **PDF**, **XLSX** oder **CSV** herunter.

Ein Nachweis ändert sich nie. Er trägt den rechtlichen Namen Ihrer Firma aus den Rechnungseinstellungen oder, wenn keiner eingetragen ist, den Namen, der bei der Einrichtung von Projektrack angegeben wurde. Die Option **Mit Beträgen** ist für das Controlling.

Unter **Aussehen des Leistungsnachweises** wählen Sie, was im Nachweis steht: Person, Arbeitspaket, Rolle und Leistungsart, wie die Zeilen gruppiert sind, ob der neueste Tag zuerst oder zuletzt kommt, und eine andere Sprache Ihrer Dokumente. Datum, Stunden und Beschreibung sind immer da, mit Beträgen auch das Arbeitspaket, weil die Beträge je Paket gerundet werden. Die Auswahl ändert nie eine Summe: Stunden und Beträge sind dieselben wie ohne sie. Lassen Sie die Person weg, steht in keiner der Dateien ein Name. Setzen Sie den Haken zum Behalten, beginnen die nächsten Nachweise dieses Kunden damit, auch die für alle Projekte auf einmal und die aus Automationen. Eine neue Version sieht aus wie die vorige.

Haben zwei Rollen desselben Arbeitspakets denselben Satz, können ein genehmigter Leistungsnachweis und eine aus den Zeiten erstellte Rechnung um einen Cent abweichen: Der Leistungsnachweis rundet einmal je Arbeitspaket und Satz, die Rechnung einmal je Rolle. Die Projektseite führt diesen Cent dann als nicht abgerechnet. Das ist eine hingenommene Rundung, kein Fehler.

Für alle Projekte auf einmal wählen Sie **Alle Berichte eines Zeitraums**: **Berichte erstellen** legt für jedes Projekt mit genehmigter Zeit, das noch keinen hat, einen an, und die Schaltflächen darunter laden sie als ein ZIP herunter.

Um die freigegebenen Nachweise eines Zeitraums an Ihre Kunden zu schicken, wählen Sie **Per E-Mail senden**. Das Fenster zeigt jeden Kunden mit seinen Nachweisen und Kontakten. Angekreuzt sind die Nachweise, die noch nicht hinausgingen, und die Kontakte der letzten E-Mail oder die, die Rechnungen bekommen; ändern Sie, was Sie möchten. Jeder Kontakt bekommt eine E-Mail mit allen angekreuzten Nachweisen seines Kunden als PDF, in der Sprache der Dokumente des Kunden. Unter **Geht nicht hinaus** stehen die Nachweise, die hier bleiben, jeweils mit dem Grund, zum Beispiel nicht freigegeben oder veraltet. Die Liste zeigt danach, wann und an wen ein Nachweis ging. Wurde eine E-Mail nicht an den Mailserver übergeben, steht das beim Nachweis, und Sie können sie noch einmal senden. Eine gesendete E-Mail lässt sich nicht zurückholen.

Ein Nachweis über mehrere Projekte: Wählen Sie unter **Leistungsnachweis für** den Eintrag **Kunde, alle Projekte** und dann den Kunden. Er hat eine Summe je Projekt und eine für alle; Beträge in verschiedenen Währungen werden nie addiert. Mit **Person, alle Projekte** erhalten Sie die Zeit einer Person bei allen Kunden. Dieser Nachweis trägt den Hinweis **Nur für den internen Gebrauch**: Er wird nicht unterschrieben, nicht an Kunden gesendet und nicht abgerechnet. Eine Rechnung gilt immer für ein Projekt.

Ein solcher Nachweis enthält nur Projekte, in denen Sie Nachweise erstellen dürfen. Haben andere im Zeitraum Zeit, nennt die Seite deren Zahl ohne Namen, und der Nachweis kann nicht genehmigt werden. Dann erstellt ihn jemand mit dem Recht in allen.

<!-- help: Projects::Projects Projects::Project -->
## Budget beobachten

1. Öffnen Sie **Projekte** und sehen Sie auf **Zustand**: **Gut**, **Budget fast verbraucht** oder **Budget überschritten**. Mit anderen Regeln (siehe unten) auch **Braucht Aufmerksamkeit** oder **Kritisch**, daneben steht der Grund.
2. Öffnen Sie ein Projekt, um die gebuchten Stunden je Arbeitspaket zu sehen.

Der Kasten **Plan und Ist** oben im Projekt zählt die Arbeitspakete zusammen: genehmigte Stunden von den geplanten, Fertigstellung in Prozent und, was Sie davon sehen dürfen, Kosten, Ertrag und Marge. Ein Arbeitspaket zeigt **Abweichung vom Plan**, sobald es fertig oder über dem Plan ist, zum Beispiel +4:00 h (+10%); vorher zeigt es, was übrig ist. Das Stundenbudget des Projekts zählt gebuchte Stunden, das eines Vertrags genehmigte.

<!-- help: Projects::Project -->
## Herausfinden, wie eine Zahl entsteht und was fehlt

Eine Zahl steht auf "nicht bekannt", wenn in ihr etwas fehlt. Die Projektseite sagt, was fehlt und wer es beheben kann.

1. Wählen Sie unter **Plan und Ist** das Fragezeichen neben einer Zahl, zum Beispiel **Marge**. Sie lesen, wie gerechnet wird, die Teile mit ihren Beträgen und den Tag. Beispiel: Einnahmen 10.000,00 abzüglich Kosten der Zeit 4.160,00 abzüglich Einkauf bei Lieferanten 300,00 sind 5.540,00.
2. Wählen Sie einen Teil mit Pfeil, zum Beispiel die Kosten der Zeit, um die Summe je Arbeitspaket zu sehen. **Einzelne Einträge anzeigen** gibt es nur für den, der Werte und Kosten der ganzen Firma sehen darf.
3. Öffnen Sie unter den Zahlen **Was fehlt**. Jede Zeile sagt, was es ist, wo und wer es beheben kann. Dürfen Sie es selbst, sehen Sie **Beheben** oder den Namen des Arbeitspakets als Link.

| Fehlt | Was zu tun ist |
|---|---|
| Einträge ohne Wert oder ohne Kosten | Stundensatz festlegen, dann den Einträgen auf der Seite der Margen ihren Wert geben |
| Arbeitspakete ohne geplante Stunden, geplante Kosten oder Tage | Arbeitspaket öffnen und eintragen. Eines über anderen übernimmt sie von dort; ein geschlossenes wird nicht verlangt |
| Personen ohne Arbeitszeit | Unter **Abwesenheiten** > **Arbeitszeit (Plan)** eintragen. Bis dahin gelten acht Stunden von Montag bis Freitag |
| Vereinbarter Preis ohne Vertrag, Zeit ohne Vertrag | Vertrag anlegen und im Arbeitspaket angeben |
| Rechnungen oder Auslagen in anderer Währung | Sie bleiben, wie sie sind. Berücksichtigen Sie sie von Hand |

- Was Sie nicht sehen dürfen, wird nicht genannt: Eine Zahl mit einem solchen Teil fehlt, und die Liste nennt keine Sätze.
- Personen ohne Arbeitszeit sieht nur, wer das Projekt führt oder Abwesenheiten verwaltet.
- In einem neuen Projekt ist die Liste offen und sagt, womit Sie beginnen. Fehlt nichts, steht das in einer Zeile.

<!-- help: Projects::HealthRules -->
## Festlegen, wann ein Projekt gelb oder rot wird

Am Anfang hat jedes Projekt eine Regel: gelb ab dem Anteil, den Sie mit **Warnung ab (%)** angeben, rot über dem Stundenbudget. Ihre Firma kann Regeln hinzufügen, und jedes Projekt kann eigene haben.

1. Für alle Projekte: Öffnen Sie **Projekte** > **Zustand der Projekte** (für alle, die Einstellungen verwalten). Für ein Projekt: Öffnen Sie es und wählen Sie **Zustandsregeln**.
2. Stellen Sie eine Regel auf **Ein** und geben Sie beide Grenzen an. Gelb kommt zuerst.
3. Speichern Sie. Die Ampel ändert sich sofort; genehmigte Statusberichte behalten ihre.

| Regel | Was zählt | Beispiel |
|---|---|---|
| Verbrauchte Stunden | Gebuchte Stunden vom Stundenbudget | Gelb ab 80 %, rot über 100 % |
| Verbrauchtes Geldbudget | Genehmigte Stunden und weiterberechnete Auslagen vom Geldbudget | Gelb ab 80 %, rot über 100 % |
| Marge | Was vom Ertrag nach den Kosten bleibt. Bei einem vereinbarten Preis zählt nur das Berechnete als Ertrag | Gelb unter 20 %, rot unter 10 % |
| Verspätete Meilensteine | Der offene Meilenstein, der am längsten verspätet ist | Gelb ab 3 Tagen, rot ab 10 |
| Verspätete Arbeitspakete | Das offene Arbeitspaket, dessen Ende am längsten zurückliegt | Gelb ab 5 Tagen, rot ab 15 |
| Kosten am Ende | Wie weit die erwarteten Kosten der Arbeitspakete mit geplanten Kosten über diesem Plan liegen. Was auf andere verbraucht wurde, ist nicht enthalten (Business, Modul **Controlling**) | Gelb über 5 %, rot über 15 % |

- Die schlechteste Regel zählt, und unter der Ampel steht warum, zum Beispiel „Meilenstein Go-live ist 4 Tage verspätet“.
- Fehlt etwas für die Marge oder die Kosten am Ende, zum Beispiel die Kosten eines Eintrags, zählt die Regel nicht, und Projekt, Liste und Portfolio sagen es. Solange es keinen Ertrag gibt, gibt es auch keine Marge.
- Beim Geldbudget zählt, was bekannt ist: Ist schon das zu viel, ändert sich die Ampel, zum Beispiel „Mindestens 105 % des Geldbudgets sind verbraucht“.
- Neben dem Grund steht die Grenze, denn 100 % können genau das Budget sein oder etwas mehr.
- Ein Statusbericht übernimmt die Ampel aller Regeln. Wer ihn schreibt, liest das dabei: Der Kunde sieht „Braucht Aufmerksamkeit“ oder „Kritisch“.
- Solange eine Regel das Geldbudget zählt, ändert es nur, wer Verkaufswerte sehen darf.
- **Warnung ab (%)** im Projekt zählt nur, solange weder die Firma noch das Projekt eine Regel für die Stunden hat.
- Alle, die das Budget sehen dürfen, sehen dieselbe Ampel. Ein Grund zu Zahlen, die Sie nicht sehen dürfen, heißt „Eine Regel, die Sie nicht sehen dürfen“, und nur wer die Zahlen sehen darf, kann so eine Regel setzen.
- Ein geschlossenes Projekt ist nie verspätet.

<!-- help: Controlling::EarnedValue -->
## Sehen, was ein Projekt am Ende kosten wird

Das gehört zur Business-Edition; das Modul **Controlling** muss eingeschaltet sein.

1. Geben Sie jedem Arbeitspaket geplante Stunden, geplante Kosten, einen Beginn und ein Ende, und halten Sie den **Fertigstellungsgrad** aktuell. Geplante Kosten enthalten Arbeitszeit, Einkäufe und Auslagen, die niemand weiterberechnet, denn die bisherigen Kosten enthalten alle drei.
2. Öffnen Sie das Projekt und wählen Sie **Fertigstellungswert und Prognose**.
3. Der **Fertigstellungswert** ist die geplanten Kosten mal Fertigstellungsgrad. Ein **Kostenindex** unter 1 bedeutet, dass die geleistete Arbeit mehr gekostet hat als geplant, ein **Terminindex** unter 1, dass bis heute weniger fertig ist als geplant.
4. **Kosten am Ende** sagt, was das Projekt kostet, wenn es so weitergeht. Ohne das Recht, Kosten zu sehen, sehen Sie dasselbe in Stunden.

Arbeitspakete ohne Plan stehen für sich und sind genannt, ebenso, was fehlt, wenn eine Kennzahl nicht bekannt ist. Nur genehmigte Zeit zählt; sind noch viele Stunden offen, sehen die Kosten besser aus, als sie sind. Ein Arbeitspaket, das unter 100 Prozent geschlossen wird, behält seinen Wert: Tragen Sie 100 Prozent ein, wenn es fertig ist.

<!-- help: Planning::Project -->
## Planen, wer wann wie viele Stunden arbeitet

Das gehört zur Business-Edition; das Modul **Planung** muss eingeschaltet sein, und Sie brauchen im Projekt das Recht **Stunden von Personen planen**.

1. Öffnen Sie das Projekt und wählen Sie **Geplante Stunden** > **Stunden planen**.
2. Wählen Sie Arbeitspaket und Person, den ersten und den letzten Tag und die Stunden: insgesamt oder pro Woche.
3. Unter den Feldern sehen Sie vor dem Speichern, wie viel für die Person schon geplant ist und was zu viel ist, und ob es mehr ist, als das Arbeitspaket hat. Sie können trotzdem speichern.
4. **Vorläufig** ist für Arbeit, die noch nicht sicher ist. Die Person erfährt es, wenn Sie sie bestätigen.

Stunden insgesamt stehen auf den Tagen, an denen die Person im Zeitraum arbeitet, an jedem gleich viele: 80:00 auf zehn Tage sind 8:00 am Tag. Ist an zwei davon eine Abwesenheit genehmigt, sind es 10:00 an acht Tagen. Eine später genehmigte Abwesenheit verschiebt nichts; öffnen Sie die Stunden und speichern Sie sie erneut, um sie neu zu verteilen. Ein Plan bucht keine Zeit, kostet nichts und ändert die geplanten Stunden des Arbeitspakets nicht.

Verlässt jemand die Firma, bleiben die Stunden nach dem letzten Tag als offene Arbeit mit durchgestrichenem Namen stehen, und Sie bekommen eine Benachrichtigung. Gezählt werden sie gleichmäßig über die Arbeitstage der Firma. Wählen Sie **Jemand anderem geben**; was bis zum letzten Tag geplant war, bleibt bei der Person, die gegangen ist. Löschen Sie Stunden, die niemand mehr arbeiten wird, auch bei einem geschlossenen Projekt, sonst zählen sie weiter als geplant.

<!-- help: Planning::Capacity -->
## Sehen, wie viel Zeit die Personen haben

1. Öffnen Sie **Kapazität**. Jede Zeile ist eine Person, jede Spalte eine Woche: verfügbare Stunden, geplante Stunden und was frei oder zu viel ist. Wählen Sie oben 12 Monate, eine Abteilung, ein Projekt oder eine Arbeitsrolle.
2. Die Zeile **Alle Personen darunter** zählt sie zusammen und sagt, wie viele Personen zu viel haben. So verdeckt eine gute Summe niemanden. Nach Monaten zählt eine Person auch, wenn nur eine einzelne Woche zu viel hat; der Monat sagt, wie viele Wochen das sind.
3. Vorläufige Stunden sind in einer anderen Farbe gezeichnet. Ohne das Häkchen bei **Vorläufige Stunden mitzählen** bleiben sie weg.

Verfügbar sind die Arbeitsstunden ohne Feiertage, freie Tage der Firma und genehmigte Abwesenheiten. Ein Antrag, über den noch niemand entschieden hat, senkt nichts; wer darüber entscheidet, sieht einen Hinweis. Warum jemand nicht da ist, steht hier nie.

Was Sie von einer anderen Person sehen, hängt von der Firma ab: Verfügbare Stunden, zu viel und **in anderen Projekten** sehen Sie nur, wenn die Firma Zahlen einzelner Personen zeigt und Sie das Recht haben oder die Abteilung leiten. Jeder solche Blick wird festgehalten, und die Person kann ihn sehen. Sonst sehen Sie nur die Stunden aus Ihren Projekten, gleichmäßig auf die Arbeitstage der Firma verteilt. Abteilungen stehen dann als Auslastung in Schritten von zehn Prozent da, gemessen an den Arbeitsstunden, als hätte niemand Urlaub.

<!-- help: Projects::Portfolio -->
## Alle Projekte im Portfolio sehen

1. Öffnen Sie **Projekte** > **Portfolio**. Eine Tabelle zeigt jedes Projekt, das Sie öffnen dürfen: Kunde, Projektleitung, Status, **Projektampel**, geplante und gebuchte Stunden, den nächsten offenen Meilenstein und die eigenen Felder, die in der Liste stehen. Es werden höchstens 200 Projekte in der gewählten Reihenfolge gezeigt, die Summen umfassen alle; grenzen Sie die Ansicht mit den Filtern für Status und eigene Felder ein.
2. Wählen Sie **Gruppieren nach**: **Kunde**, **Projektleitung** oder **Status**. Jede Gruppe endet mit einer Zeile **Summe** mit den Projekten, den geplanten und gebuchten Stunden und, wo Sie das Budget sehen dürfen, **Budget verbraucht**.
3. Wählen Sie eine Spaltenüberschrift, um danach zu sortieren, und noch einmal, um die Reihenfolge umzukehren. Leere Werte bleiben am Ende.

Die **Projektampel** ist die der Projektseite: **Budget fast verbraucht** ab dem Warnanteil des Stundenbudgets, **Budget überschritten** darüber. **Geplante Stunden** sind die in den Arbeitspaketen des Projekts geplanten Stunden, **Gebuchte Stunden** die gebuchten. **Budget verbraucht** sind die gebuchten Stunden in Prozent des Stundenbudgets des Projekts (**Budget (Stunden)** im Projekt); Sie sehen es nur bei Projekten, deren Budget Sie sehen dürfen. In einer Gruppe zählen die Projekte mit Stundenbudget, und der Wert erscheint nur, wenn Sie das Budget jedes dieser Projekte sehen dürfen. Hat ein Projekt mehrere Projektleitungen, wird die zuerst hinzugefügte gezeigt. Dieselbe Tabelle gibt es über die API als `GET /api/v1/projects/portfolio`.

<!-- help: Quotes::Quotes Quotes::Quote -->
## Ein Angebot schreiben

Ist das Modul **Angebote** eingeschaltet, zeigt das Menü **Angebote**.

1. Klicken Sie auf **Neues Angebot**, wählen Sie den Kunden und geben Sie einen Titel ein. Für jemanden, der noch kein Kunde ist, wählen Sie **Neuer Empfänger** und geben Name, E-Mail und Anschrift ein. Ohne Auftrag werden die Daten nach der für das Modul **Kunden** eingestellten Zeit gelöscht; Sie werden 30 Tage vorher informiert.
2. Klicken Sie auf **Bearbeiten** und fügen Sie die Positionen hinzu. Bei **Stunden** wählen Sie eine Rolle: Sie bringt ihren Preis mit, den eigenen Satz des Kunden, wenn einer vereinbart ist, sonst den allgemeinen. Positionen, die schon im Angebot stehen, behalten ihren Preis. Optionale und alternative Positionen sind nicht in der Summe enthalten. Eine Alternative ersetzt die letzte enthaltene Position über ihr; setzen Sie sie direkt darunter. Während Sie tippen, zeigt eine Vorschau, wie das Angebot gedruckt aussieht (neben dem Formular, auf schmalen Bildschirmen als zweiten Schritt); gespeichert wird dabei nichts. Der Editor ist eine eigene Seite wie beim Rechnungsentwurf: **Speichern** und der Weg zurück stehen oben, und beim Verlassen mit ungespeicherten Änderungen wird zuerst gefragt.
3. Klicken Sie auf **Speichern** und lesen Sie, was unter **Vor dem Senden** steht.
4. Klicken Sie auf **Senden** und wählen Sie die Kontakte oder geben Sie weitere Adressen ein. Diese erhalten das PDF und einen Link zum Annehmen oder Ablehnen. Kopie und Blindkopie erhalten nur das PDF, jeweils in eigener E-Mail; niemand sieht die anderen Adressen. Betreff und Nachricht können Sie selbst schreiben. Mit **Link erstellen** können Sie einen Link selbst übergeben; er wird nur einmal angezeigt. **Links beenden** schaltet alle Links des Angebots ab. Das Angebot geht nur so hinaus, wie Sie es gesehen haben: Haben sich Name oder Anschrift des Kunden, Ihre Firmendaten, die Steuer oder eine Summe geändert, seit Sie die Seite geöffnet haben, wird nichts gesendet; die Seite sagt, was sich geändert hat, und zeigt es.

An den Preisen können Sie auch in einer Tabelle arbeiten: Laden Sie **Kalkulation (XLSX)** herunter, ändern Sie Menge, Kosten, Preis oder Rabatt, speichern Sie als XLSX und wählen Sie unter **Kalkulation** **Geänderte Kalkulation einlesen**. Die Seite zeigt jede Änderung und die neue Summe, bevor Sie sie übernehmen. Sie nennt Zeilen, die es nur in der Datei oder nur im Angebot gibt, und lässt beide in Ruhe. Hat inzwischen jemand dieselbe Position im Angebot geändert, entscheiden Sie für jede. Fügen Sie keine Spalten ein und löschen Sie keine; Texte und Summen der Datei werden nicht gelesen. Ein gesendetes Angebot bekommt eine neue Version. Sie brauchen das Recht, Kosten zu sehen.

Ein gesendetes Angebot ändert sich nicht mehr. **Neue Version** geht von ihm aus; wenn Sie diese senden, enden die älteren Links. **Duplizieren** beginnt ein neues Angebot mit denselben Positionen, für denselben oder einen anderen Kunden.

Antwortet der Kunde telefonisch oder auf Papier, klicken Sie auf **Entscheidung eintragen**. Nach der Annahme klicken Sie auf **Projekt anlegen**: Sie erhalten das Projekt mit Vertrag, Budget, einem Arbeitspaket je Leistung und den vereinbarten Stundensätzen.

<!-- help: Expenses::Approvals -->
## Auslagen genehmigen

Öffnen Sie **Auslagen** > **Zu genehmigen**. Sie sehen die Auslagen anderer auf den Projekten, die Sie leiten. Öffnen Sie den Beleg, wählen Sie die Auslagen aus und klicken Sie auf **Genehmigen**, oder geben Sie einen Grund ein und klicken Sie auf **Ablehnen**. Über Ihre eigenen Auslagen entscheidet jemand anderes, über die anderer Projektleitungen nur die Firma.

Eine genehmigte Auslage ändert sich nicht mehr. Wurde sie versehentlich genehmigt, wählen Sie sie unter **Genehmigt** aus, geben einen Grund ein und klicken auf **Zurückgeben**. Das geht, bis eine Rechnung sie enthält.

Wer in der Firma genehmigen darf, markiert genehmigte Auslagen auch als ausgezahlt: Wählen Sie sie unter **Genehmigt** aus, wählen Sie den Tag und klicken Sie auf **Als ausgezahlt markieren**. Der Tag liegt nicht in der Zukunft und nicht vor der Genehmigung. Die Beträge ändern sich nicht. **Anzeigen** filtert die Liste nach offen oder ausgezahlt, **CSV exportieren** speichert, was angezeigt wird. Alle zeigt die Auslagen des Monats, in dem sie entstanden sind, Ausgezahlt die im angezeigten Monat ausgezahlten und Offen jede genehmigte, noch nicht ausgezahlte Auslage aus jedem Monat. Sie können eine Zahlungsreferenz angeben (bis zu 120 Zeichen, zum Beispiel die Bankreferenz); sie steht neben dem Tag. Die Datei enthält die Auslagen-ID, Menge, Satz, wer wann genehmigt hat, wer ausgezahlt hat, den Beleg, die Referenz sowie Betrag und Steuer in kleinster Einheit und als Dezimalbetrag der Währung. Um die Markierung zurückzunehmen, wählen Sie die Auslagen aus, geben einen Grund ein und klicken auf **Auszahlung zurücknehmen**. Die zurückgenommene Auszahlung bleibt bei der Auslage, mit Tag, Referenz, wer, wann und warum, und nur die geltende Auszahlung zählt. Eine ausgezahlte Auslage kann erst zurückgegeben werden, wenn die Markierung zurückgenommen ist.

<!-- help: Work::Backlog Work::Board Work::Reports Work::ProjectSettings -->
## Vorgänge und Sprints planen

Ist das Modul **Vorgänge** eingeschaltet, zeigt das Menü **Vorgänge**.

1. Klicken Sie auf **Neuer Vorgang** und wählen Sie Projekt und Typ. Ein Epic enthält Vorgänge, eine Teilaufgabe gehört zu einem Vorgang.
2. Ordnen Sie die Vorgänge unter **Backlog**: durch Ziehen oder mit den Pfeilen.
3. Klicken Sie auf **Neuer Sprint**, geben Sie Beginn und Ende ein und verschieben Sie Vorgänge hinein. **Sprint starten** startet ihn heute; in einem Projekt läuft immer nur ein Sprint.
4. Wählen Sie unter **Board** **Board einrichten**: die Spalten, die Höchstzahl der Vorgänge je Spalte und ob es alle offenen Vorgänge (Kanban) oder nur den laufenden Sprint (Scrum) zeigt.
5. Klicken Sie am Ende auf **Sprint abschließen** und wählen Sie, wohin offene Vorgänge gehen. **Berichte** zeigt den Burndown jedes Sprints und was das Team im Durchschnitt schafft.

**Anzeige** über dem Board legt fest, was eine Karte zeigt, die Randfarbe, breite oder kompakte Karten und Zeilen. Sie bleibt auf Ihrem Gerät; **Mit dem Team teilen** macht sie zu dem, was andere sehen, bis sie selbst wählen. In **Board einrichten** legen Sie auch fest, wie viele Tage eine erledigte Karte auf einem Kanban-Board bleibt. **Berichte** zeigt außerdem für die letzten zwölf Wochen, wie viele Vorgänge in welcher Stufe standen und wie viele Tage jeder erledigte Vorgang gedauert hat. Auf Telefon oder Tablet eine Karte gedrückt halten und dann ziehen. Sind die Zeilen nach Person, Priorität oder übergeordnetem Vorgang gebildet, übernimmt eine Karte, die in eine andere Zeile gezogen wird, Person, Priorität oder übergeordneten Vorgang dieser Zeile. Spalte, Zeile und Platz ändern sich gemeinsam: Lehnen der Workflow oder Ihre Rechte einen Teil ab, ändert sich nichts, die Karte bleibt, wo sie war, und die Meldung nennt den Grund.

Um mehrere Vorgänge auf einmal zu ändern, wählen Sie sie in der Liste aus und klicken auf **Vorgänge ändern**. Jeder Vorgang wird für sich geändert; die Meldung nennt die, die nicht geändert wurden, und warum.

Hat jemand versehentlich ein Passwort in einen Vorgang geschrieben? Nehmen Sie es zuerst aus dem Vorgang heraus. Öffnen Sie dann auf der Seite des Vorgangs **Verlauf** und wählen Sie neben dem Eintrag **Alten Text entfernen**. Das geht für Titel, Beschreibung und eigene Felder, Eintrag für Eintrag. Der Eintrag bleibt, mit Person und Zeit; der Text ist endgültig weg, auch wo andere Einträge desselben Feldes ihn wiederholen. Das kann, wer im Projekt Vorgänge löschen darf. Das Prüfprotokoll hält fest, dass es geschehen ist. Ändern Sie das Passwort trotzdem: Andere können es gesehen haben.

Gelöschte Vorgänge und Kommentare werden nach 90 Tagen endgültig entfernt. Ein Vorgang mit gebuchter Zeit behält Nummer und Titel.

<!-- help: Work::Deleted -->
## Einen gelöschten Vorgang zurückholen

**Löschen** auf der Seite eines Vorgangs fragt nicht nach, weil Sie es zurücknehmen können.

1. Gerade gelöscht? Wählen Sie **Rückgängig** in der Meldung, die erscheint.
2. Später öffnen Sie **Vorgänge** > Projekt > **Backlog** und wählen unten **Gelöschte Aufgaben**. Die Liste zeigt, wer welchen Vorgang wann gelöscht hat.
3. Wählen Sie neben dem Vorgang **Zurückholen**.

Das geht 90 Tage lang, für alle, die im Projekt Vorgänge löschen dürfen. Der Vorgang kommt mit Nummer, Kommentaren, Dateien und Verknüpfungen zurück. Wurde der übergeordnete Vorgang gelöscht, steht er für sich; ist sein Sprint abgeschlossen oder nicht mehr da, geht ein offener Vorgang ins Backlog. Ein Vorgang mit Vorgängen darunter lässt sich nicht löschen. Gebuchte Stunden bleiben unberührt.

<!-- help: Projects::Plan -->
## Über die Zeit planen

Öffnen Sie das Projekt, dann **Plan**. Arbeitspakete, Vorgänge und Meilensteine sehen Sie als Balken über die Zeit.

1. Ziehen Sie einen Balken, um ihn zu verschieben, oder seine Enden, um die Dauer zu ändern. Sie können die Daten auch daneben eingeben oder die Pfeiltasten nutzen.
2. Wählen Sie **Neuer Meilenstein** für einen Tag, bis zu dem etwas erreicht sein muss.
3. Ziehen Sie den Punkt neben einem Balken auf einen anderen Balken für eine Abhängigkeit, oder wählen Sie **Abhängigkeit**. Ein roter gestrichelter Pfeil heißt: Diese Daten passen nicht zusammen. Nichts verschiebt sich von selbst.
4. Wählen Sie **Export** für ein PDF zum Drucken oder ein Bild.

Ein Arbeitspaket mit Paketen darunter umfasst diese immer. Unter **Vorgänge** finden Sie auch die Ansichten **Kalender** und **Zeitleiste**.

<!-- help: Projects::History -->
## Sehen, wer was geändert hat

Öffnen Sie das Projekt, dann **Verlauf**. Sie sehen, neueste zuerst, wann und von wem das Projekt, seine Verträge und seine Arbeitspakete angelegt oder geändert wurden und welche Felder geändert wurden. Der Verlauf hält die Namen der Felder fest, nicht deren alte und neue Werte. Ein Feld, das Sie nicht sehen dürfen, zum Beispiel das Geldbudget ohne das Recht dazu, erscheint als **Eingeschränktes Feld**. Ein eigenes Feld Ihrer Firma, das Sie nicht sehen dürfen, fehlt ganz. Wer das Projekt öffnen darf, darf auch seinen Verlauf öffnen.

<!-- help: Projects::StatusReports -->
## Einen Statusbericht schreiben

Öffnen Sie das Projekt, dann **Statusberichte**, dann **Neuer Bericht**. Wählen Sie den Zeitraum und den Zustand des Projekts und schreiben Sie die Höhepunkte, die Risiken und die nächsten Schritte. Neben Ihrem Text zeigt die Seite die gebuchten, freigegebenen und geplanten Stunden und die Meilensteine des Zeitraums. Solange der Bericht ein **Entwurf** ist, sind diese Zahlen aktuell und Sie können ihn ändern oder löschen. **Freigeben** versiegelt den Bericht: Die Zahlen werden so festgehalten, wie sie in diesem Moment sind, und weder der Bericht noch seine Zahlen können danach geändert oder gelöscht werden. Zur Korrektur erstellen Sie eine **Neue Version** des freigegebenen Berichts, die als neuer Entwurf beginnt. Solange der Bericht ein Entwurf ist, zeigt die Seite auch die **bis zum Ende des Zeitraums gebuchten** Stunden (alle Tage bis zum letzten Tag des Zeitraums, auch die davor) und in einem Hinweis, wie viele davon **nach Ende des Zeitraums erfasst** wurden, mit ihren Stunden: Diese nachgebuchten Einträge sind in der Zahl enthalten. Ein Eintrag zählt nach dem Tag seiner ersten Erfassung; ein mit einem anderen zusammengeführter oder geänderter Eintrag behält diesen Tag. Was solchen älteren Einträgen nach Ende des Zeitraums **hinzugefügt oder abgezogen** wurde, steht in einem eigenen Hinweis; auf ein anderes Arbeitspaket verschobene Zeit zählt als beides. Änderungen werden je Person, Tag und Arbeitspaket zusammengezählt, genannt wird nur der Rest: was zurückgenommen wurde, zählt nicht, und 3:00 Stunden, die geleert und als 4:00 neu eingetragen wurden, zählen als 1:00 Stunde hinzugefügt. Auf die Rolle im Projekt kommt es dabei nicht an. Bei Zeiträumen, die vor der Einführung endeten, nennt der Hinweis den Tag, ab dem Änderungen bekannt sind. Bringen Korrekturen die nachgebuchten Minuten auf null oder darunter, nennt der Hinweis die Einträge ohne Stunden. Der Zeitraum endet mit seinem letzten Tag in der Zeitzone der Firma. Ein freigegebener Bericht zeigt sie nicht und behält seine versiegelten Zahlen; legen Sie eine **Neue Version** an, um nachgebuchte Einträge zu berichten. Die Stunden **bis zum Berichtsstand** sind die Summen des Projekts bis zu der auf dem Bericht genannten Zeit; die Stunden **für die Tage des Zeitraums** sind nur die an den Tagen vom ersten bis zum letzten Tag des Zeitraums geleisteten, beide eingeschlossen. Ein Bericht, der freigegeben wurde, bevor die Stunden des Zeitraums gezeigt wurden, hat nur die Summen bis zum Berichtsstand. Ein Statusbericht enthält keine Geldbeträge. Mit dem Recht zum Senden schickt **Per E-Mail senden** an einem freigegebenen Bericht dessen PDF, erstellt aus den versiegelten Zahlen, an Kontakte des Kunden mit E-Mail-Adresse: Wählen Sie bis zu fünf aus und fügen Sie bei Bedarf eine kurze Notiz hinzu. Andere Empfänger sind nicht möglich, ein Bericht kann an höchstens 50 Adressen am Tag gesendet werden (von Ihnen höchstens 100 insgesamt), unter dem Bericht zeigt die Seite, wie viele E-Mails verschickt wurden und wann die letzte, und sie nennt E-Mails, die nicht gesendet werden konnten, zum Beispiel weil der Kontakt inzwischen entfernt wurde, und der Versand wird ohne die Adressen protokolliert. Eine gesendete E-Mail kann nicht zurückgeholt werden.

Gebuchte Stunden enthalten auch Zeit, die noch nicht freigegeben ist, und Zeit, die zur Korrektur zurückgegeben wurde. Freigegeben heißt auf dem Stundenzettel freigegeben; das sind weder die abrechenbaren noch die fakturierten Stunden, ein Bericht ist also kein Nachweis für die Abrechnung. Die Stunden des Zeitraums werden dem Tag zugeordnet, an dem gearbeitet wurde, nicht dem Tag der Buchung oder der Freigabe. Die Summen gelten für die auf dem Bericht genannte Zeit, nicht für das Ende des Zeitraums, und sind deshalb nicht gleich der Summe der Zeiträume. Zeit, die nach der Freigabe eines Berichts gebucht, freigegeben oder korrigiert wird, ist nicht darin: Geben Sie den Bericht frei, wenn die Zeit des Zeitraums freigegeben und der Monat gesperrt ist, und erstellen Sie bei einer Änderung eine neue Version. Solange ein Entwurf noch nicht freigegebene Zeit seines Zeitraums hat, nennt die Seite die Zahl dieser Einträge und wiederholt sie bei der Freigabe; die Freigabe bleibt möglich.

Hat der Administrator die KI für Statusberichte eingeschaltet, hat ein Entwurf im Bearbeitungsdialog **Text vorschlagen**. Es füllt die noch leeren Felder Höhepunkte, Risiken und nächste Schritte aus den Zahlen, den Meilensteinen und dem Bericht davor; Text, den Sie geschrieben haben, bleibt, wie er ist, und nichts wird gespeichert, bevor Sie auf Speichern drücken. Der Bericht geht an Ihren Kunden, lesen und korrigieren Sie den Vorschlag deshalb immer, bevor Sie speichern und freigeben: Er kann falsch oder unvollständig sein. Die KI ist optional und jeder Vorschlag wird protokolliert.

<!-- help: Automation::Rules Automation::Rule Automation::Runs AutomationPro::Approvals AutomationPro::Approval -->
## Regeln die Arbeit machen lassen

Der Administrator schaltet das Modul Automatisierung ein. Öffnen Sie **Automatisierung > Neue Regel**.

1. Wählen Sie, was die Regel auslöst, zum Beispiel "Ein Vorgang wechselt den Status", und für welches Projekt. Regeln für die ganze Firma legen Administratoren an.
2. Unter **Nur wenn** steht eine Bedingung in der Sprache der Vorgangssuche, zum Beispiel `priorität = hoch`. Leer heißt für alle. Bei Rechnungen, Abwesenheiten und Zeiten wählen Sie die Bedingungen aus einer Liste, zum Beispiel „Betrag (brutto) ist mindestens 5000 BAM“. Alle müssen zutreffen. Beträge werden nur in derselben Währung verglichen, legen Sie also je Währung eine Regel an. Stunden sind alle eingereichten Stunden der Woche, auch wenn sie in Teilen eingereicht wird.
3. Fügen Sie Schritte hinzu: zuweisen, Status ändern, kommentieren, Vorgang anlegen, jemanden benachrichtigen. Wörter wie `{{task.key}}` füllen sich selbst. Felder setzen oder leeren Sie mit dem Schritt „Felder des Vorgangs ändern“, auch die eigenen der Firma. Ein Feld, das ein Projekt nicht verwendet, wird ausgelassen und im Protokoll genannt. Ein Schritt kann die Fälligkeit nicht vor den Beginn setzen; die Regel wird erst gespeichert, wenn beides zusammenpasst. Ein Kommentar einer Regel nennt die Regel.
4. **Ausprobieren** zeigt, was die Regel tun würde, ohne es zu tun. Wählen Sie etwas, das in den letzten 30 Tagen geschah, oder geben Sie die Werte selbst ein. Zu jeder Bedingung steht da, was gefragt war, welcher Wert vorlag und ob sie erfüllt ist. **Letzte 30 Tage** sagt, wie oft die Regel gelaufen wäre und wie viele E-Mails sie gesendet hätte. Angeboten wird nur, was Sie sehen dürfen; was vor dem Update geschah, fehlt. Die Werte des Ereignisses sind die von damals; ein Vorgang wird so gesucht, wie er heute ist.
5. Speichern und einschalten.

Eine Regel darf nur, was ihr Besitzer darf. Wer sie speichert oder einschaltet, wird Besitzer. Das Protokoll unter der Regel zeigt jeden Lauf. Läuft eine Regel zu oft, wird sie angehalten und Sie bekommen eine Nachricht. Laufen die Regeln der ganzen Firma mehr als 10.000 Mal an einem Tag, ruhen sie, bis es weniger sind; sie bleiben eingeschaltet, und die Administration bekommt eine Nachricht. Ein Titel, den eine Regel mit Worten der KI geschrieben hat, geht an niemanden außerhalb, bis Sie den Titel ändern oder jemand ihn genehmigt. Ein Lauf, der wartet, geht mit den Rechten der Person weiter, der die Regel bei seinem Beginn gehörte.

Auch Angebote können Regeln starten: gesendet, angenommen, abgelehnt, drei Tage vor dem letzten Tag ohne Antwort und ohne Antwort abgelaufen. Bedingungen sind der Nettobetrag und der Kunde. Zwei Vorlagen stehen bereit: **Vor dem Ablauf nach dem Angebot fragen** und **Der Projektleitung sagen, dass ein Angebot angenommen ist**. Ist eine Regel nicht gelaufen, steht in ihrem Protokoll, welche Bedingung nicht zutraf und wie der Wert war.

Projekte starten Regeln, wenn sie angelegt, angehalten, wieder aufgenommen oder abgeschlossen werden; Bedingungen sind der Kunde und die Abrechnungsart. Im Schritt **Vorgang anlegen** legt **Das Projekt, in dem es geschah** den Vorgang in dieses Projekt. Die Vorlage **Die ersten Vorgänge eines neuen Projekts anlegen** macht das. Ändert sich ein Vorgang, können auch Ihre eigenen Felder eine Regel starten.

Regeln starten auch, wenn ein Rechnungsentwurf entsteht oder eine Rechnung storniert wird, wenn eine Abwesenheit abgelehnt oder storniert wird und wenn Zeiten genehmigt oder zurückgegeben werden. Die Art einer Abwesenheit und der Grund einer Ablehnung werden nie genannt. Zeiten, über die gemeinsam entschieden wird, sind je Person ein Ereignis mit allen Stunden.

Drei Bedingungen gibt es für jede Regel: **Wann es geschah** (Tage, Stunden, Feiertage), **Rolle der Person, die es tat** und **Vertrag des Projekts**. Es gelten Uhrzeit und Feiertage der Firma, und es zählt, wann es geschah, nicht wann die Regel läuft. Das Ausprobieren und das Protokoll sagen nur, ob die Rolle eine der gewählten ist, nicht welche Rolle jemand hat. Für die Nacht wählen Sie **liegt außerhalb** der Stunden des Tages.

**Was Regeln getan haben**, eine Schaltfläche auf der Seite der Regeln, zeigt die Läufe aller Regeln, deren Protokoll Sie lesen dürfen, die neuesten zuerst. Filtern Sie nach Ergebnis, Tagen, Regel oder Datensatz, zum Beispiel `PORT-12`. Der Verlauf eines Vorgangs führt zu dem Lauf, der ihn geändert hat. Ging es in einem Schritt um etwas, das Sie nicht sehen dürfen oder das es nicht mehr gibt, steht dort nur, dass ein Schritt lief. Ein Lauf erscheint so, wie die Regel damals war: Läufe aus der Zeit, als eine Regel zu einem anderen Projekt gehörte oder etwas fragte, das Sie nicht wissen dürfen, fehlen. Läufe bleiben 90 Tage, übersprungene 7. Läufe von vor dem Update werden über den Datensatz nicht gefunden.

Regeln, die "Von Hand" starten, erscheinen als Schaltfläche im Vorgang.

**Erweiterte Automatisierung** (Business) bringt Regeln nach Zeitplan, Wenn/Sonst, Warten, Genehmigungen, E-Mails und andere Systeme. Beginnen Sie auf der Seite einer neuen Regel mit einer Vorlage: Sie füllt die Regel aus, Sie wählen die Person oder das Projekt, das noch fehlt. Die Schritte **E-Mail senden** und **An ein anderes System senden** brauchen ein eigenes Recht. Werden sie Ihnen nicht angeboten, fragen Sie Ihre Administration.

Mit der **Erweiterten Automatisierung** hebt der Schritt **Einen Wert für spätere Schritte merken** einen kurzen Text für die Schritte danach auf, auch über eine Wartezeit: Geben Sie ihm einen Namen, zum Beispiel `auftrag`, und schreiben Sie `{{kept.auftrag}}`, wo Sie ihn brauchen. Das Protokoll sagt nur, dass etwas aufgehoben wurde, nicht was. Ein Wert mit Worten der KI verlässt die Firma erst, wenn jemand genau diese Worte freigegeben hat. Die Antwort auf eine Freigabe kann eine eigene Regel starten: freigegeben, abgelehnt oder nicht rechtzeitig beantwortet. Die Regel erfährt Betreff und Ergebnis, nie den Kommentar, und den Betreff nur, wenn ihr Besitzer sehen darf, worum es in der ersten Regel ging.

Mit der **Erweiterten Automatisierung** und dem Modul Angebote legt der Schritt **Einen Angebotsentwurf machen** einen Entwurf für einen Kunden mit einer Position an: Text, Menge und Preis. Steuer und Texte kommen von der Firma, wie bei einem Angebot, das Sie selbst beginnen. Der Besitzer der Regel muss Angebote anlegen dürfen. Gesendet wird nichts: Eine Person öffnet den Entwurf, prüft ihn und sendet ihn.

Fragt Sie eine Regel nach einer Genehmigung, bekommen Sie eine Nachricht und sehen es auf der Startseite. Öffnen Sie **Genehmigungen** und genehmigen Sie, oder lehnen Sie mit Begründung ab. Die Seite zeigt allen Gefragten die Texte, die nach einem Ja hinausgehen, mit Empfängern und Preisen; sie werden so gesendet, wie sie dort stehen, auch wenn jemand den Vorgang inzwischen ändert. Eine Genehmigung ist keine Prüfung durch eine zweite Person: Auch der Besitzer der Regel kann gefragt werden, bei einer Antwort der KI aber nicht, wenn noch jemand gefragt wird. Keine Antwort zählt als Nein. Eine Frage wird ein Jahr nach der Antwort gelöscht; im Prüfprotokoll bleibt, was entschieden wurde. 
Eine Genehmigung kann in bis zu fünf Stufen fragen, eine nach der anderen: Wählen Sie im Schritt **Genehmigung einholen** bei den weiteren Stufen **Weitere hinzufügen** und geben Sie jeder ihre Personen und Tage. In einer Stufe genügt ein Ja, oder alle müssen zustimmen. Niemand wird gefragt, bevor er an der Reihe ist; ein Nein beendet alles. **Alle Stufen zeigen** zeigt, wer was gesagt hat und wer danach kommt. Ändert sich inzwischen etwas, das gesendet würde, beginnt eine Genehmigung mit mehreren Stufen von vorn, und wer schon gefragt war, liest warum. Nach zehn Anfängen stoppt sie: Starten Sie die Regel neu, wenn die Texte endgültig sind. Wer die Regel ausgelöst hat, wird zur eigenen Anfrage nicht gefragt; nennt eine Stufe sonst niemanden, stoppt die Regel. Diese Person sieht die Frage, das Ergebnis und die Gründe, aber nicht den Text, der nach einem Ja gesendet wird. Eine Vertretung, die eine Stufe selbst nennt, antwortet nur für sich. Am Vorgang selbst steht nur **Wartet auf Genehmigung**, ohne Namen.

Eine Stufe kann auch den Kunden fragen: Wählen Sie unter **Wer gefragt wird** **Kontakte des Kunden** und schreiben Sie die Frage genau so, wie er sie lesen wird. Ohne Adresse geht sie an die Person, die die Anfrage gesendet hat; andere Adressen müssen Kontakte des Kunden dieser Anfrage oder des Projekts sein, zu dem der Vorgang gehört. Zu einer privaten Anfrage wird nur die Person gefragt, die sie gesendet hat. Jeder Kontakt bekommt eine E-Mail mit einem eigenen Link, und wer ein Konto im Kundenportal hat, findet die Frage auch dort auf der ersten Seite. Zu sehen ist nur dieser Text, keine anderen Stufen, Namen oder Notizen. Das Öffnen des Links entscheidet nichts. Dort gibt der Kontakt seinen Namen ein und wählt **Ja**, oder **Nein** mit einem Grund; die Seite sagt, dass sie nicht prüfen kann, wer er ist. Die Antwort wird mit Name, Zeit und genau dem gezeigten Text aufbewahrt und ändert sich nie. Nach einem Jahr wird sie mit der Genehmigung gelöscht; das Protokoll behält die Entscheidung. Werden die Daten des Kontakts entfernt, gehen Name, Adresse und Kommentar, die Entscheidung bleibt. Ändert sich der Text vor der Antwort, wird der Kunde neu gefragt. Wird der Kontakt entfernt, bekommt er eine andere Adresse oder verliert er den Zugang zum Portal, endet der Link, und der Besitzer der Regel erfährt es, auch wenn die E-Mail nicht gesendet werden konnte. Einen Kunden zu fragen braucht dasselbe Recht wie eine E-Mail zu senden, und Worte der KI erreichen den Kunden erst, wenn Personen der Firma sie in einer Stufe davor genehmigt haben. Das gilt auch für eine Webadresse, die mit einem eingesetzten Wort kommt, etwa mit dem Titel einer Anfrage.

<!-- help: Product::Products Product::Product -->
## Ein Produkt über mehrere Projekte planen

Ein **Produkt** (Edition Business) bündelt die Projekte aller Teams, die es bauen. Öffnen Sie **Produkte**.

1. Wählen Sie **Produkt anlegen**. Geben Sie Name, ein kurzes Kürzel für Listen, die verantwortliche Person und die Projekte an. Sie selbst sind als verantwortlich vorgeschlagen.
2. Ein Projekt arbeitet für ein Produkt. Arbeitet es schon für ein anderes, nennt die Seite dieses Produkt.
3. **Projekte wählen** auf der Seite des Produkts ändert sie später. Projekte, die Sie nicht öffnen dürfen, werden nicht genannt; sie bleiben beim Speichern im Produkt.
4. **Produkt schließen** lässt alles lesbar, ändern kann es niemand mehr. Projekte und Vorgänge laufen weiter. **Wieder öffnen** macht das rückgängig.

Wer das Recht "Produkte ansehen" hat, sieht jedes Produkt. Von dessen Projekten liest jede Person nur die, die sie öffnen darf.

**Worin ein Produkt zählt**: Wählen Sie unter **Produkt bearbeiten** Punkte, Größen XS bis XL, Stunden oder die Anzahl der Vorgänge. Alle Summen des Produkts nutzen dieses Maß. Eine Änderung ändert keinen Vorgang, und aus Punkten werden nie Stunden. Wie viele Punkte eine Größe zählt, legt die Firma in den Einstellungen fest. Zählt ein Produkt in Größen, haben seine Vorgänge ein Feld **Größe**. Eine Summe sagt, aus wie vielen Vorgängen sie kommt; **Die ohne Schätzung zeigen** listet die anderen.

<!-- help: Product::Goals -->
## Ziele schreiben und den Fortschritt sehen, den niemand eintippt

Öffnen Sie ein Produkt, dann **Ziele**. Ein Ziel sagt, was das Produkt erreichen soll.

1. Wählen Sie **Ziel schreiben**: Titel, Warum, Zeitraum und verantwortliche Person. Ein Ziel kann unter einem anderen stehen; es gibt zwei Ebenen.
2. Wählen Sie in einer Initiative das **Ziel**, dem sie dient.
3. Der Fortschritt ist die erledigte von der gesamten Arbeit dieser Initiativen und der Ziele darunter. Niemand tippt ihn ein. "Noch keine Arbeit" heißt, dass es nichts zu zählen gibt, nicht 0 Prozent. Verworfene Initiativen zählen nicht. Ein verworfenes Ziel zählt nicht im Ziel darüber.
4. **Ziel abschließen** sagt, wie es ausging: erreicht, nicht erreicht oder verworfen, mit einem Satz warum. Der Fortschritt dieses Tages bleibt, spätere Änderungen an Vorgängen ändern ihn nicht. **Wieder öffnen** zählt neu. Wer den Ausgang korrigiert, behält den Fortschritt des Tages, an dem das Ziel abgeschlossen wurde.

<!-- help: Product::Initiatives Product::Initiative -->
## Epics mehrerer Teams in einer Initiative bündeln

Ein **Epic** hält Vorgänge eines Projekts zusammen. Eine **Initiative** ist ein großes Vorhaben mit Epics und einzelnen Vorgängen mehrerer Projekte. Öffnen Sie ein Produkt, dann **Initiativen**.

1. Wählen Sie **Initiative anlegen** und geben Sie Titel, Beginn, Ende und die verantwortliche Person an.
2. Wählen Sie **Epics und Vorgänge hinzufügen**. Ein Epic zählt mit allen seinen Vorgängen, deshalb lässt sich ein Vorgang daraus nicht noch einmal hinzufügen.
3. Ein Vorgang oder Epic ist in höchstens einer Initiative. Ist er schon in einer anderen, fragt die Seite, ob er verschoben werden soll. Bekommt ein Vorgang ein Epic einer anderen Initiative, geht er mit ihm dorthin.
4. Die Seite zeigt, wie viel der Arbeit erledigt ist, und neben den geplanten Tagen den ersten und letzten Tag der Vorgänge. Sie sagt auch, wenn die Arbeit über das geplante Ende hinausgeht.
5. Eine gelöschte Initiative lässt sich 90 Tage lang zurückholen. Ihre Epics und Vorgänge bleiben in jedem Fall.

Die Seite eines Epics oder Vorgangs zeigt die Initiative, zu der er gehört.

<!-- help: Product::Roadmap -->
## Den Plan als Roadmap zeigen

Öffnen Sie ein Produkt, dann **Roadmap**. Die Seite **Produkte** hat die Roadmap aller Produkte.

1. Die **Zeitleiste** zeigt Initiativen als Balken und Releases als Marken, nach Monaten oder Quartalen. Verschieben oder dehnen Sie einen Balken mit der Maus. Mit der Tastatur: Gehen Sie auf den Balken, verschieben Sie ihn mit einer Pfeiltaste um einen Monat (mit Umschalt nur sein Ende), dann Enter zum Behalten oder Escape zum Zurücknehmen. **Tage ändern** öffnet dasselbe als Formular.
2. Initiativen ohne Tage stehen in der Liste **Ohne Tage**. **Tage festlegen** setzt sie auf die Zeitleiste.
3. **Jetzt, als Nächstes, später** zeigt eine Richtung, ohne Tage zu versprechen. Verschieben Sie eine Karte mit der Maus, mit dem Finger oder über **Verschieben**. Wählen Sie Zeilen nach Ziel, Produkt, Team oder Person. Eine Initiative zweier Teams steht in beiden Zeilen und zählt in der Zahl darüber einmal.
4. Die Spalte wird von Hand gewählt. Sagen die Tage etwas anderes, schreibt es die Karte, und nichts verschiebt sich von selbst.
5. Filter und Ansicht lassen sich unter **Gespeicherte Ansichten** behalten, für Sie oder für alle.

<!-- help: Product::RoadmapShares -->
## Die Roadmap mit einem Kunden teilen

Öffnen Sie die Roadmap und drücken Sie **Teilen**. Den Knopf sehen nur Personen, die Roadmaps teilen dürfen.

1. Kreuzen Sie die Einträge an, die man außen sehen darf. Am Anfang ist es keiner. Die Markierung zählt sofort, auch für Links, die schon draußen sind. Ab dann ändern nur Personen, die Roadmaps teilen dürfen, was dort zu lesen ist: Titel, Tage, Stand, Spalte und Ziel. Wer Produkte verwalten darf, kann den Eintrag weiterhin wegnehmen.
2. Wählen Sie, was neben dem Titel zu sehen ist: Termine nach Quartal oder Tag, Stand, Produkt, Ziel. Am Anfang ist nichts davon an.
3. Die Vorschau ist die Seite des Kunden, Wort für Wort. Sie sagt nie, dass es andere Einträge gibt.
4. Geben Sie ein, für wen der Link ist, wie viele Tage er gilt und, wenn Sie wollen, ein Passwort. **Link machen** zeigt die Adresse einmal: Kopieren und senden Sie sie.

Darunter sehen Sie jeden Link mit dem letzten Besuch und können ihn zurückziehen. Zurückziehen und Markierung wegnehmen gehen auch, wenn die Lizenz abgelaufen ist. Ein Link endet auch, wenn das Konto der Person geschlossen wird, die ihn gemacht hat.

<!-- help: Product::Backlog Product::Order -->
## Ein Backlog über alle Projekte eines Produkts ordnen

Öffnen Sie ein Produkt, dann **Backlog**. Es zeigt die offenen Vorgänge aller seiner Projekte in einer Reihenfolge.

1. Ziehen Sie einen Vorgang an einen anderen Platz oder wählen Sie **Verschieben**: einen Platz nach oben oder unten, an den Anfang, ans Ende oder an einen Platz nach Nummer. Die Reihenfolge in jedem Projekt bleibt, wie sie ist.
2. Sagen Sie, wie weit ein Vorgang ausgearbeitet ist: **Neu**, **Im Gespräch** oder **Bereit**. Unter **Produkt bearbeiten** wählen Sie, was ein Vorgang dafür braucht: eine Beschreibung, eine Checkliste mit Abnahmekriterien, eine Schätzung. Fehlt etwas, bleibt er, wie er war, und die Seite nennt es.
3. Filtern Sie nach Projekt und Stand, um zu sehen, was beginnen kann.
4. Wer die Vorgänge eines Projekts ordnen darf, kann die Reihenfolge des Produkts übernehmen, hier unter **Reihenfolge in den Projekten** oder im Backlog des Projekts. Zuerst sehen Sie die alten und neuen Plätze. Am selben Tag lässt es sich zurücknehmen.

Vorgänge aus Projekten, die Sie nicht öffnen können, werden nicht gezeigt.

<!-- help: Product::Releases Product::Release -->
## Ein Release planen und Vorgänge aufnehmen

Öffnen Sie ein Produkt, dann **Releases**.

1. Wählen Sie **Release planen**. Geben Sie Name, Version, Beginn und den geplanten Tag an.
2. Wählen Sie auf der Seite des Releases **Vorgänge hinzufügen**. Vorgänge und Epics finden Sie über den Schlüssel oder Wörter im Titel. Ein Epic bringt alle seine Vorgänge ohne eigenes Release mit.
3. **Release** lässt sich auch im Vorgang setzen, oder in der Vorgangsliste für viele auf einmal. Ein Vorgang ist in höchstens einem Release.
4. Zum Herausnehmen Vorgänge ankreuzen und **Aus dem Release nehmen** wählen.
5. **Release verwerfen** fragt, wohin die offenen Vorgänge gehen: in ein anderes Release oder in das Backlog. Erledigtes bleibt, und kein Vorgang wird gelöscht.

Wer einen Vorgang ändern darf, darf ihn in ein Release nehmen. Die Tage des Releases ändert nur, wer Produkte verwalten darf. Jede Änderung steht im Verlauf des Vorgangs und des Releases. Ein Projekt verlässt ein Produkt erst, wenn keiner seiner Vorgänge mehr in einem offenen Release oder einer Initiative ist.

Die Zahlen zählen Vorgänge der Projekte, die Sie öffnen dürfen. Zeigt Ihre Firma ganze Zahlen, sagt die Seite, wenn auch Arbeit in anderen Projekten gezählt ist.

**Das Release ist draußen**: Wählen Sie **Veröffentlichen**, geben Sie den wirklichen Tag ein (heute oder früher) und sagen Sie, wohin die offenen Vorgänge gehen. Die Seite hält fest, wie viel von allem Geplanten erledigt war und um wie viele Tage es später oder früher kam. Spätere Änderungen an Vorgängen ändern das nicht. Aus Versehen? Am selben Tag öffnet **Zurücknehmen** das Release wieder, mit oder ohne die verschobenen Vorgänge, solange keine Notizen veröffentlicht sind.

**Arbeit Tag für Tag**: Die Seite eines Releases zeigt die gesamte und die erledigte Arbeit für jeden Tag, so sieht man auch neue Arbeit und nicht nur erledigte. **Was übrig ist** dreht das Bild um, **Tabelle** zeigt die Zahlen. Nach zwei Wochen erledigter Arbeit schätzt die Seite ein Ende aus dem Tempo der letzten vier Wochen. Ist das Release draußen, bleibt das Bild, wie es an diesem Tag war. Geben Sie einen früheren Tag ein, endet es an diesem Tag. Das Tempo zählt nur, was in diesen Wochen erledigt wurde. Ohne Schätzung der offenen Vorgänge gibt es kein geschätztes Ende. Bei mehr als 5.000 Vorgängen werden die Tage nicht gezeichnet; die Zahlen bleiben vollständig.

**Arbeit und Zeit des Teams**: Solange ein Release noch kommt, vergleicht seine Seite die offene Arbeit mit der Zeit, die das Team hat.

- Ein Produkt, das in **Stunden** zählt, zeigt die Stunden der Personen in seinen Projekten bis zum geplanten Tag und wie viele zu viel sind oder übrig bleiben. Arbeitszeiten, Feiertage und genehmigte Abwesenheiten sind darin. Nicht darin ist Arbeit für andere Projekte.
- **Zeit festlegen** sagt, wie viel ihrer Zeit jede Person für dieses Release hat. 0 heißt, dass die Person nicht daran arbeitet.
- Ein Produkt, das in **Punkten** oder **Vorgängen** zählt, zeigt, wie viele Sprints beim Tempo der letzten drei nötig sind und wie viele noch bleiben.
- Offene Vorgänge ohne Schätzung werden genannt und stecken in keiner Zahl. Solange es welche gibt, sagt die Seite nie, dass es passt.
- Abwesenheiten zählen als Durchschnitt des ganzen Teams, so erfährt hier niemand, wer fehlt. Bei weniger als zwei Personen außer Ihnen gibt es keine Zahl.

<!-- help: Product::Notes -->
## Die Notizen zu einem Release schreiben

Öffnen Sie ein Release, dann **Notizen**.

1. **Entwurf machen** setzt die Titel erledigter Vorgänge in Gruppen: neu, besser, repariert. Schlüssel, Namen von Personen, offene Vorgänge und Vorgänge mit dem Label "internal" sind nicht darin. Die Firma kann in den Einstellungen ein anderes Label wählen.
2. Machen Sie die Sätze gut und wählen Sie **Entwurf speichern**. Machen Sie später noch einmal einen Entwurf, bleibt Ihr Text, und das Neue steht daneben. Lesen Sie den Entwurf vor dem Veröffentlichen: In einem Titel kann etwas stehen, das nicht für Kunden ist. Hat inzwischen jemand anders den Entwurf gespeichert, wird Ihrer nicht gespeichert, und der andere bleibt.
3. Schreiben Sie den Text für jede Sprache der Firma. **Veröffentlichen** nennt die fehlenden; Sie können auch ohne sie veröffentlichen.
4. Eine veröffentlichte Version bleibt, wie sie ist. Eine Korrektur wird Version 2, und beide lassen sich lesen.

Ist KI eingeschaltet, schlägt **Sätze machen** einen Text vor. Er wird nur verwendet, wenn Sie ihn übernehmen, und nichts wird von selbst veröffentlicht. Wer das Produkt nur sehen darf, liest veröffentlichte Notizen und keinen Entwurf.

<!-- help: Product::Ideas Product::Idea -->
## Ideen sammeln und abstimmen

Öffnen Sie ein Produkt, dann **Ideen**.

1. **Idee vorschlagen** braucht nur einen Titel. Während Sie tippen, erscheinen ähnliche Ideen: Stimmen Sie für eine davon, wenn sie dasselbe sagt.
2. Der Knopf mit dem Pfeil ist Ihre Stimme. Drücken Sie noch einmal, um sie zurückzunehmen. Jeder hat eine Stimme, und wer eine Idee vorschlägt, hat für sie gestimmt.
3. Hat ein Kunde danach gefragt, nennen Sie den Kunden und den Kontakt. Es wird ihnen nichts geschickt. Wer Kunden nicht sehen darf, liest nur, wie viele gefragt haben.
4. Dateien wie eine Skizze kommen auf der Seite der Idee dazu.

Wer über Ideen entscheiden darf, setzt den Stand: neu, in Prüfung, geplant, erledigt oder abgelehnt. Bis dahin kann der Verfasser den Text ändern.

**Auf eine Idee antworten**: Öffnen Sie die Idee und drücken Sie **Entscheiden**. Wählen Sie den Stand und schreiben Sie die Antwort; eine abgelehnte Idee braucht eine. Das Fenster zeigt, wer davon erfährt: Personen der Firma bekommen eine Mitteilung, Kontakte, die gefragt haben, eine Mail in der Sprache ihres Kunden. Nehmen Sie den Haken bei einem Kontakt weg, der keine bekommen soll. Die Mail enthält Titel, Stand und Antwort, sonst nichts.

Die **interne Notiz** ist ein zweites Feld. Nur wer über Ideen entscheidet, liest sie, und sie steht in keiner Mail. Ist eine Idee erledigt, lassen sich die veröffentlichten Notizen eines Releases als Antwort übernehmen.

**Ideen von Kunden**: Mit dem Modul **Service-Desk** können Kontakte Ihrer Kunden im Portal Ideen für ein Produkt senden. Drücken Sie auf der Seite der Ideen **Ideen von Kunden** und schalten Sie es für das Produkt ein. Dafür braucht es das Recht, über Ideen zu entscheiden.

- Was ist was: Eine **Idee** ist ein Wunsch für das Produkt. Was nicht funktioniert, oder eine Frage, ist eine **Anfrage** und gehört in den Service-Desk. Das sagt auch das Portal den Kunden.
- Bei einer Idee aus dem Portal steht der Kunde, für alle, die Kunden sehen dürfen. Alle dieses Kunden mit Zugang zum Portal lesen Text, Stand und Antwort. Die Worte eines Kunden ändert niemand.
- Nennen Sie bei einer Idee Ihres Teams einen Kunden, sieht dieser davon nichts.
- **Allen Kunden zeigen** auf der Seite einer Idee: Schreiben Sie einen Titel für außen. Alle Kunden im Portal lesen dann diesen Titel, den Stand und die Antwort und können die Idee unterstützen. Sie lesen nie den Text, die Dateien, die interne Notiz oder wer gefragt hat. Das Fenster zeigt, was sie lesen; achten Sie auf Namen, die andere nichts angehen.
- Ob Kunden die Zahl der Stimmen sehen, gilt je Produkt. Ohne das sehen sie nur ihre eigene.
- Einen neuen Stand und eine Antwort lesen Kunden im Portal, sobald Sie speichern. Ein Kontakt, der nur abgestimmt hat, steht für die Mail zur Wahl und ist nicht angekreuzt. Beenden Sie den Zugang eines Kontakts, bleiben seine Ideen und Stimmen, und er bekommt keine Mail mehr.
- Von einem Konto kommen höchstens 10 Ideen in einer Stunde.

**Arbeit daraus machen**: macht aus einer Idee ein Epic, einen Vorgang oder eine Initiative. Titel und Text werden übernommen, und Sie können sie vorher ändern. **Arbeit verknüpfen** zeigt auf einen Vorgang, den es schon gibt. Idee und Arbeit zeigen sich dann gegenseitig: Der Vorgang sagt, aus welcher Idee er kommt und wie viele Stimmen sie hat, nie welcher Kunde gefragt hat. Der Stand der Idee ändert sich nur, wenn Sie das Kästchen ankreuzen.

<!-- help: ServiceDesk::TargetReport -->
## Einem Kunden zeigen, wie viele Zielzeiten eingehalten wurden

Öffnen Sie **Service-Desk** > **Eingehaltene Zielzeiten**. Die Seite gehört zur Business Edition. Sie beantwortet eine Frage: Wie oft haben Sie die zugesagte Zeit eingehalten? Festgelegt wird diese Zeit unter **Servicezeiten**; diese Seite zählt nur.

1. Wählen Sie die Tage, zum Beispiel den letzten Monat. Jeder Kunde und jeder Vertrag hat eine Zeile, aus den Projekten, die Sie sehen.
2. "38 von 40, 95,0 %" heißt: 40 erste Antworten wurden gezählt, 38 davon kamen rechtzeitig. Eine Anfrage, die noch offen ist und deren Zeit abgelaufen ist, zählt als verspätet. Eine, die noch Zeit hat, zählt noch nirgends.
3. Eine Zielzeit zählt an dem Tag, an dem sie eingehalten wurde oder abgelaufen ist. Jede Anfrage wird an der Zielzeit gemessen, mit der sie begonnen hat, auch wenn die Zielzeiten seither geändert wurden. Eine andere Priorität ändert die Zielzeit nur, solange sie nicht verpasst ist. Eine Anfrage, die ohne Antwort gelöst wurde, zählt bei den Lösungen, nicht bei den ersten Antworten. Eine Anfrage, die eine Regel geschlossen hat, weil niemand geantwortet hat, zählt an diesem Tag als gelöst, und was eine Regel geschrieben hat, ist keine erste Antwort.
4. Bei weniger als 10 steht kein Prozentsatz: Er würde mehr sagen, als bekannt ist.
5. **2 verspätet** listet diese Anfragen auf: um wie viel, und warum ihre Zeit stillstand. "0:00 Servicestunden" heißt, dass die Antwort nach Ende der Servicestunden kam.
6. **Als Datei** liefert dieselben Zahlen für eine Tabelle, mit der Zeitzone und dem Tag der Erstellung. Eine Anfrage wieder zu öffnen oder einem anderen Vertrag zuzuordnen ändert auch frühere Monate. Bewahren Sie die Datei auf, die Sie gesendet haben.

Zahlen nach Person gibt es nicht, und das ist Absicht.

<!-- help: ServiceDesk::RatingReport -->
## Sehen, wie zufrieden Kunden sind

Öffnen Sie **Service-Desk** > **Zufriedenheit**. Die Seite gehört zur Edition Business. Sie zeigt, was Kontakte geantwortet haben, als sie zu einer geschlossenen Anfrage gefragt wurden. Ein Administrator schaltet die Frage in den **Portal-Einstellungen** ein.

1. Wählen Sie die Tage, zum Beispiel die des letzten Monats. "85 % zufrieden, 20 von 50 beantwortet" heißt: 50 Fragen gingen hinaus, 20 Personen haben geantwortet, und 17 davon haben 4 oder 5 von 5 gewählt.
2. Darunter stehen dieselben Zahlen je Kunde und je Anfrageart, und je Monat, wenn Sie mehr als einen gewählt haben. Wählen Sie einen Namen, um nur diesen zu sehen.
3. Die Liste beginnt mit denen, die am wenigsten zufrieden sind, mit ihrem Kommentar. Die Nummer führt zur Anfrage.
4. Eine Frage zählt in dem Monat, in dem die Anfrage geschlossen wurde. Ändert jemand die Antwort, zählt nur die letzte. Eine Frage, deren E-Mail nicht ankam, zählt nicht. Ein vergangener Monat kann sich noch ändern: Antworten lassen sich bis 14 Tage nach der Frage geben oder ändern.
5. Bei weniger als 10 Antworten gibt es keine Prozentzahl: Sie würde mehr sagen, als man weiß.
6. **Als Datei** liefert die Zahlen für eine Tabelle, ohne die Kommentare.

Sie sehen die Kunden der Projekte, die Sie sehen. Zahlen nach Personen gibt es absichtlich nicht: Eine Bewertung gilt der Anfrage, nicht der Person, die daran gearbeitet hat.
