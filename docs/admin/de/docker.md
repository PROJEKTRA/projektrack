# Projektrack mit Docker Compose betreiben

Für Betreiber des Docker-Compose-Profils und verwalteter Instanzen (S-0923, Infrastrukturprofile, Abschnitte 4 und 7). Alle Dateien liegen in `deploy/docker/`.

## Was läuft

| Dienst | Image | Aufgabe |
|---|---|---|
| `proxy` | Caddy | Der einzige Dienst mit veröffentlichten Ports (80, 443). Automatisches TLS, Pflicht-Header, kein Header `Server`, kein Zugriffslog. |
| `app` | Projektrack | Nginx und PHP-FPM als unprivilegierter Benutzer, Root-Dateisystem nur lesbar. |
| `worker` | Projektrack | Abarbeitung der Job-Queue (E-Mails, Benachrichtigungen). |
| `scheduler` | Projektrack | Geplante Aufgaben (Systemprüfung, Prüfung des Prüfprotokolls). |
| `migrate` | Projektrack | Läuft bei jedem Start: Migrationen, Berechtigungskatalog, Datenbankrechte. Beendet sich danach. Eine leere Datenbank migriert er, eine bestehende nur innerhalb von `deploy/docker/projektrack update`, nach dem Snapshot; ein `docker compose up` mit einem neueren Image bricht mit einer Meldung ab, die dorthin verweist. Eine Datenbank eines neueren Release lehnt er ab. |
| `backup` | Projektrack | Verschlüsselte Sicherungen alle 6 Stunden, 14 Tage aufbewahrt. |
| `db` | MariaDB 11.4 | Datenvolume, von außen nicht erreichbar. |
| `redis` | Valkey 8 | Cache und Job-Queue, passwortgeschützt, nur intern. |

Zwei Netzwerke: `frontend` (proxy, app, worker, scheduler; der Worker braucht es für den E-Mail-Versand) und das interne `backend` ohne Internetzugang (Datenbank, Cache, Migrationen, Sicherungen). Der Proxy erreicht die Datenbank nicht. Er hat eine feste Adresse, der die Anwendung als ihrem einzigen Proxy vertraut. Andere Adressen vergibt Docker nur aus der oberen Hälfte des Netzwerks, daher kann kein Container sie übernehmen.

Zwei Datenbankkonten: `projektrack_migrator` besitzt das Schema. Die Anwendung läuft als `projektrack`: Dieses Konto liest und schreibt Zeilen, kann das Schema nicht ändern und das Prüfprotokoll nur ergänzen. Das Root-Passwort der Datenbank ist zufällig und wird nie gebraucht.

Noch nicht enthalten: Meilisearch, Gotenberg, MinIO und Reverb. Die Anwendung nutzt dafür ihre eingebauten Alternativen (Infrastrukturprofile, Abschnitt 2).

## Voraussetzungen

Ubuntu 24.04 LTS, Docker Engine 27 oder neuer mit Compose v2, 2 vCPU, 4 GB RAM, 40 GB Festplatte, erreichbare Ports 80 und 443 und ein DNS-Name, der auf den Host zeigt. Härten Sie den Host nach Abschnitt 7 der Infrastrukturprofile (nur SSH-Schlüssel, Firewall, automatische Updates).

Einen neuen Server Schritt für Schritt vorbereiten (Host, DNS, Edge-Proxy, E-Mail, Staging): [server.md](server.md).

## Erste Installation

1. Holen Sie das Release. Entpacken Sie das geprüfte ZIP (`docs/admin/releases.md`) und legen Sie `SHA256SUMS`, `SHA256SUMS.sig` und `projektrack-X.Y.Z.image.txt` desselben Releases in einen leeren Ordner. Solange es kein signiertes Release gibt, bauen Sie das Image im Wurzelverzeichnis des Repositorys: `docker build -f deploy/docker/Dockerfile -t projektrack:local .`
2. Schreiben Sie in `deploy/docker/` einmalig die geheimen Werte:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --release /pfad/zum/ordner
   ```

   Das Skript prüft die Signatur mit den Schlüsseln des ZIP (`resources/release/public-keys.txt`) und nimmt das dort genannte Image. Passt das Image nicht zu seiner Signatur, wird nichts geschrieben und nichts gestartet. Ein selbst gebautes Image hat keine Signatur: Geben Sie es mit `--image projektrack:local` statt `--release` an.

   Das schreibt `.env` und `backup-identity.txt` (beide nur für Sie lesbar) und den Ordner `backups/`. Jeder geheime Wert wird erzeugt; das Skript weigert sich, eine vorhandene `.env` zu überschreiben. Ist das Netzwerk `172.31.240.0/24` auf dem Host belegt, ergänzen Sie `--network 10.99.7` (die ersten drei Teile eines freien privaten /24-Netzwerks). Bauen Sie aus einem sauberen Checkout: Alles im Ordner, was nicht ausgeschlossen ist, landet im Image.
3. Tragen Sie den Mailserver in die `MAIL_`-Zeilen der `.env` ein. Vorgabe ist implizites TLS auf Port 465 (`MAIL_SCHEME=smtps`). Erreicht der Server Port 465 nicht (manche Anbieter sperren ihn bei neuen Servern), nutzen Sie STARTTLS: `MAIL_SCHEME=smtp` und `MAIL_PORT=587`, und behalten Sie `MAIL_REQUIRE_TLS=true` bei, damit Mail abgelehnt statt lesbar verschickt wird, wenn das TLS-Angebot unterwegs entfernt wird. `projektrack:tenant:create` verweigert die Ausführung, solange kein Mailserver eingetragen ist.
4. Verschieben Sie `backup-identity.txt` vom Host in den Passwort-Tresor, zusammen mit einer Kopie von `.env`. Ohne beide lässt sich keine Sicherung wiederherstellen.
5. Starten Sie die Dienste: `docker compose up -d`. Caddy holt das Zertifikat bei der ersten Anfrage.
6. Legen Sie den Mandanten und seinen ersten Administrator an:

   ```
   docker compose exec app php artisan projektrack:tenant:create --slug=acme --name="Acme d.o.o." \
     --domain=app.example.com --admin-email=admin@example.com --admin-name="Ana Admin" \
     --locale=bs --country=BA --currency=BAM --timezone=Europe/Sarajevo
   ```

   Der Administrator erhält per E-Mail einen Einrichtungslink, der 60 Minuten gilt, und setzt Passwort und zweiten Faktor selbst. Der Link wird dem Betreiber nie angezeigt. Läuft er ab, nutzt der Administrator "Passwort vergessen?" auf der Anmeldeseite.
7. Prüfen Sie von außen: `docker compose exec app php artisan projektrack:doctor`.

Das Zertifikat wird in Certificate-Transparency-Logs veröffentlicht; wählen Sie einen unauffälligen Hostnamen (Infrastrukturprofile, Abschnitt 7).

Ein Server mit IPv6: Lesen Sie [Besucher über IPv6](#besucher-über-ipv6), bevor Sie einen AAAA-Eintrag veröffentlichen.

## Besucher über IPv6

Anmeldelimits, Audit-Log und Anmeldenetze brauchen die echte Adresse jedes Besuchers. Mit der Datei `compose.ipv6.yaml` hat das Netzwerk der Dienste auch IPv6, und ein Besucher über IPv6 behält die eigene Adresse. Die Zeile `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml` in der `.env` wählt sie aus; `setup.sh` schreibt sie, wenn der Server über IPv6 ins Internet kommt. Bevor Sie neben dem A-Eintrag einen AAAA-Eintrag veröffentlichen, lesen Sie unten den Punkt zu den Anmeldenetzen.

- **Eine Instanz, die schon läuft:** Führen Sie `docker compose down` aus, nehmen Sie die Zeile `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml` in die `.env` auf, dann `docker compose up -d`: Docker ändert ein Netzwerk nur, wenn es neu angelegt wird. Ihre Daten bleiben. Hinter dem Edge-Proxy lassen Sie die `.env` der Instanz, wie sie ist, und nehmen dieselbe Zeile in `deploy/edge/.env` auf. Das Netzwerk `edge` lässt sich nur neu anlegen, solange keine andere Anwendung es nutzt: Führen Sie also zuerst `docker compose down` im Ordner jeder Anwendung aus, dann in `deploy/edge/`, ergänzen Sie die Zeile und starten Sie alles in umgekehrter Reihenfolge wieder. Um IPv6 wieder abzuschalten, tun Sie dasselbe ohne `:compose.ipv6.yaml`.
- **Ein Server ohne IPv6, oder IPv6 ist in Docker abgeschaltet** (`"ip6tables": false` in `/etc/docker/daemon.json`): Lassen Sie `compose.ipv6.yaml` weg und veröffentlichen Sie nur einen A-Eintrag, keinen AAAA-Eintrag. Docker würde Besucher über IPv6 mit der einen Adresse seines Gateways weiterreichen: Eine Person mit falschen Passwörtern würde alle anderen aussperren, und eine Liste von Anmeldenetzen ließe alle oder niemanden hinein.
- **Listen von Anmeldenetzen (Verwaltung > Netze für die Anmeldung):** Browser bevorzugen IPv6. Lässt eine Firma Personen nur von ihren IPv4-Adressen herein, ist das ganze Büro ausgesperrt, sobald der AAAA-Eintrag da ist. Bitten Sie deshalb zuerst jede Firma mit einer solchen Liste, ihr IPv6-Netz zu ergänzen, meist ein /56 oder /48 vom Anbieter; die Seite schlägt das /64 der Person vor, die sie öffnet. Eine einzelne IPv6-Adresse taugt nicht für die Liste, weil Geräte sie von selbst wechseln, oft täglich. Ist doch jemand ausgesperrt, siehe [Niemand kommt hinein, weil das Büro eine neue Adresse hat](#niemand-kommt-hinein-weil-das-büro-eine-neue-adresse-hat).
- **Personen, die von innen mit IPv6-Adressen eines privaten Netzes kommen (`fc00::/7`):** Projektrack hält eine solche Adresse für das Gateway von Docker und warnt. Kommen Ihre Leute wirklich so, nennen Sie in der `.env` nur die Netzwerke von Docker, zum Beispiel `PROXY_NETWORKS=172.31.240.0/24` (im Edge-Modus auch `,172.31.250.0/24`); dann warnt die Systemprüfung nicht mehr.

Die Systemprüfung warnt, wenn eine Anmeldung des letzten Tages mit einer Adresse der internen Netzwerke kam (`PROXY_NETWORKS`, von `compose.yaml` gesetzt), und solange Ihre eigene Adresse so ankommt, lassen sich die Anmeldenetze nicht einschalten. Die Anwendung glaubt nur dem Proxy (`PROXY_IP`, im Edge-Modus auch `EDGE_PROXY_IP`), wenn er die Adresse eines Besuchers nennt, über IPv4 und IPv6 gleichermaßen; was ein Besucher selbst in einen solchen Header schreibt, zählt nicht.

## Mehrere Anwendungen auf einem Server (Edge-Proxy)

Standardmäßig belegen die Dienste die Ports 80 und 443. Damit Projektrack unter `app.example.com` und andere Anwendungen unter anderen Subdomains desselben Hosts laufen, belegt stattdessen ein gemeinsamer Edge-Proxy (`deploy/edge/`) die Ports: ein Caddy, der für jeden Hostnamen das Zertifikat holt und jeden über das Docker-Netzwerk `edge` an seine Anwendung weiterreicht. Projektrack läuft dann im Edge-Modus: Sein Proxy veröffentlicht keinen Port, liefert im Netzwerk `edge` einfaches HTTP mit denselben Headern aus und glaubt nur der festen Adresse des Edge-Proxys die Clientadresse und HTTPS. Anmeldelimits und `HEALTH_ALLOWED_IPS` sehen weiter die echte Clientadresse. Der Edge-Modus braucht Docker Compose 2.24 oder neuer.

Auf einem frischen Ubuntu-Host (Voraussetzungen wie oben):

1. DNS: ein A-Eintrag für jeden Hostnamen (zum Beispiel `app.example.com` und `other.example.com`), der auf den Host zeigt. Zu IPv6 siehe [Besucher über IPv6](#besucher-über-ipv6).
2. Starten Sie einmalig die Edge-Dienste, in `deploy/edge/`:

   ```
   echo 'ACME_EMAIL=ops@example.com' > .env
   docker compose up -d
   ```

   Das legt das Netzwerk `edge` an (`172.31.250.0/24`, Edge-Proxy auf `172.31.250.10`). Ist dieses Netzwerk auf dem Host belegt, setzen Sie `EDGE_SUBNET`, `EDGE_IP_RANGE` und `EDGE_PROXY_IP` in dieser `.env` (die Adresse unterhalb des Bereichs, wie bei den Vorgaben) und geben dieselbe Adresse an `setup.sh` mit `--edge-ip`. Lassen Sie `deploy/edge/` neben `deploy/docker/`: Es nutzt das Header-Snippet `deploy/docker/headers.caddy`.
3. Legen Sie die Site-Datei von Projektrack in `deploy/edge/` an: `cp sites/projektrack.caddy.example sites/projektrack.caddy`, ersetzen Sie `app.example.com` an beiden Stellen durch Ihren Hostnamen, dann `docker compose restart edge`. Ergänzen Sie dort kein `encode`: Projektrack komprimiert nur statische Dateien.
4. Installieren Sie Projektrack wie unter "Erste Installation", mit `--edge` in Schritt 2:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --image projektrack:local --edge
   ```

   Das schreibt zusätzlich `COMPOSE_FILE=compose.yaml:compose.edge.yaml`, `EDGE_PROXY_IP` und `EDGE_ALIAS` in die `.env`, sodass jeder Aufruf von `docker compose` in `deploy/docker/` und jeder Befehl `./projektrack` (Sicherung, Wiederherstellung, Aktualisierung) ohne weitere Optionen den Edge-Modus nutzt. `ACME_EMAIL` bleibt Pflicht, obwohl der Edge-Proxy die Zertifikate holt.
5. Fahren Sie mit den Schritten 3 bis 7 von "Erste Installation" fort. Solange der Proxy von Projektrack gestoppt ist, zum Beispiel während einer Aktualisierung, antwortet der Edge-Proxy mit 502 und den Pflicht-Headern.

Eine weitere Anwendung auf einer Subdomain: Ihr Webdienst tritt dem externen Netzwerk `edge` unter einem Alias und ohne veröffentlichte Ports bei (ein Beispiel steht in `deploy/edge/sites/other-app.caddy.example`). Kopieren Sie dieses Beispiel nach `sites/other-app.caddy`, tragen Sie Hostnamen und Alias ein, legen Sie den A-Eintrag an und führen Sie in `deploy/edge/` `docker compose restart edge` aus. Der Edge-Proxy hat keine Admin-Schnittstelle, daher braucht jede Änderung einer Site-Datei diesen Neustart; er trennt offene Verbindungen für einen Moment.

Eine zweite Projektrack-Instanz auf demselben Host: eine zweite Kopie des Releases in einem eigenen Ordner, dort `setup.sh` mit `--edge` und einem eigenen Netzwerk (zum Beispiel `--network 172.31.241`), dann in ihrer `.env` ein eigener `COMPOSE_PROJECT_NAME` und ein eigener `EDGE_ALIAS`, und eine zweite Site-Datei in `deploy/edge/sites/`, die an diesen Alias weiterreicht. Zwei Instanzen mit demselben Alias würden sich die Anfragen teilen.

Warnung: Setzen Sie `COMPOSE_PROJECT_NAME` in der `.env` der zweiten Instanz vor ihrem ersten `docker compose up`. Ohne ihn verwendet die zweite Instanz den Projektnamen `projektrack` und übernimmt Container und Volumes der Standardinstanz.

Eine bestehende Instanz wechselt so in den Edge-Modus: Geben Sie die Ports mit `docker compose stop proxy` in `deploy/docker/` frei, führen Sie die Schritte 2 und 3 aus, nehmen Sie die drei Zeilen `COMPOSE_FILE`, `EDGE_PROXY_IP` und `EDGE_ALIAS` so in ihre `.env` auf, wie `setup.sh --edge` sie schreibt, und führen Sie in `deploy/docker/` `docker compose up -d` aus.

## Grenzen und Rechte jedes Teils

Jeder Teil darf nur so viel Speicher, so viele Prozessoren und so viele Prozesse nutzen. Einer, der mehr will, wird beendet und startet von selbst neu, die anderen laufen weiter. Die Werte sind Obergrenzen, die auf einen Server mit 4 GB passen; um einen zu ändern, schreiben Sie die Zeile in die `.env` und führen `docker compose up -d` aus. Zusammen sind es etwa 4,75 GB, ohne `clamav`, `validator` und eine zweite Instanz: Die Grenzen halten einen Teil auf, der ausfällt, aber nicht mehrere, die im selben Moment wachsen. Halten Sie auf einem Server mit 4 GB, der auch die Testinstanz trägt, etwas Swap bereit, und sehen Sie ab und zu auf `docker stats`.

| Teil | Speicher | Prozessoren | Prozesse |
|---|---|---|---|
| `proxy` | `PROXY_MEMORY=256m` | `PROXY_CPUS=1` | `PROXY_PIDS=200` |
| `app` | `APP_MEMORY=1536m` | `APP_CPUS=2` | `APP_PIDS=300` |
| `worker`, `scheduler`, `migrate`, `backup`, `restore`, `snapshot`, jeweils | `JOB_MEMORY=512m` | `JOB_CPUS=1` | `JOB_PIDS=200` |
| `db` | `DB_MEMORY=1g` | `DB_CPUS=2` | `DB_PIDS=500` |
| `redis` | `REDIS_MEMORY=512m` | `REDIS_CPUS=1` | `REDIS_PIDS=100` |
| `clamav` | `CLAMAV_MEMORY=4g` | `CLAMAV_CPUS=1` | `CLAMAV_PIDS=200` |
| `validator` | `VALIDATOR_MEMORY=1g` | `VALIDATOR_CPUS=1` | `VALIDATOR_PIDS=200` |
| `edge` (in `deploy/edge/.env`) | `EDGE_MEMORY=256m` | `EDGE_CPUS=1` | `EDGE_PIDS=200` |

Ein Server mit einem Prozessor: Docker lehnt mehr Prozessoren ab, als es gibt. Setzen Sie dann `APP_CPUS=1` und `DB_CPUS=1`.

**Wenn der Cache voll ist.** Er nimmt höchstens `REDIS_MAXMEMORY` (256 MB), die Hälfte seines Teils, weil das Neuschreiben seiner Datei noch einmal so viel brauchen kann. Ist das erreicht, verwirft er nichts, weder Sperren der Anmeldung noch wartende Aufträge, nimmt aber nichts Neues an: Niemand kann sich anmelden, keine E-Mail und kein anderer Auftrag wird angenommen, und Seiten können fehlschlagen, bis wieder Platz ist. Die Systemprüfung warnt, wenn er zu vier Fünfteln voll ist. Für mehr Platz schreiben Sie beide Zeilen in die `.env`, zum Beispiel `REDIS_MEMORY=1g` und `REDIS_MAXMEMORY=512mb`, und führen `docker compose up -d` aus.

Rechte, die bleiben, und warum:

- `proxy` und `edge`: `NET_BIND_SERVICE`, um auf den Ports 80 und 443 zu antworten.
- `clamav`: `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID` und `SETUID`; es startet als root und übergibt an seinen eigenen Benutzer.
- Alle anderen, auch Datenbank und Cache: keine. Sie starten nicht als root, kein Teil kann später ein Recht dazubekommen, und ihr Dateisystem ist nicht beschreibbar. Die Datenbank schreibt nur in ihre Daten, in ihren Ordner für temporäre Dateien und in den ihres Sockets, der Cache nur in seine Daten.

Jedes Image ist mit seinem Digest benannt, damit niemand ein anderes unterschieben kann. Das heißt auch, dass `docker compose pull` keinen reparierten Webserver, keine reparierte Datenbank und keinen reparierten Cache mehr bringt: Sie kommen mit den Dateien jedes Releases, siehe [Aktualisierungen](#aktualisierungen).

## E-Rechnungen nach den amtlichen Regeln

Vor dem Ausstellen prüft Projektrack eine E-Rechnung gegen das Schema und eigene Regeln. Die amtlichen Regeln von EN 16931 und XRechnung brauchen ein Programm, das einfacher Webspace nicht hat. Auf einem eigenen Server können Sie es neben Projektrack betreiben; jede Rechnung, die als E-Rechnung ausgestellt wird, wird dann auch dort geprüft, und eine, die gegen eine amtliche Regel verstößt, wird nicht ausgestellt.

1. Legen Sie den Ordner `deploy/docker/validator` an und legen Sie aus den Veröffentlichungen auf GitHub (`itplr-kosit/validator` und `itplr-kosit/validator-configuration-xrechnung`) den KoSIT-Validator 1.6.3 als `validator.jar` und die entpackte Konfiguration für XRechnung vom 31.08.2026 als Ordner `rules` hinein. Alle müssen sie lesen können (`chmod -R a+rX validator`). Vergleichen Sie beide Dateien vor dem Einsatz mit diesen SHA-256-Summen (`sha256sum <Datei>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Tragen Sie `KOSIT_VALIDATOR_URL=http://validator:8081` in `.env` ein. Ohne die Einstellung ändert sich nichts, und die Seite des Entwurfs sagt, dass die amtlichen Regeln nicht geprüft werden.
3. Starten Sie ihn und geben Sie die Einstellung an die Anwendung weiter: `docker compose --profile einvoice up -d`. Auf einer Instanz, die vor 0.28.0 installiert wurde, kopieren Sie zuerst die neue `compose.yaml` aus dem geprüften ZIP der Ausgabe.

Die ganze Rechnung geht an diese Adresse und an keine andere. Der Dienst verlangt kein Passwort; deshalb liegt er im internen Netz des Stacks, veröffentlicht keinen Port und hat keinen Weg ins Internet. Tragen Sie nie die Adresse eines Dienstes im Internet ein. Die Systemprüfung (**Administration** > **Systemprüfung**) sagt, ob er antwortet. Kommt innerhalb von 10 Sekunden keine Antwort, wird er eine halbe Minute lang nicht mehr gefragt, und die Rechnung kann nach den eigenen Prüfungen trotzdem ausgestellt werden; ihre Seite sagt dann, nur für Ihre Firma, dass die amtliche Prüfung fehlt. Stornos und Gutschriften werden dort nicht geprüft, damit sich Ausgestelltes immer zurücknehmen lässt. Eine XRechnung in der Form UBL wird in der Form CII, aus der sie entsteht, gegen das Schema geprüft; das UBL selbst prüft nur dieser Dienst. Neue Regeln erscheinen etwa zweimal im Jahr; der neue Ordner muss die Fassung der XRechnung, die Projektrack schreibt (3.0), weiter kennen, sonst wird nichts geprüft, und die Rechnungen sagen es: Ersetzen Sie den Ordner und führen Sie `docker compose --profile einvoice restart validator` aus.

## Meldung von Sicherheitsproblemen

Setzen Sie `SECURITY_CONTACT` in `.env` auf eine E-Mail-Adresse oder eine eigene https-Seite. Dann sagt `/.well-known/security.txt` jedem, der ein Sicherheitsproblem findet, wo es zu melden ist und bis wann die Adresse gilt (immer die nächsten 30 Tage). Weder Produkt noch Version werden genannt. Ohne die Einstellung wird die Adresse nicht gefunden, wie jede andere unbekannte. Führen Sie im Docker-Stack danach erneut `docker compose up -d` aus.

## Eigene Adressen von Organisationen

Administratoren können den Arbeitsbereich unter einer Adresse der eigenen Domain öffnen, unter Verwaltung > Adresse: Sie tragen sie ein, legen beim Domainanbieter zwei Einträge an (TXT als Nachweis, CNAME auf diesen Server) und wählen Jetzt prüfen. Erst dann öffnet die Adresse den Arbeitsbereich.

Damit eine solche Adresse von selbst ein Zertifikat bekommt, fragt der Webserver zuerst die Anwendung:

1. Erzeugen Sie ein Geheimnis, zum Beispiel mit `openssl rand -hex 32`, und setzen Sie es als `CERTIFICATE_KEY` in `.env`.
2. Führen Sie `docker compose up -d` aus.

Die Antwort ist nur für eine nachgewiesene Adresse eines aktiven Arbeitsbereichs Ja; ohne das Geheimnis bekommt niemand eine Antwort. Ohne die Einstellung bleibt alles, wie es ist: Nur die Hauptadresse des Stacks wird bedient.

Hinter einem gemeinsamen Edge-Proxy führen Sie beide Schritte für die Instanz aus und folgen dann den Zeilen am Anfang von `deploy/edge/sites/own-addresses.caddy.example`. Pro Edge-Proxy kann eine Instanz eigene Adressen haben.

Hat die Domain einer Adresse den Besitzer gewechselt, kann der neue Besitzer sie nicht eintragen. Geben Sie sie mit `docker compose exec app php artisan projektrack:tenant:release-address projects.example.com` frei.

Jeden Montag prüft der `scheduler`, wohin die eigenen Adressen führen. Führt eine zweimal hintereinander woandershin, bekommen die Administratoren dieser Organisation einmal eine Nachricht. Von selbst wird nichts entfernt. Ein Schutzdienst vor der Adresse sieht genauso aus; dann ist nichts zu tun.

## Firmen registrieren sich selbst (optional)

Standardmäßig aus. Ist es an, öffnet eine Firma ihren Arbeitsbereich unter `https://<Domain>/signup`. Sie bekommt eine E-Mail mit einem Link, und erst der Link öffnet den Arbeitsbereich, unter einer zufälligen Adresse unterhalb der Domain. Was niemand bestätigt, wird nach 24 Stunden gelöscht.

1. Setzen Sie `DOCTOR_OPERATOR_TENANT` auf den Slug Ihres eigenen Arbeitsbereichs, damit Systemprüfung und Lizenz bei Ihnen bleiben, wenn es andere gibt.
2. Wählen Sie eine eigene Domain, zum Beispiel `start.example.com`, nie die Adresse eines Arbeitsbereichs. Lassen Sie `start.example.com` und `*.start.example.com` auf diesen Server zeigen.
3. Setzen Sie `CERTIFICATE_KEY` wie unter "Eigene Adressen von Organisationen" beschrieben: Der Webserver holt dann das Zertifikat für die Registrierung und für jede neue Adresse selbst. Zertifizierungsstellen begrenzen, wie viele Zertifikate eine Domain pro Woche bekommt, und veröffentlichen die Namen. Erwarten Sie viele Arbeitsbereiche, nehmen Sie ein Wildcard-Zertifikat.
4. Veröffentlichen Sie Ihre Nutzungsbedingungen und Ihren Vertrag zur Auftragsverarbeitung und setzen Sie `SIGNUP_TERMS_URL` und `SIGNUP_PROCESSING_URL` auf deren Adressen. Wer sich registriert, muss sie akzeptieren; das Auditprotokoll des Arbeitsbereichs hält fest, welche Adressen akzeptiert wurden. Bis dahin warnt die Systemprüfung.
5. Setzen Sie `SIGNUP_DOMAIN=start.example.com` und führen Sie `docker compose up -d` aus.

Ein so geöffneter Arbeitsbereich hat Platz für drei aktive Personen (`SIGNUP_PEOPLE` für neue) und die Module der Community-Edition, auch wenn Ihre Installation eine Lizenz hat. Für einen Arbeitsbereich ändern Sie das so:

```
docker compose exec app php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` statt einer Zahl hebt die Grenze auf und gibt dem Arbeitsbereich die Module Ihrer Lizenz. Solange ein solcher Arbeitsbereich eine Grenze für Personen hat, ist darin Platz für 1 GB Dateien; ohne Grenze sind es 10 GB.

Er schreibt an höchstens 50 Adressen am Tag, im Namen Ihrer Installation, damit kein Fremder über Ihren Mailserver Spam versendet. Am Tag öffnen höchstens 20 Arbeitsbereiche (`SIGNUP_PER_DAY`); die Systemprüfung meldet, wenn die Grenze erreicht ist.

## Zustandsprüfung

`GET /health` antwortet nur den Adressen in `HEALTH_ALLOWED_IPS` mit `OK` (Vorgabe: der Container selbst). Ergänzen Sie die Adresse Ihres Überwachungshosts, durch Komma getrennt, und führen Sie `docker compose up -d` erneut aus. Der Container `app` meldet seinen Zustand selbst an Docker.

## Sicherungen

Der Dienst `backup` schreibt alle 6 Stunden einen Ordner `backups/<UTC time>/` (UTC-Zeit; `BACKUP_INTERVAL_HOURS`) und entfernt Ordner, die älter als 14 Tage sind (`BACKUP_KEEP_DAYS`). Jeder Ordner enthält:

- `database.sql.gz.age`: die Datenbank,
- `files.tar.gz.age`: hochgeladene Dateien und Schlüssel aus dem Speicher-Volume (keine Caches oder Logs),
- `SHA256SUMS`: Prüfsummen von beiden,
- `SHA256SUMS.hmac`: eine Signatur der Prüfsummen mit `BACKUP_HMAC_KEY` aus `.env`.

Beide Dateien werden schon beim Schreiben für den öffentlichen Schlüssel in `.env` verschlüsselt; nichts Unverschlüsseltes gelangt auf die Festplatte. Nur der private Schlüssel im Tresor kann sie entschlüsseln. Der Ordner bleibt daher vertraulich, auch wenn Sie ihn an einen anderen Standort kopieren (zum Beispiel mit `rsync` oder `rclone` vom Host aus). Der öffentliche Schlüssel ist nicht geheim, also könnte jeder eine eigene Sicherung verschlüsseln. Erst die Signatur beweist, dass eine Sicherung von dieser Instanz stammt. Eine Wiederherstellung lehnt jede Sicherung ohne gültige Signatur ab.

Heute bleiben Sicherungen auf dem Host, bis Sie sie selbst an einen anderen Standort kopieren. Richten Sie das für eine verwaltete Instanz vom ersten Tag an ein (zweiter EU-Standort, Infrastrukturprofile, Abschnitt 7). Der Container `backup` wechselt in den Zustand unhealthy, wenn der letzte Erfolg älter ist als das Intervall plus eine Stunde; überwachen Sie diesen Zustand.

Sicherung jetzt: `docker compose exec backup projektrack-backup run`.

## Wiederherstellung üben

Üben Sie monatlich auf einem temporären Host, und stellen Sie nach einem Verlust genauso wieder her. CI führt diese Übung bei jeder Änderung aus (`tests/docker/stack.sh`).

1. Legen Sie auf dem neuen Host die Kopien von `.env` und `backup-identity.txt` aus dem Tresor in `deploy/docker/` ab (`chmod 600` für beide) und die Sicherungsordner in `backups/`. Derselbe `APP_KEY` ist nötig, sonst sind verschlüsselte Werte nicht lesbar.
2. Starten Sie nur Datenbank und Cache: `docker compose up -d db redis`
3. Stellen Sie eine Sicherung in die leere Instanz wieder her:

   ```
   docker compose --profile restore run --rm restore restore 20261123T020000Z
   ```

   Das Skript prüft Signatur und Prüfsummen und entschlüsselt beide Dateien einmal zur Probe, bevor es etwas schreibt. Es weigert sich, in eine Datenbank oder ein Speicher-Volume mit Daten zu schreiben. `BACKUP_HMAC_KEY` in `.env` muss der Schlüssel der Instanz sein, von der die Sicherung stammt.
4. Starten Sie alles: `docker compose up -d`. Der Dienst `migrate` bringt das Schema auf die Version des Images und setzt die Datenbankrechte.
5. Entfernen Sie `backup-identity.txt` wieder vom Host.

Ziele für verwaltete Instanzen: RPO 6 Stunden, RTO 4 Stunden (Geschäftszeiten).

## Niemand kommt hinein, weil das Büro eine neue Adresse hat

Eine Firma kann Personen nur aus ihren eigenen Netzen hineinlassen (**Verwaltung** > **Netze für die Anmeldung**). Ändert sich ihre Adresse, setzen Sie `SIGN_IN_ADDRESSES=off` in `.env` und führen Sie `docker compose up -d` aus. Dann kommen alle wieder hinein, in jeder Firma dieser Installation. Berichtigen Sie die Liste und nehmen Sie die Zeile wieder heraus, dann gelten die Listen wie zuvor; bis dahin warnt die Systemprüfung. Hinter einem Proxy funktionieren die Listen nur, wenn genau dieser Proxy in `TRUSTED_PROXIES` steht.

## Wenn jemand anderes `APP_KEY` kennt

Der Schlüssel kommt aus `.env` neben `compose.yaml`, dort ändern Sie ihn auch:

1. Machen Sie eine Sicherung. Kopieren Sie in `.env` den Wert von `APP_KEY` nach `APP_PREVIOUS_KEYS` (Zeile ergänzen; mehrere Schlüssel durch Komma trennen) und tragen Sie in `APP_KEY` einen neuen ein: `echo "base64:$(openssl rand -base64 32)"`.
2. `docker compose up -d`
3. `docker compose exec app php artisan projektrack:key:rotate --values-only --sign-out`. Ohne `--sign-out` bleiben alle angemeldet.
4. Führen Sie den Befehl zehn Minuten später noch einmal nur mit `--values-only` aus.

Was bleibt, was endet und welche Kopien Sie behalten: dieselbe Überschrift in [plain-hosting.md](plain-hosting.md).

## Logs

Container loggen nach Docker (`docker compose logs`), rotiert bei 10 x 10 MB pro Container. Kein Log enthält Anfragepfade, denn Pfade können Einmal-Token enthalten (Passwort zurücksetzen, Freigabelinks): Zugriffslogs lassen sie weg, Nginx loggt nur kritische Fehler, und die Einträge von Caddy zu Anfragefehlern sind abgeschaltet. Für 90 Tage Aufbewahrung auf verwalteten Instanzen leiten Sie die Docker-Logs in das Journal des Hosts.

Mit `MAIL_MAILER=log` geht keine Mail hinaus: Jede Mail, auch Einrichtungs- und Passwort-Links, wird in das Log des Dienstes `worker` geschrieben. Verwenden Sie diese Einstellung nur auf Testinstanzen mit synthetischen Daten.

## Aktualisierungen

Laden Sie `SHA256SUMS`, `SHA256SUMS.sig` und `projektrack-X.Y.Z.image.txt` des Releases in einen leeren Ordner auf dem Host, dann in `deploy/docker/`:

```
./projektrack update /path/to/folder
```

Der Befehl:

1. prüft die Signatur mit den Release-Schlüsseln der laufenden Version (`docs/admin/releases.md`), nimmt den Image-Digest aus der geprüften Datei und lehnt eine Version ab, die nicht neuer als die laufende ist;
2. prüft Zustand und Speicherplatz, erstellt eine verschlüsselte Sicherung, schaltet den Wartungsmodus ein, beendet laufende Anfragen und Jobs und stoppt die Hintergrunddienste;
3. erstellt einen lokalen Snapshot von Datenbank und Dateien und führt dann die Migrationen der neuen Version aus (Besucher sehen die Wartungsseite);
4. stoppt den Proxy, startet die neue Version, prüft ihren Zustand und öffnet sie wieder.

Scheitert ein Schritt, stellt der Befehl den Snapshot wieder her, startet die vorherige Version, prüft ihren Zustand und endet mit Exit-Code 1. Der Snapshot ist nötig, weil der private Schlüssel der Sicherungen nicht auf dem Host liegt; er liegt nur während einer Aktualisierung in einem eigenen Docker-Volume.

Ist die neue Version in Ordnung, aber ein Dienst startet danach nicht, gibt es kein Rollback mehr, weil Benutzer bereits Daten geschrieben haben können; der Befehl sagt das.

**Kopieren Sie nach jeder Aktualisierung auch die Dateien.** Kopieren Sie `deploy/docker/` und `deploy/edge/` aus dem geprüften Release-ZIP über Ihre, und führen Sie `docker compose up -d` in jedem der beiden Ordner aus, den Sie nutzen, danach `docker compose restart proxy` (in `deploy/edge/`: `docker compose restart edge`), damit der Proxy seine neuen Dateien liest. Ihre `.env`, `backup-identity.txt`, `backups/` und Site-Dateien bleiben. Die Versionen von Webserver, Datenbank und Cache stehen in diesen Dateien, und `./projektrack update` ersetzt nur das Image von Projektrack: Wer die Dateien lässt, wie sie sind, behält jede Lücke, die in den anderen Teilen gefunden wird. Eigene Änderungen an `compose.yaml` gehören in eine eigene Datei, die `COMPOSE_FILE` ebenfalls nennt.

### Bevor Sie auf 0.31 aktualisieren

- **Kopieren Sie die neuen Dateien aus `deploy/docker/`** (und `deploy/edge/`) aus dem geprüften Release-ZIP, am besten gleich nach der Aktualisierung; vorher geht es auch. Die Grenzen, die wenigen Rechte von Datenbank und Cache, die Digests und IPv6 stehen in diesen Dateien; `./projektrack update` ersetzt nur das Image. Ohne sie läuft alles wie bisher, aber nichts davon ist da, und die Systemprüfung bemerkt nicht, wenn Besucher mit der Adresse eines Gateways kommen. Führen Sie danach `docker compose up -d` aus; das legt die Teile mit Ihren Daten neu an.
- **Ihre `.env` bleibt, wie sie ist.** Jede neue Einstellung hat auch ohne sie einen Wert. Ein eigenes `CADDY_IMAGE`, `MARIADB_IMAGE`, `VALKEY_IMAGE`, `CLAMAV_IMAGE` oder `VALIDATOR_IMAGE` gilt weiter; ohne eines bekommen Sie das Image mit Digest. Haben Sie `EDGE_SUBNET` in `deploy/edge/.env` geändert? Dann nehmen Sie dieselbe Zeile in die `.env` der Instanz auf, damit die Systemprüfung dieses Netzwerk kennt.
- **Ein Server mit einem Prozessor:** Schreiben Sie `APP_CPUS=1` und `DB_CPUS=1` in die `.env`, bevor Sie `docker compose up -d` ausführen; Docker lehnt mehr Prozessoren ab, als es gibt.
- **Ein Volume, das Sie einmal von Hand kopiert haben:** Datenbank und Cache starten nicht mehr als root und berichtigen daher den Besitzer ihrer Dateien nicht mehr. Startet einer von beiden nicht und nennt fehlende Rechte, geben Sie ihm seine Dateien zurück: `docker compose run --rm --no-deps --user 0:0 --cap-add CHOWN --cap-add DAC_OVERRIDE --entrypoint chown db -R mysql:mysql /var/lib/mysql`, und für den Cache dasselbe mit `redis -R valkey:valkey /data`.
- **Besucher über IPv6:** siehe [Besucher über IPv6](#besucher-über-ipv6). Es bleibt aus, bis Sie es einschalten.

### Bevor Sie auf 0.24 aktualisieren

- **Gelöschte Vorgänge und Kommentare gehen endgültig.** Ab 0.24 werden sie 90 Tage nach dem Löschen entfernt. Der erste Lauf, in der Nacht nach der Aktualisierung, entfernt alles, was vor mehr als 90 Tagen gelöscht wurde, egal wie alt es ist. Das lässt sich nicht rückgängig machen. Braucht noch jemand einen gelöschten Vorgang oder Kommentar? Kopieren Sie eine Sicherung von vor der Aktualisierung vom Host, denn ältere Ordner werden nach 14 Tagen entfernt; nur dort gibt es ihn noch. Vorgänge mit gebuchter Zeit behalten Nummer und Titel, verlieren aber Beschreibung, Kommentare und Dateien.
- **Ein neues Recht bestimmt, wer Regeln nach außen senden lassen darf.** Es heißt `automation_pro.send` und gilt für die Schritte "E-Mail senden" und "An ein anderes System senden" der Erweiterten Automatisierung. Die Aktualisierung gibt es einmal jeder Rolle, die Regeln verwalten darf, damit alles weiterläuft. Standardmäßig sind das Administratoren und Projektleitungen: Prüfen Sie, dass nur Personen diese Rollen haben, die für die Firma nach außen schreiben dürfen. Eine Rolle, der es später entzogen wird, bekommt es nicht zurück.

### Wenn eine Aktualisierung unterbrochen wurde

Exit-Code 2 bedeutet, dass auch das Rollback gescheitert ist: Der Proxy bleibt gestoppt, und der Snapshot bleibt erhalten. Ein Stromausfall hinterlässt die Datei `.update-state` mit dem vorherigen Image. Der Befehl lehnt weitere Aktualisierungen ab, bis das behoben ist:

1. Stoppen Sie alles, was schreibt: `docker compose stop proxy app worker scheduler backup`, und entfernen Sie Reste mit `docker rm -f projektrack-update-snapshot projektrack-update-migrate`.
2. Enthält `.update-state` den Eintrag `committed=1`, war die neue Version in Ordnung und enthält möglicherweise schon neue Daten: Behalten Sie sie und springen Sie zu Schritt 5.
3. Setzen Sie `PROJEKTRACK_IMAGE` in `.env` auf `previous` aus `.update-state`.
4. Stellen Sie wieder her: `docker compose --profile update run --rm snapshot projektrack-snapshot restore`. Meldet der Befehl, dass es keinen vollständigen Snapshot gibt, wurde die Datenbank noch nicht angetastet (ohne `committed=1`). Meldet er, dass der Snapshot beschädigt ist, stellen Sie die verschlüsselte Sicherung auf einem neuen Host wieder her.
5. Starten Sie nur die Anwendung, der Proxy bleibt noch gestoppt: `docker compose up -d --no-deps app`, `docker compose exec app php artisan up`, und prüfen Sie, dass `docker compose exec app wget -q -O - http://127.0.0.1:8080/health` mit `OK` antwortet (nach dem Start dauert es einige Sekunden).
6. Erst wenn alles in Ordnung ist: `docker compose --profile update run --rm snapshot projektrack-snapshot drop`, löschen Sie `.update-state` und öffnen Sie die Instanz mit `docker compose up -d`.

Der Snapshot enthält unverschlüsselte Daten, wie das Datenbank-Volume. Schließen Sie das Volume `projektrack_snapshot` von Host-Sicherungen aus.

Die Namen `projektrack-update-snapshot`, `projektrack-update-migrate` und `projektrack_snapshot` enthalten den Projektnamen. Für eine Instanz mit `COMPOSE_PROJECT_NAME=<name>` in ihrer `.env` lauten sie `<name>-update-snapshot`, `<name>-update-migrate` und `<name>_snapshot`.

Vorabversionen wie `0.9.0-rc1` gelten als älter als `0.9.0` und lassen sich wie jedes signierte Release installieren.
Der Befehl aktualisiert die Dateien in `deploy/docker/` nicht selbst; nehmen Sie diese nach jeder Aktualisierung aus dem geprüften Release-ZIP (siehe oben und `docs/admin/releases.md`). Er ersetzt nur das Image (`PROJEKTRACK_IMAGE` in `.env`). Eine neue `compose.yaml` oder `clamd.conf` gelangt daher nur auf Ihre Instanz, wenn Sie sie selbst kopieren: Für das Release 0.16.0 ist das nötig, bevor `UPLOAD_CLAMD` und das Profil `scan` funktionieren (siehe unten). Denken Sie beim Kopieren an eigene Änderungen in `compose.yaml`.

## Virenprüfung von Uploads (optional)

Das Profil `scan` ergänzt ClamAV. Es braucht 4 GB RAM mehr und lädt seine Signaturen vom ClamAV-Projekt herunter. Das ist der einzige Aufruf nach außen, den dieser Dienst macht, daher ist es aus, bis Sie es einschalten.

Kopieren Sie auf einer Instanz, die vor 0.16.0 installiert wurde, zuerst die neuen Dateien `compose.yaml` und `clamd.conf` aus dem geprüften Release-ZIP nach `deploy/docker/`. `./projektrack update` ersetzt nur das Image: Die alte `compose.yaml` reicht `UPLOAD_CLAMD` nicht an die Anwendung weiter und kennt das Profil `scan` nicht. Dann:

1. Tragen Sie `UPLOAD_CLAMD=tcp://clamav:3310` in `.env` ein. Setzen Sie es nur zusammen mit dem Scanner: Solange es gesetzt ist und kein Scanner antwortet, wird jeder Upload abgelehnt.
2. Starten Sie ihn: `docker compose --profile scan up -d`. Beim ersten Start werden die Signaturen geladen, das kann einige Minuten dauern; die Anwendung lehnt Uploads ab, bis der Scanner antwortet.
3. Der Doktor (`docker compose exec app php artisan projektrack:doctor` und die Seite Systemprüfung des Administrators) schickt dem Scanner PING und den EICAR-Teststring und warnt, wenn er nicht antwortet.

Der Scanner liegt in einem eigenen Netzwerk, dem die Webanwendung, der Worker und der Scheduler beitreten (die beiden letzten prüfen empfangene Rechnungen und führen die tägliche Prüfung aus), und veröffentlicht keinen Port. `clamd.conf` setzt `AlertExceedsMax yes` und `StreamMaxLength 26M`: Ohne das meldet clamd eine Datei über seinen Grenzen als sauber, was die Anwendung nicht sehen kann. Eine infizierte Datei und eine Datei, die nicht geprüft werden konnte, werden abgelehnt und nie gespeichert. Dateien, die vor dem Einschalten der Prüfung gespeichert wurden, werden nachträglich mit `docker compose exec app php artisan projektrack:files:rescan` geprüft (200 Dateien je Firma und Lauf; führen Sie ihn erneut aus, solange er Dateien meldet). Eine infizierte Datei wird gesperrt, nicht gelöscht: Sie lässt sich nicht mehr herunterladen oder mailen, und das Auditprotokoll hat einen Eintrag; ein Administrator entscheidet, was damit geschieht.

## Befehle

| Befehl | Wirkung |
|---|---|
| `./projektrack install --domain ... --email ... --release <Ordner>` | Prüft die Signatur des Images und schreibt die geheimen Werte (`setup.sh`) |
| `./projektrack backup` | Eine verschlüsselte Sicherung jetzt |
| `./projektrack restore <backup>` | Stellt eine Sicherung in eine leere Instanz wieder her und startet sie |
| `./projektrack update <folder>` | Aktualisierung mit automatischem Rollback |

Befehle der Anwendung laufen im Container `app`: `docker compose exec app php artisan <Befehl>`. Ihre Optionen und ihre Wirkung stehen in [plain-hosting.md](plain-hosting.md) (die Befehle sind dieselben):

| Befehl | Wirkung |
|---|---|
| `projektrack:files:rescan` | Prüft Dateien, die vor dem Einschalten der Virenprüfung gespeichert wurden; eine infizierte Datei wird gesperrt, nie gelöscht. Von Hand ausführen. |
| `projektrack:files:locked` | Listet die gesperrten Dateien; `--release=<id>` entsperrt eine nur, wenn eine neue Prüfung sie sauber findet. Von Hand ausführen. |
| `projektrack:files:orphans` | Listet hochgeladene Dateien auf, die kein Datensatz kennt; mit `--delete` entfernt er sie. Von Hand ausführen. |
| `projektrack:status-reports:prune` | Leert Notizen und ersetzt Adressen versandter Statusberichte nach 90 und 365 Tagen. Der `scheduler` führt ihn täglich aus. |
| `projektrack:invoices:clear-mails` | Löscht Texte und Zusatzdateien versandter Rechnungen nach der Zeit, die jede Firma gewählt hat. Der `scheduler` führt ihn täglich aus. |
| `projektrack:service-reports:prune` | Ersetzt Adressen versandter Leistungsnachweise nach 365 Tagen. Der `scheduler` führt ihn täglich aus. |
| `projektrack:quotes:reminders` | Benachrichtigt, bevor ein gesendetes Angebot abläuft. Der `scheduler` führt ihn täglich aus. |
| `projektrack:work:prune` | Entfernt Vorgänge und Kommentare endgültig, die vor mehr als 90 Tagen gelöscht wurden. Der `scheduler` führt ihn täglich aus. |
| `projektrack:addresses:look` | Benachrichtigt Administratoren, wenn eine eigene Adresse zweimal hintereinander woandershin führt. Der `scheduler` führt ihn montags aus. |
| `projektrack:servicedesk:clocks` | Benachrichtigt, wer eine Anfrage hat, wenn ihre Zielzeit abläuft oder abgelaufen ist. Der `scheduler` führt ihn jede Minute aus. |
