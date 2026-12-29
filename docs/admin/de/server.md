# Einen Server für den Produktivbetrieb vorbereiten

Für Betreiber, die einen neuen Cloud-Server für Projektrack einrichten: den Host selbst, DNS, den gemeinsamen Edge-Proxy, eine Live-Instanz, eine Staging-Instanz auf demselben Host, E-Mail, Sicherungen, Prüfungen und Aktualisierungen. Die Schritte der Anwendung stehen in [Projektrack mit Docker Compose betreiben](docker.md); diese Anleitung verweist darauf, statt sie zu wiederholen.

Platzhalter im Folgenden: Serveradresse `203.0.113.10`, Hostnamen `app.example.com` (live) und `staging.example.com` (Staging), Betreiberadresse `ops@example.com`, Mailserver `smtp.example.com`. Ersetzen Sie sie durch Ihre eigenen Werte.

## Voraussetzungen

- Ein Cloud-Server mit 2 vCPU, 4 GB RAM und 40 GB Festplatte, einer öffentlichen IPv4-Adresse und Zugang zur Konsole und zum Rescue-System des Anbieters. Diese Größe trägt eine Live- und eine Staging-Instanz.
- Ubuntu 24.04 LTS.
- Eine DNS-Zone, in der Sie A-Einträge anlegen können.
- Ein vorhandenes Postfach, das Mail-Einlieferung auf Port 587 mit STARTTLS annimmt.
- Ein Passwort-Tresor für `.env`, den Sicherungsschlüssel und das Mailpasswort.
- Ein Arbeitsplatzrechner mit SSH-Agent.
- Ein geprüftes Release von Projektrack ([Releases](../releases.md)). Sein ZIP enthält die Ordner `deploy/docker/` und `deploy/edge/`.

Aufteilung auf dem Host:

| Pfad | Inhalt |
|---|---|
| `/opt/projektrack/deploy/docker` | Live-Instanz |
| `/opt/projektrack/deploy/edge` | Gemeinsamer Edge-Proxy (Ports 80 und 443) |
| `/opt/projektrack-staging/deploy/docker` | Staging-Instanz |
| `/opt/projektrack-src` | Quellbaum, nur für Entwicklungs-Builds vor dem ersten signierten Release |

## 1. Admin-Benutzer und SSH-Schlüssel

Erzeugen Sie auf dem Arbeitsplatzrechner einen Schlüssel mit Passphrase und laden Sie ihn in den Agenten:

```
ssh-keygen -t ed25519 -a 100 -C ops@workstation
ssh-add ~/.ssh/id_ed25519
```

Melden Sie sich einmal als `root` mit dem Schlüssel am neuen Server an, den Sie beim Anbieter hinterlegt haben, und legen Sie den Benutzer `ops` an:

```
adduser --disabled-password --gecos '' ops
usermod -aG sudo ops
install -d -m 700 -o ops -g ops /home/ops/.ssh
install -m 600 -o ops -g ops /dev/null /home/ops/.ssh/authorized_keys
echo 'ssh-ed25519 AAAA...Ihr öffentlicher Schlüssel... ops@workstation' >> /home/ops/.ssh/authorized_keys
echo 'ops ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-ops
chmod 440 /etc/sudoers.d/90-ops
visudo -cf /etc/sudoers.d/90-ops
```

Lassen Sie die Root-Sitzung offen. Prüfen Sie in einem zweiten Terminal, dass das neue Konto funktioniert: `ssh ops@203.0.113.10 sudo true`. Arbeiten Sie ab hier als `ops` weiter.

## 2. Zeitzone, NTP und Swap

```
sudo timedatectl set-timezone Europe/Sarajevo
sudo timedatectl set-ntp true
timedatectl
```

Erwartet: `System clock synchronized: yes` und `NTP service: active` (systemd-timesyncd). Projektrack speichert jede Zeit in UTC. Auf MySQL und MariaDB setzt eine neue Installation `DB_TIMEZONE=+00:00` in `.env`, damit die Sitzungszone nicht vom Host abhängt. Eine Installation, die geschrieben wurde, als der Datenbankserver in einer anderen Zone lief, behält ihre älteren Werte nur ohne diese Zeile lesbar: Fügen Sie `DB_TIMEZONE` in eine solche `.env` nicht ein, bevor die gespeicherten Zeiten umgerechnet wurden. Die Systemprüfung warnt, wenn die Sitzungszone nicht UTC ist. Die Zeitzone des Hosts betrifft sonst nur dessen eigene Logs.

Eine Swap-Datei von 2 GB fängt Speicherspitzen bei Builds und Aktualisierungen ab:

```
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 3. SSH: nur Schlüssel

Legen Sie `/etc/ssh/sshd_config.d/00-projektra.conf` an:

```
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AllowUsers ops
MaxAuthTries 3
X11Forwarding no
```

Der Name ist wichtig. sshd übernimmt für jede Einstellung den ersten Wert, den es liest, und liest die Zusatzdateien in Namensreihenfolge, vor dem Rest von `sshd_config`. Cloud-Images bringen eigene Zusatzdateien mit (zum Beispiel `50-cloud-init.conf` mit `PasswordAuthentication yes`). Eine Datei, die mit `00-` beginnt, wird zuerst gelesen, also gelten ihre Werte.

Prüfen Sie die Syntax und die Werte, die sshd tatsächlich verwendet, und laden Sie dann neu:

```
sudo sshd -t
sudo sshd -T | grep -Ei '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication|pubkeyauthentication|allowusers|maxauthtries|x11forwarding) '
sudo systemctl reload ssh
```

Bevor Sie die Root-Sitzung schließen, melden Sie sich in einem neuen Terminal erneut als `ops` an. `ssh root@203.0.113.10` muss jetzt abgelehnt werden.

## 4. Firewall, fail2ban, Updates, Audit

```
sudo apt update && sudo apt -y full-upgrade
sudo apt -y install ufw fail2ban unattended-upgrades auditd
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw allow 443/udp
sudo ufw enable
sudo ufw status verbose
```

`443/udp` ist optional und dient nur HTTP/3.

Docker schreibt für veröffentlichte Containerports eigene Paketfilterregeln, die ufw nicht sieht. In diesem Aufbau veröffentlicht nur der Edge-Proxy Ports (80 und 443), die ohnehin offen sind. Veröffentlichen Sie auf diesem Host nie einen weiteren Containerport: Datenbank und Cache bleiben in internen Docker-Netzwerken.

fail2ban: Legen Sie `/etc/fail2ban/jail.d/sshd.local` an:

```
[sshd]
enabled = true
maxretry = 5
bantime = 1h
```

```
sudo systemctl enable --now fail2ban
sudo systemctl restart fail2ban
sudo fail2ban-client status sshd
```

Sicherheitsupdates täglich:

```
sudo dpkg-reconfigure -plow unattended-upgrades
cat /etc/apt/apt.conf.d/20auto-upgrades
```

Die Datei muss enthalten:

```
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
```

Der Host startet nicht von selbst neu. Wenn `/var/run/reboot-required` existiert, starten Sie ihn in einer ruhigen Stunde neu; die Container starten von selbst wieder.

Audit und AppArmor:

```
sudo systemctl enable --now auditd
sudo aa-status
```

`aa-status` muss melden, dass AppArmor geladen ist.

## 5. Docker

Installieren Sie Docker Engine und das Compose-Plugin aus Dockers eigenem apt-Repository (die Ubuntu-Pakete sind für den Edge-Modus zu alt, der Compose 2.24 oder neuer braucht):

```
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt update
sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

Legen Sie `/etc/docker/daemon.json` an:

```json
{
  "log-driver": "local",
  "log-opts": { "max-size": "20m", "max-file": "5" },
  "live-restore": true,
  "no-new-privileges": true
}
```

```
sudo systemctl restart docker
sudo usermod -aG docker ops
```

Melden Sie sich ab und wieder an, dann prüfen Sie: `docker version` und `docker compose version`.

- `live-restore` hält Container am Laufen, während der Docker-Dienst selbst neu startet, zum Beispiel bei einem Sicherheitsupdate.
- `no-new-privileges` gilt für jeden Container, auch für die anderer Anwendungen.
- Projektrack und der Edge-Proxy setzen ihre eigene Logrotation (10 x 10 MB je Container). Die Werte in `daemon.json` gelten für alle übrigen Container.
- Mitgliedschaft in der Gruppe `docker` entspricht Root-Rechten auf dem Host. Geben Sie sie nur `ops`.

## 6. DNS

Legen Sie beim DNS-Anbieter für jeden Hostnamen einen A-Eintrag an, der auf den Server zeigt:

| Name | Typ | Wert |
|---|---|---|
| `app.example.com` | A | `203.0.113.10` |
| `staging.example.com` | A | `203.0.113.10` |

Ein AAAA-Eintrag nur mit IPv6 in Docker (siehe [Besucher über IPv6](docker.md#besucher-über-ipv6)). Prüfen Sie vom Arbeitsplatzrechner: `dig +short app.example.com A`. Zertifikate werden automatisch ausgestellt, sobald die Namen aufgelöst werden. Hostnamen erscheinen in öffentlichen Zertifikatslogs; wählen Sie daher Namen, die sich nicht leicht erraten lassen.

## 7. Dateien auf dem Host

```
sudo install -d -o ops -g ops /opt/projektrack /opt/projektrack-staging
```

Entpacken Sie das geprüfte Release-ZIP in einen temporären Ordner und kopieren Sie dessen `deploy/docker/` und `deploy/edge/` nach `/opt/projektrack/deploy/` und dessen `deploy/docker/` noch einmal nach `/opt/projektrack-staging/deploy/`. Kopieren Sie aus dem Release, nie aus einem Live-Ordner: Der enthält `.env`, Sicherungsschlüssel und Sicherungen der Live-Instanz. Kopieren Sie auch `deploy/release/` und `resources/release/` an dieselben Stellen beider Ordner: Damit prüft `setup.sh` die Signatur des Images.

## 8. Edge-Proxy

Der Edge-Proxy belegt die Ports 80 und 443 und holt die Zertifikate für alle Hostnamen. Einzelheiten: [Mehrere Anwendungen auf einem Server](docker.md#mehrere-anwendungen-auf-einem-server-edge-proxy).

```
cd /opt/projektrack/deploy/edge
echo 'ACME_EMAIL=ops@example.com' > .env
docker compose up -d
```

Das legt das Docker-Netzwerk `edge` an (`172.31.250.0/24`) mit dem Edge-Proxy auf `172.31.250.10`. Der Container läuft mit nur lesbarem Dateisystem und ohne jede Capability außer dem Binden der Ports 80 und 443.

Site-Datei der Live-Instanz:

```
cp sites/projektrack.caddy.example sites/projektrack.caddy
sed -i 's/app\.example\.com/<Live-Hostname>/g' sites/projektrack.caddy
chmod 644 sites/projektrack.caddy
docker compose restart edge
```

Die `sed`-Zeile setzt Ihren Hostnamen an beiden Stellen der Datei ein. Die Datei muss für alle lesbar sein (Modus 644): Der Edge-Container hat keine Capability, eine Datei zu lesen, die nur `ops` lesen darf. Führen Sie nach jeder Änderung einer Site-Datei `docker compose restart edge` aus.

## 9. Live-Instanz

Holen Sie die Dateien des Releases wie in [Erste Installation](docker.md#erste-installation), Schritt 1, und schreiben Sie dann die geheimen Werte:

```
cd /opt/projektrack/deploy/docker
./setup.sh --domain app.example.com --email ops@example.com --release <Ordner> --edge --edge-ip 172.31.250.10
```

Die Instanz nutzt das Netzwerk `172.31.240.0/24` und tritt `edge` unter dem Alias `projektrack-proxy` bei, an den die Site-Datei weiterreicht. Starten Sie sie noch nicht: Zuerst kommt die E-Mail.

## 10. E-Mail über Port 587

Viele Anbieter sperren bei neuen Cloud-Servern die ausgehenden Ports 25 und 465. Prüfen Sie vom Host:

```
nc -vz -w 5 smtp.example.com 465
nc -vz -w 5 smtp.example.com 587
```

Läuft 465 in eine Zeitüberschreitung und verbindet 587, nutzen Sie STARTTLS auf 587 mit einem vorhandenen Postfach. Setzen Sie diese Zeilen in `.env`:

```
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_REQUIRE_TLS=true
MAIL_USERNAME=ops@example.com
MAIL_FROM_ADDRESS=ops@example.com
MAIL_FROM_NAME="Example GmbH"
```

`MAIL_REQUIRE_TLS=true` verweigert den Versand, wenn der Server kein TLS anbietet, damit keine Mail im Klartext hinausgeht.

Tippen Sie das Mailpasswort nie in die Befehlszeile (es landet in der Shell-Historie und in der Prozessliste) und fügen Sie es nie in einen Chat oder ein Ticket ein. Verwenden Sie ein kleines Hilfsskript, das es verdeckt liest. Speichern Sie es als `/opt/projektrack/set-mail-password` mit Modus 700:

```bash
#!/usr/bin/env bash
# Writes MAIL_PASSWORD into the .env of one instance. The password is read
# without echo and never appears on a command line.
set -Eeuo pipefail
env_file="${1:?Usage: set-mail-password <path to .env>}"
[[ -f "${env_file}" ]] || { echo "No file ${env_file}" >&2; exit 1; }
read -rsp 'Mail password: ' password; echo
[[ -n "${password}" ]] || { echo 'Empty password, nothing changed.' >&2; exit 1; }
# Single quotes keep the value literal for Docker Compose; it cannot hold one itself.
[[ "${password}" != *"'"* ]] || { echo 'The password contains a single quote; change it at the mail provider.' >&2; exit 1; }
tmp="$(mktemp "${env_file}.XXXXXX")"
grep -v '^MAIL_PASSWORD=' "${env_file}" > "${tmp}" || true
printf "MAIL_PASSWORD='%s'\n" "${password}" >> "${tmp}"
unset password
mv "${tmp}" "${env_file}"
echo "MAIL_PASSWORD set in ${env_file}. Apply it with: docker compose up -d"
```

```
chmod 700 /opt/projektrack/set-mail-password
/opt/projektrack/set-mail-password /opt/projektrack/deploy/docker/.env
```

`mktemp` legt die neue Datei nur für Sie lesbar an, daher behält `.env` den Modus 600.

## 11. Live-Instanz starten und ersten Mandanten anlegen

```
cd /opt/projektrack/deploy/docker
docker compose up -d
docker compose ps
```

Alle Dienste müssen `running` sein (und `healthy`, wo sie ihren Zustand melden); `migrate` hat sich mit Code 0 beendet. Legen Sie dann den Mandanten an wie in [Erste Installation](docker.md#erste-installation), Schritt 6, mit Ihrer Firma, `--domain=app.example.com` und der Adresse des ersten Administrators. Vorgaben sind Bosnisch, BA, BAM und Europe/Sarajevo.

Der Administrator erhält per E-Mail einen Einrichtungslink, setzt ein Passwort und muss danach, vor allem anderen, die Zwei-Faktor-Anmeldung einrichten: Die Administratorrolle verlangt sie. Diese Mail ist zugleich der erste echte Test der Maileinstellungen. Kommt sie nicht an, siehe [Fehlerbehebung](#fehlerbehebung).

## 12. Sicherungsschlüssel vom Host entfernen

`setup.sh` hat neben `.env` den privaten Sicherungsschlüssel `backup-identity.txt` geschrieben. Der Host darf ihn nicht behalten. Vom Arbeitsplatzrechner:

```
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/.env ./live.env
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/backup-identity.txt ./live-backup-identity.txt
```

Legen Sie beide Dateien im Passwort-Tresor ab, löschen Sie die lokalen Kopien, dann auf dem Server:

```
shred -u /opt/projektrack/deploy/docker/backup-identity.txt
```

Eine Wiederherstellung braucht beide Dateien. Der Sicherungsdienst schreibt alle 6 Stunden eine verschlüsselte Sicherung und bewahrt sie 14 Tage auf; legen Sie sofort eine erste mit `./projektrack backup` an und prüfen Sie, dass in `backups/` ein Ordner erscheint. Sicherungen an einen zweiten Ort kopieren und monatlich die Wiederherstellung üben: [Sicherungen](docker.md#sicherungen) und [Wiederherstellung üben](docker.md#wiederherstellung-üben).

## 13. Staging-Instanz

Staging läuft auf demselben Host, nur mit synthetischen Daten. Jede Aktualisierung geht zuerst auf Staging.

```
cd /opt/projektrack-staging/deploy/docker
./setup.sh --domain staging.example.com --email ops@example.com --release <Ordner> --network 172.31.241 --edge
sed -i -e 's/^EDGE_ALIAS=.*/EDGE_ALIAS=projektrack-staging-proxy/' -e 's/^MAIL_MAILER=.*/MAIL_MAILER=log/' .env
echo 'COMPOSE_PROJECT_NAME=projektrack-staging' >> .env
```

Setzen Sie `COMPOSE_PROJECT_NAME` vor dem ersten Start. Ohne ihn verwendet Staging den Projektnamen `projektrack` und übernimmt Container und Volumes der Live-Instanz. `MAIL_MAILER=log` stellt sicher, dass Staging nie jemandem eine Mail schickt.

Site-Datei, im Ordner des Edge-Proxys:

```
cd /opt/projektrack/deploy/edge
sed -e 's/app\.example\.com/staging.example.com/g' -e 's/projektrack-proxy:80/projektrack-staging-proxy:80/' sites/projektrack.caddy.example > sites/staging.caddy
chmod 644 sites/staging.caddy
docker compose restart edge
```

Starten Sie Staging und legen Sie einen Testmandanten mit Beispieldaten an:

```
cd /opt/projektrack-staging/deploy/docker
docker compose up -d
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:tenant:create \
  --slug=demo --name="Demo d.o.o." --domain=staging.example.com \
  --admin-email=test-admin@example.test --admin-name="Test Admin"
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:demo demo
```

Die Dienste laufen immer mit `APP_ENV=production`. `projektrack:demo` lehnt das ab, und `projektrack:tenant:create` lehnt es ab, solange Mail nur ins Log geht. Deshalb laufen beide Befehle einmalig in einem Einmal-Container mit `APP_ENV=staging`; die laufenden Dienste bleiben, wie sie sind.

Der Einrichtungslink des Testadministrators steht im Log des Queue-Workers: `docker compose logs worker`. Öffnen Sie ihn, setzen Sie Passwort und Zwei-Faktor-Anmeldung, und bewahren Sie die Zugangsdaten nur in einer Datei auf dem Server auf, die nur Sie lesen können:

```
install -m 600 /dev/null /opt/projektrack-staging/test-account.txt
nano /opt/projektrack-staging/test-account.txt
```

Da Staging nur synthetische Daten enthält, darf sein `backup-identity.txt` auf dem Host bleiben. Eine Kopie seiner `.env` gehört trotzdem in den Tresor.

## 14. Prüfungen

Auf jeder Instanz:

```
docker compose exec app php artisan projektrack:doctor
```

Jede Zeile muss OK sein. Vom Arbeitsplatzrechner, für jeden Hostnamen:

```
curl -sSIL https://app.example.com/ | grep -iE '^(HTTP/|strict-transport-security|x-robots-tag|server|via)'
curl -sS https://app.example.com/robots.txt
curl -sSI http://app.example.com/ | head -n 1
```

Erwartet:

- die letzte Statuszeile `200`;
- `strict-transport-security` und `x-robots-tag: noindex, ...` vorhanden;
- kein Header `server` und kein `via`, damit nichts die Software oder ihre Version nennt;
- `robots.txt` mit `Disallow: /` für jeden User-Agent;
- einfaches HTTP wird mit `308` auf HTTPS umgeleitet.

Optional, von außen: `nmap -Pn 203.0.113.10` zeigt nur die Ports 22, 80 und 443.

## 15. Aktualisierungen

Aktualisierungen mit Datenbankänderungen laufen nur über den Weg der signierten Releases, zuerst auf Staging, dann live:

```
cd /opt/projektrack-staging/deploy/docker
./projektrack update /path/to/release
# Staging gesund und geprüft: dann dasselbe für live
cd /opt/projektrack/deploy/docker
./projektrack update /path/to/release
```

Der Befehl prüft die Signatur, legt eine Sicherung und einen Snapshot an, schaltet den Wartungsmodus ein, migriert, prüft den Zustand und rollt bei einem Fehler automatisch zurück: [Aktualisierungen](docker.md#aktualisierungen). Kopieren Sie danach auch das neue `deploy/docker/` und, einmal für den Host, `deploy/edge/`, und führen Sie dort `docker compose up -d` aus, zuerst auf Staging: Reparierter Webserver, reparierte Datenbank und reparierter Cache kommen nur mit diesen Dateien. Ein einfaches `docker compose up -d` mit einem neueren Image verweigert ausstehende Migrationen auf einer Datenbank mit Daten. Das ist Absicht: Es würde ohne Sicherung und ohne Weg zurück migrieren.

Solange es kein signiertes Release gibt, kann ein aus dem Quellbaum gebautes Image (`docker build -f deploy/docker/Dockerfile -t projektrack:<commit> .` in `/opt/projektrack-src`) das laufende nur ersetzen, wenn es keine Datenbankänderungen mitbringt: `PROJEKTRACK_IMAGE` in `.env` setzen und `docker compose up -d` ausführen, auch hier zuerst auf Staging.

## Fehlerbehebung

**Ein Administrator hat Telefon und Wiederherstellungscodes verloren.** Gibt es einen zweiten Administrator, wählt dieser **Zwei-Faktor zurücksetzen** unter Administration > Benutzer. Sonst entfernen Sie die Einrichtung auf dem Server. Vergewissern Sie sich zuerst persönlich oder am Telefon, dass die Anfrage wirklich von dieser Person kommt. Sie wird überall abgemeldet, per E-Mail informiert und richtet die Zwei-Faktor-Anmeldung nach der nächsten Anmeldung mit dem Passwort neu ein. Der Schritt steht im Prüfprotokoll.

```
docker compose exec app php artisan projektrack:auth:reset-two-factor <tenant> <email>
```

**Mail geht nicht hinaus.** `docker compose logs worker` zeigt eine Zeitüberschreitung zu Port 465 oder 25: Der Anbieter sperrt diese Ports bei neuen Servern. Nutzen Sie Port 587 mit STARTTLS (Abschnitt 10). Ein Fehler zu TLS bedeutet, dass der Mailserver kein STARTTLS anbietet; fragen Sie den Mailanbieter, setzen Sie nicht `MAIL_REQUIRE_TLS=false`. Führen Sie nach einer Änderung der `.env` `docker compose up -d` aus.

**SSH-Schlüssel abgelehnt.** Prüfen Sie zuerst am Arbeitsplatzrechner: `ssh-add -l` listet den Schlüssel, `ssh -v ops@203.0.113.10` zeigt, welcher Schlüssel angeboten wird. Sind Sie ausgesperrt, starten Sie das Rescue-System des Anbieters, binden Sie die Serverfestplatte ein und tragen Sie den öffentlichen Schlüssel wieder ein:

```
mount /dev/sda1 /mnt
grep '^ops:' /mnt/etc/passwd      # drittes und viertes Feld: Benutzer- und Gruppen-ID, meist 1000
echo 'ssh-ed25519 AAAA... ops@workstation' >> /mnt/home/ops/.ssh/authorized_keys
chmod 700 /mnt/home/ops/.ssh
chmod 600 /mnt/home/ops/.ssh/authorized_keys
chown -R 1000:1000 /mnt/home/ops/.ssh
umount /mnt
reboot
```

Der Name der Festplatte kann abweichen (`lsblk` zeigt ihn). Im Rescue-System ist der Name `ops` unbekannt, verwenden Sie daher die numerischen IDs aus `/mnt/etc/passwd`. Endet das Rescue-System nicht mit dem Neustart, schalten Sie es in der Konsole des Anbieters ab.

**sshd ignoriert eine Einstellung.** Eine andere Zusatzdatei sortiert vor Ihrer und setzt dieselbe Option. `ls /etc/ssh/sshd_config.d/` zeigt die Reihenfolge, `sudo sshd -T` die wirksamen Werte. Behalten Sie für Ihre Datei den Namen `00-projektra.conf`.

**Kein Zertifikat.** Prüfen Sie, dass `dig +short app.example.com A` die Serveradresse liefert, dass kein AAAA-Eintrag woandershin zeigt und dass die Ports 80 und 443 in ufw und in einer etwaigen Firewall des Anbieters offen sind. `docker compose logs edge` in `/opt/projektrack/deploy/edge` zeigt den Grund. Sobald DNS auflöst, versucht `docker compose restart edge` es sofort erneut. Nach mehreren Fehlversuchen wartet die Zertifizierungsstelle eine Stunde, bevor sie den Namen erneut prüft.

**Der Edge-Proxy antwortet mit 502.** Die Instanz ist gestoppt (normal während einer Aktualisierung), oder der Alias in der Site-Datei weicht von `EDGE_ALIAS` in der `.env` der Instanz ab.

**Der Edge-Proxy liefert eine Site nicht aus.** Die Site-Datei ist für den Container nicht lesbar: `chmod 644 sites/*.caddy`, dann `docker compose restart edge`. Ein Syntaxfehler in einer Site-Datei zeigt sich in `docker compose logs edge`.

**Beispieldaten auf Staging abgelehnt.** `Not on a production installation (APP_ENV)` heißt, der Befehl lief innerhalb der laufenden Dienste: Führen Sie ihn in einem Einmal-Container mit `-e APP_ENV=staging` aus (Abschnitt 13). `This tenant has customers already` heißt, Beispieldaten kommen nur in einen leeren Mandanten.

**`docker compose up` bricht wegen ausstehender Migrationen ab.** Absicht: Verwenden Sie `./projektrack update` mit einem signierten Release (Abschnitt 15).
