# Pokretanje Projektracka s Docker Composeom

Za operatere profila Docker Compose i upravljanih instanci (S-0923, infrastrukturni profili, odjeljci 4 i 7). Sve datoteke su u `deploy/docker/`.

## Šta se pokreće

| Servis | Image | Zadatak |
|---|---|---|
| `proxy` | Caddy | Jedini servis s objavljenim portovima (80, 443). Automatski TLS, obavezna zaglavlja, bez zaglavlja `Server`, bez dnevnika pristupa. |
| `app` | Projektrack | Nginx i PHP-FPM kao neprivilegovani korisnik, korijenski datotečni sistem samo za čitanje. |
| `worker` | Projektrack | Obrada reda poslova (e-mailovi, obavještenja). |
| `scheduler` | Projektrack | Planirani zadaci (provjera sistema, provjera revizijskog zapisnika). |
| `migrate` | Projektrack | Izvršava se pri svakom pokretanju: migracije, katalog ovlaštenja, prava u bazi. Zatim završava. Praznu bazu migrira, a postojeću samo unutar `deploy/docker/projektrack update`, nakon snimka; `docker compose up` s novijim imageom staje s porukom koja upućuje na to. Odbija bazu novijeg izdanja. |
| `backup` | Projektrack | Šifrovani backup svakih 6 sati, čuva se 14 dana. |
| `db` | MariaDB 11.4 | Volumen s podacima, nije dostupan izvana. |
| `redis` | Valkey 8 | Keš i red poslova, zaštićen lozinkom, samo interno. |

Dvije mreže: `frontend` (proxy, app, worker, scheduler; worker je treba za slanje e-maila) i interna `backend` bez pristupa internetu (baza, keš, migracije, backup). Proxy ne može doći do baze. Ima fiksnu adresu kojoj aplikacija vjeruje kao svom jedinom proxyju. Docker dodjeljuje druge adrese samo iz gornje polovine mreže, pa je nijedan kontejner ne može preuzeti.

Dva računa u bazi: `projektrack_migrator` je vlasnik sheme. Aplikacija radi kao `projektrack`: čita i piše redove, ne može mijenjati shemu, a u revizijski zapisnik može samo dodavati. Root lozinka baze je nasumična i nikada nije potrebna.

Još nisu dio ovog skupa servisa: Meilisearch, Gotenberg, MinIO i Reverb. Aplikacija umjesto njih koristi ugrađene zamjene (infrastrukturni profili, odjeljak 2).

## Zahtjevi

Ubuntu 24.04 LTS, Docker Engine 27 ili noviji s Compose v2, 2 vCPU, 4 GB RAM-a, 40 GB diska, dostupni portovi 80 i 443 i DNS ime koje pokazuje na host. Osigurajte host prema odjeljku 7 infrastrukturnih profila (samo SSH ključevi, firewall, automatska ažuriranja).

Priprema novog servera korak po korak (host, DNS, edge proxy, e-mail, staging): [server.md](server.md).

## Prva instalacija

1. Nabavite izdanje. Raspakujte provjereni ZIP (`docs/admin/releases.md`) i stavite `SHA256SUMS`, `SHA256SUMS.sig` i `projektrack-X.Y.Z.image.txt` istog izdanja u prazan folder. Dok potpisano izdanje ne postoji, izgradite image iz korijena repozitorija: `docker build -f deploy/docker/Dockerfile -t projektrack:local .`
2. U `deploy/docker/` jednom upišite tajne vrijednosti:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --release /put/do/foldera
   ```

   Skripta provjerava potpis ključevima iz ZIP-a (`resources/release/public-keys.txt`) i uzima image koji je tamo naveden. Ako image ne odgovara svom potpisu, ništa se ne upisuje i ništa se ne pokreće. Image koji ste sami izgradili nema potpis: navedite ga sa `--image projektrack:local` umjesto `--release`.

   Time nastaju `.env` i `backup-identity.txt` (oboje čitljivo samo vama) i folder `backups/`. Svaka tajna vrijednost se generiše; skripta odbija prepisati postojeći `.env`. Ako se mreža `172.31.240.0/24` već koristi na hostu, dodajte `--network 10.99.7` (prva tri dijela slobodne privatne /24 mreže). Gradite iz čistog checkouta: sve u folderu što nije isključeno završava u imageu.
3. Upišite mail server u redove `MAIL_` datoteke `.env`. Zadan je implicitni TLS na portu 465 (`MAIL_SCHEME=smtps`). Ako server ne dosiže port 465 (neki provajderi ga blokiraju na novim serverima), koristite STARTTLS: `MAIL_SCHEME=smtp` i `MAIL_PORT=587`, i zadržite `MAIL_REQUIRE_TLS=true`, da se mail odbije umjesto da ode čitljiv kad se ponuda TLS-a ukloni usput. `projektrack:tenant:create` odbija rad dok mail server nije postavljen.
4. Premjestite `backup-identity.txt` s hosta u trezor lozinki, zajedno s kopijom datoteke `.env`. Bez oboje se nijedan backup ne može vratiti.
5. Pokrenite servise: `docker compose up -d`. Caddy pribavlja certifikat pri prvom zahtjevu.
6. Kreirajte zakupca i njegovog prvog administratora:

   ```
   docker compose exec app php artisan projektrack:tenant:create --slug=acme --name="Acme d.o.o." \
     --domain=app.example.com --admin-email=admin@example.com --admin-name="Ana Admin" \
     --locale=bs --country=BA --currency=BAM --timezone=Europe/Sarajevo
   ```

   Administrator e-mailom dobija link za postavljanje, koji važi 60 minuta, i sam postavlja lozinku i drugi faktor. Link se nikada ne prikazuje operateru. Ako istekne, administrator koristi "Zaboravili ste lozinku?" na stranici za prijavu.
7. Provjerite izvana: `docker compose exec app php artisan projektrack:doctor`.

Certifikat se objavljuje u dnevnicima Certificate Transparency; izaberite ime hosta koje se ne može lako pogoditi (infrastrukturni profili, odjeljak 7).

Server s IPv6: prije nego što objavite AAAA zapis, pogledajte [Posjetioci preko IPv6](#posjetioci-preko-ipv6).

## Posjetioci preko IPv6

Ograničenja prijave, revizijski zapisnik i mreže za prijavu trebaju stvarnu adresu svakog posjetioca. Uz datoteku `compose.ipv6.yaml` mreža servisa ima i IPv6, pa posjetilac preko IPv6 zadržava vlastitu adresu. Bira je red `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml` u `.env`; `setup.sh` ga upisuje kada server ima izlaz na internet preko IPv6. Prije nego što pored A zapisa objavite i AAAA zapis, pročitajte tačku o mrežama za prijavu u nastavku.

- **Instanca koja već radi:** pokrenite `docker compose down`, u `.env` upišite red `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml`, zatim `docker compose up -d`: Docker mijenja mrežu samo kada je ponovo napravi. Vaši podaci ostaju. Iza edge proxyja `.env` instance ostavite kakav jeste, a isti red upišite u `deploy/edge/.env`. Mreža `edge` može se ponovo napraviti samo dok je ne koristi nijedna druga aplikacija, pa prvo pokrenite `docker compose down` u folderu svake aplikacije, zatim u `deploy/edge/`, dodajte red i pokrenite ih obrnutim redom. Da IPv6 ponovo isključite, uradite isto bez `:compose.ipv6.yaml`.
- **Server bez IPv6, ili IPv6 isključen u Dockeru** (`"ip6tables": false` u `/etc/docker/daemon.json`): izostavite `compose.ipv6.yaml` i objavite samo A zapis, bez AAAA zapisa. Docker bi posjetioce preko IPv6 prosljeđivao s jednom adresom svog gatewaya: jedna osoba s pogrešnim lozinkama zaključala bi sve ostale, a lista mreža za prijavu pustila bi sve ili nikoga.
- **Liste mreža za prijavu (Administracija > Mreže za prijavu):** preglednici radije koriste IPv6. Ako firma pušta ljude samo sa svojih IPv4 adresa, cijeli ured ostaje vani čim se objavi AAAA zapis. Zato prvo zamolite svaku firmu s takvom listom da doda svoju IPv6 mrežu, obično /56 ili /48 od svog provajdera; stranica predlaže /64 osobe koja je gleda. Pojedinačna IPv6 adresa nije dobra za listu, jer je uređaji sami mijenjaju, često svaki dan. Ako neko ipak ostane vani, pogledajte [Niko ne može ući jer je ured dobio novu adresu](#niko-ne-može-ući-jer-je-ured-dobio-novu-adresu).
- **Ljudi koji iznutra dolaze s IPv6 adresama privatne mreže (`fc00::/7`):** Projektrack takvu adresu smatra gatewayem Dockera i upozorava. Ako vaši ljudi zaista dolaze s takvom adresom, u `.env` navedite samo mreže Dockera, na primjer `PROXY_NETWORKS=172.31.240.0/24` (u edge načinu i `,172.31.250.0/24`), i provjera sistema neće upozoravati.

Provjera sistema upozorava kada je prijava u posljednjem danu stigla s adresom internih mreža (`PROXY_NETWORKS`, postavlja ih `compose.yaml`), a dok i vaša adresa stiže tako, mreže za prijavu se ne mogu uključiti. Aplikacija vjeruje samo proxyju (`PROXY_IP`, a u edge načinu i `EDGE_PROXY_IP`) kada navodi adresu posjetioca, jednako preko IPv4 i IPv6; ono što posjetilac sam upiše u takvo zaglavlje ne vrijedi ništa.

## Više aplikacija na jednom serveru (edge proxy)

Zadano servisi zauzimaju portove 80 i 443. Da bi Projektrack radio na `app.example.com`, a druge aplikacije na drugim poddomenama istog hosta, portove umjesto toga zauzima zajednički edge proxy (`deploy/edge/`): jedan Caddy koji pribavlja certifikat za svako ime hosta i svako prosljeđuje njegovoj aplikaciji preko Docker mreže `edge`. Projektrack tada radi u edge načinu: njegov proxy ne objavljuje nijedan port, unutar mreže `edge` poslužuje običan HTTP s istim zaglavljima i samo fiksnoj adresi edge proxyja vjeruje da prosljeđuje adresu klijenta i HTTPS. Ograničenja prijave i `HEALTH_ALLOWED_IPS` i dalje vide stvarnu adresu klijenta. Edge način traži Docker Compose 2.24 ili noviji.

Na novom Ubuntu hostu (zahtjevi kao gore):

1. DNS: A zapis za svako ime hosta (na primjer `app.example.com` i `other.example.com`) koji pokazuje na host. Za IPv6 pogledajte [Posjetioci preko IPv6](#posjetioci-preko-ipv6).
2. Jednom pokrenite edge servise, u `deploy/edge/`:

   ```
   echo 'ACME_EMAIL=ops@example.com' > .env
   docker compose up -d
   ```

   Time nastaje mreža `edge` (`172.31.250.0/24`, edge proxy na `172.31.250.10`). Ako se ta mreža već koristi na hostu, postavite `EDGE_SUBNET`, `EDGE_IP_RANGE` i `EDGE_PROXY_IP` u ovom `.env` (adresa ispod raspona, kao u zadanim vrijednostima) i istu adresu dajte skripti `setup.sh` sa `--edge-ip`. Držite `deploy/edge/` pored `deploy/docker/`: koristi snippet zaglavlja `deploy/docker/headers.caddy`.
3. Dodajte datoteku stranice za Projektrack u `deploy/edge/`: `cp sites/projektrack.caddy.example sites/projektrack.caddy`, na oba mjesta zamijenite `app.example.com` svojim imenom hosta, zatim `docker compose restart edge`. Ne dodajte joj `encode`: Projektrack komprimira samo statične datoteke.
4. Instalirajte Projektrack kao u "Prva instalacija", sa `--edge` u koraku 2:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --image projektrack:local --edge
   ```

   Ovo u `.env` dodatno upisuje `COMPOSE_FILE=compose.yaml:compose.edge.yaml`, `EDGE_PROXY_IP` i `EDGE_ALIAS`, pa svaki poziv `docker compose` u `deploy/docker/` i svaka naredba `./projektrack` (backup, vraćanje, ažuriranje) koristi edge način bez dodatnih opcija. `ACME_EMAIL` ostaje obavezan, iako certifikate pribavlja edge proxy.
5. Nastavite s koracima 3 do 7 iz "Prva instalacija". Dok je proxy Projektracka zaustavljen, na primjer tokom ažuriranja, edge proxy odgovara s 502 i obaveznim zaglavljima.

Druga aplikacija na poddomeni: njen web servis neka se pridruži vanjskoj mreži `edge` pod aliasom i bez objavljenih portova (primjer je u `deploy/edge/sites/other-app.caddy.example`). Kopirajte taj primjer u `sites/other-app.caddy`, upišite ime hosta i alias, dodajte A zapis i u `deploy/edge/` pokrenite `docker compose restart edge`. Edge proxy nema administratorski interfejs, pa svaka izmjena datoteke stranice traži ovo ponovno pokretanje; ono na trenutak prekida otvorene veze.

Druga instanca Projektracka na istom hostu: druga kopija izdanja u vlastitom folderu, tamo `setup.sh` sa `--edge` i vlastitom mrežom (na primjer `--network 172.31.241`), zatim u njenom `.env` vlastiti `COMPOSE_PROJECT_NAME` i vlastiti `EDGE_ALIAS`, i druga datoteka stranice u `deploy/edge/sites/` koja prosljeđuje na taj alias. Dvije instance s istim aliasom bi dijelile zahtjeve među sobom.

Upozorenje: postavite `COMPOSE_PROJECT_NAME` u `.env` druge instance prije njenog prvog `docker compose up`. Bez njega druga instanca koristi ime projekta `projektrack` i preuzima kontejnere i volumene zadane instance.

Postojeća instanca prelazi u edge način ovako: oslobodite portove sa `docker compose stop proxy` u `deploy/docker/`, uradite korake 2 i 3, u njen `.env` dodajte tri reda `COMPOSE_FILE`, `EDGE_PROXY_IP` i `EDGE_ALIAS` kako ih piše `setup.sh --edge` i u `deploy/docker/` pokrenite `docker compose up -d`.

## Ograničenja i prava svakog dijela

Svaki dio smije koristiti samo toliko memorije, procesora i procesa. Dio koji želi više zaustavlja se i sam ponovo pokreće, a ostali rade dalje. Vrijednosti su gornje granice koje odgovaraju serveru s 4 GB; da promijenite neku, upišite red u `.env` i pokrenite `docker compose up -d`. Zajedno iznose oko 4,75 GB, bez `clamav`, `validator` i druge instance: granice zadržavaju jedan dio koji zakaže, ali ne više njih koji rastu u istom trenutku. Na serveru s 4 GB koji nosi i probnu instancu držite nešto swapa i povremeno pogledajte `docker stats`.

| Dio | Memorija | Procesori | Procesi |
|---|---|---|---|
| `proxy` | `PROXY_MEMORY=256m` | `PROXY_CPUS=1` | `PROXY_PIDS=200` |
| `app` | `APP_MEMORY=1536m` | `APP_CPUS=2` | `APP_PIDS=300` |
| `worker`, `scheduler`, `migrate`, `backup`, `restore`, `snapshot`, svaki | `JOB_MEMORY=512m` | `JOB_CPUS=1` | `JOB_PIDS=200` |
| `db` | `DB_MEMORY=1g` | `DB_CPUS=2` | `DB_PIDS=500` |
| `redis` | `REDIS_MEMORY=512m` | `REDIS_CPUS=1` | `REDIS_PIDS=100` |
| `clamav` | `CLAMAV_MEMORY=4g` | `CLAMAV_CPUS=1` | `CLAMAV_PIDS=200` |
| `validator` | `VALIDATOR_MEMORY=1g` | `VALIDATOR_CPUS=1` | `VALIDATOR_PIDS=200` |
| `edge` (u `deploy/edge/.env`) | `EDGE_MEMORY=256m` | `EDGE_CPUS=1` | `EDGE_PIDS=200` |

Server s jednim procesorom: Docker odbija više procesora nego što ih ima, pa postavite `APP_CPUS=1` i `DB_CPUS=1`.

**Keš kada je pun.** Uzima najviše `REDIS_MAXMEMORY` (256 MB), polovinu svog dijela, jer za ponovno pisanje njegove datoteke može trebati još toliko. Kada se to dostigne, ne briše ništa, ni zaključavanja prijave ni poslove koji čekaju, ali ne prima ništa novo: niko se ne može prijaviti, ne prima se nijedan e-mail ni drugi posao, a stranice mogu prikazati grešku dok ne bude mjesta. Provjera sistema upozorava kada je pun četiri petine. Za više mjesta upišite oba reda u `.env`, na primjer `REDIS_MEMORY=1g` i `REDIS_MAXMEMORY=512mb`, i pokrenite `docker compose up -d`.

Prava koja ostaju, i zašto:

- `proxy` i `edge`: `NET_BIND_SERVICE`, da odgovaraju na portovima 80 i 443.
- `clamav`: `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID` i `SETUID`; pokreće se kao root i predaje rad svom korisniku.
- Svi ostali, i baza i keš: nijedno. Ne pokreću se kao root, nijedan dio ne može kasnije dobiti pravo, i u njihov datotečni sistem se ne može pisati. Baza piše samo u svoje podatke, svoj folder za privremene datoteke i folder svog socketa, a keš samo u svoje podatke.

Svaki image je naveden sa svojim digestom, pa niko ne može podmetnuti drugi. To znači i da `docker compose pull` više ne donosi popravljen web server, bazu ili keš: oni dolaze s datotekama svakog izdanja, vidi [Ažuriranja](#ažuriranja).

## E-fakture po službenim pravilima

Prije izdavanja Projektrack provjerava e-fakturu prema shemi i vlastitim pravilima. Službena pravila EN 16931 i XRechnung traže program koji običan hosting nema. Na vlastitom serveru možete ga pokrenuti pored Projektracka; svaka faktura koja se izdaje kao e-faktura tada se provjerava i tamo, a ona koja krši službeno pravilo se ne izdaje.

1. Napravite folder `deploy/docker/validator` i u njega stavite, s njihovih izdanja na GitHubu (`itplr-kosit/validator` i `itplr-kosit/validator-configuration-xrechnung`), KoSIT validator 1.6.3 kao `validator.jar` i raspakovanu konfiguraciju za XRechnung od 31.08.2026. kao folder `rules`. Svi ih moraju moći čitati (`chmod -R a+rX validator`). Prije upotrebe uporedite obje datoteke s ovim SHA-256 zbirovima (`sha256sum <datoteka>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Upišite `KOSIT_VALIDATOR_URL=http://validator:8081` u `.env`. Bez te postavke se ništa ne mijenja, a stranica nacrta kaže da se službena pravila ne provjeravaju.
3. Pokrenite ga i predajte postavku aplikaciji: `docker compose --profile einvoice up -d`. Na instanci instaliranoj prije 0.28.0 prvo kopirajte novi `compose.yaml` iz provjerenog ZIP-a izdanja.

Cijela faktura ide na ovu adresu i ni na jednu drugu. Servis ne traži lozinku, zato je na internoj mreži stacka, ne objavljuje port i nema put do interneta. Nikada ne upisujte adresu servisa na internetu. Provjera sistema (**Administracija** > **Provjera sistema**) kaže da li servis odgovara. Ako u 10 sekundi nema odgovora, pola minute se više ne pita, a faktura se nakon vlastitih provjera ipak može izdati; njena stranica tada kaže, samo za vašu firmu, da službena provjera nedostaje. Storna i knjižna odobrenja se ne provjeravaju tamo, pa se izdato uvijek može povući. XRechnung u obliku UBL provjerava se prema shemi u obliku CII, iz kojeg nastaje; sam UBL provjerava samo ovaj servis. Nova pravila izlaze otprilike dva puta godišnje; novi folder i dalje mora poznavati verziju XRechnung koju Projektrack piše (3.0), inače se ništa ne provjerava i fakture to kažu: zamijenite folder i izvršite `docker compose --profile einvoice restart validator`.

## Prijava sigurnosnih problema

Postavite `SECURITY_CONTACT` u `.env` na e-mail adresu ili vlastitu https stranicu, pa `/.well-known/security.txt` kaže onome ko nađe sigurnosni problem gdje da ga prijavi i do kada adresa vrijedi (uvijek narednih 30 dana). Ne navodi ni proizvod ni verziju. Bez te postavke adresa ne postoji, kao i svaka druga nepoznata. U Docker stacku zatim ponovo pokrenite `docker compose up -d`.

## Vlastite adrese organizacija

Administrator može otvarati radni prostor na adresi vlastite domene organizacije, pod Administracija > Adresa: unese je, napravi dva unosa kod provajdera domene (TXT kao dokaz, CNAME prema ovom serveru) i odabere Provjeri sada. Tek tada adresa otvara radni prostor.

Da takva adresa sama dobije certifikat, neka web server prvo pita aplikaciju:

1. Napravite tajnu, na primjer s `openssl rand -hex 32`, i upišite je kao `CERTIFICATE_KEY` u `.env`.
2. Pokrenite `docker compose up -d`.

Odgovor je potvrdan samo za dokazanu adresu aktivnog radnog prostora; bez tajne niko ne dobija odgovor. Bez ove postavke sve ostaje kako jeste: poslužuje se samo glavna adresa stacka.

Iza zajedničkog edge proxyja uradite oba koraka za instancu, a zatim slijedite upute na vrhu datoteke `deploy/edge/sites/own-addresses.caddy.example`. Vlastite adrese može imati jedna instanca po edge proxyju.

Ako je domena neke adrese promijenila vlasnika, novi vlasnik je ne može unijeti. Oslobodite je sa `docker compose exec app php artisan projektrack:tenant:release-address projects.example.com`.

Svakog ponedjeljka `scheduler` provjerava kuda vode vlastite adrese. Ako neka dva puta zaredom vodi drugdje, administratori te organizacije dobijaju obavijest, jednom. Ništa se ne uklanja samo. Zaštitna usluga ispred adrese izgleda isto i ne traži nikakvu radnju.

## Firme se registruju same (opcionalno)

Zadano je isključeno. Kada je uključeno, firma otvara svoj radni prostor na `https://<domena>/signup`. Dobija e-poruku s linkom, i tek link otvara radni prostor, na nasumičnoj adresi ispod te domene. Što niko ne potvrdi briše se nakon 24 sata.

1. Postavite `DOCTOR_OPERATOR_TENANT` na slug svog radnog prostora, da provjera sistema i licenca ostanu vaši i kada postoje drugi.
2. Izaberite zasebnu domenu, na primjer `start.example.com`, nikada adresu nekog radnog prostora. Usmjerite `start.example.com` i `*.start.example.com` na ovaj server.
3. Postavite `CERTIFICATE_KEY` kako je opisano pod "Vlastite adrese organizacija": web server tada sam pribavlja certifikat za registraciju i za svaku novu adresu. Izdavaoci certifikata ograničavaju koliko certifikata jedna domena dobija sedmično i objavljuju nazive. Ako očekujete mnogo radnih prostora, koristite wildcard certifikat.
4. Objavite svoje uslove korištenja i ugovor o obradi podataka i postavite `SIGNUP_TERMS_URL` i `SIGNUP_PROCESSING_URL` na njihove adrese. Ko se registruje mora ih prihvatiti; revizijski zapisnik radnog prostora čuva koje su adrese prihvaćene. Do tada provjera sistema upozorava.
5. Postavite `SIGNUP_DOMAIN=start.example.com` i pokrenite `docker compose up -d`.

Tako otvoren radni prostor ima mjesta za tri aktivne osobe (`SIGNUP_PEOPLE` za nove) i module izdanja Community, i kada vaša instalacija ima licencu. Da to promijenite za jedan radni prostor:

```
docker compose exec app php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` umjesto broja uklanja ograničenje i daje radnom prostoru module vaše licence. Dok ima ograničen broj osoba, takav radni prostor ima mjesta za 1 GB datoteka; bez ograničenja 10 GB.

Dnevno šalje poruke na najviše 50 adresa, u ime vaše instalacije, da stranci ne bi slali neželjenu poštu preko vašeg servera. Dnevno se otvara najviše 20 radnih prostora (`SIGNUP_PER_DAY`); provjera sistema javlja kada je ograničenje dostignuto.

## Provjera stanja

`GET /health` odgovara s `OK` samo adresama iz `HEALTH_ALLOWED_IPS` (zadano: sam kontejner). Dodajte adresu svog hosta za nadzor, odvojenu zarezom, i ponovo pokrenite `docker compose up -d`. Kontejner `app` sam prijavljuje svoje stanje Dockeru.

## Backup

Servis `backup` svakih 6 sati upisuje folder `backups/<UTC time>/` (UTC vrijeme; `BACKUP_INTERVAL_HOURS`) i uklanja foldere starije od 14 dana (`BACKUP_KEEP_DAYS`). Svaki folder sadrži:

- `database.sql.gz.age`: bazu,
- `files.tar.gz.age`: učitane datoteke i ključeve iz volumena za pohranu (bez keša i dnevnika),
- `SHA256SUMS`: kontrolne sume obje datoteke,
- `SHA256SUMS.hmac`: potpis kontrolnih suma ključem `BACKUP_HMAC_KEY` iz `.env`.

Obje datoteke se šifruju javnim ključem iz `.env` već dok se upisuju; ništa nešifrovano ne dolazi na disk. Samo privatni ključ iz trezora ih može dešifrovati, pa folder ostaje povjerljiv i kada ga kopirate na drugu lokaciju (na primjer s `rsync` ili `rclone` s hosta). Javni ključ nije tajna, pa bi svako mogao šifrovati vlastiti backup. Tek potpis dokazuje da backup dolazi iz ove instance, a vraćanje odbija svaki backup bez važećeg potpisa.

Danas backupi ostaju na hostu dok ih sami ne kopirate na drugu lokaciju. Za upravljanu instancu to postavite od prvog dana (druga lokacija u EU, infrastrukturni profili, odjeljak 7). Kontejner `backup` dobija stanje unhealthy kada je posljednji uspjeh stariji od intervala uvećanog za jedan sat; nadzirite to stanje.

Backup odmah: `docker compose exec backup projektrack-backup run`.

## Vježba vraćanja

Vježbajte svakog mjeseca na privremenom hostu, a nakon gubitka vraćajte na isti način. CI izvršava ovu vježbu pri svakoj izmjeni (`tests/docker/stack.sh`).

1. Na novom hostu stavite kopije datoteka `.env` i `backup-identity.txt` iz trezora u `deploy/docker/` (`chmod 600` za obje), a foldere backupa u `backups/`. Potreban je isti `APP_KEY`, inače se šifrovane vrijednosti ne mogu pročitati.
2. Pokrenite samo bazu i keš: `docker compose up -d db redis`
3. Vratite jedan backup u praznu instancu:

   ```
   docker compose --profile restore run --rm restore restore 20261123T020000Z
   ```

   Skripta provjerava potpis i kontrolne sume i jednom probno dešifruje obje datoteke prije nego što išta upiše. Odbija pisati u bazu ili volumen za pohranu koji sadrži podatke. `BACKUP_HMAC_KEY` u `.env` mora biti onaj iz instance iz koje backup potiče.
4. Pokrenite sve: `docker compose up -d`. Servis `migrate` dovodi shemu na verziju imagea i postavlja prava u bazi.
5. Ponovo uklonite `backup-identity.txt` s hosta.

Ciljevi za upravljane instance: RPO 6 sati, RTO 4 sata (radno vrijeme).

## Niko ne može ući jer je ured dobio novu adresu

Firma može dozvoliti ulaz samo sa svojih mreža (**Administracija** > **Mreže za prijavu**). Kada joj se adresa promijeni, stavite `SIGN_IN_ADDRESSES=off` u `.env` i pokrenite `docker compose up -d`. Tada svi ponovo mogu ući, u svakoj firmi ove instalacije. Ispravite listu, uklonite taj red i liste važe kao prije; provjera sistema dotle upozorava. Iza proxyja liste rade samo kada je baš taj proxy naveden u `TRUSTED_PROXIES`.

## Kada neko drugi zna `APP_KEY`

Ključ dolazi iz datoteke `.env` pored `compose.yaml`, pa ga mijenjate tamo:

1. Napravite backup. U `.env` prekopirajte vrijednost iz `APP_KEY` u `APP_PREVIOUS_KEYS` (dodajte red; više ključeva odvojite zarezom), a u `APP_KEY` stavite novi: `echo "base64:$(openssl rand -base64 32)"`.
2. `docker compose up -d`
3. `docker compose exec app php artisan projektrack:key:rotate --values-only --sign-out`. Bez `--sign-out` ljudi ostaju prijavljeni.
4. Deset minuta kasnije pokrenite je još jednom, samo uz `--values-only`.

Šta ostaje, šta prestaje i koje kopije čuvati: isti naslov u [plain-hosting.md](plain-hosting.md).

## Dnevnici

Kontejneri pišu dnevnike u Docker (`docker compose logs`), s rotacijom na 10 x 10 MB po kontejneru. Nijedan dnevnik ne sadrži putanje zahtjeva, jer putanje mogu nositi jednokratne tokene (postavljanje nove lozinke, dijeljeni linkovi): dnevnici pristupa ih izostavljaju, Nginx bilježi samo kritične greške, a Caddyjevi unosi o greškama zahtjeva su isključeni. Za čuvanje od 90 dana na upravljanim instancama prosljeđujte Docker dnevnike u journal hosta.

Sa `MAIL_MAILER=log` nijedan mail ne odlazi: svaki mail, uključujući linkove za postavljanje i obnovu lozinke, upisuje se u dnevnik servisa `worker`. Tu postavku koristite samo na testnim instancama sa sintetičkim podacima.

## Ažuriranja

Preuzmite `SHA256SUMS`, `SHA256SUMS.sig` i `projektrack-X.Y.Z.image.txt` izdanja u prazan folder na hostu, zatim u `deploy/docker/`:

```
./projektrack update /path/to/folder
```

Naredba:

1. provjerava potpis ključevima izdanja iz verzije koja radi (`docs/admin/releases.md`), uzima digest imagea iz provjerene datoteke i odbija verziju koja nije novija od one koja radi;
2. provjerava stanje i prostor na disku, pravi šifrovani backup, uključuje režim održavanja, završava zahtjeve i poslove u toku i zaustavlja pozadinske servise;
3. pravi lokalni snimak baze i datoteka, zatim izvršava migracije nove verzije (posjetioci vide stranicu održavanja);
4. zaustavlja proxy, pokreće novu verziju, provjerava njeno stanje i ponovo je otvara.

Ako neki korak ne uspije, naredba vraća snimak, pokreće prethodnu verziju, provjerava njeno stanje i završava s izlaznim kodom 1. Snimak je potreban jer privatni ključ backupa nije na hostu; nalazi se u vlastitom Docker volumenu samo dok ažuriranje traje.

Ako je nova verzija ispravna, ali se neki servis nakon toga ne pokrene, povratka više nema, jer su korisnici možda već upisali podatke; naredba to kaže.

**Poslije svakog ažuriranja kopirajte i datoteke.** Kopirajte `deploy/docker/` i `deploy/edge/` iz provjerenog ZIP-a izdanja preko svojih i pokrenite `docker compose up -d` u svakom od ta dva foldera koji koristite, zatim `docker compose restart proxy` (u `deploy/edge/`: `docker compose restart edge`), da proxy pročita svoje nove datoteke. Vaši `.env`, `backup-identity.txt`, `backups/` i datoteke stranica ostaju. Verzije web servera, baze i keša su u tim datotekama, a `./projektrack update` zamjenjuje samo image Projektracka: ko datoteke ostavi kakve jesu, zadržava svaki sigurnosni propust koji se nađe u ostalim dijelovima. Vlastite izmjene u `compose.yaml` stavite u zasebnu datoteku koju također navodi `COMPOSE_FILE`.

### Prije ažuriranja na 0.31

- **Kopirajte nove datoteke iz `deploy/docker/`** (i `deploy/edge/`) iz provjerenog ZIP-a izdanja, najbolje odmah poslije ažuriranja; može i prije. Ograničenja, mala prava baze i keša, digesti i IPv6 su u tim datotekama; `./projektrack update` zamjenjuje samo image. Bez njih sve radi kao i do sada, ali ničega od ovoga nema, a provjera sistema ne primjećuje kada posjetioci stižu s adresom gatewaya. Zatim pokrenite `docker compose up -d`, što dijelove pravi ponovo s vašim podacima.
- **Vaš `.env` ostaje kakav jeste.** Svaka nova postavka ima vrijednost i bez njega. Vlastiti `CADDY_IMAGE`, `MARIADB_IMAGE`, `VALKEY_IMAGE`, `CLAMAV_IMAGE` ili `VALIDATOR_IMAGE` i dalje važi; bez njega dobijate image s digestom. Jeste li mijenjali `EDGE_SUBNET` u `deploy/edge/.env`? Upišite isti red i u `.env` instance, da provjera sistema zna za tu mrežu.
- **Server s jednim procesorom:** prije `docker compose up -d` upišite `APP_CPUS=1` i `DB_CPUS=1` u `.env`; Docker odbija više procesora nego što ih ima.
- **Volumen koji ste nekad kopirali ručno:** baza i keš se više ne pokreću kao root, pa više ne popravljaju vlasnika svojih datoteka. Ako se neki od njih ne pokrene i navodi da mu nedostaju prava, vratite mu datoteke: `docker compose run --rm --no-deps --user 0:0 --cap-add CHOWN --cap-add DAC_OVERRIDE --entrypoint chown db -R mysql:mysql /var/lib/mysql`, a za keš isto s `redis -R valkey:valkey /data`.
- **Posjetioci preko IPv6:** pogledajte [Posjetioci preko IPv6](#posjetioci-preko-ipv6). Ostaje isključeno dok ga ne uključite.

### Prije ažuriranja na 0.24

- **Izbrisani zadaci i komentari trajno se uklanjaju.** Od 0.24 uklanjaju se 90 dana nakon brisanja. Prvo pokretanje, u noći nakon ažuriranja, uklanja sve što je izbrisano prije više od 90 dana, ma koliko staro bilo. To se ne može poništiti. Treba li nekome još izbrisani zadatak ili komentar? Kopirajte s hosta backup napravljen prije ažuriranja, jer se stariji folderi uklanjaju nakon 14 dana; samo tamo još postoji. Zadaci s knjiženim vremenom zadržavaju broj i naslov, ali gube opis, komentare i datoteke.
- **Novo pravo određuje ko smije dopustiti pravilima da šalju prema van.** Zove se `automation_pro.send` i važi za korake "Pošalji e-poštu" i "Pošalji drugom sistemu" Napredne automatizacije. Ažuriranje ga jednom daje svakoj ulozi koja smije upravljati pravilima, da sve radi kao i do sada. Po zadanom su to administratori i voditelji projekata: provjerite da te uloge imaju samo osobe koje smiju pisati prema van u ime firme. Uloga kojoj se kasnije oduzme ne dobija ga ponovo.

### Kada je ažuriranje prekinuto

Izlazni kod 2 znači da ni povratak nije uspio: proxy ostaje zaustavljen, a snimak se čuva. Nestanak struje ostavlja datoteku `.update-state` s prethodnim imageom. Naredba odbija dalja ažuriranja dok se to ne riješi:

1. Zaustavite sve što piše: `docker compose stop proxy app worker scheduler backup`, i uklonite ostatke s `docker rm -f projektrack-update-snapshot projektrack-update-migrate`.
2. Ako `.update-state` sadrži `committed=1`, nova verzija je bila ispravna i možda već sadrži nove podatke: zadržite je i pređite na korak 5.
3. Postavite `PROJEKTRACK_IMAGE` u `.env` na vrijednost `previous` iz `.update-state`.
4. Vratite: `docker compose --profile update run --rm snapshot projektrack-snapshot restore`. Ako javi da nema potpunog snimka, baza još nije dirana (bez `committed=1`). Ako javi da je snimak oštećen, vratite šifrovani backup na novom hostu.
5. Pokrenite samo aplikaciju, dok je proxy još zaustavljen: `docker compose up -d --no-deps app`, `docker compose exec app php artisan up`, i provjerite da `docker compose exec app wget -q -O - http://127.0.0.1:8080/health` odgovara s `OK` (nakon pokretanja treba nekoliko sekundi).
6. Tek kada je sve u redu: `docker compose --profile update run --rm snapshot projektrack-snapshot drop`, obrišite `.update-state` i otvorite instancu s `docker compose up -d`.

Snimak sadrži nešifrovane podatke, kao i volumen baze. Isključite volumen `projektrack_snapshot` iz backupa hosta.

Imena `projektrack-update-snapshot`, `projektrack-update-migrate` i `projektrack_snapshot` sadrže ime projekta. Za instancu sa `COMPOSE_PROJECT_NAME=<name>` u njenom `.env` ona glase `<name>-update-snapshot`, `<name>-update-migrate` i `<name>_snapshot`.

Predizdanja kao `0.9.0-rc1` smatraju se starijim od `0.9.0` i mogu se instalirati kao svako potpisano izdanje.
Naredba ne ažurira same datoteke u `deploy/docker/`; uzmite ih iz provjerenog ZIP-a izdanja poslije svakog ažuriranja (vidi gore i `docs/admin/releases.md`). Zamjenjuje samo image (`PROJEKTRACK_IMAGE` u `.env`). Novi `compose.yaml` ili `clamd.conf` zato stižu do vaše instance tek kada ih sami kopirate: za izdanje 0.16.0 to je potrebno prije nego što `UPLOAD_CLAMD` i profil `scan` rade (vidi dolje). Kod kopiranja imajte na umu vlastite izmjene u `compose.yaml`.

## Skeniranje otpremljenih datoteka na viruse (opcionalno)

Profil `scan` dodaje ClamAV. Treba još 4 GB RAM-a i preuzima svoje signature od projekta ClamAV, što je jedini poziv prema vani koji ovaj servis upućuje, pa je isključen dok ga ne uključite.

Na instanci instaliranoj prije 0.16.0 prvo kopirajte novi `compose.yaml` i `clamd.conf` iz provjerenog ZIP-a izdanja u `deploy/docker/`. `./projektrack update` zamjenjuje samo image: stari `compose.yaml` ne prosljeđuje `UPLOAD_CLAMD` aplikaciji i nema profil `scan`. Zatim:

1. U `.env` upišite `UPLOAD_CLAMD=tcp://clamav:3310`. Postavite ga samo zajedno sa skenerom: dok je postavljen, a nijedan skener ne odgovara, svako otpremanje se odbija.
2. Pokrenite ga: `docker compose --profile scan up -d`. Prvo pokretanje preuzima signature i može trajati nekoliko minuta; aplikacija odbija otpremanja dok skener ne odgovori.
3. Doktor (`docker compose exec app php artisan projektrack:doctor` i stranica provjere sistema za administratora) pita skener PING i testni niz EICAR i upozorava kada ne odgovori.

Skener je na vlastitoj mreži kojoj se pridružuju web aplikacija, worker i scheduler (posljednja dva skeniraju primljene fakture i vrše dnevnu provjeru) i ne objavljuje nijedan port. `clamd.conf` postavlja `AlertExceedsMax yes` i `StreamMaxLength 26M`: bez toga clamd datoteku preko svojih granica proglašava čistom, što aplikacija ne može vidjeti. Zaražena datoteka i datoteka koja se nije mogla provjeriti odbijaju se i nikada se ne pohranjuju. Datoteke pohranjene prije uključivanja skeniranja skeniraju se naknadno sa `docker compose exec app php artisan projektrack:files:rescan` (200 datoteka po firmi i pokretanju; pokrenite ponovo dok javlja datoteke). Datoteka koja se nađe zaražena zaključava se, ne briše: više se ne može preuzeti ni poslati e-mailom, a revizijski zapis ima unos; administrator odlučuje šta s njom.

## Naredbe

| Naredba | Šta radi |
|---|---|
| `./projektrack install --domain ... --email ... --release <folder>` | Provjerava potpis imagea i upisuje tajne vrijednosti (`setup.sh`) |
| `./projektrack backup` | Jedan šifrovani backup odmah |
| `./projektrack restore <backup>` | Vraća backup u praznu instancu i pokreće je |
| `./projektrack update <folder>` | Ažuriranje s automatskim povratkom |

Naredbe aplikacije izvršavaju se u kontejneru `app`: `docker compose exec app php artisan <naredba>`. Njihove opcije i šta rade opisano je u [plain-hosting.md](plain-hosting.md) (naredbe su iste):

| Naredba | Šta radi |
|---|---|
| `projektrack:files:rescan` | Skenira datoteke pohranjene prije uključivanja skeniranja na viruse; zaražena datoteka se zaključava, nikada briše. Pokreće se ručno. |
| `projektrack:files:locked` | Ispisuje zaključane datoteke; `--release=<id>` otključava datoteku samo ako je novo skeniranje nađe čistom. Pokreće se ručno. |
| `projektrack:files:orphans` | Ispisuje otpremljene datoteke koje nijedan zapis ne poznaje; sa `--delete` ih uklanja. Pokreće se ručno. |
| `projektrack:status-reports:prune` | Prazni napomene i zamjenjuje adrese poslanih izvještaja o stanju poslije 90 i 365 dana. `scheduler` je pokreće svaki dan. |
| `projektrack:invoices:clear-mails` | Briše tekst i dodatne priloge poslanih faktura nakon vremena koje je svaka firma izabrala. `scheduler` je pokreće svaki dan. |
| `projektrack:service-reports:prune` | Zamjenjuje adrese poslanih servisnih izvještaja poslije 365 dana. `scheduler` je pokreće svaki dan. |
| `projektrack:quotes:reminders` | Obavještava prije nego što poslana ponuda istekne. `scheduler` je pokreće svaki dan. |
| `projektrack:work:prune` | Trajno uklanja zadatke i komentare izbrisane prije više od 90 dana. `scheduler` je pokreće svaki dan. |
| `projektrack:addresses:look` | Obavještava administratore kada vlastita adresa dva puta zaredom vodi drugdje. `scheduler` je pokreće ponedjeljkom. |
| `projektrack:servicedesk:clocks` | Obavještava onoga ko ima zahtjev da rok ističe ili je istekao. `scheduler` je pokreće svake minute. |
