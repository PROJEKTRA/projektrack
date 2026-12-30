# Instalacija Projektracka na običnom hostingu

Za operatere dijeljenog ili običnog AMP hostinga (S-0925): Apache, PHP, MySQL ili MariaDB i jedan cron unos. Na serveru nema Dockera, Redisa, Composera ni Nodea. CI prije svake objave instalira isti ZIP na ovaj način (`tests/amp/install.sh`).

## Zahtjevi

- PHP 8.4 ili noviji, za web i komandnu liniju, s ekstenzijama bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, pdo_mysql, session, sodium, tokenizer, xml, xmlreader, xmlwriter i zip. Instalacija navodi koja nedostaje. `intl` treba svoje podatke za sve jezike (neke male slike Alpine Linuxa ih izostavljaju, paket je `icu-data-full`): bez njih se iznosi i datumi pišu na engleski način, a provjera sistema to kaže.
- MySQL 8.4 ili MariaDB 11.4 s praznom bazom i računom koji u njoj smije kreirati tabele. Baza na drugom serveru se koristi preko TLS-a: u `.env` postavite `MYSQL_ATTR_SSL_CA` na CA datoteku servera baze (PostgreSQL: `DB_SSLMODE=verify-full`). Provjera sistema upozorava ako to nedostaje.
- Apache s `mod_rewrite` i `AllowOverride`. Domena mora pokazivati na podfolder (`public/`).
- Cron unos svake minute, podešen u panelu hostinga. Za instalaciju nije potreban pristup komandnoj liniji (SSH); ažuriranja i neki zadaci u nastavku i dalje koriste komandnu liniju.
- Vlastito ime hosta (ne podfolder neke stranice) s certifikatom. Kad `APP_URL` počinje sa `https://`, aplikacija sama preusmjerava običan HTTP na HTTPS; "force HTTPS" u panelu hostinga ne smeta. Iza TLS proxyja hostinga upišite ga u `TRUSTED_PROXIES`, inače aplikacija ne zna da je veza sigurna. Provjera sistema upozorava kad se običan HTTP ne preusmjerava na HTTPS i kad stranice vode na `http://` jer proxy nije u `TRUSTED_PROXIES`.
- Račun na mail serveru. Prvi administrator dobija link za postavljanje e-mailom.

## Preuzmite ZIP

## Instalacija na stranici

Komandna linija nije potrebna. Pripremite podatke baze i mail računa iz panela hostinga.

1. Raspakujte ZIP u folder izvan svakog drugog web korijena i usmjerite domenu na njegov folder `public`, nikada na sam folder. Prvo uključite certifikat za domenu: preko `http://` stranica ništa ne traži.
2. Otvorite adresu. Stranica traži kod. On je u datoteci `storage/app/install-code.txt`; otvorite je u upravitelju datoteka hostinga ili preko FTP-a. Tako može instalirati samo ko ima pristup datotekama. Kod važi jedan dan. Nakon pet pogrešnih kodova stranica čeka 15 minuta; izbrišite datoteku i odmah dobijate novi kod. Ako datoteku ne smijete čitati, web server i FTP račun su različiti korisnici: pitajte hosting ili koristite naredbu u nastavku.
3. Stranica navodi šta serveru nedostaje. Uključite to u panelu i izaberite "Provjeri ponovo".
4. Unesite bazu podataka i mail server. Oba se isprobaju prije nego što se upiše `.env` s novim ključem, čitljiv samo vlasniku. Ako u bazi već postoji firma, ništa se ne mijenja: vratite njenu staru datoteku `.env`. Baza na drugom serveru koja traži TLS: koristite naredbu ili naknadno dodajte `MYSQL_ATTR_SSL_CA` u `.env`.
5. Tabele se prave u više kratkih koraka. Ostavite stranicu otvorenu. Možete je zatvoriti u svakom trenutku i kasnije nastaviti s kodom.
6. Napravite ključeve za backup i preuzetu datoteku čuvajte u trezoru lozinki, nikada na serveru, zajedno s kopijom datoteke `.env`: bez `APP_KEY` su šifrovani podaci izgubljeni.
7. Red za cron kopirajte u panel. Stranica kaže kada se prvi put pokrenuo.
8. Unesite svoju firmu i sebe. Stranica jednom prikazuje link za postavljanje lozinke; isti link stiže e-mailom kada se cron pokrene. Ako ga izgubite, na stranici za prijavu izaberite "Zaboravili ste lozinku?".
9. Prijavite se, uključite dvofaktorsku autentifikaciju (obavezna za administratore), zatim otvorite "Provjera sistema" i pokrenite je.

Od tada je stranica zauvijek zatvorena i njena adresa je nepoznata kao svaka druga, i kada se `.env` izgubi: to govori datoteka `storage/app/installed`. Ona sa `storage/app` ide u folder novijeg izdanja i u svaki backup. Izbrišite je samo da biste počeli ispočetka s praznom bazom.

Iza TLS proxyja hostinga naknadno postavite `TRUSTED_PROXIES` u `.env` (vidi Zahtjevi). Probnih 30 dana paketa Business pokreće se na stranici Licenca.

Provjerite da `https://<host>/.env` i `https://<host>/composer.json` vraćaju 403 ili 404.

## Instalacija naredbom

Drugi način, s pristupom komandnoj liniji (SSH). Oba rade isto, a jedan odbija dok drugi radi. Naredbe se izvršavaju u folderu s datotekom `artisan`. Ako hosting PHP 8.4 zove drugačije (na primjer `php8.4`), svuda koristite to ime. Ograničenje po IP adresi ili lozinci pripada u panel hostinga; `public/.htaccess` otvara svoj folder, a ažuriranja ga zamjenjuju.

1. Raspakujte ZIP u folder izvan svakog drugog web korijena i usmjerite domenu na njegov folder `public`, nikada na sam folder.
2. Prvo pokretanje. Upisuje `.env` s generisanim ključem, čitljiv samo vama:

   ```
   php artisan projektrack:install
   ```

3. Uredite `.env`: zamijenite svaki `CHANGE-ME`. Kopiju datoteke `.env` stavite u trezor lozinki: bez `APP_KEY` su šifrovani podaci izgubljeni.
4. Drugo pokretanje, s vašim vrijednostima:

   ```
   php artisan projektrack:install --slug=acme --name="Acme d.o.o." --admin-email=admin@example.com --admin-name="First Last"
   ```

Dodajte `--trial` da biste 30 dana isprobali funkcije paketa Business (jednom po instalaciji, ništa se ne šalje).

   Zadano: bosanski, BA, BAM, Europe/Sarajevo (`--locale`, `--country`, `--currency`, `--timezone`). Ako nešto nedostaje, naredba to kaže i ništa ne mijenja.
5. Cron, svake minute. Pokreće sve pozadinske poslove, pa se bez njega ne šalje nijedan e-mail:

   ```
   * * * * * php /path/to/projektrack/artisan schedule:run >/dev/null 2>&1
   ```

6. Otvorite link iz e-maila, postavite lozinku, prijavite se i uključite dvofaktorsku autentifikaciju (obavezna za administratore).
7. Otvorite "Provjera sistema" i pokrenite je.

Log datoteke u `storage/logs` može čitati samo njihov vlasnik; `projektrack:install` i starije log datoteke uskraćuje drugim računima. Zato web server i cron moraju raditi kao isti korisnik. Ako rade kao različiti korisnici iste grupe, u `.env` postavite `LOG_PERMISSION=0660` (vrijednosti koje dopuštaju čitanje drugim računima vrijede kao 0600). Nova datoteka dobija glavnu grupu korisnika koji prvi u nju piše, zato `storage/logs` mora pripadati zajedničkoj grupi i prenositi je na nove datoteke (`chgrp <grupa> storage/logs; chmod g+s storage/logs`). Provjera sistema javlja log datoteku u koju web server ne može pisati.

Provjerite da `https://<host>/.env` i `https://<host>/composer.json` vraćaju 403 ili 404.

## Testni računar bez HTTPS-a i mail servera

Samo za računar koji nije dostupan s interneta. U `.env`:

```
APP_ENV=staging
APP_URL=http://test.localhost
MAIL_MAILER=log
LOG_LEVEL=debug
```

Preostale vrijednosti `CHANGE-ME` za mail server tada nisu bitne. Nakon što se cron jednom izvrši (`php artisan schedule:run`), link za postavljanje je u najnovijoj datoteci u `storage/logs/`. Taj dnevnik sadrži linkove za prijavu: ove vrijednosti nikada ne koristite na dostupnom serveru.

## Primjeri podataka

Na testnoj instalaciji (`APP_ENV=staging`), za praznu firmu:

```
php artisan projektrack:demo <slug>
```

Sve u njoj je sintetičko; niko se ne može prijaviti kao osoba iz primjera, a nijedna faktura se ne izdaje.

## Šta se danas može testirati

| Oblast | Stanje |
|---|---|
| Postavljanje lozinke, prijava, dvofaktorska autentifikacija, sesije, profil | spremno |
| Jezici i vlastiti izrazi (bs, en, de), zdesna nalijevo | spremno |
| Brend, postavke, svijetli i tamni prikaz | spremno |
| Ekran licence (bez licence radi kao Community) | spremno |
| Provjera sistema, revizijski zapisnik, obavještenja, API tokeni | spremno |
| Korisnici i uloge, početna ploča | spremno |
| Klijenti, projekti, ugovori, radni paketi | spremno |
| Sedmični unos vremena, odobravanje, korekcije, zaključenje mjeseca | spremno |
| Cijene sata, servisni izvještaji (PDF, CSV) | spremno |
| Fakture za izdavaoce u DE i BA, storno, uplate (PDF) | spremno; zakonske napomene mora potvrditi računovođa |
| Tajmer, XLSX, DOCX, fakture e-mailom, ZUGFeRD i XRechnung (CII, UBL) | spremno; uzorci se prije svakog izdanja provjeravaju službenim validatorima (KoSIT, veraPDF) |
| Odsustva s odobravanjem, državni praznici i kalendar tima | spremno |
| Ponude s verzijama, kalkulacija (XLSX), PDF, Word, online prihvatanje i projekat iz prihvaćene ponude | spremno |
| Troškovi s računima, odobravanje i obračun kupcu | spremno |
| Avansi | još nije izrađeno |
| Šifrovani backup i vraćanje na običnom hostingu | spremno |
| Instalacija na stranici, bez komandne linije | spremno |
| Primjer za Nginx | još nije izrađeno |

## Backup

1. `php artisan projektrack:backup:key`. Redove `BACKUP_PUBLIC_KEY` i `BACKUP_SIGNING_KEY` stavite u `.env`. Tajni ključ i ključ za provjeru stavite u trezor lozinki, nikada na server.
2. Od tada cron svake noći upisuje šifrovani, potpisani backup u `storage/backups` (čuva se 14 dana). `php artisan projektrack:backup` ga upisuje odmah. Bez `BACKUP_SIGNING_KEY` backup nije potpisan; komanda i sistemska provjera na to upozoravaju.
3. Redovno kopirajte backupe van servera, zajedno s jednom kopijom datoteke `.env`: backup je ne sadrži, a bez `APP_KEY` su šifrovane vrijednosti izgubljene.

### Niko ne može ući jer je ured dobio novu adresu

Firma može dozvoliti ulaz samo sa svojih mreža (**Administracija** > **Mreže za prijavu**). Kada joj se adresa promijeni, stavite `SIGN_IN_ADDRESSES=off` u `.env`. Tada svi ponovo mogu ući, u svakoj firmi ove instalacije. Ispravite listu, uklonite taj red i liste važe kao prije; provjera sistema dotle upozorava. Iza proxyja liste rade samo kada je baš taj proxy naveden u `TRUSTED_PROXIES`.

### Kada neko drugi zna `APP_KEY`

Napravite backup, zatim pokrenite `php artisan projektrack:key:rotate` kao korisnik kojem pripadaju datoteke. Naredba upisuje novi ključ u `.env`, stari čuva u `APP_PREVIOUS_KEYS` i iznova zapisuje svaku šifrovanu vrijednost i otiske bankovnih računa, dok ljudi rade.

- Deset minuta kasnije pokrenite je još jednom uz `--values-only`. Tako obuhvata i ono što se čuvalo u trenutku promjene.
- Ako bude prekinuta, pokrenite je ponovo: nastavlja bez još jednog novog ključa. Sve se u svakom trenutku može pročitati.
- Uz `--sign-out` svi se prijavljuju ponovo, a otvorene pozivnice i linkovi za novu lozinku prestaju važiti. Koristite to kada je `.env` bio u pogrešnim rukama.
- Stari ključ ostavite u `APP_PREVIOUS_KEYS`. Njime se provjeravaju raniji revizijski zapisnik i odobreni izvještaji o stanju.
- Kopiju nove datoteke `.env` stavite u trezor lozinki, a starije kopije čuvajte dok čuvate backupe iz tih dana: svaki backup traži `.env` svog dana.
- Naredba broji neuspjele poslove s tekstovima koje stari ključ još otvara, na primjer e-poštu koja se nije mogla poslati. Pokušajte ih ponovo uz `php artisan queue:retry all` ili uklonite sve neuspjele poslove uz `php artisan queue:flush`.
- Ako kaže da zapamćeni platioci ostaju kakvi jesu, u `APP_PREVIOUS_KEYS` nedostaje neki raniji ključ. Dodajte ga i pokrenite naredbu još jednom uz `--values-only`.
- Naredba imenuje tabele s vrijednostima koje nijedan ključ ne otvara. Unesite ih ponovo, na primjer lozinku poštanskog sandučeta.
- Pravo na brisanje podataka firme, dato naredbom `projektrack:data-reset:grant`, prestaje. Po potrebi ga dajte ponovo.
- Lozinke baze i e-pošte u `.env` ovim se ne mijenjaju. Promijenite ih kod hostinga ako je neko drugi znao datoteku.

Bez komandne linije dodajte naredbu u raspored zadataka hostinga za jedno jedino vrijeme danas, na primjer `php /path/to/projektrack/artisan projektrack:key:rotate`, i obrišite unos čim se izvrši: svako pokretanje pravi novi ključ.

Ako ste `APP_KEY` ranije promijenili ručno, stavite stari u `APP_PREVIOUS_KEYS` (odvojeno zarezom) i pokrenite naredbu uz `--values-only`. Prije 0.31 bankovni računi i zapamćeni platioci nakon takve promjene više nisu bili pronađeni; ovo to popravlja.

Sistemska provjera upozorava kada je najnoviji backup stariji od 26 sati ili nije potpisan, a na MySQL-u ili MariaDB-u kada tabela ne podržava transakcije (MyISAM): tu se neuspjelo vraćanje ili ažuriranje ne može poništiti.

Vraćanje, u praznu instalaciju iste verzije (`.env` stare, `php artisan migrate --force`, ne `projektrack:install`): `php artisan projektrack:restore <file> --key-file=<file with the secret key> --verify-key=<verify key>` (datoteka backupa, datoteka s tajnim ključem i ključ za provjeru), zatim obrišite datoteku s ključem. Vraćanje provjerava potpis prije nego što išta pročita, pa se odbija backup koji je neko drugi napisao vašim javnim ključem. Backup napravljen prije ključeva za potpis traži `--unsigned` umjesto `--verify-key`; dok je `BACKUP_SIGNING_KEY` postavljen, i `--accept-unsigned`. Revizijski zapis bilježi da li je vraćeni backup bio potpisan. Potpis pomaže samo kada je javni ključ procurio bez `.env`: ko ima `.env` (ili server), ima i ključ za potpis. Backupi Docker instalacije još nisu potpisani. Mailovi koji su bili u redu čekanja kada je backup napravljen označavaju se kao neuspjeli; pošaljite ih ponovo iz fakture. Ne na PostgreSQL. Isprobajte vraćanje jednom prije nego što se oslonite na njega.

## Arhiva izdatih faktura

Kada se izda faktura, storno ili knjižno odobrenje, njegov PDF (i XML e-fakture) čuva se nepromijenjen u `storage/app/private/invoices/<tenant id>/` sa SHA-256 hashom i posljednjim danom do kojeg se mora čuvati. Svako preuzimanje i svaki mail koristi tačno tu datoteku. Rok se računa od kraja kalendarske godine izdavanja: 8 godina za prodavca u Njemačkoj (§14b UStG, §147 AO), 10 godina u Bosni i Hercegovini (privremeno, dok računovođa ne potvrdi, BL-034), 10 godina drugdje.

- `php artisan projektrack:archive:verify` provjerava svaku sačuvanu datoteku prema njenom hashu i navodi svaku promijenjenu ili nedostajuću datoteku; izlazni kod tada nije 0. `--tenant=<slug>` provjerava jednu firmu. Pokrenite ga nakon vraćanja backupa ili preseljenja u novi folder.
- Fakture izdate prije ove verzije još nemaju sačuvanu datoteku. Provjera ih navodi kao "još nema originala" bez greške; datoteka se sačuva pri sljedećem preuzimanju.
- Projektrack nikada ne briše ove datoteke i odbija obrisati zapis prije njegovog posljednjeg dana. Firma sa sačuvanim originalima ne može se obrisati iz baze. Brisanje nakon posljednjeg dana je dokumentovan, evidentiran korak operatera, nikada automatski.
- Neka `storage/app` bude u backupu i kopirajte ga pri svakom preseljenju (vidi gore).

## Noviji ZIP

Od verzije 0.31 s MySQL-om ili MariaDB-om: **Administracija** > **Ažuriranja** > **Ažuriraj sada**, bez komandne linije. Ako ne uspije, prethodna verzija sama ponovo radi s podacima od prije. Povratak unutar 24 sata: `php artisan projektrack:update:back`; tada se gubi sve što je uneseno nakon ažuriranja. Koraci, povratak bez komandne linije i šta učiniti kad i povratak ne uspije: [uputstvo na engleskom](../plain-hosting.md#update).

Ručno, na primjer s PostgreSQL-om ili starijom verzijom od 0.31:

1. Provjerite potpisano izdanje iz starog foldera (`docs/admin/releases.md`), zatim `php artisan projektrack:backup` i kopirajte datoteku van servera.
2. `php artisan down`
3. Raspakujte novi ZIP u novi folder. Iz starog kopirajte `.env` (`cp -p`, da ostane čitljiv samo vama) i `storage/app`.
4. U novom folderu: `php artisan projektrack:install`. Migrira bazu i čuva podatke. Radi samo jedno pokretanje u isto vrijeme i odbija bazu novijeg izdanja. Za povratak na stariju verziju vratite backup; migracije nikada ne poništavajte ručno, na primjer ona za troškove zaboravlja šta je već naplaćeno, pa bi se moglo naplatiti dvaput. Prije migracije piše backup sa `projektrack:backup` u `storage/backups` i zaustavlja se ako je `BACKUP_PUBLIC_KEY` prazan ili backup ne uspije. Nakon vlastitog backupa (na PostgreSQL-u, ili dump u panelu hostinga) `--without-backup` ga preskače; to se bilježi u revizijski zapis svake firme. Dok pravi backup i migrira, noćni backup preskače svoj red. Ručni `php artisan migrate --force` ima isto zaključavanje i odbija noviju bazu; postojeću bazu s migracijama na čekanju odbija i upućuje na `projektrack:install`, tako da nijedno ažuriranje ne ide bez backupa. Za firmu koja je postojala prije modula: `php artisan projektrack:modules:enable <slug> service_reports` i isto s `invoices` (oba donose ono što im treba).
5. Usmjerite domenu i cron na novi folder.

Ako korak 4 ne uspije: vratite bazu, pokrenite `php artisan up` u starom folderu i zadržite domenu na njemu.

### Prije ažuriranja na 0.24

- **Izbrisani zadaci i komentari trajno se uklanjaju.** Od 0.24 uklanjaju se 90 dana nakon brisanja. Prvo pokretanje, u noći nakon ažuriranja, uklanja sve što je izbrisano prije više od 90 dana, ma koliko staro bilo. To se ne može poništiti. Treba li nekome još izbrisani zadatak ili komentar? Sačuvajte backup napravljen prije ažuriranja; samo tamo još postoji. Zadaci s knjiženim vremenom zadržavaju broj i naslov, ali gube opis, komentare i datoteke.
- **Novo pravo određuje ko smije dopustiti pravilima da šalju prema van.** Zove se `automation_pro.send` i važi za korake "Pošalji e-poštu" i "Pošalji drugom sistemu" Napredne automatizacije. Ažuriranje ga jednom daje svakoj ulozi koja smije upravljati pravilima, da sve radi kao i do sada. Po zadanom su to administratori i voditelji projekata: provjerite da te uloge imaju samo osobe koje smiju pisati prema van u ime firme. Uloga kojoj se kasnije oduzme ne dobija ga ponovo.

## Noćna provjera faktura

Svake noći `php artisan projektrack:invoices:check` traži praznine i duplikate u brojevima izdanih faktura, storna i knjižnih odobrenja, računajući od prvog broja svake serije i godine, te brojeve iznad posljednjeg izvučenog. Nalazi i izdane dokumente čiji sadržaj više ne odgovara hashu, čiji se broj ili iznosi razlikuju od zapečaćenog sadržaja, te dokumente koje revizijski zapis navodi, a nedostaju ili nose drugi hash. Rezultat se čuva u bazi (tabela `check_results`), pa ga čišćenje keša ne gubi, i prikazuje se u doktoru. Nalaz je kritičan: prazninu nikad ne popunjavajte ručno; vratite dokument iz sigurnosne kopije ili dokumentujte razlog. Ako provjera nije radila više od jednog dana, doktor i to prikazuje kao kritično: provjerite radi li scheduler (cron).

Gdje se koristi modul Banka, `php artisan projektrack:cash:check` svake noći provjerava i blagajničku knjigu: nijedan broj knjige ne nedostaje i svaki zaključeni mjesec i dalje kaže ono što je zaključeno. Istom komandom pokreće se i ručno. Nalaz je kritičan i vidi se u provjeri sistema; prazninu nikad ne popunjavajte ručno, vratite iz sigurnosne kopije.

## E-fakture po službenim pravilima

Prije izdavanja Projektrack provjerava e-fakturu prema shemi i vlastitim pravilima. Službena pravila EN 16931 i XRechnung traže program koji običan hosting nema. Na vlastitom serveru možete ga pokrenuti pored Projektracka; svaka faktura koja se izdaje kao e-faktura tada se provjerava i tamo, a ona koja krši službeno pravilo se ne izdaje.

1. Instalirajte Javu 11 ili noviju i preuzmite KoSIT validator 1.6.3 (`validator-1.6.3-standalone.jar`) i konfiguraciju za XRechnung od 31.08.2026. s njihovih izdanja na GitHubu (`itplr-kosit/validator` i `itplr-kosit/validator-configuration-xrechnung`). Konfiguraciju raspakujte u folder `rules`.

Prije upotrebe uporedite obje datoteke s ovim SHA-256 zbirovima (`sha256sum <datoteka>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Pokrenite ga kao poseban korisnik bez dodatnih prava, kao servis koji se vraća i nakon ponovnog pokretanja servera:

```bash
java -jar validator-1.6.3-standalone.jar -s rules/scenarios.xml -r rules -D -H 127.0.0.1 -P 8081 --disable-gui
```

3. Postavite `KOSIT_VALIDATOR_URL=http://127.0.0.1:8081` u `.env`. Bez te postavke se ništa ne mijenja, a stranica nacrta kaže da se službena pravila ne provjeravaju.

Cijela faktura ide na ovu adresu i ni na jednu drugu. Servis ne traži lozinku: neka sluša samo na ovom serveru ili u vlastitoj mreži do koje niko drugi ne može. Nikada ne upisujte adresu servisa na internetu. Provjera sistema (**Administracija** > **Provjera sistema**) kaže da li servis odgovara. Ako u 10 sekundi nema odgovora, pola minute se više ne pita, a faktura se nakon vlastitih provjera ipak može izdati; njena stranica tada kaže, samo za vašu firmu, da službena provjera nedostaje. Storna i knjižna odobrenja se ne provjeravaju tamo, pa se izdato uvijek može povući. XRechnung u obliku UBL provjerava se prema shemi u obliku CII, iz kojeg nastaje; sam UBL provjerava samo ovaj servis. Nova pravila izlaze otprilike dva puta godišnje; novi folder i dalje mora poznavati verziju XRechnung koju Projektrack piše (3.0), inače se ništa ne provjerava i fakture to kažu: zamijenite folder i ponovo pokrenite servis.

## Prijava sigurnosnih problema

Postavite `SECURITY_CONTACT` u `.env` na e-mail adresu ili vlastitu https stranicu, pa `/.well-known/security.txt` kaže onome ko nađe sigurnosni problem gdje da ga prijavi i do kada adresa vrijedi (uvijek narednih 30 dana). Ne navodi ni proizvod ni verziju. Bez te postavke adresa ne postoji, kao i svaka druga nepoznata.

## Vlastite adrese organizacija

Administrator može otvarati radni prostor na adresi vlastite domene organizacije, pod Administracija > Adresa: unese je, napravi dva unosa kod provajdera domene (TXT kao dokaz, CNAME prema ovom serveru) i odabere Provjeri sada. Tek tada adresa otvara radni prostor.

Na običnom hostingu dodajte domenu u panelu svog provajdera kao dodatnu domenu istog foldera, s certifikatom, prije ili poslije provjere. U `.env` ne treba ništa postaviti. Ako imate vlastiti web server koji certifikate pribavlja po potrebi, postavite `CERTIFICATE_KEY` na tajnu i neka pita `/certificate?key=<tajna>&domain=<adresa>`: 200 znači da, 404 znači ne.

Ako je domena neke adrese promijenila vlasnika, novi vlasnik je ne može unijeti. Oslobodite je sa `php artisan projektrack:tenant:release-address projects.example.com`.

Svakog ponedjeljka `php artisan projektrack:addresses:look` provjerava kuda vode vlastite adrese. Ako neka dva puta zaredom vodi drugdje, administratori te organizacije dobijaju obavijest, jednom. Ništa se ne uklanja samo. Zaštitna usluga ispred adrese izgleda isto i ne traži nikakvu radnju.

## Firme se registruju same (opcionalno)

Zadano je isključeno. Kada je uključeno, firma otvara svoj radni prostor na `https://<domena>/signup`. Dobija e-poruku s linkom, i tek link otvara radni prostor, na nasumičnoj adresi ispod te domene. Što niko ne potvrdi briše se nakon 24 sata.

1. Postavite `DOCTOR_OPERATOR_TENANT` na slug svog radnog prostora, da provjera sistema i licenca ostanu vaši i kada postoje drugi.
2. Izaberite zasebnu domenu, na primjer `start.example.com`, nikada adresu nekog radnog prostora. Usmjerite `start.example.com` i `*.start.example.com` na ovaj server.
3. Pribavite wildcard certifikat za `*.start.example.com` i `start.example.com` i usmjerite oboje na folder `public` aplikacije. Ako vaš provajder ne nudi wildcard, registracija tamo nije moguća.
4. Objavite svoje uslove korištenja i ugovor o obradi podataka i postavite `SIGNUP_TERMS_URL` i `SIGNUP_PROCESSING_URL` na njihove adrese. Ko se registruje mora ih prihvatiti; revizijski zapisnik radnog prostora čuva koje su adrese prihvaćene. Do tada provjera sistema upozorava.
5. Postavite `SIGNUP_DOMAIN=start.example.com`.

Tako otvoren radni prostor ima mjesta za tri aktivne osobe (`SIGNUP_PEOPLE` za nove) i module izdanja Community, i kada vaša instalacija ima licencu. Da to promijenite za jedan radni prostor:

```
php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` umjesto broja uklanja ograničenje i daje radnom prostoru module vaše licence.

Dok ima ograničen broj osoba, takav radni prostor ima mjesta za 1 GB datoteka. Za drugu veličinu postavite `UPLOAD_QUOTA_FREE_MB` u `.env`, u MB (zadano 1024). Svaki drugi radni prostor ima mjesta za 10 GB (`UPLOAD_QUOTA_TENANT_MB`, zadano 10240); više od toga ne dobija ni onaj manji.

Dnevno šalje poruke na najviše 50 adresa, u ime vaše instalacije, da stranci ne bi slali neželjenu poštu preko vašeg servera. Dnevno se otvara najviše 20 radnih prostora (`SIGNUP_PER_DAY`); provjera sistema javlja kada je ograničenje dostignuto.

## Skeniranje otpremljenih datoteka na viruse (opcionalno)

Otpremanja se ne skeniraju dok ne navedete ClamAV daemon. Običan hosting rijetko dopušta daemon na istoj mašini; koristite daemon koji sami vodite, na ovom hostu ili na drugom kojem vjerujete.

1. U `.env` postavite `UPLOAD_CLAMD` na `tcp://host:3310` ili, za daemon na istoj mašini, `unix:///path/to/clamd.ctl`. `UPLOAD_CLAMD_TIMEOUT` (sekunde, zadano 10) je vremensko ograničenje za cijelu razmjenu s daemonom. `UPLOAD_SCAN_BUDGET` (sekunde, zadano 120) je ukupno vrijeme koje smije potrošiti jedna provjera sandučeta e-faktura ili jedno pokretanje ponovnog skeniranja firme: ostatak čeka sljedeće pokretanje (e-mail ili datoteka koji su počeli završavaju se prvi).
2. U `clamd.conf` daemona postavite `AlertExceedsMax yes` i `StreamMaxLength 26M` (najmanje koliko je najveće otpremanje, 25 MB). Bez toga clamd datoteku preko svojih granica proglašava čistom, što aplikacija ne može vidjeti.
3. Daemon neka bude dostupan samo aplikaciji: clamd nema vlastitu prijavu. Ne otvarajte njegov port prema internetu.
4. Otvorite "Provjera sistema" i pokrenite je. Kada je `UPLOAD_CLAMD` postavljen, pita daemon PING i testni niz EICAR i upozorava kada ne odgovori ili ga ne nađe.

Od tada se datoteka koja je zaražena, kao i ona koju skener ne može procijeniti ili dosegnuti, odbija prije pohrane. Ranije pohranjene datoteke skeniraju se naknadno sa `php artisan projektrack:files:rescan`. Uzima 200 datoteka po firmi u jednom pokretanju (`--limit=200`) i za svaku firmu ispisuje koliko je bilo čistih, zaraženih, nedostajućih ili neprocijenjenih, te koliko datoteka ukupno ostaje neskenirano (datoteka koju skener nije mogao procijeniti ne uzima se ponovo i još se može preuzeti; provjera sistema upozorava s njihovim brojem); pokrenite ga ponovo dok javlja datoteke, i opet kasnije ako se zaustavio jer daemon nije odgovorio. Datoteka koja se nađe zaražena zaključava se, ne briše: više se ne može preuzeti ni poslati e-mailom, a revizijski zapis ima unos. Bez `UPLOAD_CLAMD` naredba odbija rad. Nije planirana u rasporedu. `php artisan projektrack:files:locked` ispisuje zaključane datoteke (oznaka, mjesto i vrsta, bez naziva). Ako je datoteka zaključana greškom, ažurirajte potpise ili ograničenja daemona i pokrenite `php artisan projektrack:files:locked --release=<id>`: datoteka se ponovo skenira i otključava samo ako je čista; to se upisuje u revizijski zapisnik. Drugog načina otključavanja nema. Zadržite `AlertExceedsMax yes` i nikada ne smanjujte ograničenja niti gasite to upozorenje da bi se datoteka otključala. Dok `UPLOAD_CLAMD` nije postavljen, provjera sistema upozorava da se datoteke pohranjuju bez provjere. Docker instalacija ima daemon kao opcionalni profil: `docs/admin/docker.md`.

## Datoteke bez zapisa

Pad između upisa otpremljene datoteke i spremanja njenog zapisa ostavlja datoteku koju nijedan zapis ne poznaje. `php artisan projektrack:files:orphans` ih ispisuje; sa `--delete` ih uklanja. Gleda samo datoteke u folderu za otpremanje `tenants/` starije od jednog dana, pa se otpremanje koje se još sprema nikada ne uzima za ostatak. Ako više od polovine tih datoteka nema zapis, baza je možda stara, prazna ili pogrešna: naredba tada ništa ne briše i to kaže, osim ako dodate `--force`. Poslije vraćanja iz backupa ni datoteke otpremljene nakon backupa nemaju zapis: pročitajte popis prije nego što brišete. Naredba nije planirana u rasporedu.

## Planirane naredbe nove u 0.16

Cron svake minute pokreće `schedule:run`, a scheduler ove dvije naredbe pokreće jednom dnevno; svaka se može pokrenuti i ručno. Druge planirane naredbe, kao noćni backup i provjera faktura, opisane su tamo gdje pripadaju. Firma s isključenim modulom se preskače, a ona koja ne uspije ne zaustavlja ostale.

| Naredba | Vrijeme | Šta radi |
|---|---|---|
| `php artisan projektrack:status-reports:prune` | 04:50 | Prazni napomene poslanih izvještaja o stanju poslije 90 dana i zamjenjuje adrese na koje su poslani poslije 365 dana. |
| `php artisan projektrack:invoices:clear-mails` | 04:55 | Briše tekst i dodatne priloge poslanih faktura nakon vremena koje je svaka firma izabrala; bez izabranog vremena ništa. |
| `php artisan projektrack:service-reports:prune` | 04:55 | Zamjenjuje adrese na koje su poslani servisni izvještaji poslije 365 dana. |
| `php artisan projektrack:quotes:reminders` | 04:40 | Pet dana prije nego što poslana ponuda istekne bez odluke obavještava osobu koja ju je kreirala i onu koja ju je poslala, jednom po verziji. Ponovno pokretanje ne šalje ništa dvaput. |

## Planirane naredbe nove u 0.24

Scheduler pokreće i ove dvije; svaka se može pokrenuti i ručno.

| Naredba | Vrijeme | Šta radi |
|---|---|---|
| `php artisan projektrack:work:prune` | svaki dan, 04:20 | Trajno uklanja zadatke i komentare izbrisane prije više od 90 dana, s njihovim datotekama. Zadaci s knjiženim vremenom zadržavaju broj i naslov. Radi i gdje je modul Zadaci isključen. |
| `php artisan projektrack:addresses:look` | ponedjeljkom, 05:10 | Provjerava vode li vlastite adrese još na ovaj server i obavještava administratore kada neka dva puta zaredom vodi drugdje. |
| `php artisan projektrack:servicedesk:clocks` (novo u 0.32) | svake minute | Obavještava onoga ko ima zahtjev servisnog centra da rok ističe ili je istekao, po jednom. Ako je server bio ugašen, računa se od trenutka kada je vrijeme isteklo. |
