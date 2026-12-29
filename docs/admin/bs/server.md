# Priprema servera za produkciju

Za operatere koji postavljaju novi cloud server za Projektrack: sam host, DNS, zajednički edge proxy, produkcijsku instancu, staging instancu na istom hostu, e-mail, backup, provjere i ažuriranja. Koraci same aplikacije su u [Pokretanje Projektracka s Docker Composeom](docker.md); ovo uputstvo upućuje na njih umjesto da ih ponavlja.

Zamjenske vrijednosti u nastavku: adresa servera `203.0.113.10`, imena hostova `app.example.com` (produkcija) i `staging.example.com` (staging), adresa operatera `ops@example.com`, mail server `smtp.example.com`. Zamijenite ih svojim vrijednostima.

## Zahtjevi

- Cloud server s 2 vCPU, 4 GB RAM-a i 40 GB diska, javnom IPv4 adresom i pristupom konzoli i rescue sistemu provajdera. Ova veličina nosi jednu produkcijsku i jednu staging instancu.
- Ubuntu 24.04 LTS.
- DNS zona u kojoj možete dodavati A zapise.
- Postojeći poštanski sandučić koji prima slanje maila na portu 587 sa STARTTLS-om.
- Trezor lozinki za `.env`, ključ backupa i lozinku maila.
- Radna stanica sa SSH agentom.
- Provjereno izdanje Projektracka ([izdanja](../releases.md)). Njegov ZIP sadrži foldere `deploy/docker/` i `deploy/edge/`.

Raspored na hostu:

| Putanja | Sadržaj |
|---|---|
| `/opt/projektrack/deploy/docker` | Produkcijska instanca |
| `/opt/projektrack/deploy/edge` | Zajednički edge proxy (portovi 80 i 443) |
| `/opt/projektrack-staging/deploy/docker` | Staging instanca |
| `/opt/projektrack-src` | Izvorni kod, samo za razvojne buildove prije prvog potpisanog izdanja |

## 1. Administratorski korisnik i SSH ključ

Na radnoj stanici napravite ključ s lozinkom i učitajte ga u agent:

```
ssh-keygen -t ed25519 -a 100 -C ops@workstation
ssh-add ~/.ssh/id_ed25519
```

Prijavite se na novi server jednom kao `root`, ključem koji ste dali provajderu, i kreirajte korisnika `ops`:

```
adduser --disabled-password --gecos '' ops
usermod -aG sudo ops
install -d -m 700 -o ops -g ops /home/ops/.ssh
install -m 600 -o ops -g ops /dev/null /home/ops/.ssh/authorized_keys
echo 'ssh-ed25519 AAAA...vaš javni ključ... ops@workstation' >> /home/ops/.ssh/authorized_keys
echo 'ops ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-ops
chmod 440 /etc/sudoers.d/90-ops
visudo -cf /etc/sudoers.d/90-ops
```

Ne zatvarajte root sesiju. U drugom terminalu provjerite da novi račun radi: `ssh ops@203.0.113.10 sudo true`. Odavde nastavite kao `ops`.

## 2. Vremenska zona, NTP i swap

```
sudo timedatectl set-timezone Europe/Sarajevo
sudo timedatectl set-ntp true
timedatectl
```

Očekujte `System clock synchronized: yes` i `NTP service: active` (systemd-timesyncd). Projektrack svako vrijeme čuva u UTC-u. Na MySQL-u i MariaDB-u nova instalacija postavlja `DB_TIMEZONE=+00:00` u `.env`, pa zona sesije ne zavisi od hosta. Instalacija koja je pisana dok je server baze radio u drugoj zoni zadržava starije vrijednosti čitljivima samo bez tog reda: ne dodajte `DB_TIMEZONE` u takav `.env` prije nego što se pohranjena vremena pretvore. Provjera sistema upozorava kada zona sesije nije UTC. Vremenska zona hosta inače utiče samo na dnevnike samog hosta.

Swap datoteka od 2 GB hvata vrhove potrošnje memorije tokom buildova i ažuriranja:

```
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 3. SSH: samo ključevi

Napravite `/etc/ssh/sshd_config.d/00-projektra.conf`:

```
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AllowUsers ops
MaxAuthTries 3
X11Forwarding no
```

Ime je važno. sshd za svaku postavku uzima prvu vrijednost koju pročita, a dodatne datoteke čita po redu imena, prije ostatka `sshd_config`. Cloud imageovi donose vlastite dodatne datoteke (na primjer `50-cloud-init.conf` sa `PasswordAuthentication yes`). Datoteka koja počinje sa `00-` čita se prva, pa njene vrijednosti važe.

Provjerite sintaksu i vrijednosti koje sshd stvarno koristi, zatim ga ponovo učitajte:

```
sudo sshd -t
sudo sshd -T | grep -Ei '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication|pubkeyauthentication|allowusers|maxauthtries|x11forwarding) '
sudo systemctl reload ssh
```

Prije nego što zatvorite root sesiju, prijavite se ponovo kao `ops` u novom terminalu. `ssh root@203.0.113.10` sada mora biti odbijen.

## 4. Firewall, fail2ban, ažuriranja, revizija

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

`443/udp` nije obavezan i služi samo za HTTP/3.

Docker za objavljene portove kontejnera piše vlastita pravila filtriranja paketa, a ufw ih ne vidi. U ovoj postavci portove objavljuje samo edge proxy (80 i 443), a oni su ionako otvoreni. Nikada ne objavljujte drugi port kontejnera na ovom hostu: baza i keš ostaju na internim Docker mrežama.

fail2ban: napravite `/etc/fail2ban/jail.d/sshd.local`:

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

Sigurnosna ažuriranja svaki dan:

```
sudo dpkg-reconfigure -plow unattended-upgrades
cat /etc/apt/apt.conf.d/20auto-upgrades
```

Datoteka mora sadržavati:

```
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
```

Host se sam ne restartuje. Kada postoji `/var/run/reboot-required`, restartujte ga u mirnom satu; kontejneri se sami ponovo pokreću.

Revizija i AppArmor:

```
sudo systemctl enable --now auditd
sudo aa-status
```

`aa-status` mora javiti da je AppArmor učitan.

## 5. Docker

Instalirajte Docker Engine i Compose dodatak iz Dockerovog vlastitog apt repozitorija (Ubuntu paketi su prestari za edge način, kojem treba Compose 2.24 ili noviji):

```
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt update
sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

Napravite `/etc/docker/daemon.json`:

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

Odjavite se i ponovo prijavite, zatim provjerite: `docker version` i `docker compose version`.

- `live-restore` drži kontejnere pokrenutim dok se sam Docker servis restartuje, na primjer tokom sigurnosnog ažuriranja.
- `no-new-privileges` važi za svaki kontejner, i za kontejnere drugih aplikacija.
- Projektrack i edge postavljaju vlastitu rotaciju dnevnika (10 x 10 MB po kontejneru). Vrijednosti iz `daemon.json` važe za sve ostale kontejnere.
- Članstvo u grupi `docker` jednako je root pristupu hostu. Dajte ga samo korisniku `ops`.

## 6. DNS

Kod svog DNS provajdera dodajte A zapis za svako ime hosta, koji pokazuje na server:

| Ime | Tip | Vrijednost |
|---|---|---|
| `app.example.com` | A | `203.0.113.10` |
| `staging.example.com` | A | `203.0.113.10` |

AAAA zapis samo uz IPv6 u Dockeru (vidi [Posjetioci preko IPv6](docker.md#posjetioci-preko-ipv6)). Provjerite s radne stanice: `dig +short app.example.com A`. Certifikati se izdaju automatski čim se imena razrješavaju. Imena hostova se pojavljuju u javnim dnevnicima certifikata, pa birajte imena koja se ne mogu lako pogoditi.

## 7. Datoteke na hostu

```
sudo install -d -o ops -g ops /opt/projektrack /opt/projektrack-staging
```

Raspakujte provjereni ZIP izdanja u privremeni folder i kopirajte njegove `deploy/docker/` i `deploy/edge/` u `/opt/projektrack/deploy/`, a njegov `deploy/docker/` još jednom u `/opt/projektrack-staging/deploy/`. Kopirajte iz izdanja, nikada iz produkcijskog foldera: on sadrži `.env`, ključ backupa i backupe produkcijske instance. Kopirajte i `deploy/release/` i `resources/release/` na ista mjesta oba foldera: `setup.sh` njima provjerava potpis imagea.

## 8. Edge proxy

Edge proxy zauzima portove 80 i 443 i pribavlja certifikate za sva imena hostova. Detalji: [Više aplikacija na jednom serveru](docker.md#više-aplikacija-na-jednom-serveru-edge-proxy).

```
cd /opt/projektrack/deploy/edge
echo 'ACME_EMAIL=ops@example.com' > .env
docker compose up -d
```

Time nastaje Docker mreža `edge` (`172.31.250.0/24`) s edge proxyjem na `172.31.250.10`. Kontejner radi s datotečnim sistemom samo za čitanje, bez ijedne posebne sposobnosti osim vezivanja portova 80 i 443.

Datoteka stranice za produkcijsku instancu:

```
cp sites/projektrack.caddy.example sites/projektrack.caddy
sed -i 's/app\.example\.com/<ime produkcijskog hosta>/g' sites/projektrack.caddy
chmod 644 sites/projektrack.caddy
docker compose restart edge
```

Red sa `sed` upisuje vaše ime hosta na oba mjesta u datoteci. Datoteka mora biti čitljiva svima (način 644): edge kontejner nema sposobnost da pročita datoteku koju smije čitati samo `ops`. Nakon svake izmjene datoteke stranice pokrenite `docker compose restart edge`.

## 9. Produkcijska instanca

Nabavite datoteke izdanja kao u [Prva instalacija](docker.md#prva-instalacija), korak 1, zatim upišite tajne vrijednosti:

```
cd /opt/projektrack/deploy/docker
./setup.sh --domain app.example.com --email ops@example.com --release <folder> --edge --edge-ip 172.31.250.10
```

Instanca koristi mrežu `172.31.240.0/24` i pridružuje se mreži `edge` pod aliasom `projektrack-proxy`, na koji prosljeđuje datoteka stranice. Još je ne pokrećite: prvo dolazi e-mail.

## 10. E-mail preko porta 587

Mnogi provajderi na novim cloud serverima blokiraju odlazne portove 25 i 465. Provjerite s hosta:

```
nc -vz -w 5 smtp.example.com 465
nc -vz -w 5 smtp.example.com 587
```

Ako 465 istekne, a 587 se poveže, koristite STARTTLS na 587 s postojećim sandučićem. Postavite ove redove u `.env`:

```
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_REQUIRE_TLS=true
MAIL_USERNAME=ops@example.com
MAIL_FROM_ADDRESS=ops@example.com
MAIL_FROM_NAME="Example d.o.o."
```

`MAIL_REQUIRE_TLS=true` odbija slanje kada server ne nudi TLS, pa nijedan mail ne odlazi kao čitljiv tekst.

Lozinku maila nikada ne kucajte u komandnu liniju (završava u historiji shella i u listi procesa) i nikada je ne lijepite u chat ili tiket. Koristite mali pomoćni program koji je čita skriveno. Sačuvajte ga kao `/opt/projektrack/set-mail-password` s načinom 700:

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

`mktemp` pravi novu datoteku čitljivu samo vama, pa `.env` zadržava način 600.

## 11. Pokretanje produkcijske instance i prvi zakupac

```
cd /opt/projektrack/deploy/docker
docker compose up -d
docker compose ps
```

Svi servisi moraju biti `running` (i `healthy` gdje prijavljuju stanje); `migrate` je završio s kodom 0. Zatim kreirajte zakupca kao u [Prva instalacija](docker.md#prva-instalacija), korak 6, sa svojom firmom, `--domain=app.example.com` i adresom prvog administratora. Zadano je bosanski, BA, BAM i Europe/Sarajevo.

Administrator e-mailom dobija link za postavljanje, postavlja lozinku i zatim, prije bilo čega drugog, mora postaviti dvofaktorsku autentifikaciju: uloga administratora je traži. Ovaj mail je ujedno prvi stvarni test postavki maila. Ako ne stigne, vidi [Rješavanje problema](#rješavanje-problema).

## 12. Ključ backupa van hosta

`setup.sh` je pored `.env` upisao privatni ključ backupa `backup-identity.txt`. Host ga ne smije čuvati. S radne stanice:

```
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/.env ./live.env
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/backup-identity.txt ./live-backup-identity.txt
```

Pohranite obje datoteke u trezor lozinki, obrišite lokalne kopije, zatim na serveru:

```
shred -u /opt/projektrack/deploy/docker/backup-identity.txt
```

Za vraćanje su potrebne obje datoteke. Servis za backup svakih 6 sati piše šifrovani backup i čuva ga 14 dana; prvi napravite odmah sa `./projektrack backup` i provjerite da se u `backups/` pojavio folder. Kopiranje backupa na drugu lokaciju i mjesečna vježba vraćanja: [Backup](docker.md#backup) i [Vježba vraćanja](docker.md#vježba-vraćanja).

## 13. Staging instanca

Staging radi na istom hostu, samo sa sintetičkim podacima. Svako ažuriranje ide prvo na staging.

```
cd /opt/projektrack-staging/deploy/docker
./setup.sh --domain staging.example.com --email ops@example.com --release <folder> --network 172.31.241 --edge
sed -i -e 's/^EDGE_ALIAS=.*/EDGE_ALIAS=projektrack-staging-proxy/' -e 's/^MAIL_MAILER=.*/MAIL_MAILER=log/' .env
echo 'COMPOSE_PROJECT_NAME=projektrack-staging' >> .env
```

Postavite `COMPOSE_PROJECT_NAME` prije prvog pokretanja. Bez njega staging koristi ime projekta `projektrack` i preuzima kontejnere i volumene produkcijske instance. `MAIL_MAILER=log` osigurava da staging nikada nikome ne šalje mail.

Datoteka stranice, u folderu edge proxyja:

```
cd /opt/projektrack/deploy/edge
sed -e 's/app\.example\.com/staging.example.com/g' -e 's/projektrack-proxy:80/projektrack-staging-proxy:80/' sites/projektrack.caddy.example > sites/staging.caddy
chmod 644 sites/staging.caddy
docker compose restart edge
```

Pokrenite staging i dodajte testnog zakupca s primjerom podataka:

```
cd /opt/projektrack-staging/deploy/docker
docker compose up -d
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:tenant:create \
  --slug=demo --name="Demo d.o.o." --domain=staging.example.com \
  --admin-email=test-admin@example.test --admin-name="Test Admin"
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:demo demo
```

Servisi uvijek rade sa `APP_ENV=production`. `projektrack:demo` to odbija, a `projektrack:tenant:create` to odbija dok mail ide samo u dnevnik. Zato se obje naredbe jednom izvršavaju u jednokratnom kontejneru sa `APP_ENV=staging`; pokrenuti servisi ostaju kakvi jesu.

Link za postavljanje testnog administratora upisuje se u dnevnik obrade reda poslova: `docker compose logs worker`. Otvorite ga, postavite lozinku i dvofaktorsku autentifikaciju, a pristupne podatke čuvajte samo u datoteci na serveru koju samo vi možete čitati:

```
install -m 600 /dev/null /opt/projektrack-staging/test-account.txt
nano /opt/projektrack-staging/test-account.txt
```

Pošto staging sadrži samo sintetičke podatke, njegov `backup-identity.txt` smije ostati na hostu. Kopiju njegovog `.env` ipak čuvajte u trezoru.

## 14. Provjere

Na svakoj instanci:

```
docker compose exec app php artisan projektrack:doctor
```

Svaki red mora biti OK. S radne stanice, za svako ime hosta:

```
curl -sSIL https://app.example.com/ | grep -iE '^(HTTP/|strict-transport-security|x-robots-tag|server|via)'
curl -sS https://app.example.com/robots.txt
curl -sSI http://app.example.com/ | head -n 1
```

Očekujte:

- posljednji statusni red `200`;
- prisutni `strict-transport-security` i `x-robots-tag: noindex, ...`;
- bez zaglavlja `server` i `via`, pa ništa ne imenuje softver ili njegovu verziju;
- `robots.txt` sa `Disallow: /` za svakog korisničkog agenta;
- običan HTTP odgovara sa `308` na HTTPS.

Neobavezno, izvana: `nmap -Pn 203.0.113.10` navodi samo portove 22, 80 i 443.

## 15. Ažuriranja

Ažuriranja s izmjenama baze idu samo putem potpisanih izdanja, prvo na staging, zatim na produkciju:

```
cd /opt/projektrack-staging/deploy/docker
./projektrack update /path/to/release
# staging ispravan i provjeren: zatim isto za produkciju
cd /opt/projektrack/deploy/docker
./projektrack update /path/to/release
```

Naredba provjerava potpis, pravi backup i snimak, uključuje režim održavanja, migrira, provjerava stanje i pri grešci se automatski vraća: [Ažuriranja](docker.md#ažuriranja). Poslije nje kopirajte i novi `deploy/docker/` i, jednom za cijeli server, `deploy/edge/`, pa tamo pokrenite `docker compose up -d`, prvo na stagingu: popravljeni web server, baza i keš dolaze samo s tim datotekama. Običan `docker compose up -d` s novijim imageom odbija migracije na čekanju na bazi koja sadrži podatke. To je namjerno: migrirao bi bez backupa i bez puta nazad.

Dok prvo potpisano izdanje ne postoji, image izgrađen iz izvornog koda (`docker build -f deploy/docker/Dockerfile -t projektrack:<commit> .` u `/opt/projektrack-src`) može zamijeniti pokrenuti samo ako ne donosi izmjene baze: postavite `PROJEKTRACK_IMAGE` u `.env` i pokrenite `docker compose up -d`, opet prvo na stagingu.

## Rješavanje problema

**Administrator je izgubio telefon i kodove za oporavak.** Ako postoji drugi administrator, on bira **Resetuj dvofaktorsku** u Administracija > Korisnici. Ako ne postoji, uklonite postavku na serveru. Prvo lično ili telefonom provjerite da zahtjev zaista dolazi od te osobe. Osoba se odjavljuje svuda, dobija obavijest mailom i nakon sljedeće prijave lozinkom ponovo postavlja dvofaktorsku prijavu. Korak je zapisan u revizijskom zapisniku.

```
docker compose exec app php artisan projektrack:auth:reset-two-factor <tenant> <email>
```

**Mail ne odlazi.** `docker compose logs worker` pokazuje istek veze prema portu 465 ili 25: provajder blokira te portove na novim serverima. Koristite port 587 sa STARTTLS-om (odjeljak 10). Greška o TLS-u znači da mail server ne nudi STARTTLS; pitajte provajdera maila, ne postavljajte `MAIL_REQUIRE_TLS=false`. Nakon izmjene `.env` pokrenite `docker compose up -d`.

**SSH ključ odbijen.** Prvo provjerite na radnoj stanici: `ssh-add -l` navodi ključ, `ssh -v ops@203.0.113.10` pokazuje koji se ključ nudi. Ako ste zaključani napolju, pokrenite rescue sistem provajdera, montirajte disk servera i vratite javni ključ:

```
mount /dev/sda1 /mnt
grep '^ops:' /mnt/etc/passwd      # treće i četvrto polje: id korisnika i grupe, obično 1000
echo 'ssh-ed25519 AAAA... ops@workstation' >> /mnt/home/ops/.ssh/authorized_keys
chmod 700 /mnt/home/ops/.ssh
chmod 600 /mnt/home/ops/.ssh/authorized_keys
chown -R 1000:1000 /mnt/home/ops/.ssh
umount /mnt
reboot
```

Ime diska može biti drugačije (`lsblk` ga pokazuje). U rescue sistemu ime `ops` nije poznato, pa koristite brojčane id-jeve iz `/mnt/etc/passwd`. Ako se rescue sistem ne završi restartom, isključite ga u konzoli provajdera.

**sshd ignoriše postavku.** Druga dodatna datoteka sortira se prije vaše i postavlja istu opciju. `ls /etc/ssh/sshd_config.d/` pokazuje redoslijed, a `sudo sshd -T` vrijednosti koje važe. Držite svoju datoteku pod imenom `00-projektra.conf`.

**Nema certifikata.** Provjerite da `dig +short app.example.com A` vraća adresu servera, da nijedan AAAA zapis ne pokazuje drugdje i da su portovi 80 i 443 otvoreni u ufw-u i u eventualnom firewallu provajdera. `docker compose logs edge` u `/opt/projektrack/deploy/edge` pokazuje razlog. Čim se DNS razrješava, `docker compose restart edge` odmah pokušava ponovo. Nakon nekoliko neuspjelih pokušaja izdavač certifikata čeka sat vremena prije nego što ponovo pokuša to ime.

**Edge proxy odgovara s 502.** Instanca je zaustavljena (normalno tokom ažuriranja) ili se alias u datoteci stranice razlikuje od `EDGE_ALIAS` u `.env` instance.

**Edge proxy ne poslužuje stranicu.** Datoteka stranice nije čitljiva kontejneru: `chmod 644 sites/*.caddy`, zatim `docker compose restart edge`. Sintaksna greška u datoteci stranice vidi se u `docker compose logs edge`.

**Primjer podataka odbijen na stagingu.** `Not on a production installation (APP_ENV)` znači da je naredba pokrenuta unutar pokrenutih servisa: pokrenite je u jednokratnom kontejneru sa `-e APP_ENV=staging` (odjeljak 13). `This tenant has customers already` znači da primjer podataka ide samo u praznog zakupca.

**`docker compose up` staje zbog migracija na čekanju.** Namjerno: koristite `./projektrack update` s potpisanim izdanjem (odjeljak 15).
