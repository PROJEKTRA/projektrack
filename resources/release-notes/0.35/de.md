# Versionshinweise 0.35.0 „Lavanda“

Stand: in Vorbereitung, noch nicht veröffentlicht.

In 0.35 geht es darum, die Arbeit als Ganzes zu sehen: von der Anfrage eines Kunden über das Projekt bis zum Produkt, das mehrere Teams bauen. Der Name ist der des Lavendels, den man mit Geduld erntet und der lange duftet. Das Release enthält auch alles aus 0.30 bis 0.34.

## Neu in 0.35

| Bereich                 | Inhalt                                                                                                                                                                                                                                                       |
| ----------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Anfragen von Kunden     | **Service-Desk** (Edition Business): Ihre Kunden stellen Anfragen in einem eigenen Portal und lesen dort die Antworten. Ihr Team bearbeitet sie als Vorgänge, mit Warteschlangen, Suche, internen Notizen und Servicezeiten. Konten von Kunden kosten nichts |
| Zeit auf einer Anfrage  | Minuten buchen Sie direkt auf der Anfrage; von dort gehen sie in den Leistungsnachweis und in die Rechnung                                                                                                                                                   |
| Produkte                | Ein Produkt fasst die Projekte mehrerer Teams zusammen (Edition Business): Ziele, Initiativen, Roadmap, Releases mit Hinweisen und ein gemeinsames Backlog                                                                                                   |
| Ideen                   | Kolleginnen und Kollegen schlagen vor und stimmen ab, und an der Idee steht, welcher Kunde sie wollte. Aus einer guten wird mit einem Klick ein Vorgang, und die Antwort geht an alle, die gefragt haben                                                     |
| Roadmap für Kunden      | Ein Link mit Vorschau vor dem Senden. Außen ist nur zu sehen, was Sie markiert haben                                                                                                                                                                         |
| Plan und Ist            | Oben im Projekt: wie viele Stunden und wie viel Geld vom Geplanten verbraucht sind und was bleibt. Mit **Controlling** (Edition Business) auch, was das Projekt am Ende kosten wird                                                                          |
| Auslastung              | Wie viel Ihrer Zeit Sie gebucht haben und wie viel davon für Kunden war. Zu Beginn sieht jede Person nur die eigene; die Firma entscheidet, ob auch Teams gezeigt werden, und alle erfahren es                                                               |
| Vier-Augen-Prüfung      | Ein Angebot oder eine Rechnung ab einem Betrag, den Sie festlegen, geht erst weiter, wenn eine zweite Person sie angesehen und freigegeben hat                                                                                                               |
| Regeln                  | Sie folgen jetzt auch Angeboten, Projekten, Rechnungen und Abwesenheiten. Eine Regel lässt sich an etwas ausprobieren, das wirklich geschehen ist, und eine Seite zeigt, was alle Regeln getan haben                                                         |
| Assistent               | Auf jeder Seite, mit einer Schaltfläche oder Strg und J (Edition Business, mit KI). Sie schreiben, was Sie möchten, oder geben ein Dokument und bekommen ein ausgefülltes Formular zum Prüfen und Speichern                                                  |
| Angebote                | Der Kunde bekommt genau das, was Sie gesehen haben. Haben sich inzwischen Adresse, Steuer oder Betrag geändert, hält das Programm an und sagt, was anders ist                                                                                                |
| Installation und Update | Das Programm wird auf einer Seite installiert, ohne Kommandozeile. Neue Versionen und Sicherheitshinweise stehen unter **Updates**, und auf einfachem Hosting können Sie von dort aktualisieren                                                              |
| Anmeldung               | Eine Firma kann die Anmeldung nur aus ihren eigenen Netzen erlauben, zum Beispiel aus dem Büro                                                                                                                                                               |

## Vor dem Update

- Machen Sie zuerst eine Sicherung und kopieren Sie sie vom Server. Ausgestellte Dokumente und freigegebene Zeiten bleiben, wie sie sind.
- **Wartende E-Mails:** Lassen Sie die Warteschlange leer laufen, bevor Sie beginnen.
- **Word-Vorlagen:** Eine Vorlage mit verborgenem Text oder mit Text in einer abgeschalteten Kopfzeile wird nicht mehr angenommen. Öffnen Sie Ihre Vorlagen und löschen Sie solchen Text.
- **Docker:** Kopieren Sie mit diesem Release auch die Ordner `deploy/docker` und `deploy/edge` und führen Sie `docker compose up -d` aus. Reparierter Webserver, Datenbank und Cache kommen nur mit ihnen. Auf einem Server mit einem Prozessor tragen Sie vorher `APP_CPUS=1` und `DB_CPUS=1` in `.env` ein.
- **IPv6:** Bevor Sie einen AAAA-Eintrag veröffentlichen, muss jede Firma, die die Anmeldung auf ihre Netze beschränkt, auch ihr IPv6-Netz eintragen. Sonst bleibt ihr ganzes Büro draußen.
- **Einfaches Hosting:** Auf dieses Release wechseln Sie noch von Hand, wie bisher. Die Schaltfläche **Jetzt aktualisieren** gibt es ab dem nächsten Update, mit MySQL, MariaDB oder SQLite. Eine SQLite-Datei im Ordner `database` muss bis dahin nach `storage`.
- Wenn Sie von 0.29 kommen, lesen Sie auch die Hinweise zu 0.30 darunter; von 0.16 oder später alle ab 0.17. Dieses Update enthält sie alle.

## Nach dem Update

- **Neue Module:** Service-Desk, Produkte und Controlling ruhen, bis ein Administrator sie unter **Verwaltung** > **Module** einschaltet.
- **Budgets:** Sehen Sie Budgets ab 1.666 Stunden und ab 100.000.000 durch. Ein Betrag mit zu vielen Stellen konnte früher in der falschen Einheit gespeichert werden.
- **Regeln:** Öffnen Sie die Liste der Regeln. Eine Regel nach Zeitplan, deren Besitzer gegangen ist, hält jetzt an; schalten Sie sie ein, dann gehört sie Ihnen. Eine Regel mit einem Preis, den das Programm nicht lesen kann, ist markiert: Öffnen und speichern Sie sie noch einmal.
- **Genehmigungen:** Was vor dem Update angefragt wurde, lässt sich weiter genehmigen, aber eine Regel, die auf die Antwort wartet, weiß dann nicht, worum es ging. Projektleitungen sehen nicht mehr, was ältere Fassungen einer Regel getan haben.
- **Zurückgehen:** Wenn Sie künftig auf der Seite aktualisieren, können Sie 24 Stunden lang zurück. Das löscht alles, was nach dem Update eingegeben wurde, in allen Firmen auf diesem Server; gesendete E-Mails bleiben gesendet. In dieser Zeit liegen eine verschlüsselte Kopie der Daten und ihr Schlüssel auf derselben Platte. Ist alles gut, löschen Sie den Rückweg.
- **Neue Versionen:** Wenn Sie das Nachsehen einschalten und 14 Tage nichts Neues kommt, sagt die Seite das. Das ist kein Fehler Ihres Servers.
- **Die Zeile des Herstellers** am Fuß der Seiten lässt sich nur mit der Edition Enterprise oder dem Zusatz für die eigene Marke ausblenden.
