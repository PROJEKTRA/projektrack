# Schnellstart: Administration

Richten Sie Ihre Firma in einem Zug ein. Installation und Aktualisierung: `docs/admin/plain-hosting.md`. Ihre Rolle verlangt die Zwei-Faktor-Anmeldung: siehe Schnellstart für Mitarbeiter. Manche Seiten fragen zuerst nach einem Code aus Ihrer Authenticator-App. Jeder Code gilt einmal; ohne Telefon verwenden Sie einen Wiederherstellungscode.

Die Bezeichnungen in der Oberfläche können leicht abweichen.

<!-- help: admin/Users -->
## Benutzer und Rollen

1. Öffnen Sie **Benutzer** und wählen Sie **Einladen**.
2. Geben Sie **Name** und **E-Mail** ein, wählen Sie eine oder mehrere **Rollen**. Mit **Projekt hinzufügen** ist die Person von Anfang an Mitglied, mit der gewählten Rolle; Sie sehen die Projekte, deren Mitglieder Sie verwalten. Dann **Einladung senden**. Die Mail nennt Rollen und Projekte.
3. Die Person erhält eine E-Mail mit einem Link für das Passwort. Er gilt 7 Tage. Hat die Person ihn nicht rechtzeitig genutzt, wählen Sie **Einladung erneut senden**. Kommt die Mail nicht an, wählen Sie **Passwort setzen**: Das Konto ist sofort aktiv, und Sie geben das Passwort persönlich oder telefonisch weiter, nie per Mail. Bei der ersten Anmeldung muss die Person ein eigenes Passwort wählen.
4. Prüfen Sie die Spalte **Zwei-Faktor**. Pflicht ist sie für **Administrator**, **Controller** und **Steuerberater**. Verliert oder wechselt eine Person ihr Telefon, wählen Sie **Zwei-Faktor zurücksetzen**: Die Person wird überall abgemeldet, per Mail informiert und richtet den zweiten Faktor bei der nächsten Anmeldung neu ein.
5. Ändern Sie später mit **Bearbeiten** Name, E-Mail und Rollen. Die alte Adresse erfährt von der Änderung. Eigene Daten ändern Sie in den Einstellungen, und der letzte Administrator behält die Rolle.
8. Wenn jemand geht, wählen Sie **Deaktivieren** und bestätigen. Die Person kann sich nicht mehr anmelden; offene Sitzungen, API-Tokens und geteilte Links der Person enden sofort. Die Daten bleiben, und die Lizenz zählt die Person nicht mehr. **Wieder aktivieren** macht es rückgängig. Sich selbst, den letzten Administrator und jemanden, dessen Rollen mehr erlauben als Ihre, können Sie nicht deaktivieren.

| Rolle | Für |
|---|---|
| Administrator | Alles in der Firma |
| Controller | Kunden, Verträge, Sätze, Monatsabschluss, Rechnungen |
| Projektleiter | Projekte anlegen, Kunden (Ansicht) und deren Kontakte |
| Mitarbeiter | Eigene Zeit buchen |
| Serviceagent | Aufgaben aller Projekte, eigene Zeit, Kunden (Ansicht) |
| Product Owner | Aufgaben in allen Projekten planen, eigene Zeit |
| Extern | Eigene Zeit buchen |
| Steuerberater (nur lesen) | Ein externer Steuerberater: Rechnungen, ihr Export und Kontoauszüge der Kunden, die Bank mit Belegen und Kassenbuch sowie empfangene E-Rechnungen. Legt nichts an und ändert nichts. Auslagen der Mitarbeiter sind nicht enthalten. Die Person zählt als Vollbenutzer |

Genehmigung und Leistungsnachweise kommen mit der Projektrolle, nicht mit der Rolle hier.

Viele Personen auf einmal? Wählen Sie **Aus einer Liste einladen**.

1. Bereiten Sie eine CSV-Datei oder eine Tabelle (XLSX) mit den Überschriften **Name**, **E-Mail** und **Rollen** in der ersten Zeile vor, höchstens 200 Zeilen und 2 MB. Mehrere Rollen in einer Zelle trennt ein Komma.
2. Wählen Sie die Datei und dann **Datei prüfen**. Jede Zeile zeigt **Wird eingeladen**, **Schon vorhanden** oder **Fehlerhaft**, mit dem Grund. Gesendet wird noch nichts.
3. Wählen Sie die Schaltfläche mit der Zahl, zum Beispiel **12 Personen einladen**. Bestätigen Sie mit Ihrem Code und wählen Sie die Schaltfläche erneut. Die E-Mails gehen nacheinander hinaus.

Fehlerhafte und schon vorhandene Zeilen bleiben aus. Korrigieren Sie sie und senden Sie dieselbe Datei erneut: Niemand bekommt eine zweite E-Mail. Eine Rolle, die mehr erlaubt als Ihre, macht die Zeile fehlerhaft. Hat Ihr Tarif zu wenige Plätze, wird niemand eingeladen, und die Seite sagt, wie viele fehlen. Projekte stehen nicht in der Datei: Nehmen Sie die Personen im Projekt ins Team auf.

Sie suchen jemanden für ein Projekt? Wählen Sie unter **Mehr** **Fähigkeiten und Sprachen** und vermerken Sie, was jemand kann und welche Sprachen er oder sie spricht. Das Feld **Name, Adresse, Fähigkeit oder Sprache** über der Liste findet die Person dann danach. Sie sieht die Einträge in ihrem Profil, und sie gehören zum Export ihrer Daten. Vermerken Sie nur, was die Arbeit braucht.

Unter **Mehr** > **Erster und letzter Tag** tragen Sie ein, von wann bis wann jemand in der Firma ist. Arbeitsstunden zählen nur zwischen diesen Tagen, zum Beispiel in den Stunden eines Sprints: Ist Mittwoch der erste Tag, hat die Woche drei Tage. Ein leerer Tag heißt, dass er nicht bekannt ist. Das Konto bleibt nach dem letzten Tag offen; deaktivieren Sie es ebenfalls. Beide Tage sieht nur, wer Benutzer verwaltet, und sie gehören zum Export der Daten der Person. Die Überstunden zählen wie bisher.

Ist ein Gerät verloren, beendet **Passkeys entfernen** unter **Mehr** die Anmeldung mit allen Passkeys der Person. Das Zurücksetzen der Zwei-Faktor-Authentifizierung tut dasselbe.

<!-- help: admin/Departments -->
## Abteilungen

Unter **Benutzer** > **Abteilungen** fassen Sie Menschen zusammen, zum Beispiel "Design" mit sechs Personen und einer Leitung. Eine Person ist höchstens in einer Abteilung: Wer aus einer anderen gewählt wird, wechselt hierher.

Danach können Sie eine Abteilung unter **Benutzer**, im Teamkalender und unter **Abwesenheiten > Arbeitszeit (Plan)** ansehen. Dort stehen die Personen untereinander mit Soll, gebuchten Stunden und Überstunden des Jahres; ein Klick auf den Namen öffnet die Person.

Eine Abteilung gibt niemandem ein Recht: Was jemand sehen und tun darf, kommt aus den Rollen. Einzige Ausnahme ist die Leitung: Sie darf die Auslastung ihres Teams sehen, wo die Firma sie zeigt. Deshalb kann sich niemand selbst zur Leitung machen, der die Auslastung anderer nicht ohnehin sehen darf. Im Teamkalender werden nur Abteilungen angeboten, in denen jemand ist, den Sie sehen dürfen; wer dort eine Kollegin oder einen Kollegen sieht, kann so auch die Abteilung herausfinden. Ihr Name sollte deshalb nichts Vertrauliches verraten. Löschen Sie eine Abteilung, bleiben ihre Leute ohne Abteilung.

<!-- help: admin/Roles admin/Role -->
## Rollen und Rechte

Öffnen Sie **Rollen und Rechte**. Jede Rolle sagt, wofür sie da ist, wie viele Personen sie haben und ob sie einen zweiten Faktor verlangt. **Alle Rollen nebeneinander** zeigt die Rechte als Tabelle.

1. Öffnen Sie eine Rolle. Jedes Recht hat eine Erklärung, und ein Hinweis daneben sagt, warum es heikel ist, etwa **Geld** oder **Verlässt die Firma**. Rechte, die Sätze, Kosten und Beträge öffnen, stehen zuerst.
2. Setzen oder entfernen Sie Rechte. Die Leiste unten zeigt, was Sie geben und was Sie nehmen. **Änderungen speichern** gilt ab dem nächsten Klick aller mit dieser Rolle.
3. Sie brauchen etwas anderes? Wählen Sie **Kopieren**, geben Sie einen Namen ein und ändern Sie die Rechte. Eine eigene Rolle löschen Sie, sobald niemand sie mehr hat. Die mitgelieferten Rollen bleiben.
4. **Ansehen als** zeigt das Programm so, wie diese Rolle es sieht. Dieselbe Schaltfläche steht unter **Benutzer** neben jeder Person; dann zählen auch deren Projekte. Solange Sie ansehen, lässt sich nichts ändern. Seiten über Sie selbst, etwa Stunden, Abwesenheiten und Nachrichten, bleiben Ihre eigenen. Genehmigungen zeigen, was Sie ohnehin sehen dürfen. **Vorschau beenden** bringt Ihre Rechte zurück.

Sie können nur ein Recht geben, das Sie selbst haben. Ein Administrator kann jedes geben. Die Rollen in Projekten stehen auf derselben Seite und gelten nur in dem Projekt, in dem jemand sie hat. Das Prüfprotokoll behält, wer was geändert und wer wie wer angesehen hat.

Programme verwenden `/api/v1/roles` und `/api/v1/project-roles` mit einem Token für den Bereich `core:people`. Ein solches Token gilt höchstens 30 Tage.

<!-- help: admin/PersonData -->
## Daten einer Person, und eine Person, die gegangen ist

Öffnen Sie **Benutzer** und wählen Sie neben der Person **Daten**. Dafür brauchen Sie das Recht für Datenschutzanfragen (`core.data_requests.manage`), Ihr Passwort und Ihren Code.

1. Jemand fragt, was Sie über ihn speichern? Wählen Sie **Datei herunterladen**. Das ZIP enthält je Bereich eine lesbare Datei: Konto, Zeiten, Abwesenheiten, Auslagen, Aufgaben und mehr. Es enthält auch Notizen zu Abwesenheiten und die Bankverbindung; geben Sie es nur dieser Person. Daten ausgeschalteter Module sind ebenfalls darin.
2. Jemand ist gegangen, und Sie möchten nur behalten, was das Gesetz verlangt? Deaktivieren Sie die Person zuerst. Dann zeigt die Seite, was gelöscht wird, was ohne Namen bleibt und was wie ausgestellt bleibt.
3. Etwas ist noch offen, etwa nicht freigegebene Zeit oder eine nicht erstattete Auslage? Die Seite nennt es. Schließen Sie es zuerst ab.
4. Geben Sie den Namen der Person ein und wählen Sie **Namen endgültig entfernen**. Listen zeigen dann "Ehemalige Person" und eine Nummer. Die Stunden zählen weiter in Projekten, Berichten und Rechnungen.

Das lässt sich nicht rückgängig machen. Ausgestellte Rechnungen, genehmigte Leistungsnachweise und Unterschriften bleiben, wie sie sind, mit dem darauf gedruckten Namen. Der Name kann auch in Texten anderer stehen und in Sicherungen, bis neuere sie ersetzen. Namen werden 10 Jahre aufbewahrt, bis zum Ende des Kalenderjahres nach dem Austritt; die Zahl der Jahre ändern Sie in **Einstellungen**. Früher entfernen Sie einen Namen nur mit einer Begründung, die im Audit-Log bleibt. Das gilt auch, wenn genehmigte abrechenbare Zeit in keinem genehmigten Leistungsnachweis steht; die Seite nennt die Zahl der Einträge. Fragen Sie Ihre Buchhaltung, wie lange Ihr Land den Namen an Arbeitszeiten und Auslagen verlangt.

<!-- help: admin/ContactData -->
## Daten einer externen Person

Ein Kontakt eines Kunden fragt, was Sie über ihn speichern, oder möchte entfernt werden? Suchen Sie nach der E-Mail-Adresse; es ist gleich, ob der Kontakt ein Konto im Kundenportal hat. Öffnen Sie **Benutzer** und wählen Sie **Daten einer externen Person**. Dafür brauchen Sie das Recht für Datenschutzanfragen (`core.data_requests.manage`) und eine Bestätigung Ihrer Identität.

1. Geben Sie die **E-Mail-Adresse der Person** ein und wählen Sie **Suchen**. Die Seite zeigt je Bereich, was unter dieser Adresse gespeichert ist.
2. Wählen Sie **Datei herunterladen** für ein ZIP mit einer lesbaren Datei je Bereich. Geben Sie es nur dieser Person.
3. Wählen Sie **Endgültig entfernen** und bestätigen Sie. Hier wird jedes Mal nach Ihrem Code gefragt.

- Was geht: der Kontakt bei Kunden und die Adresse an Links, Statusberichten und Angeboten, aus denen nichts wurde. Aus einem Angebot wurde nichts, wenn keine Version angenommen wurde und alle abgelehnt oder seit mehr als 90 Tagen abgelaufen sind. Offene Links für die Adresse enden. In der Automatisierung verschwinden die Adresse und der volle Name aus dem Protokoll der Regeln, aus Fragen nach einer Genehmigung und aus dem, was zum Ausprobieren aufgehoben wird; eine Regel, die mit dem Namen noch wartet, wird angehalten.
- Was als Nachweis bleibt: an wen Rechnungen, Mahnungen und offene oder angenommene Angebote gingen, mit ihren Links, wer um eine Freigabe gebeten wurde und was unterschrieben wurde.
- Aus dem Kundenportal gehen auch das Konto, die Nachrichten, Antworten und Dateien der Person und die Adresse an E-Mails. Die Anfragen bleiben unter ihrer Nummer, mit "Ehemaliger Kontakt" und der gebuchten Zeit. Antworten Ihres Teams und Notizen bleiben. In bereits eingereichter Zeit kann der Betreff noch im Text stehen, und damit auf Leistungsnachweisen und Rechnungen; ebenso bleiben Dateien, die jemand in den Vorgang kopiert hat. In der Datei für die Person stehen hochgeladene Dateien nur mit ihrem Namen.
- Entfernen Sie den Namen eines Kontakts mit Konto stattdessen unter **Benutzer**, sagt die Seite der Person dasselbe, und dass der Kontakt beim Kunden bleibt. Diesen entfernen Sie hier.
- Vor dem Entfernen warnt die Seite, wenn bei einem Kunden niemand mehr die Rechnungen bekäme, wenn eine Privatperson selbst Kunde ist und wenn jemand aus Ihrer Firma die Adresse nutzt. Das Konto einer Person Ihrer Firma bleibt unberührt. Für das Portal nennt sie noch offene Anfragen und Antworten, in denen der Name steht: Lesen Sie diese und entfernen Sie den Text, wenn nötig.

Das Entfernen lässt sich nicht rückgängig machen. Der Name kann weiter auf Dokumenten, in Texten und in Sicherungen stehen. Nutzt die Person mehrere Adressen, suchen Sie nach jeder. Die Adresse steht weder in der Adresse einer Seite noch im Prüfprotokoll; das Protokoll hält fest, wer es wann getan hat, wie viele Einträge es in welchem Bereich waren und die Nummern der Kunden.

Programme verwenden `POST /api/v1/outside-people/data` und `POST /api/v1/outside-people/remove` mit einem Token für den Bereich `core:privacy`.

<!-- help: admin/Settings -->
## Einstellungen

1. Öffnen Sie **Einstellungen** im Hauptmenü. Jede Gruppe hat ihr eigenes **Speichern**.
2. Legen Sie unter **Allgemein** **Sprache der Organisation**, **Regionales Format** und **Zeitzone** fest.
3. Legen Sie unter **Zeiterfassung** **Beschreibung nötig ab (Minuten)** (0 schaltet aus) und **Warnen ab (Minuten pro Tag)** fest. Setzen Sie unter **Projekte** **Aufrunden auf (Minuten)** und **Mindestbuchung (Minuten)**: Sie gelten, wo weder Vertrag noch Kunde etwas anderes sagen.
4. Legen Sie unter **Kunden** das **Zahlungsziel neuer Kunden (Tage)** fest. Es wird beim Anlegen eines Kunden vorausgefüllt; bestehende Kunden behalten ihres.
5. Unter **Kunden** schalten Sie auch **USt-IdNr. beim öffentlichen Register prüfen** ein. Anfangs ist es aus, und dann wird nie ein Register gefragt. Ist es an und wählt jemand bei einem Kunden **Jetzt prüfen**, geht die USt-IdNr. des Kunden an das Register der Europäischen Kommission (VIES), zusammen mit Ihrer eigenen, wenn sie aus einem EU-Land ist. Ist Ihre eigene USt-IdNr. deutsch, wird stattdessen das Bundeszentralamt für Steuern gefragt, und Name und Anschrift des Kunden gehen ebenfalls dorthin. Ohne diesen Klick wird nichts gesendet.
6. Arbeiten Sie allein? Schalten Sie unter **Allgemein** **Ich genehmige meine Zeiten und Spesen selbst** ein. Was Sie einreichen, ist sofort genehmigt und kann abgerechnet werden, und das Prüfprotokoll hält fest, dass niemand sonst geprüft hat. Kommt eine weitere Person in die Firma, die genehmigen könnte, schaltet sich die Einstellung von selbst aus und Sie erhalten eine Nachricht; Genehmigtes bleibt genehmigt.

<!-- help: admin/Settings -->
## Identität bestätigen

Geschützte Seiten fragen nach einem Code Ihrer Authenticator-App oder einem Wiederherstellungscode (ohne Zwei-Faktor-Anmeldung: nach Ihrem Passwort).

- Eine Anmeldung mit Code, Wiederherstellungscode oder Passkey zählt als Bestätigung. Eine Anmeldung nur mit dem Passwort oder mit dem Konto eines anderen Anbieters, die hier keinen Code verlangt, zählt nicht.
- Eine Bestätigung öffnet alle geschützten Seiten für 15 Minuten. Jede geschützte Aktion startet die Zeit neu, jedoch nie länger als 60 Minuten nach der Bestätigung; dann wird erneut gefragt.
- Die Dauer ändern Sie unter **Einstellungen**, im Bereich **Allgemein** mit **Bestätigung gilt (Minuten)** (5 bis 60), dann **Speichern**. Für eine längere Dauer ist zuerst eine Bestätigung nötig.
- Sensible Aktionen fragen jedes Mal nach, egal wie kurz Anmeldung oder Bestätigung zurückliegen: Rechnungen stornieren, gutschreiben und berichtigen sowie die Fiskalbelegnummer nach dem Ausstellen ändern; jede Änderung an Benutzern, ihren Rollen und ihrer Zwei-Faktor-Anmeldung; das Entfernen der Daten einer externen Person; neue API-Token; Verbindungen, Anmeldeanbieter, Apps, Webhooks, Chat-Adresse, die Einstellungen, Modelle und Verwendungen der KI, das Postfach für E-Rechnungen und Automatisierungsverbindungen; ein neues Geheimnis in den Einstellungen; Ihr Konto für die Erstattung von Auslagen; das Löschen eines Interessenten; die Seiten zum Zurücksetzen der Daten. Eine Bestätigung gilt für eine solche Aktion. Öffnet sich die Frage über Ihrem Formular, bestätigen Sie und drücken Sie die Schaltfläche erneut.
- Rechnungen ausstellen und Personen einladen fragen einmal: Nach der ersten geht dieselbe Aktion 5 Minuten lang ohne neuen Code weiter. Eine Einladung fragt immer, wenn sie Projekte gibt oder eine Rolle mit Gewicht: eine, die Zwei-Faktor-Anmeldung verlangt oder Geld, Sicherheit oder Endgültiges betrifft. Ebenso eine Einladung aus einer Liste und eine erneut gesendete.
- Gleich nach der Anmeldung fragen einige Dinge trotzdem einmal: **Sicherheit** in den eigenen Einstellungen öffnen, die Daten einer Person öffnen, einen Leistungsnachweis freigeben und als zweite Person über eine Rechnung oder ein Angebot entscheiden.
- Jede Bestätigung und jede damit geöffnete Dauer steht im Prüfprotokoll.

<!-- help: admin/Settings -->
## Rechnungseinstellungen

1. Erfassen Sie unter **Rechnungen** **Rechtlicher Name auf Rechnungen**, **Straße und Nummer**, **Postleitzahl** und **Ort**.
2. Geben Sie **Steuernummer** oder **USt-IdNr.** ein und wählen Sie den **USt-Status**.
3. Geben Sie **Bank**, **IBAN** und **BIC** ein.
4. Füllen Sie für E-Rechnungen **Ansprechpartner (E-Rechnungen)**, **Telefon (E-Rechnungen)** und **E-Mail (E-Rechnungen)** aus.
5. Lassen Sie die rechtlichen Hinweise steuerlich prüfen. Schalten Sie erst dann **Rechtliche Hinweise vom Steuerberater bestätigt** ein. Ohne das lässt sich keine Rechnung mit Hinweis ausstellen, zum Beispiel bei Steuerschuldumkehr.
6. Wählen Sie **Speichern**. Rechnungsnummern laufen je Jahr lückenlos. Präfix, erste Nummer und Format können Sie hier einstellen.

<!-- help: admin/Languages admin/Strings admin/Brand -->
## Sprachen und Marke

1. Öffnen Sie **Sprachen**. Wählen Sie bei den Aktionen **Aktivieren** oder **Deaktivieren**.
2. Wählen Sie **Texte bearbeiten** für eigene Formulierungen. Behalten Sie die Platzhalter in Klammern.
3. Weitere Sprache nötig? Wählen Sie **Sprache kopieren**, dann **Exportieren**, übersetzen und **Importieren**.
4. Öffnen Sie **Marke**. Legen Sie **Produktname**, **Absendername für E-Mails**, **Logo**, **Symbol des Browser-Tabs** und **Primärfarbe** fest, dann **Speichern**. Das Symbol ist ein eigenes quadratisches Bild, damit ein breites Logo es nicht verdirbt; ohne Symbol zeigt der Tab das Logo.

Unter **Eigene Adressen** tragen Sie **Impressum**, **Datenschutz** und **Nutzungsbedingungen** ein, nur mit https. Sie stehen am Fuß der Anmeldung und jeder Seite, die ein Kunde über einen Link öffnet, und im Menü jeder Person. **Hilfe** nimmt eine Adresse mit https oder eine E-Mail-Adresse und steht in der Hilfe des Programms. Was leer bleibt, wird nicht angezeigt.

Mit einer Lizenz der Enterprise-Edition oder einer mit dem Zusatz dafür lässt sich **Zeile des Herstellers anzeigen** ausschalten. Endet die Lizenz, ist die Zeile wieder da. **Über** zeigt immer die Lizenzen des Programms und seiner Teile, in jeder Edition.

Français, Español, العربية und فارسی tragen den Hinweis **Vorschau**: maschinell übersetzt und noch nicht geprüft. Aktivieren Sie eine, dann kann sie jede Person im Profil wählen. Sie kann nicht die Sprache der Organisation sein, und Dokumente an Kunden nutzen sie nie. Texte, die Sie unter **Texte bearbeiten** ändern, gelten sofort. Exporte für die Buchhaltung, die Bankdatei und was Regeln versenden, nutzen dann die Sprache der Organisation. Für eine eigene Fassung für Personen kopieren Sie die Vorschau als regionale Sprache, zum Beispiel `fr-FR`; für die Organisation und ihre Dokumente gilt auch eine solche Kopie als Vorschau.

Daten in einem anderen Kalender oder Zahlen in anderen Ziffern wählt jede Person selbst: **Einstellungen** > **Profil** > **Regionales Format**. Die Organisation kann nur die Ziffern wählen.

Rechtliche Hinweise auf Rechnungen: in den Texten einer Sprache nach `legal_notice` suchen und den Satz ändern. Jeder Steuerfall hat seinen eigenen Satz; dafür ist das Recht zum Ändern rechtlicher Hinweise nötig. Neue Rechnungen verwenden ihn, ausgestellte behalten ihren Text. Lassen Sie jede Änderung von Ihrer Buchhaltung bestätigen.

Die Seitenleiste ist dunkel. Ist Ihr Logo auch dunkel, haken Sie **Heller Hintergrund hinter dem Logo** an. **Das Logo in der Seitenleiste** zeigt sofort, wie es aussieht, auch mit einer Datei, die Sie gerade gewählt haben. Dokumente ändern sich nicht.

<!-- help: ServiceReports::Templates -->
## Word-Vorlagen für Leistungsnachweise

Ein Kunde möchte den Leistungsnachweis in seiner eigenen Form? Öffnen Sie **Leistungsnachweise** und wählen Sie **Word-Vorlagen**. Sie brauchen das Recht, die Einstellungen der Firma zu ändern.

1. Wählen Sie unter **Mit einer funktionierenden Vorlage beginnen** die Sprache und **Vorlage herunterladen**.
2. Ändern Sie sie in Ihrer Textverarbeitung: Logo, Schriften, Text, Kopf- und Fußzeile. Fügen Sie Bilder als PNG oder JPEG ein; Zeichnungen im Format SVG werden nicht angenommen. Lassen Sie die Platzhalter, zum Beispiel `${number}`, wie sie sind. Die Liste am Ende der Seite sagt, wofür jeder steht und welche nötig sind.
3. `${rows}`, `${sums}` und `${signature}` brauchen je eine eigene Zeile. Dort setzt das Programm seine Tabellen ein, damit jede Datei dasselbe sagt.
4. Wählen Sie unter **Vorlage hochladen** die Datei, dann Kunde und Sprache, oder alle. Wählen Sie **Vorlage speichern**.
5. Wählen Sie **Muster** und sehen Sie sich die Datei mit erfundenen Daten an, bevor der nächste Nachweis hinausgeht.

Ein Nachweis nimmt die nächstliegende Vorlage: die seines Kunden in seiner Sprache, dann die des Kunden, die der Sprache und zuletzt die für alle. Die neue ersetzt die alte für dieselbe Wahl. Freigegebene Nachweise behalten ihre Dateien, auch wenn Sie die Vorlage ändern oder entfernen.

Textverarbeitungen lassen manchmal Teile in einer Datei, auf die nichts im Dokument verweist, zum Beispiel aus einer älteren Fassung. Die Seite sagt, wie viele es sind. Kein Nachweis gibt sie heraus, auch nicht aus einer früher hochgeladenen Vorlage.

Eine Vorlage gilt nur für die DOCX-Datei. Das PDF behält das Aussehen des Programms, und per E-Mail geht das PDF hinaus. Ein Nachweis über eine Person nimmt nie eine Vorlage.

Abgelehnt werden Dateien mit Makros, Kommentaren oder nachverfolgten Änderungen, mit verborgenem Text (auch in Fußnoten oder durch eine Formatvorlage verborgen), mit Text in einer abgeschalteten Kopf- oder Fußzeile, mit Bildern oder Feldern von anderswo und Dateien über 5 MB. Die Meldung sagt, was zu ändern ist.

<!-- help: admin/License Licensing::Orders Licensing::Order -->
## Lizenz

1. Öffnen Sie **Lizenz**. Ohne Lizenz läuft die Installation als **Community**, ohne Grenze für Benutzer oder Zeit.
2. Senden Sie für eine Lizenz die **Instanz-ID** an den Lizenzgeber.
3. Wählen Sie die **Lizenzdatei** oder fügen Sie den **Lizenztext** ein, dann **Lizenz installieren**. Geprüft wird ohne Internetverbindung.
4. Um Business zuerst auszuprobieren, wählen Sie **30 Tage starten**. Das geht einmal pro Installation; danach sind die Funktionen von Business nur noch lesbar, Ihre Daten bleiben.
5. Für mehr Benutzer wählen Sie **Benutzer hinzufügen**: Senden Sie den Text an den Lizenzgeber und installieren Sie danach die neue Lizenzdatei.

**Lizenzverkauf** (nur auf der Installation des Lizenzgebers): **Neuer Auftrag** erstellt den Rechnungsentwurf. Im Auftrag erstellen **Benutzer hinzufügen** und **Jetzt verlängern** den nächsten; die Lizenz ändert sich nach der Zahlung.

<!-- help: admin/Doctor -->
## Systemprüfung

1. Öffnen Sie **Systemprüfung** und wählen Sie **Jetzt prüfen**.
2. Laden Sie die Seite nach einer Minute neu. Lösen Sie erst **Kritisch**, dann **Warnung**. Jedes Problem nennt die Abhilfe.

**Lizenz** und **Systemprüfung** sehen nur Administratoren der Firma, die die Installation betreibt.

<!-- help: admin/Updates -->
## Updates

Nur für Administratoren der Firma, die die Installation betreibt.

1. Öffnen Sie **Updates**. Die Seite zeigt die laufende Version und, wenn das Nachsehen eingeschaltet ist, neuere Versionen und Sicherheitshinweise.
2. Holen Sie das ZIP der neuen Version mit `SHA256SUMS` und `SHA256SUMS.sig`. Legen Sie die drei Dateien mit dem Dateimanager Ihres Hosters in den Ordner `storage/releases`. Benennen Sie sie nicht um.
3. Wählen Sie **Prüfen**. Nach einer Minute steht da, ob der Hersteller das Release signiert hat, was auf dem Server fehlt, wie lange das Update dauert und was es ändert.
4. Gibt es noch keinen Schlüssel für Sicherungen, wählen Sie **Schlüssel für Sicherungen machen** und speichern Sie die Datei außerhalb des Servers. Sie sehen ihn nur einmal.
5. Wählen Sie **Jetzt aktualisieren** und geben Sie Ihr Passwort ein. Lassen Sie die Seite offen. Die Seiten schließen für alle einige Minuten, dann läuft die neue Version.
6. Ist alles gut, wählen Sie **Alles gut: Rückweg löschen**. Nach 24 Stunden geschieht das von selbst.

Schlägt etwas fehl, läuft von selbst wieder die vorige Version mit den Daten von vorher, und Sie bekommen eine E-Mail.

**Von Hand**, zum Beispiel mit PostgreSQL:

1. Machen Sie eine Sicherung und kopieren Sie sie vom Server: `php artisan projektrack:backup`
2. Schließen Sie die Seiten: `php artisan down`
3. Entpacken Sie das ZIP in einen neuen Ordner. Kopieren Sie `.env` und `storage/app` aus dem alten.
4. Im neuen Ordner: `php artisan projektrack:install`
5. Lassen Sie Domain und Zeitplaner auf den neuen Ordner zeigen.

Schlägt Schritt 4 fehl, spielen Sie die Sicherung in die Datenbank zurück und führen Sie im alten Ordner `php artisan up` aus.

<!-- help: Absences::Manage Absences::Approvals Absences::WorkingTime Absences::Overtime Absences::UsualTimes -->
## Abwesenheiten

1. Schalten Sie **Abwesenheiten** unter **Admin > Module** ein. In der geführten Einrichtung oder mit **Feiertage und übliche Arbeitswoche** unter **Abwesenheiten > Urlaub und Feiertage** wählen Sie die Feiertage der Firma und die Stunden einer üblichen Woche. Die Urlaubstage im Jahr stehen unter **Admin > Einstellungen**.
2. Tragen Sie unter **Abwesenheiten > Urlaub und Feiertage** die Tage einer Person, Tage aus dem Vorjahr und abweichende Feiertage ein.
3. Die übliche Woche ist das Soll aller ohne eigene Arbeitszeit. Beides zählt ab einem Tag: Davor eingereichte Stunden und gesperrte Monate behalten ihr Soll. Abwesenheiten danach werden neu gezählt, und wen es betrifft, bekommt eine Nachricht.
4. Fügen Sie von der Regierung freigegebene Tage unter **Freie Tage der Firma** hinzu. In der Föderation Bosnien und Herzegowina kommt der Tag nach Neujahr oder dem Tag der Arbeit von selbst hinzu, wenn einer der beiden Tage ein Sonntag ist; andere Feiertage werden nicht verschoben.

Wählen Sie die Region der Feiertage unter **Feiertage und übliche Arbeitswoche**: Föderation Bosnien und Herzegowina, Republika Srpska, eines der 16 deutschen Bundesländer (mit eigener Wahl für Augsburg, die katholischen Orte Bayerns und die Orte mit Fronleichnam in Sachsen und Thüringen; wozu ein Ort gehört, weiß die Gemeinde), die Vereinigten Staaten (Bund, Florida, Illinois, Kalifornien, Massachusetts, New Jersey, New York, Pennsylvania, Texas oder Washington) oder **Keine Feiertage**. Zeit an den Feiertagen der Region erhält auch den Feiertagszuschlag, wo einer vereinbart ist: Sehen Sie sich Ihre Sätze an, wenn Sie vom Bund zu einem Bundesstaat der USA wechseln. Für eine Person, die anderswo arbeitet, wählen Sie unter **Feiertage** in **Abwesenheiten > Urlaub und Feiertage** > **Bearbeiten** eigene; **Wie die Firma** behält die Wahl der Firma. Die Tabellen enthalten die Tage, die das Gesetz nennt. In der Republika Srpska kommt der Tag nach Neujahr oder dem Tag der Arbeit hinzu, wenn der zweite der beiden Tage ein Sonntag ist. Andere kirchliche Feiertage und Feiertage anderer Städte stehen nicht in den Tabellen: Tragen Sie sie unter **Freie Tage der Firma** ein. Sie zählen für Abwesenheiten, geben aber keinen Feiertagszuschlag.

Genehmigen dürfen Personen mit dem Recht `absences.approve` in einer Rolle der Firma, standardmäßig Administratoren und Controller. Ein Projekt zu leiten genügt nicht. Sie öffnen **Abwesenheiten** > **Zu genehmigen**, wählen Anträge aus und klicken auf **Genehmigen**, oder geben einen Grund ein und klicken auf **Ablehnen**. Über ihre eigenen Abwesenheiten entscheidet jemand anderes. Eine begonnene Abwesenheit wird unter **Team** storniert: Klicken Sie auf den Tag der Person und geben Sie einen Grund ein.

Soll eine Person für eine andere entscheiden, wählen Sie unter **Abwesenheiten > Urlaub und Feiertage** > **Bearbeiten** aus, **Wer genehmigt**. Diese Person braucht kein weiteres Recht. Ist sie abwesend, entscheidet auch die Vertretung ihrer Abwesenheit. Mit **Genehmigungen gewählter Personen bestätigen** in den Einstellungen hat jemand mit dem Recht für das ganze Unternehmen das letzte Wort.

Unter **Wer genehmigt** können Sie auch **Die Projektleiter** wählen: Dann entscheidet, wer ein Projekt der Person leitet, und einer davon genügt. Wer kein Projekt hat oder alle allein leitet, fragt alle mit dem Recht. Ein Projektleiter entscheidet nur über Personen, die jemand mit dem Recht, Mitglieder in der ganzen Firma auszuwählen, ins Projekt aufgenommen hat, in der Voreinstellung Administratoren und Controller. Kein Projektleiter erhält ein Mitspracherecht, indem er eine Person hinzufügt: Fügt ein Projektleiter jemanden hinzu oder macht er jemanden zum Projektleiter, zählt das hier nicht, und alle mit dem Recht entscheiden. Dasselbe gilt für alle, die schon vor Version 0.29 im Projekt waren, Personen und Projektleiter. Soll es zählen, fügt ein Administrator die Person und den Projektleiter noch einmal hinzu, jeweils mit derselben Rolle; sonst ändert sich für sie nichts. Für jemanden, der Projekte anlegen oder Mitglieder auswählen darf, gilt diese Wahl ebenfalls nicht: Dann entscheiden alle mit dem Recht.

Mit **Vertretungen geben Zeiten und Spesen frei** in den Einstellungen des Moduls kann die Vertretung aus einer genehmigten Abwesenheit auch die Zeiten und Spesen freigeben, die die abwesende Person freigeben darf, vom ersten bis zum letzten Tag der Abwesenheit. Die Vertretung entscheidet nie über eigene Zeiten oder Spesen und erhält kein anderes Recht: keine Auszahlung und keinen Zugang zu Projekten. Verlangt die Rolle der abwesenden Person die Zwei-Faktor-Anmeldung, braucht die Vertretung sie auch. Im Protokoll steht, wer entschieden hat und für wen. Ein halber freier Tag verleiht das Recht für den ganzen Tag. Wer früher zurück ist, oder wer über die Abwesenheiten der Person entscheidet, beendet es mit **Vertretung beenden**: Die Abwesenheit bleibt, wie sie ist. Die Einstellung ist aus, bis Sie sie einschalten. Mit der Erweiterten Automatisierung gilt die Einstellung auch für Genehmigungen, um die Regeln bitten; darf die Vertretung nicht antworten, weil die Anfrage oder die Regel ihre eigene ist, erfährt es der Besitzer der Regel.

**Übernehmen** unter **Abwesenheiten > Urlaub und Feiertage** macht aus den Resttagen des Vorjahres bei allen **Aus dem Vorjahr**. Tage in Anträgen, über die noch niemand entschieden hat, stehen vorher in einer Liste und werden nicht übernommen. Wird so ein Antrag später abgelehnt oder storniert, bietet die Seite den Rest je Person an; nichts ändert sich, bis Sie es wählen. Nimmt jemand nach der Übernahme noch Tage des alten Jahres, sagt die Seite, dass weniger übrig ist, und berichtigt die Zahl für diese Person, damit kein Tag doppelt zählt. Vor dem Bestätigen zeigt das Fenster, wie viele Tage übernommen werden, und nennt: wessen von Hand eingetragene Zahl ersetzt wird, wer im letzten Jahr ohne eigene Zahl hinzukam (für sie zählt der ganze Urlaub der Firma) und wer mehr genommen hat, als da war (vom neuen Jahr wird nichts abgezogen). Für Personen, die erst im neuen Jahr angelegt wurden, wird nichts übernommen: Tragen Sie ein, was sie mitbringen. Übernehmen können Sie ab Dezember. Ob Resttage verfallen, regeln Gesetz und Vertrag, und ein Vertrag darf das Gesetz nicht unterschreiten: Klären Sie das, bevor Sie Tage verfallen lassen. Übernommene Tage können auch während des Jahres verfallen; Projektrack streicht sie nicht und warnt niemanden.

Mit **Abwesenheit nach Stunden** in den Einstellungen des Moduls lassen sich Urlaub, persönliche Gründe und Freizeitausgleich auch von einer Uhrzeit bis zu einer anderen am selben Tag nehmen. Die Stunden zählen als der Teil des Tages, den die Person arbeitet: Bei einem Tag mit 8 Stunden sind 2 Stunden ein Vierteltag, bei einem Tag mit 6 Stunden sind 6 Stunden ein ganzer. Die Person braucht eine Arbeitszeit, eine eigene oder die übliche Woche. Stunden haben keine Vertretung, und im Teamkalender zählt die Person an dem Tag als da. Stunden über Mitternacht brauchen für jeden Tag einen Antrag. Die Person zählt auch dann als da, wenn die Stunden den Tag füllen. In manchen Ländern, zum Beispiel in Deutschland und in Bosnien und Herzegowina, wird der gesetzliche Urlaub in Tagen genommen. Projektrack weiß nicht, welche Tage das sind, und prüft es nicht: Genehmigen Sie Urlaub nach Stunden nur Personen, die mehr Tage haben, als das Gesetz gibt, und nur aus diesen. Legen Sie eine andere Arbeitszeit fest, zeigt das Fenster, was vorher und nachher übrig ist; Tage bleiben Tage. Arbeitet die Person an mehr oder weniger Tagen der Woche, tragen Sie den neuen Urlaub des Jahres von Hand ein. Rechnen Sie jeden Teil des Jahres für sich: Was vorher erworben wurde, bleibt. Abwesenheiten nach Stunden zählen neu als Teil des neuen Tages, und die Person erfährt davon.

Geben Sie das Recht `absences.view_reasons` nur Personen, die von Krankheit wissen dürfen. Darf niemand sonst die Abwesenheiten einer Person genehmigen, gelten sie sofort als genehmigt, und das steht im Protokoll. Wer den Urlaub verwaltet, sieht den Resturlaub aller und kann deshalb mit dem Teamkalender Urlaub von anderen Abwesenheiten unterscheiden.

Unter **Abwesenheiten > Arbeitszeit (Plan)** wählen Sie eine Person und **Arbeitszeit festlegen**: die Stunden jedes Wochentags ab einem Tag. Von da an zeigt die Seite Soll, gebuchte Stunden und Überstunden bis gestern. Feiertage und freie Tage der Firma haben kein Soll. Genehmigte Abwesenheiten zählen als gearbeitet, **Freizeitausgleich für Überstunden** verbraucht die Überstunden. **Überstunden ändern** fügt mitgebrachte Stunden hinzu oder zieht ausgezahlte ab. Ihre eigene Arbeitszeit legt jemand anderes fest. Ist jemand gegangen, endet der Saldo mit dem letzten Tag, also dem Tag, an dem Sie die Person deaktiviert haben. Freizeitausgleich nach diesem Tag verbraucht die Überstunden weiter, und Stunden, die Sie später auszahlen, zählen noch. War der letzte Arbeitstag ein anderer, berichtigen Sie das mit **Überstunden ändern**; die Person bleibt in der Liste. Aktivieren Sie jemanden wieder, zählt die Zeit dazwischen keine Sollstunden.

Firmen in den USA haben außerdem **Abwesenheiten > Überstunden für die Lohnabrechnung**: gebuchte Stunden je Arbeitswoche, normal, 1,5-fach und 2-fach. Legen Sie zuerst für jede Person den Status fest und bei Angestellten mit Überstunden die Regeln, die gelten: die des Bundes (über 40 Stunden je Woche) oder die von Alaska, Kalifornien oder Colorado. Die Bundesregel gilt auch in den meisten anderen Staaten; das Fenster nennt sie. Connecticut, Kentucky, Nevada, Oregon, Puerto Rico und Rhode Island haben eigene Regeln, die Projektrack nicht unterstützt: Rechnen Sie diese Stunden mit Ihrer Lohnabrechnung aus. Einzelne Branchen können andere Grenzen haben, und das letzte Wort hat Ihre Lohnabrechnung.

## Angebote

1. Schalten Sie **Angebote** unter **Admin > Module** ein. Die Daten Ihrer Firma kommen aus den Einstellungen der Rechnungen.
2. Legen Sie unter **Admin > Einstellungen** fest, wie viele Tage ein neues Angebot gilt, und den Schlusstext, zum Beispiel die Zahlungsbedingungen.
3. Soll eine zweite Person große Angebote freigeben, tragen Sie den Betrag unter **Angebote brauchen ab diesem Betrag eine zweite Person** ein, und für Rechnungen dasselbe in deren Einstellungen. Ohne Betrag ist es aus. Mindestens zwei Personen brauchen das Recht **Angebote anderer freigeben** oder **Rechnungen anderer freigeben**; Administratoren und Controller haben es. Wer den Betrag später ändert oder entfernt, bestätigt seine Identität, und es steht im Prüfprotokoll. Jedes Dokument wird für sich gemessen: mehrere kleine für einen Auftrag werden nicht zusammengezählt, die Rechnungskorrekturen einer Rechnung aber schon. Der Betrag gilt in der Währung der Firma, die sich nach dem ersten Angebot, der ersten Rechnung oder dem ersten Kurs nicht mehr ändern lässt. Große Rabatte sieht er nicht: Es zählt nur, was danach übrig bleibt. Die Freigabe sagt, dass eine zweite Person das Dokument angesehen hat; sie ist keine rechtliche oder steuerliche Prüfung.

Kosten, Marge und die Kalkulation (XLSX) sind nur für Personen mit dem Recht `rates.view_cost`. Administratoren, Controller und Projektleiter sehen in der Voreinstellung alle Angebote.

<!-- help: Expenses::Rates -->
## Auslagen

1. Schalten Sie **Auslagen** unter **Admin > Module** ein.
2. Öffnen Sie **Auslagen** > **Sätze** und legen Sie fest, was ein Kilometer und ein Reisetag wert sind. Ohne Satz kann niemand sie eingeben. Für einen neuen Betrag beenden Sie den alten Satz und legen einen neuen an; Auslagen behalten den Satz ihres Tages. Ein versehentlich angelegter Satz lässt sich löschen, solange keine Auslage ihn nutzt.

Projektrack kennt die gesetzlichen Beträge nicht. Fragen Sie Ihre Steuerberatung, welche Tagegelder und Kilometersätze steuerfrei sind.

Genehmigte Auslagen, die der Kunde zahlt, kommen auf eine Rechnung: Öffnen Sie einen Entwurf und klicken Sie auf **Auslagen hinzufügen**. Die Rechnung berechnet ihre eigene Steuer. Die Steuer auf dem Beleg bleibt nur weg, wenn Ihre Firma sie zurückbekommt: wenn Sie umsatzsteuerlich registriert sind, wenn der Beleg in der Währung Ihres Landes ist und in Bosnien und Herzegowina nicht bei Hotel und Verpflegung. Alles andere wird zum bezahlten Preis berechnet. Fragen Sie Ihre Steuerberatung nach durchlaufenden Posten; Projektrack berechnet sie nicht ohne Steuer.

Über die Auslagen einer Projektleitung entscheidet nur, wer firmenweit genehmigen darf; zwei Leitungen eines Projekts können einander nicht genehmigen.

Eine Auslage auf einer ausgestellten Rechnung lösen Sie durch Storno oder Korrektur der Rechnung, nicht durch eine Rechnungskorrektur über einen Teilbetrag: Danach bleibt die Auslage berechnet.

<!-- help: Dunning::Levels -->
## Mahnwesen

Benötigt die Edition Business.

1. Schalten Sie **Mahnwesen** unter **Admin > Module** ein.
2. Öffnen Sie **Mahnungen** > **Mahnstufen**. Die vorgeschlagenen Stufen gelten erst, wenn Sie sie speichern. Legen Sie je Stufe die Tage nach Fälligkeit, die Zahlungsfrist, die Gebühr und die Verzugszinsen im Jahr fest. Leere Texte sind die von Projektrack.

Fragen Sie Ihren Rechts- oder Steuerberater, welche Gebühren und Zinsen Sie verlangen dürfen. Projektrack prüft das nicht. Die Zinsen laufen ab dem Tag nach der Fälligkeit auf den Betrag, der am Tag der Mahnung offen ist, mit 365 Tagen im Jahr. Gebühr und Zinsen stehen nur im Schreiben; die Rechnung selbst ändert sich nicht.

<!-- help: Workflow::Workflows Workflow::Workflow Work::Types Work::Fields -->
## Vorgänge und Workflows

Schalten Sie **Vorgänge** und **Workflows** unter **Administration** > **Module** ein.

1. Öffnen Sie **Workflows**. Die mitgelieferten lassen sich nicht löschen; **Neuer Workflow** legt einen eigenen aus einer Vorlage an.
2. Ändern Sie Status und Übergänge und wählen Sie **Veröffentlichen**. Entfernen Sie einen Status, in dem Vorgänge stehen, wählen Sie den Status, der sie übernimmt. Vorgänge folgen immer der veröffentlichten Version.
   - **Wer**: alle, die zugewiesene Person, die meldende Person, Personen mit gewählter Rolle im Projekt oder nur die Projektleitung. Die Projektleitung darf jeden Schritt machen.
   - **Nicht die Person, die den Schritt davor gemacht hat**: Prüfung durch eine zweite Person. Das gilt auch für die Projektleitung und für Regeln. Vor dem ersten Schritt zählt, wer den Vorgang angelegt hat. Bei einem Schritt einer Regel zählen auch ihr Besitzer und wer ihre Schaltfläche gedrückt hat. Ein Vorgang, der einen anderen Typ bekommt, beginnt von vorn, wenn sein Status diese Prüfung verlangt. Wer Workflows oder die Typen von Vorgängen ändern darf, kann auch die Prüfung ändern; das steht im Protokoll. Wo Vorgänge die Prüfung umgehen würden, kann die Projektleitung keinen anderen Workflow wählen.
   - **Braucht zuerst**: was der Vorgang haben muss, zum Beispiel eine Beschreibung, gebuchte Zeit oder ein eigenes Feld. Ein Feld, das bei diesem Vorgang nicht abgefragt wird, hält den Schritt nicht auf.
   - **Braucht zuerst: Eine Genehmigung** (mit der Erweiterten Automatisierung): Niemand kann den Schritt von Hand machen, nicht auf dem Board, nicht mit mehreren Vorgängen auf einmal und nicht über ein Programm. Die Seite des Vorgangs bietet stattdessen **Genehmigung einholen** an. Wer genehmigt, sagt eine Regel unter **Automatisierung**, aus der Vorlage **Genehmigung einer Änderung einholen**; ohne solche Regel, oder wenn zwei passen, wird niemand gefragt und die Seite sagt es. Diese Regel kann nur anlegen, wer Workflows ändern darf. Nach dem letzten Ja macht der Vorgang den Schritt im Namen der Person, die es gegeben hat. Niemand genehmigt den Schritt, um den er selbst gebeten hat, und jede Person zählt einmal. Ein Nein gilt für diese Anfrage endgültig: Bitten Sie danach neu. Antwortet niemand rechtzeitig, kann nur eine Genehmigung, die die Regel unter **Sonst** einholt, den Schritt noch öffnen. Ein Vorgang, der einen Typ mit anderem Workflow bekommt, beginnt von vorn, wenn sein Status dort hinter einer Genehmigung liegt. Wird die Erweiterte Automatisierung später ausgeschaltet, bleibt der Schritt geschlossen und der Workflow sagt es: Schalten Sie sie wieder ein oder nehmen Sie die Bedingung heraus.
   - **Benachrichtigen**: wer eine Nachricht über den Schritt bekommt. Jede Person bekommt eine, und nur wer den Vorgang sehen darf. Wer den Schritt macht, bekommt keine.

   Unter **Versionen** öffnen Sie eine frühere Version. **Wiederherstellen** übernimmt sie als Vorschlag ins Formular; erst mit **Veröffentlichen** wird sie zur neuen Version. Frühere Versionen bleiben.

   Im **Diagramm** verschieben Sie einen Status mit der Maus, dem Finger oder den Pfeiltasten. Ziehen Sie vom Kreis am Rand eines Status zu einem anderen, um einen Übergang anzulegen; den Namen geben Sie in der Liste ein. Die Anordnung wird beim Veröffentlichen gespeichert.
3. Öffnen Sie **Vorgänge** > **Vorgangstypen** und wählen Sie den Workflow jedes Typs. Mit einem anderen Workflow wechseln alle Vorgänge des Typs dorthin: in den Status gleichen Namens, sonst in den ersten derselben Gruppe.

Ein Projekt kann andere Typen und Workflows verwenden und hat ein eigenes Kürzel in den Vorgangsnummern: **Vorgänge** > Projekt > **Einstellungen**.

Unter **Vorgänge** > **Eigene Felder** legen Sie an, was Ihre Firma von einem Vorgang wissen will: einen Text, eine Zahl, ein Datum, eine Person oder eine Auswahl aus einer Liste. Wählen Sie die Typen und Projekte, für die es abgefragt wird; ohne Auswahl gilt es für alle. Ein Pflichtfeld muss in jedem neuen Vorgang ausgefüllt sein. Die Art eines Feldes bleibt; eine entfernte Auswahl wird nicht mehr angeboten, bleibt aber in den Vorgängen, die sie haben.

Gelöschte Vorgänge und Kommentare werden nach 90 Tagen endgültig entfernt. Ein Vorgang mit gebuchter Zeit behält Nummer und Titel, damit die Zeit weiter zeigt, wofür sie war.

<!-- help: ServiceDesk::Settings ServiceDesk::Kinds ServiceDesk::Targets -->
## Service-Desk und Kundenportal

Mit dem Modul **Service-Desk** stellen Kontakte Ihrer Kunden Anfragen in einem eigenen Portal. Jede Anfrage wird ein Vorgang, und Ihr Team beantwortet sie dort. Konten von Kunden kosten nichts: Sie zählen nicht als Personen Ihrer Lizenz.

**Erste Schritte des Service-Desks** stehen über den Warteschlangen, bis jeder Schritt erledigt oder übersprungen ist: ein Projekt für die Anfragen, Anfragearten, ein Postfach, Servicezeiten und der erste Kontakt. Jeder Schritt führt auf seine Seite. Wählen Sie **Schritt überspringen** bei dem, was Sie nicht brauchen, zum Beispiel das Postfach, wenn Kunden nur im Portal schreiben; **Wieder öffnen** holt ihn zurück. Danach stehen die Schritte unter **Service-Desk** > **Portal-Einstellungen**.

Wer sich erst umsehen will, wählt **Beispiel hinzufügen**: ein erfundener Kunde mit drei Anfragearten und vier Anfragen, markiert mit **Beispiel**. Niemand bekommt eine E-Mail oder Mitteilung, keine Zielzeit läuft, und die Arten werden im Portal nicht angeboten. **Beispiel entfernen** nimmt alles weg; was Sie davon benutzen oder geändert haben, bleibt als Ihres, und das Programm nennt es. Dafür braucht es die Rechte, das Portal einzurichten, Anfragearten zu verwalten und Kunden zu ändern.

1. Öffnen Sie die Seite eines Kunden unter **Kunden**. Wählen Sie bei **Kundenportal** **Projekt festlegen**: Neue Anfragen dieses Kunden werden dort Vorgänge, im gewählten Arbeitspaket. Das Paket entscheidet, zu welchem Vertrag die Zeit gehört. Die Titel der Vorgänge lesen alle, die das Projekt sehen; am besten ist deshalb ein eigenes Projekt für Anfragen. Ohne Projekt warten Anfragen unter **Service-Desk** > **Zuzuordnen**, bis jemand eines wählt.
2. Wählen Sie neben einem Kontakt **Einladen**. Die Person bekommt eine E-Mail mit einem Link zum Festlegen des Passworts; er gilt 7 Tage. **Erneut senden** macht einen neuen Link und beendet den alten. Eine Adresse Ihrer Mitarbeitenden geht nicht.
3. Ein Kontakt sieht nur die eigenen Anfragen. Setzen Sie **Sieht alle Anfragen des Kunden** für jemanden, der den Überblick braucht.
4. **Service-Desk** > **Anfragearten**: Schreiben Sie für jede Art den Namen und bis zu 20 Fragen in den Sprachen Ihrer Kunden. Eine Frage kann ein eigenes Feld des Vorgangs füllen. **Wie der Kunde es sieht** zeigt das Formular vor dem Speichern. Ohne Arten bietet das Portal eine allgemeine Anfrage an.
5. **Service-Desk** > **Portal-Einstellungen**: der Text zur Begrüßung, ob Kunden nur das Team oder auch den Namen der antwortenden Person lesen, ob sie zum Anmelden einen zweiten Schritt brauchen und was sie bei jedem Status Ihrer Vorgänge lesen. Unter **Tage, in denen Kunden eine geschlossene Anfrage wieder öffnen können** legen Sie fest, wie lange **Nicht gelöst** angeboten wird; ohne Änderung 14 Tage, 0 für nie. **Grenzen** verhindern, dass eine Person oder ein defektes Gerät den Service-Desk für alle anhält: Anfragen und Nachrichten eines Kontos in einer Stunde, neue Anfragen eines Absenders per Mail an einem Tag und Mails aller Kunden an einem Tag. Im Portal bleibt der Text im Formular, und die Seite sagt, wann es weitergeht; Mails über einer Grenze warten unter **Unbekannte Absender**. Dateien von Kunden haben die Hälfte Ihres Speichers, für Ihre eigenen bleibt also immer Platz. Eine Mitteilung kommt einmal am Tag, wenn eine Grenze erreicht ist, und wenn 80 % dieser Hälfte belegt sind.
6. **Service-Desk** > **Warteschlange hinzufügen**: eine Warteschlange für alle, zum Beispiel die dringenden Anfragen eines Kunden, mit eigener Reihenfolge. **Neu**, **Meine**, **Wartet auf den Kunden** und **Zuzuordnen** gibt es immer. Jede Person findet darin nur Anfragen von Projekten, die sie sieht.
7. **Service-Desk** > **Servicezeiten**: innerhalb welcher Zeit Sie antworten und lösen. Fügen Sie zuerst **Servicestunden** hinzu: die Woche, die Zeitzone, die Feiertage einer Region und eigene Tage, zum Beispiel bis Mittag am 24. Dezember. Ohne den Abwesenheitskalender tragen Sie Feiertage als eigene Tage ein; ebenso Feiertage, die der Kalender nicht kennt, etwa religiöse. Dann **Zielzeiten hinzufügen**: Minuten bis zur ersten Antwort und bis zur Lösung je Priorität, für alle Kunden, für einen Kunden oder für einen Vertrag. Der Vertrag geht dem Kunden vor, der Kunde allen; ein Vertrag zählt, wenn er am Tag des Eingangs läuft. Eine Zielzeit von 60 Minuten bei Service bis 16:00 heißt: Was am Freitag um 15:30 eingeht, ist am Montag um 08:30 fällig. Offene Anfragen behalten die Zielzeiten, mit denen sie eingegangen sind. Nur eine andere Priorität, solange sie nicht verpasst sind, und ein Arbeitspaket eines anderen Vertrags ändern sie. Die bis dahin verbrauchten Minuten zählen weiter. Eine Zeit, die innerhalb Ihrer Servicestunden nie erreicht wird, wird abgelehnt. Ohne Zielzeiten gilt nichts als verspätet. Unter **Portal-Einstellungen** markieren Sie Status, in denen **Die Zielzeit steht still**, zum Beispiel solange ein Teil bestellt ist; solange eine Anfrage auf den Kunden wartet, ist das immer so. Die Markierung zählt ab jetzt, auch für Anfragen, die schon in dem Status sind. Ändern Sie Servicestunden, werden offene Anfragen von diesem Moment an nach den neuen gezählt. Dafür braucht es das Recht **Reaktionszeiten verwalten**. Kunden sehen nie Zielzeiten.
8. **Automatisierung** > **Neue Regel**: Geben Sie Anfragen weiter, bevor es jemand zu spät merkt. Eine Regel kann beginnen, wenn **Eine Zielzeit einer Anfrage läuft bald ab**, wenn **Eine Zielzeit einer Anfrage wurde verfehlt** und wenn **Eine Anfrage hat nach einer Zeit noch niemand**; diese Zeit legen Sie bei den Zielzeiten unter **Niemand hat sie nach** fest, sie gilt nur für Ihr Team und ist keine Zusage an den Kunden. Der Schritt **Die Anfrage an eine Warteschlange oder Person geben** gibt sie weiter, sofort oder nach weiteren Minuten in den Servicestunden, solange sie noch offen ist. In einer Warteschlange hat sie niemand, bis sie dort jemand übernimmt. Beispiel: eine Warteschlange "Zweite Ebene" mit dem Haken **Enthält nur, was eine Regel weitergibt** und einer **Leitung der Warteschlange**; die Regel "verfehlt" setzt die höchste Priorität, informiert die Leitung und gibt die Anfrage nach 60 Minuten an diese Warteschlange. Zeit, die stillsteht, zählt auch hier nicht. Der Verlauf der Anfrage nennt die Regel. Eine Anfrage ohne Projekt startet keine Regel; von ihren Zielzeiten erfährt, wer das Projekt des Kunden leitet.
9. Auch eine Regel kann Anfragen verteilen, damit keine liegen bleibt, bis jemand nachsieht. Haken Sie unter **Service-Desk** > **Warteschlange ändern** die **Personen der Warteschlange** an und wählen Sie ihre Leitung. Fügen Sie dann eine Regel hinzu: Sie beginnt, wenn **Eine Anfrage eines Kunden ist in ihrem Projekt angekommen**, und ihr Schritt **Die Anfrage in einer Warteschlange verteilen** gibt sie jemandem **der Reihe nach** oder **am wenigsten ausgelastet**: wer die wenigsten offenen Anfragen hat. Für den Fall, dass niemand passt, können Sie einen zweiten und dritten Weg nennen. Wer abwesend ist, das Projekt verlassen hat oder keine Anfragen bearbeiten darf, wird übergangen und behält den Platz in der Reihe; niemand liest, warum. Kann sie niemand übernehmen, bleibt sie in der Warteschlange, und die Leitung erfährt es. Was jemand schon hat, bleibt bei dieser Person. Im selben Schritt können Sie zuerst nach der richtigen Person fragen: nach der **Ansprechperson des Kunden** (Sie wählen sie mit **Bearbeiten** auf der Seite des Kunden, auch außerhalb der Warteschlange), nach jemandem **mit den Fähigkeiten, die die Art der Anfrage verlangt** (haken Sie sie unter **Anfragearten** an; sie stammen aus den Profilen der Personen Ihrer Warteschlangen), oder danach, **wer die Sprache des Kontakts spricht**. Hat die Reihenfolge einmal nach Fähigkeiten gefragt, bekommt niemand ohne sie die Anfrage: Sie bleibt in der Warteschlange, und die Leitung liest, was fehlt. Scheidet eine Ansprechperson aus, nennt **Kunden** die Kunden ohne Ansprechperson. Kunden lesen den Namen nur, wenn Sie in den **Portal-Einstellungen** **Kunden zeigen, wer für sie zuständig ist** einschalten.
10. Jemand geht in Urlaub? Schalten Sie **Stellvertretungen übernehmen Anfragen** in den **Portal-Einstellungen** ein. Es wirkt bei einer genehmigten Abwesenheit von ganzen Tagen mit Stellvertretung (Modul **Abwesenheiten**). Am ersten Tag bekommt die Stellvertretung eine Nachricht und die Anfragen, deren Zielzeit vor der Rückkehr endet; die anderen bleiben. Was der Person inzwischen gegeben wird, und Anfragen, zu denen ein Kunde schreibt, gehen an die Stellvertretung, und der Verlauf sagt, für wen. Wer zurück ist, holt sie auf der Seite des Service-Desks mit einem Klick wieder oder lässt sie dort; von selbst geht nichts zurück. Darf die Stellvertretung eine Anfrage nicht öffnen, bleibt sie, und die Leitung der Warteschlange erfährt es. Ist auch die Stellvertretung abwesend, geht sie zurück in die Warteschlange. Die Leitung einer Warteschlange wird ebenso vertreten. Alle lesen nur, bis wann jemand abwesend ist, nie warum.
11. Kunden antworten nicht? Beginnen Sie unter **Automatisierung** > **Neue Regel** mit **Kunden erinnern, die nicht antworten**. Die Regel beginnt, wenn **Eine Anfrage wartet auf eine Antwort des Kunden**. Sie wartet so viele Servicetage, wie Sie festlegen, und schreibt dann der Kontaktperson in ihrer Sprache. Es zählen die Tage Ihrer Servicezeiten: Feiertage und geschlossene Tage nicht, und außerhalb der Servicezeit geht nichts hinaus. Antwortet der Kunde, endet die Regel. Schreibt jemand aus Ihrem Team, beginnen die Tage neu. **Das Schließen ist ein zweiter Schritt und am Anfang aus:** Schalten Sie zuerst in den **Portal-Einstellungen** **Regeln dürfen Anfragen von Kunden schließen, die nicht antworten** ein, dann wird auch **Erinnern und stille Anfragen schließen** angeboten. Eine Regel schließt nur eine Anfrage, an die vorher erinnert wurde, und der Hinweis sagt, wie man sie wieder öffnet: Wer innerhalb der dafür festgelegten Tage antwortet, öffnet dieselbe Anfrage, später wird es eine neue, die die alte nennt. Anfragen der höchsten Priorität bleiben offen, außer die Regel nennt sie. Eine solche Regel braucht das Recht, Kunden zu antworten. **Was ist der Unterschied?** Diese Erinnerung bittet um eine Antwort auf eine Anfrage; die Mahnung zu einer Rechnung bittet um eine Zahlung und hat eine eigene Seite.
12. Wie zufrieden sind Ihre Kunden? Schalten Sie in den **Portal-Einstellungen** **Kunden fragen, wie zufrieden sie sind** ein, für alle oder nur für einige Anfragearten. 24 Stunden nach dem Schließen einer Anfrage bekommt ihr Kontakt eine Frage in seiner Sprache, per E-Mail und im Portal: eine von fünf Stufen und, wenn er möchte, einen Kommentar. Das Öffnen des Links zählt nicht, nur die Schaltfläche; ein Virenscanner gibt also keine Bewertung ab. Die Antwort lässt sich 14 Tage lang mit demselben Link ändern. Wird die Anfrage vor Ablauf der 24 Stunden wieder geöffnet, wird niemand gefragt, ebenso wenig zu einer Anfrage, die eine Regel geschlossen hat, weil keine Antwort kam. Jede Person wird höchstens einmal in 30 Tagen gefragt, und **Fragen Sie mich nicht mehr** beendet die Fragen an diese Adresse; andere E-Mails kommen weiterhin. Die Seite der Anfrage zeigt die Antwort oder warum niemand gefragt wurde, und wer die Anfrage hat, bekommt eine Benachrichtigung. Hinter dem Link stehen nur Nummer und Titel, und im Portal sieht jeder nur die eigene Bewertung. **Was ist der Unterschied?** Eine Bewertung sagt, wie der Kunde eine Anfrage erlebt hat; **Eingehaltene Zielzeiten** sagt, ob Sie die versprochene Zeit eingehalten haben. Sie gilt der Anfrage, nicht einer Person aus Ihrem Team.
13. Die KI kann Anfragen nach Art, Warteschlange und Priorität einordnen. Erlauben Sie zuerst die Verwendung **Anfragen einordnen** unter **Administration** > **KI**; bis dahin ist sie aus. Danach kann Ihr Team auf der Seite einer Anfrage einen Vorschlag holen. Damit ihn jede neue Anfrage bekommt, fügen Sie eine Regel hinzu: Sie beginnt, wenn **Eine Anfrage eines Kunden ist in ihrem Projekt angekommen**, und ihr Schritt ist **Anfrage von der KI einordnen lassen**. Beginnen Sie mit **Nur vorschlagen**: Ein Mensch übernimmt mit einem Klick. Die Seite der Regel sagt, wie viele der letzten 100 Antworten ohne Änderung übernommen oder belassen wurden; ist das gut genug, wählen Sie **Von selbst setzen**. Den Schritt gibt es nur für Personen, die die KI selbständig arbeiten lassen dürfen (anfangs Administratoren). Von selbst ersetzt die KI nie eine Art oder Warteschlange, die jemand gewählt hat, und sie wählt nur aus Ihren Listen: Eine Antwort mit etwas anderem wird verworfen. Ist die KI aus, über ihrer Grenze oder antwortet sie nicht, kommt die Anfrage trotzdem an, der nächste Schritt der Regel folgt, und das Protokoll sagt, warum nichts eingeordnet wurde. Anfragen ohne Projekt starten keine Regel.

Personen eines Kunden finden im Portal **Hilfe**: wie man schreibt, eine Anfrage verfolgt und E-Mails abbestellt. Sie erreichen nur das Portal. Sie sehen nie Notizen, Kommentare, Schätzungen, Preise, Dateien des Vorgangs oder andere Kunden. Zum Prüfen öffnen Sie **Administration** > **Benutzer** und sehen das Programm mit den Augen dieser Person.

Wer eingeladen hat, erfährt, wenn die Einladung angenommen wurde. Kontakten wird auf ihrer ersten Seite ein zweiter Schritt zum Anmelden angeboten; sie können **Jetzt nicht** wählen.

**Konto schließen** meldet die Person sofort ab und beendet alle E-Mails. Die Anfragen bleiben beim Kunden; wählen Sie, wer ab jetzt die Antworten bekommt. Anfragen, die nur die anfragende Person sehen darf, werden nicht übergeben; das Programm sagt, wie viele es sind. Entfernen Sie einen Kontakt oder deaktivieren Sie das Konto unter **Benutzer**, enden Zugang und E-Mails ebenfalls. Ein unter **Benutzer** deaktiviertes Konto kann nur wieder einladen, wer Personen verwalten darf, auch mit einer neuen Adresse. Ein mit **Konto schließen** geschlossenes Konto kann jeder wieder öffnen, der einladen darf. Wer das Portal benutzt hat, kann unter **Benutzer** nicht gelöscht, nur deaktiviert werden.

Vor der Antwort sagt die Seite einer Anfrage, wenn beim Kunden niemand sie lesen würde: Weder Konto noch E-Mail erreicht jemanden.

Ein Projekt, in dem Anfragen eines Kunden liegen, kann nicht an einen anderen Kunden gehen: Die Zeit dafür würde dem falschen berechnet. Schließen Sie es und legen Sie ein neues Projekt an. Ist das Projekt eines Kunden geschlossen oder gehörte es schon einem anderen Kunden, warten neue Anfragen unter **Service-Desk**, bis Sie ein Projekt wählen. Der Vorgang einer Anfrage, die nur die anfragende Person sehen darf, heißt "Anfrage" mit ihrer Nummer, denn den Titel lesen alle im Projekt. Wenn Sie einen Kunden archivieren, schließen sich alle seine Konten; das Programm fragt vorher. Ein Kontakt mit einer neuen Adresse meldet sich mit der alten an, bis Sie die neue einladen. Anfragen, die nur die anfragende Person sehen darf, bleiben beim alten Konto; das Programm sagt, wie viele es sind.

Ein Text, der nicht in einer Nachricht stehen darf, zum Beispiel ein Passwort, wird auf der Seite der Anfrage mit **Text entfernen** gelöscht. Beide Seiten lesen dann, wann er entfernt wurde. Dafür braucht es das Recht **Portal und Warteschlangen einrichten**.

**Wenn die Lizenz endet**, können Mitarbeitende und Kunden weiter alle Anfragen lesen. Neues lässt sich nicht senden: **Antworten** und **Neue Anfrage** fehlen, und Kunden lesen, dass sie sich direkt an Sie wenden sollen, mit der Hilfe-Adresse aus **Marke**. An Kunden geht keine Mail. Zurücknehmen geht weiterhin: **Konto schließen**, das Häkchen bei **Sieht alle Anfragen des Kunden** entfernen und **Text entfernen** funktionieren. Mails bleiben im Postfach und werden zu Anfragen mit der Zeit ihres Eintreffens, sobald wieder eine Lizenz da ist. Ziele, die inzwischen abliefen, stehen als verpasst da; über alte bekommt niemand Mitteilungen. **Wenn Sie das Modul ausschalten**, sagt das Programm zuerst, wie viele offene Anfragen und Konten des Portals es betrifft. Kunden kommen dann nicht hinein; Vorgänge und ihre Zeit bleiben. Nach dem Einschalten ist alles wie zuvor.

### Anfragen aus Programmen, und Nachrichten an andere Systeme

**Wofür es da ist:** Ihre Überwachung bemerkt eine Störung vor dem Kunden. Sie meldet sie selbst, und die Anfrage geht denselben Weg wie jede andere: in das Projekt des Kunden, mit ihrer Zielzeit für die Antwort. Umgekehrt kann ein anderes System sofort erfahren, dass sich eine Anfrage geändert hat.

- **Ein Programm meldet eine Störung:** Erstellen Sie in Ihrem Konto ein API-Token mit dem Zugriff **Anfragen von Kunden beantworten und den Service-Desk einrichten**. Das Programm sendet Kunde, Art, Betreff und Text. An der Anfrage steht, dass sie **durch ein Programm (API)** kam, und kein Kontakt bekommt eine E-Mail, außer das Programm nennt einen und verlangt eine Bestätigung. Kontakte, die alle Anfragen des Kunden sehen, lesen sie im Portal. Fragt die Art etwas ab, muss auch das Programm antworten. Sendet das Programm dieselbe Meldung noch einmal mit demselben Schlüssel, bleibt es bei einer Anfrage. Das Token darf, was seine Person darf, nicht mehr.
- **Ein anderes System erfährt davon:** Fügen Sie einen Webhook hinzu (siehe "Anmeldung, Apps und Webhooks") mit den Ereignissen **Anfrage eines Kunden: angelegt**, **öffentliche Antwort**, **gelöst** oder **Zielzeit verfehlt**. Die öffentliche Antwort enthält ihren Text, denn der Kunde hat ihn schon. Wählen Sie nur eine Adresse, der Sie ihn anvertrauen. Entfernen Sie den Text später, geht er auch aus den Aufrufen, die das Programm aufbewahrt, aber nicht aus dem anderen System.
- **Bleibt im Haus:** interne Notizen und Anfragen, die nur der Anfragende sehen darf. Kein Webhook berichtet von ihnen, nicht einmal ihre Nummer.

**Was ist der Unterschied?** Die **öffentliche Antwort** geht an den Kunden; eine **interne Notiz** ist ein Kommentar des Vorgangs für Ihr Team. Programme nutzen dafür je eine eigene Adresse, damit nichts durch eine falsche Einstellung hinausgeht. So geht es: `docs/api/developer-guide.md`.

<!-- help: ServiceDesk::Mailboxes -->
## Anfragen per E-Mail

Kunden können auch an eine Adresse von Ihnen schreiben, zum Beispiel an ein Postfach nur für den Support. Dafür braucht es das Recht **Postfächer für Anfragen verwalten**, und die Seite fragt nach Ihrem Passwort.

1. Öffnen Sie **Service-Desk** > **Postfächer** und wählen Sie **Postfach hinzufügen**. Tragen Sie die Adresse ein, an die Kunden schreiben, den Mailserver (IMAP), Benutzername und Passwort. Manche Anbieter brauchen ein Passwort für Apps.
2. **Testen** prüft nur die Verbindung. **Testen und speichern** speichert das Postfach, wenn die Verbindung steht. Das Passwort wird verschlüsselt gespeichert und nie wieder gezeigt.
3. Unter **Auch Mails seit** können Sie einen Tag wählen. Bleibt das Feld leer, werden nur Mails gelesen, die ab jetzt eintreffen.
4. Wählen Sie **Testmail senden**. Kommt sie zurück, sagt die Seite, dass Senden und Empfangen funktionieren.

Bis zu 5 Postfächer werden alle 5 Minuten gelesen. Im Postfach ändert sich nichts. Ein Postfach, das für E-Rechnungen gelesen wird, geht hier nicht. Lässt sich ein Postfach 30 Minuten lang nicht lesen, bekommen alle mit diesem Recht eine Mitteilung, und eine weitere, wenn es wieder geht. Die Seite sagt, welcher Server ablehnt und warum.

Die Mail eines Kontakts wird eine Anfrage seines Kunden. Der Absender bekommt eine Bestätigung, höchstens 5 in einer Stunde. Eine Mail über 15 MB wird nicht übernommen: Die Seite zeigt Absender und Betreff, und Sie lesen sie im Postfach. Programme, Dateien mit doppelter Endung und andere nicht erlaubte Dateien bleiben im Postfach; die Anfrage nennt sie mit dem Grund. Das gilt auch für ein Bild mit mehr als 25 Megapixeln (20 bei PNG und WebP) und wenn die Bilder einer Mail zusammen mehr als 75 haben.

Kann eine Mail an einen Kunden nicht zugestellt werden, geht die Meldung an die Adresse, von der Ihre Mails ausgehen. Damit sie an der Anfrage steht, tragen Sie diese Adresse hier als Postfach ein oder leiten Sie sie in eines weiter.

<!-- help: AutomationPro::Connections -->
## Andere Systeme verbinden

Mit dem Modul Erweiterte Automatisierung öffnen Sie **Verbindungen**.

- **Ausgehend**: Geben Sie eine https-Adresse ein. Regeln können dorthin senden. Das Geheimnis erscheint einmal; der Empfänger prüft damit die Kopfzeile `X-Signature`: `t=<Zeit>,v1=<HMAC-SHA256 von "<Zeit>.<Inhalt>">`.
- **Eingehend**: Sie bekommen einmal eine Adresse. Ein anderes System sendet JSON mit `title`, `text`, `from` und `link` dorthin, und eine Regel mit dem Auslöser "Ein anderes System meldet sich" übernimmt. Mit **Aufrufe müssen signiert sein** bekommen Sie einmal auch einen Schlüssel: Jeder Aufruf braucht dann die Kopfzeile `X-Signature`, gebildet wie bei ausgehenden Aufrufen, höchstens 5 Minuten alt, und jede zählt einmal.

Ohne Signatur kann jeder, der die Adresse hat, die Regel auslösen. Schreibt die Regel an die Adresse aus `from`? Dann verlangen Sie die Signatur oder legen die Liste der erlaubten Domains für das Teilen fest: Sonst bestimmt der Aufrufer, wer eine E-Mail von Ihnen bekommt. Wird sie bekannt, löschen Sie die Verbindung und legen eine neue an.

Die Adresse einer ausgehenden Verbindung wird verschlüsselt gespeichert; die Seite zeigt nur ihren Host. Der Empfänger darf mit bis zu 1 MB antworten. Eine längere Antwort beendet den Aufruf, und der Schritt gilt als fehlgeschlagen.

Wer Regeln nach außen senden lassen darf, hat das Recht `automation_pro.send`. Es gilt für die Schritte **E-Mail senden** und **An ein anderes System senden**. Ohne dieses Recht kann eine Person weiter Regeln anlegen, aber nicht mit diesen zwei Schritten. In neuen Firmen haben es Administratoren und Projektleitungen. Mit der Aktualisierung auf 0.24 bekam es jede Rolle, die Regeln verwalten durfte, einmal. Eine Rolle, der es später entzogen wird, bekommt es nicht zurück.

<!-- help: AutomationPro::Accounts -->
## Regeln als ein Konto laufen lassen, das niemandem gehört

Eine Regel darf, was ihr Besitzer darf. Geht diese Person, steht die Regel still. Mit dem Modul Erweiterte Automatisierung kann eine Regel für die ganze Firma stattdessen als **Dienstkonto** laufen.

1. Öffnen Sie **Dienstkonten**, geben Sie dem Konto einen Namen und wählen Sie seine Rollen. Sie können nur Rollen geben, deren Rechte Sie selbst haben, und nie die der Administration. Geben Sie so wenige, wie die Regeln brauchen: Am besten ist eine eigene Rolle dafür.
2. Öffnen Sie die Regel. Wählen Sie unter **Läuft als** das Konto und dann **Festlegen, als wer sie läuft**.

Niemand kann sich mit einem solchen Konto anmelden. Es hat kein Passwort, keine Adresse und kein Token, braucht keine Lizenz und steht in keiner Liste von Personen. Es wird nie um eine Genehmigung gebeten. Eine Nachricht an **Besitzer der Regel** erreicht dann niemanden, und der Schritt scheitert: Wählen Sie stattdessen Personen. Der Verlauf eines Vorgangs nennt das Konto und die Regel.

Wer eine solche Regel ändert oder einschaltet, braucht das Recht **Dienstkonten verwenden und verwalten** und jedes Recht, das das Konto hat. Ausschalten kann sie jeder, der Regeln der Firma verwaltet. Eine verbundene App kann sie nur ausschalten. Scheitert ein Schritt oder kann das Konto nicht mehr verwendet werden, bekommen alle Administratoren eine Nachricht, weil es keinen Besitzer gibt. Eine Regel ohne verwendbares Konto steht still, bis Sie sie als Person oder als anderes Konto laufen lassen.

Eine Firma kann fünf Konten haben. Anlegen, Ändern und Löschen und das Festlegen bei einer Regel fragen jedes Mal nach Ihrem Passwort und stehen im Prüfprotokoll. Verbundene Apps können das nicht. Mit dem Update auf 0.33 bekommen Administratoren das neue Recht einmal.

<!-- help: Ai::Ai -->
## KI

Solange Sie es nicht wollen, geht nichts an einen KI-Anbieter. Alles funktioniert auch ohne KI.

1. Schalten Sie unter **Verwaltung** > **Module** **KI** ein und öffnen Sie **KI**. Bestätigen Sie Ihr Passwort.
2. Wählen Sie **Modell hinzufügen**. Geben Sie Adresse, Modellname, Ihren Schlüssel und die Preise Ihres Anbieters ein. Der Schlüssel wird nie wieder angezeigt. Ein Modell im eigenen Netz gibt zuerst der Betreiber des Servers frei: `AI_INTERNAL_ORIGINS` in `.env`.
3. Wählen Sie **KI verwenden**, lesen Sie den Hinweis und bestätigen Sie ihn. Legen Sie fest, wie viele Aufrufe am Tag und welche Kosten im Monat erlaubt sind, für die Firma und für jede Person. Jede Verwendung kann eigene Grenzen haben. Geben Sie die Preise des Anbieters ein: Ohne sie sind die Kosten 0, und Grenzen für die Kosten wirken nicht. Was eine Regel fragt, zählt für die Firma und die Verwendung, nicht für eine Person. Vor einem Aufruf wird der höchste mögliche Preis reserviert. Bricht der Aufruf nach dem Senden ab und kommt keine Antwort, zählt dieser Betrag weiter: Der Anbieter kann ihn trotzdem berechnen.
4. Schalten Sie unter **Wofür sie verwendet wird** ein, was Sie brauchen, mit Modell und den Daten, die gesendet werden dürfen. **Ausprobieren** fragt das Modell nach einem Wort.

Jede Änderung an Einstellungen, Modellen und Verwendungen verlangt jedes Mal eine Bestätigung Ihrer Identität. **Ausprobieren** verlangt keine.

**Persönliche Daten vor dem Senden verbergen** ersetzt Namen von Benutzern und Kunden, E-Mail-Adressen, Telefonnummern und IBANs. Auch inaktive Kunden gehören dazu; dafür muss das Modul **Kunden** eingeschaltet sein. Ein Name, den Projektrack nicht kennt, bleibt im Text. Erlauben Sie deshalb nur Daten, die Sie weitergeben dürfen, und prüfen Sie, ob Sie einen Vertrag zur Auftragsverarbeitung brauchen.

Sie sehen, wer KI wofür und zu welchen Kosten verwendet hat. Die Texte werden nicht gespeichert. Die Anweisungen an das Modell sind die Texte, die auf `_prompt` enden, unter **Verwaltung** > **Sprachen**.

Mit der erweiterten Automatisierung wird der Schritt **KI fragen** Personen mit dem Recht "KI in Regeln" angeboten. Setzen Sie **Genehmigung einholen** dahinter, wenn seine Antwort in eine E-Mail, einen Webhook oder eine Rechnung geht: Sonst hält die Regel dort an.

Mit dem Service-Desk schreibt die Verwendung **Entwurf einer Antwort an einen Kunden** Entwürfe, die ein Mensch liest und sendet. Dafür gehen die Nachrichten Ihrer Kunden an den Anbieter: Sagen Sie das im Datenschutzhinweis für Ihre Kunden, bevor Sie sie einschalten.

Die Verwendung **Anfragen einordnen** sendet Titel und ersten Text einer Anfrage und die Namen Ihrer Anfragearten und Warteschlangen. Interne Notizen, Preise und Daten des Vertrags gehen nie hinaus. In den **Portal-Einstellungen** können Sie einen **Hinweis zu KI und Daten** schreiben: Kunden lesen ihn dort, wo sie eine neue Anfrage schreiben.

Für den **Assistenten** (Edition Business) schalten Sie das Modul **Assistent** ein und dann unter **Wofür sie verwendet wird** alles, was Sie davon möchten. Das Fenster des Assistenten gibt es nur mit dem ersten Punkt: Dokumente und Bilder brauchen ihn auch. Dokumente und Bilder sind anfangs ausgeschaltet, auch wenn der Assistent schon früher eingerichtet wurde:

- **Assistent**: was Personen eingeben. Daten: **Befehle an den Assistenten**.
- **Assistent: Dokumente**: der Text eines Dokuments, das eine Person gibt. Die Person sieht den Text und kann ihn vor dem Senden kürzen. Die Datei selbst wird nicht gesendet und nicht aufbewahrt, außer die Person behält einen Beleg bei den Spesen.
- **Assistent: Fotos und Scans**: Das Bild selbst wird gesendet, denn das Modell liest es. Auf einem Bild lässt sich nichts verbergen, was auch immer Sie oben gewählt haben. Nötig ist ein Modell, das Bilder liest; reine Textmodelle antworten meist mit einem Fehler.

Der Assistent kann von sich aus nichts tun. Was eine Person bestätigt, durchläuft dieselben Prüfungen und Rechte wie auf der Seite.

<!-- help: admin/Modules -->
## Teile ein- und ausschalten

Öffnen Sie **Module** und wählen Sie **Einschalten** oder **Ausschalten**. Die Daten eines Moduls bleiben, wenn es ausgeschaltet ist. Manche Module brauchen ein anderes, manche eine Lizenz der Edition Business; die Seite sagt, welche.

<!-- help: admin/Integrations -->
## Anmeldung, Apps und Webhooks

Öffnen Sie **Verbindungen**.

1. **Anmeldung mit anderen Konten**: Geben Sie Adresse, Client-ID und Geheimnis Ihres OpenID-Connect-Anbieters ein und tragen Sie dort die hier gezeigte Adresse ein. Niemand bekommt so ein Konto: Sie laden weiterhin ein, und jede Person verbindet ihr Konto einmal unter **Einstellungen** > **Verbundene Konten**.
2. **Apps (OAuth 2.0)**: Registrieren Sie ein Programm, das Personen um Zugriff bittet. Es arbeitet mit den Rechten der Person, in dem Rahmen, den Sie hier erlauben, und tut nie, was ein frisches Passwort verlangt, etwa Rechnungen ausstellen.
3. **Webhooks**: eine https-Adresse, die aufgerufen wird, wenn etwas geschieht. Der Aufruf sagt, was womit geschah, nicht den Inhalt; nur die öffentliche Antwort auf eine Anfrage enthält ihren Text. Prüfen Sie den Header `X-Signature` mit dem Geheimnis. Die Adresse wird verschlüsselt gespeichert, nur ihr Host wird wieder angezeigt. Antworten Sie mit höchstens 1 MB; bei einer längeren Antwort gilt der Aufruf als nicht zugestellt.
4. **Chat**: die Adresse des eingehenden Webhooks eines Raums Ihres Chat-Werkzeugs. Dann können Regeln den Schritt **In den Chat senden** nutzen. Die Adresse wird verschlüsselt gespeichert, nur ihr Host wird wieder angezeigt; **Testnachricht senden** zeigt, ob sie ankommt. Ohne Adresse wird nichts gesendet. Den Schritt können nur Personen nutzen, die Einstellungen verwalten dürfen, und in zehn Minuten gehen höchstens 30 Nachrichten hinaus; weitere werden zurückgehalten. Es funktionieren nur öffentliche https-Adressen, und der Text geht als einfacher Text: Auszeichnungen, Links und Erwähnungen werden unschädlich gemacht.

Geheimnisse werden einmal angezeigt. Die REST-API beschreibt `docs/api/openapi.json`.

<!-- help: admin/Audit -->
## Prüfprotokoll

Öffnen Sie das **Prüfprotokoll**, um zu sehen, wer was wann getan hat. Filtern Sie nach Person, Aktion und Tag und exportieren Sie als CSV oder XLSX. Einträge lassen sich nicht ändern. **Jetzt prüfen** belegt, dass keiner fehlt; schlägt die Prüfung fehl, lassen Sie die Datenbank, wie sie ist, und wenden Sie sich an Ihren Betreiber.

<!-- help: admin/ExternalSharing -->
## Externes Teilen

Freigabelinks und E-Mails mit Dokumenten, etwa Angebote, Rechnungen, Mahnungen, Unterschriftsanfragen und E-Mails von Automatisierungsregeln, können Sie auf Adressen ausgewählter Domains beschränken.

1. Öffnen Sie **Einstellungen** und tragen Sie **Erlaubte Domains für externes Teilen** ein, durch Kommas getrennt, zum Beispiel `example.com, partner.example`, dann **Speichern**. Verglichen wird nur die Domain nach dem @, ohne Beachtung der Groß- und Kleinschreibung. Subdomains werden einzeln aufgeführt. Leer bedeutet keine Einschränkung.
2. Von da an wird der Versand an eine Adresse einer anderen Domain mit einer Meldung abgelehnt, die die erlaubten Domains nennt, und die Ablehnung steht im Prüfprotokoll (Domain und Anzahl, nie die Adresse). Eine E-Mail, die beim Ändern der Regel noch wartete, wird ebenfalls nicht gesendet. Ein Schritt einer Automatisierungsregel, der an eine Adresse außerhalb der Regel mailt, schlägt fehl und sagt das im Ausführungsprotokoll.
3. Öffnen Sie **Externes Teilen**, um die offenen Links zu sehen, die an eine Adresse außerhalb der erlaubten Domains gingen oder für sie kopiert wurden. Wählen Sie **Widerrufen** für einen oder **Alle widerrufen**. Die Person kann sie nicht mehr öffnen; jeder Widerruf steht im Prüfprotokoll.

Solange die Regel gilt, fragt das Kopieren eines Angebots- oder Unterschriftslinks nach der Adresse, für die er gedacht ist; eine Adresse außerhalb der erlaubten Domains wird abgelehnt, und die Adresse wird beim Link gespeichert. Wohin Sie ihn danach schicken, kann das Programm nicht prüfen. Früher kopierte Links haben keine Adresse und werden nicht geprüft. Die Regel gilt nicht für Einladungen der eigenen Mitarbeitenden.

<!-- help: admin/SignInNetworks -->
## Anmelden nur aus Ihren Netzen

Arbeitet Ihre Firma nur an festen Orten, lassen Sie nur von dort jemanden hinein. Ein gestohlenes Passwort nützt anderswo dann nichts.

1. Öffnen Sie **Netze für die Anmeldung** und bestätigen Sie Ihr Passwort. Die Seite zeigt die Adresse, von der Sie jetzt kommen.
2. Wählen Sie **Netz hinzufügen**. Beim ersten ist Ihre eigene Adresse eingetragen. Geben Sie jedem einen Namen, zum Beispiel Büro. Tragen Sie eine Adresse (`203.0.113.7`) oder ein ganzes Netz (`203.0.113.0/24`, `2001:db8:10::/48`) ein, dann **Netze speichern**.

- Fragen Sie zuerst Ihren Internetanbieter, ob Ihre Adresse gleich bleibt. Wechselt sie, tragen Sie das Netz ein, aus dem sie kommt, oder verzichten Sie auf die Liste.
- Eine Liste ohne Ihre eigene Adresse wird abgelehnt, Sie können sich auf der Seite also nicht aussperren.
- Zeigt die Seite eine Adresse aus einem internen Netz (etwa `10.0.0.7` oder `192.168.1.20`), sollen Sie bestätigen, dass der Server nur in Ihrem eigenen Netz benutzt wird. Ist er auch aus dem Internet erreichbar, bestätigen Sie das nicht: Dann scheinen vielleicht alle von dieser einen Adresse zu kommen, und die Liste hält niemanden fern. Fragen Sie zuerst den Betreiber des Servers.
- Von anderswo bekommt jeder dieselbe Antwort wie bei einem falschen Passwort, auch mit einem Passkey oder über einen anderen Anbieter. Das Prüfprotokoll nennt die Adresse als Grund, wenn das Passwort stimmte: Dann kennt es vielleicht jemand anderes, setzen Sie also ein neues.
- Wer mit offener Sitzung das Netz verlässt, muss sich neu anmelden.
- Die Liste gilt auch für Gäste der Firma, Tokens und verbundene Apps. Ein Programm mit eigener Adresse braucht diese Adresse in der Liste.
- Kunden mit einem Konto für das Portal, geteilte Links, Unterschriften und Antworten auf Angebote funktionieren von überall.
- Wer unterwegs arbeitet, braucht ein VPN der Firma, das durch eines der Netze führt.

Bekommt das Büro eine neue Adresse und niemand kommt mehr hinein, lässt der Betreiber des Servers mit einer Zeile in `.env` wieder alle hinein, siehe Installationsanleitung.

<!-- help: admin/Addresses -->
## Adresse des Arbeitsbereichs

Ihre Mitarbeitenden und Kunden können den Arbeitsbereich unter einer Adresse Ihrer eigenen Domain öffnen, zum Beispiel `projekte.ihre-firma.example`. Sie brauchen Zugang zu den Einstellungen der Domain bei dem Anbieter, bei dem sie registriert ist.

1. Öffnen Sie **Adresse**, geben Sie die Adresse unter **Adresse hinzufügen** ein und wählen Sie **Hinzufügen**. Sie öffnet noch nichts.
2. Legen Sie bei Ihrem Domainanbieter die zwei Einträge an, die die Seite zeigt: einen TXT-Eintrag als Nachweis, dass die Domain Ihnen gehört, und einen CNAME-Eintrag, der hierher führt. **Kopieren** übernimmt den jeweiligen Wert.
3. Wählen Sie **Jetzt prüfen**. Neue Einträge können bis zu einer Stunde brauchen, bis sie sichtbar sind; prüfen Sie dann erneut. Ab dann öffnet die Adresse Ihren Arbeitsbereich.
4. Wählen Sie **Als Hauptadresse festlegen**, wenn Links in E-Mails sie verwenden sollen. Früher versendete Links funktionieren weiter, solange ihre Adresse in der Liste steht.

Die Adresse braucht auch ein Zertifikat. Ob es von selbst kommt, hängt vom Server ab; fragen Sie, wer ihn betreibt. Öffnen Sie die neue Adresse einmal, bevor Sie sie zur Hauptadresse machen. An einer neuen Adresse melden sich alle neu an. Wenn Sie sich über einen Identitätsanbieter anmelden oder Dienste wie einen Kalender verbinden, tragen Sie dort auch die Weiterleitungsadresse ein, die das Programm an der neuen Adresse anzeigt, denn sie enthält die Adresse des Arbeitsbereichs.

**Entfernen** beendet eine Adresse sofort. Die Hauptadresse und die gerade verwendete lassen sich nicht entfernen. Danach können Sie auch die Einträge beim Domainanbieter löschen.

Einmal in der Woche sieht das Programm nach, wohin Ihre Adressen führen. Führt eine zweimal hintereinander woandershin, bekommen Administratoren eine Nachricht. Prüfen Sie die Einträge beim Domainanbieter, oder entfernen Sie die Adresse, wenn Sie sie nicht mehr nutzen. Von selbst wird nichts entfernt. Ein Schutzdienst vor der Adresse sieht genauso aus; dann ist nichts zu tun.

<!-- help: Invoices::Design -->
## Rechnungsdesign

Öffnen Sie **Rechnungen** > **Design**. Zuerst bestätigen Sie Ihr Passwort.

1. Wählen Sie Aufbau, Farbe, Schrift und Schriftgröße. Im **eigenen Aufbau** wählen Sie auch, wo Logo und Kundenadresse stehen.
2. Ändern Sie die Reihenfolge der Spalten. Nur die Positionsnummer kann entfallen.
3. Ergänzen Sie einen Text über den Positionen und unter den Summen. **Kopftext** und **Fußtext** sind reiner Text mit bis zu vier Zeilen und 200 Zeichen, für Rechnungen, Angebote und Leistungsnachweise: der Kopftext oben auf der ersten Seite, der Fußtext unter den Firmendaten auf jeder Seite. Sie werden wie das übrige Aussehen aufbewahrt, mit dem Dokument festgehalten und wiederhergestellt und stehen auch auf Stornos und Rechnungskorrekturen.
4. Legen Sie eigene Felder an, etwa eine Kostenstelle. Sie füllen sie je Entwurf über **Zusätzliche Felder** aus; nur zum Druck markierte Felder erscheinen auf der Rechnung und in der E-Rechnung.
5. Das Muster neben dem Formular (ab 1024 Pixel Breite; auf schmaleren Bildschirmen unter **Vorschau**) folgt Ihrer Auswahl, während Sie das Aussehen ändern, noch vor dem Speichern. Eigene Felder zeigt es wie zuletzt gespeichert, und sein Zahlungscode enthält nichts zum Bezahlen. **Muster anzeigen** öffnet es in einem eigenen Tab.
6. **QR-Code zum Bezahlen**: Wählen Sie keinen Code, einen aus der Rechnung erzeugten Code oder Ihr eigenes Bild von der Bank. Der erzeugte Code wird auf Rechnungen in Euro mit einem Konto (IBAN) aus dem SEPA-Raum gedruckt und enthält Betrag und Rechnungsnummer. Ihr eigenes Bild (PNG oder JPG) wird unverändert gedruckt; prüfen Sie es zuerst mit Ihrer Banking-App. Rechnungskorrekturen, Stornos und die Word-Kopie tragen keinen Code. Konten in Bosnien und Herzegowina gehören noch nicht zu SEPA: Laden Sie den Code Ihrer Bank hoch.

Am Fuß jeder Seite einer Rechnung stehen Name und Anschrift Ihrer Firma, Steuernummer, USt-IdNr., Bank und Konto.

**Angebote und Leistungsnachweise.** Wählen Sie oben auf der Seite **Für**: Angebote und Leistungsnachweise sehen **Wie bei Rechnungen** aus, bis Sie das Häkchen entfernen und ihnen eigene Farbe, Schrift, Schriftgröße, Logoposition, Logogröße, Kopftext und Fußtext geben (ein leerer Text ist der der Rechnungen); der Verlauf nennt das geänderte Dokument, und **Standard wiederherstellen** wirkt auf das gewählte Dokument.

**Aussehen für Kunden.** Unter **Für** > **Kunden** können Sie bis zu 20 Aussehen mit eigenem Namen aufbewahren, für Kunden, die Sie in einem anderen Aussehen kennen. Wählen Sie eines auf der Seite des Kunden (**Aussehen der Dokumente**) oder an einem Entwurf einer Rechnung oder eines Angebots: Zuerst zählt das des Entwurfs, dann das des Kunden, dann das der Firma. Auch die Leistungsnachweise (PDF), Mahnungen und Lieferscheine des Kunden haben sein Aussehen. Nur das Aussehen ändert sich: Name, Anschrift, Steuerdaten, Bank und Reihenfolge bleiben gleich, auch das Logo. Bevor Sie ein Aussehen löschen, sagt die Seite, wie viele Kunden es haben; sie übernehmen das der Firma, ausgestellte Rechnungen, gesendete Angebote und freigegebene Nachweise behalten ihres. Eine Rechnung aus einem Angebot hat das Aussehen des Kunden, nicht das am Angebot gewählte. Ein gelöschtes Aussehen lässt sich nicht aus dem Verlauf zurückholen.

**Verlauf.** Jede Änderung des Aussehens behält das Design, wie es vorher war, mit Zeitpunkt und Person; die Seite zeigt die letzten zehn. Ein in den allgemeinen Einstellungen geänderter Aufbau wird ebenfalls behalten. **Wiederherstellen** holt eine Version zurück, **Standard wiederherstellen** setzt das mitgelieferte Design; das bisherige bleibt im Verlauf. Eigene Felder und der hochgeladene Zahlungscode bleiben.

Pflichtangaben und gesetzliche Hinweise sind in jedem Design gleich. Eine ausgestellte Rechnung behält Design und Werte. Das PDF eines Angebots und seiner Auftragsbestätigung folgt der Wahl von Schrift, Schriftgröße, Farbe und Logo (Position des Logos nur im **Eigenen Aufbau**) und hat denselben Fuß auf jeder Seite; ein gesendetes Angebot behält das Design, mit dem es gesendet wurde. Solange die Rechnungsstellung eingeschaltet ist, folgt das PDF eines Leistungsnachweises derselben Wahl samt Kopftext und Fuß; ein freigegebener Leistungsnachweis behält das Aussehen bei der Freigabe (Word, Excel und CSV bleiben unverändert).

<!-- help: Projects::Fields -->
## Eigene Felder an Projekten

Öffnen Sie **Projekte** > **Eigene Felder**. Sie brauchen das Recht, die Einstellungen zu ändern.

1. Wählen Sie **Feld hinzufügen**, geben Sie einen **Namen** ein und wählen Sie die **Art**: Text, Zahl, Datum oder Auswahlliste (eine Auswahl je Zeile). Die Art kann später nicht geändert werden.
2. Aktivieren Sie **Pflichtfeld**, damit das Feld beim Anlegen eines Projekts und immer dann verlangt wird, wenn es aus dem Projektformular gesendet wird. Das gilt auch, wenn ein Projekt aus einer Vorlage oder einem angenommenen Angebot entsteht: Der Dialog fragt nach dem Feld, und ein fehlender Wert wird mit dem Namen des Feldes abgelehnt. Ist ein Pflichtfeld beschränkt, können nur Personen, die es sehen dürfen, ein solches Projekt starten; für alle anderen wird der Start abgelehnt und nichts angelegt.
3. Aktivieren Sie **Eingeschränkt** für Werte, die nur Personen lesen und ändern können, die das Projektbudget sehen dürfen. Alle anderen sehen das Feld nicht und können nicht danach filtern.
4. Aktivieren Sie **Als Spalte in der Projektliste anzeigen**, um den Wert in der Liste zu zeigen. Über der Liste können Sie nach den Feldern filtern; ein Filter behält die Projekte mit genau diesem Wert.
5. Ändern Sie die Reihenfolge mit den Pfeilen und wählen Sie dann **Speichern**.

Die Felder werden im Formular des Projekts ausgefüllt und dürfen von allen geändert werden, die das Projekt ändern dürfen. Ein entferntes Feld verschwindet mit seinen Werten aus allen Projekten. Jede Änderung der Felder und ihrer Werte steht im Prüfprotokoll, mit dem Namen des Feldes und nie mit dem Wert.

Eingeschränkte Felder bleiben für alle verschlossen, die das Budget nicht sehen dürfen. Dürfen Sie die Einstellungen ändern, aber das Budget nicht sehen, sagt diese Seite nur, dass es weitere Felder gibt; beim Speichern bleiben sie, wie sie sind. Der **Verlauf** des Projekts lässt jedes eigene Feld weg, das der Leser nicht sehen darf, ohne Hinweis darauf, dass etwas fehlt, auch nachdem das Feld umbenannt oder entfernt wurde. Das Prüfprotokoll nennt die Felder weiterhin.

Auch Arbeitspakete und Verträge können eigene Felder haben: Wählen Sie sie unter **Felder für**. Sie stehen im Fenster des Arbeitspakets oder des Vertrags und folgen denselben Regeln. Ein neues Feld an Verträgen ändert nie eine ausgestellte Rechnung.

<!-- help: Projects::Categories -->
## Leistungsarten

Öffnen Sie **Projekte** > **Leistungsarten**. Sie brauchen das Recht, die Einstellungen zu ändern.

1. Jedes Arbeitspaket kann eine Leistungsart haben, und Leistungsnachweise summieren die Stunden jeder Art. Sechs gehören zum Programm. Geben Sie einen **Namen** ein, um eine anders zu nennen, oder öffnen Sie **Andere Namen in einzelnen Sprachen** für die Sprachen Ihrer Dokumente.
2. Wählen Sie **Leistungsart hinzufügen** für eine eigene, zum Beispiel Schulung oder Übersetzung.
3. Aktivieren Sie **Für neue Arbeitspakete ausgeblendet**, was Sie nicht brauchen. Arbeitspakete, die sie haben, behalten sie. Eine Leistungsart, die zum Programm gehört oder verwendet wird, lässt sich nicht löschen.
4. Die Pfeile bestimmen die Reihenfolge, in der Arbeitspakete sie anbieten.
5. Kennt Ihr Land mehrere Steuerklassen für Leistungen, wählen Sie die **Steuerklasse**. Rechnungspositionen aus Zeit dieser Leistungsart übernehmen sie, und Zeit mit verschiedenen Klassen teilt sich nie eine Position. Welche Leistung welchen Satz hat, entscheiden Sie mit Ihrer Steuerberatung. Der Rechnungsentwurf sagt, wenn eine Zeitposition eine andere Klasse als den Regelsatz hat.
6. Wählen Sie **Speichern**.

Freigegebene Leistungsnachweise, Entwürfe und ausgestellte Rechnungen bleiben, wie sie sind.

<!-- help: admin/Setup admin/Basics -->
## Ersteinrichtung

In einer neuen Firma öffnet sie sich einmal von selbst, wenn ein Administrator erstmals das **Dashboard** erreicht. Später wählen Sie auf dem **Dashboard** unter **Erste Schritte** die **Ersteinrichtung**. Sie zeigt die Schritte der Ersteinrichtung der Reihe nach und was erledigt ist. Mit **Öffnen** erledigen Sie einen Schritt auf seiner eigenen Seite, mit **Schritt überspringen** lassen Sie ihn aus; das gilt für die ganze Firma. Kommen Sie jederzeit zurück: Der Link bleibt, solange ein Schritt offen ist.

Der erste Schritt sind die **Grunddaten der Firma**: Land, Währung, Sprache, Zeitzone und USt-Status auf einer Seite. Wenn Sie das Land ändern, passen sich Währung und Zeitzone an; vor **Speichern** wird nichts übernommen. Die Währung steht fest, sobald es Beträge gibt, das Land, sobald ein Dokument mit Steuern ausgestellt ist. Die Seite sagt dann, warum.

Ändert sich der USt-Status, geben Sie den ersten Tag des neuen an. Solange es keine Dokumente gibt, kann der Tag leer bleiben; der Status gilt dann von Anfang an. Leistungen davor werden nach dem alten Status besteuert, auch wenn Sie die Rechnung später schreiben. Ändert er sich mitten im Leistungszeitraum, schreiben Sie für Stunden oder vereinbarte Teile eine Rechnung bis zu diesem Tag und eine ab ihm; bei einem abgeschlossenen Werk tragen Sie den Tag der Fertigstellung als Zeitraum ein. Eine Rechnung im Voraus wartet, bis der neue Status zählt. Sind für die Zeit ab diesem Tag schon Rechnungen ausgestellt, nennt die Seite sie und fragt vor dem Speichern; korrigieren Sie sie danach oder fragen Sie zuerst Ihre Steuerberatung. Einen falschen Tag berichtigen Sie, indem Sie für denselben Tag den alten Status wieder setzen und ihn dann neu eingeben.

Möchten Sie sich vor den eigenen Daten erst umsehen? Solange die Firma keinen Kunden und kein Projekt hat, bietet die Seite der Einrichtung **Beispieldaten** an.

1. Wählen Sie **Beispieldaten anlegen**. Sie erhalten drei erfundene Kunden, zwei Projekte mit Arbeitspaketen und fünfzehn Vorgänge. Die Namen der Kunden und Projekte enden auf "(Beispiel)". Es entstehen keine Personen, Stunden, Beträge oder Dokumente, und keine E-Mail wird gesendet.
2. Probieren Sie das Programm damit aus.
3. Wählen Sie **Beispieldaten entfernen** und bestätigen Sie. Das lässt sich nicht rückgängig machen; Ihre eigenen Daten bleiben.

Machen Sie aus Beispielen keine echten Daten und buchen Sie keine echten Stunden darauf: Hängt etwas Eigenes an einem Beispiel oder wurde ein Kunde, Kontakt, Projekt, Paket oder Vorgang umgeschrieben, wird nichts entfernt, und die Seite nennt, was im Weg steht. Löschen Sie es oder ändern Sie es zurück. Checklisten und andere Ergänzungen an einem Beispiel gehen mit ihm. Haben Sie bis dahin keinen eigenen Kunden oder kein eigenes Projekt, beginnen deren Nummern wieder bei 1. Das Prüfprotokoll hält fest, wer die Beispiele angelegt und entfernt hat.

<!-- help: admin/DataReset -->
## Daten zurücksetzen (Vorschau)

Der Betreiber schaltet die Funktion für eine Firma mit `DATA_RESET_COMPANY=<Firmenkürzel>` auf dem Server ein (nur bei einer Instanz mit einer Firma) und gibt einem Administrator mit Zwei-Faktor-Anmeldung das Recht mit `php artisan projektrack:data-reset:grant <E-Mail> --company=<Kürzel>` (`...:revoke` nimmt es zurück; neues Passwort, neue Adresse oder neuer zweiter Faktor beenden es). Diese Person öffnet `/admin/data-reset` über die Adresse (die Seite steht nicht im Menü) und bestätigt das Passwort. Wählen Sie die Bereiche und Personen, die bleiben; die Vorschau zeigt, was gelöscht würde und was bliebe. Sie löscht nichts.
