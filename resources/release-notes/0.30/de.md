# Versionshinweise 0.30.0 „Đurđevak“

Stand: fertig am 28.12.2026, noch nicht veröffentlicht.

In 0.30 geht es darum, zu sagen, was Sie möchten, statt das Formular zu suchen. Der Name ist der des Maiglöckchens: klein und leicht zu finden, wenn man den Duft kennt.

## Neu in 0.30

| Bereich     | Inhalt                                                                                                                                                                                                                                                                            |
| ----------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Assistent   | Auf jeder Seite, mit einer Schaltfläche oder Strg und J (Edition Business, mit KI). Sie geben ein, was Sie möchten, und erhalten ausgefüllte Formulare: Vorgänge, Kunden, Projekte, Zeiten, Spesen, Abwesenheiten, Entwürfe von Angeboten und Rechnungen, auch mehrere auf einmal |
| Dokumente   | Geben Sie dem Assistenten einen Vertrag, eine Anfrage, einen Beleg oder eine Liste. Den Text sehen Sie vor dem Senden, und unter jedem Wert steht, wo er im Dokument steht                                                                                                        |
| Unternehmen | Name, Adresse, Steuernummern und Bankverbindung Ihres Unternehmens aus einer alten Rechnung oder einem Briefbogen, eingetragen auf der Seite Einstellungen; die erste Einrichtung öffnet sie                                                                                      |
| Fotos       | Ein Beleg vom Telefon, wenn Ihr Unternehmen Bilder erlaubt und ein Modell hat, das sie liest                                                                                                                                                                                      |
| Belege      | Ein mit dem Telefon hochkant aufgenommenes Foto liegt nicht mehr auf der Seite                                                                                                                                                                                                    |

## Vor dem Update

- Machen Sie zuerst eine Sicherung. Ausgestellte Dokumente und freigegebene Zeiten bleiben, wie sie sind.
- **Assistent:** Er hieß bisher Befehlsfenster. Wer ihn eingerichtet hat, behält ihn für eingegebene Befehle. Dokumente und Bilder sind aus, bis ein Administrator sie unter **Verwaltung** > **KI** einzeln erlaubt.
- **Was gesendet wird:** von einem Dokument nur der Text, den Sie stehen lassen, von einem Foto das Bild selbst mit allem darauf. Prüfen Sie, ob Ihr Vertrag mit dem KI-Anbieter das abdeckt.
- **Ohne KI** ändert sich nichts: Jedes Formular hat seine Seite.
- **Bereits gespeicherte Fotos** von Belegen bleiben, wie sie sind. Geben Sie eines erneut, wenn es auf der Seite liegt.
- **Verbundene Apps** können über die API keine Verbindung für Regeln mehr anlegen oder entfernen und keinen Interessenten löschen: Auf der Seite bestätigt das eine Person, also ist ein eigenes Token einer Person nötig.
- **CSV für die Buchhaltung:** Negative Beträge wie -119.00 stehen als Zahl da, ohne Apostroph davor. Falls Ihr Import den Apostroph entfernt, ist das nicht mehr nötig.
- **Postfach für Eingangsrechnungen:** Das Lesen braucht je Firma höchstens 256 MB Speicher, und eine nicht lesbare Datei bleibt nicht mehr auf dem Server liegen. `php artisan projektrack:files:orphans` findet Dateien, die früher liegen geblieben sind.
- Wenn Sie von 0.16 kommen, lesen Sie auch die Hinweise zu 0.17 bis 0.29 darunter: Dieses Update enthält sie alle.
