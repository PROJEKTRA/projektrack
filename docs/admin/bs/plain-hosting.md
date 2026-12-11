# Instalacija Projektracka na običnom hostingu

Za operatere dijeljenog ili običnog AMP hostinga (S-0925): Apache, PHP, MySQL ili MariaDB i jedan cron unos. Na serveru nema Dockera, Redisa, Composera ni Nodea. CI pri svakoj izmjeni instalira isti ZIP na ovaj način (`tests/amp/install.sh`).

## Zahtjevi

- PHP 8.4 ili noviji, za web i komandnu liniju, s ekstenzijama bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, pdo_mysql, session, sodium, tokenizer, xml, xmlreader, xmlwriter i zip. Instalacija navodi koja nedostaje.
- MySQL 8.4 ili MariaDB 11.4 s praznom bazom i računom koji u njoj smije kreirati tabele. Baza na drugom serveru se koristi preko TLS-a: u `.env` postavite `MYSQL_ATTR_SSL_CA` na CA datoteku servera baze (PostgreSQL: `DB_SSLMODE=verify-full`). Provjera sistema upozorava ako to nedostaje.
- Apache s `mod_rewrite` i `AllowOverride`. Domena mora pokazivati na podfolder (`public/`).
- Pristup komandnoj liniji (SSH) i cron unos svake minute. Web instalacija još ne postoji.
- Vlastito ime hosta (ne podfolder neke stranice) s certifikatom. Kad `APP_URL` počinje sa `https://`, aplikacija sama preusmjerava običan HTTP na HTTPS; "force HTTPS" u panelu hostinga ne smeta. Iza TLS proxyja hostinga upišite ga u `TRUSTED_PROXIES`, inače aplikacija ne zna da je veza sigurna. Provjera sistema upozorava kad se običan HTTP ne preusmjerava na HTTPS i kad stranice vode na `http://` jer proxy nije u `TRUSTED_PROXIES`.
- Račun na mail serveru. Prvi administrator dobija link za postavljanje e-mailom.

## Preuzmite ZIP

Dok ne postoji prvo potpisano izdanje, postoji **testni ZIP** (samo za testne instalacije sa sintetičkim podacima, nije potpisan): u GitHubu otvorite posljednje uspješno izvršavanje workflowa `ci` na grani `main` (događaj push, nikada pull request), dio Artifacts, `test-zip` (čuva se 14 dana). GitHub ga pakuje još jednom; prvo raspakujte vanjsku datoteku. Potpisana izdanja: `docs/admin/releases.md`.

## Instalirajte

Naredbe se izvršavaju u folderu s datotekom `artisan`. Ako hosting PHP 8.4 zove drugačije (na primjer `php8.4`), svuda koristite to ime. Ograničenje po IP adresi ili lozinci pripada u panel hostinga; `public/.htaccess` otvara svoj folder, a ažuriranja ga zamjenjuju.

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
| Provjera sistema, dnevnik revizije, obavještenja, API tokeni | spremno |
| Korisnici i uloge, početna ploča | spremno |
| Klijenti, projekti, ugovori, radni paketi | spremno |
| Sedmični unos vremena, odobravanje, korekcije, zaključenje mjeseca | spremno |
| Cijene sata, servisni izvještaji (PDF, CSV) | spremno |
| Fakture za izdavaoce u DE i BA, storno, uplate (PDF) | spremno; zakonske napomene mora potvrditi računovođa |
| Tajmer, XLSX, DOCX, fakture e-mailom, ZUGFeRD i XRechnung (CII, UBL) | spremno; još nije provjereno zvaničnim validatorima (KoSIT, veraPDF) |
| Ponude, troškovi, odsustva, avansi | još nije izrađeno |
| Šifrovani backup i vraćanje na običnom hostingu | spremno |
| Web instalacija, primjer za Nginx | još nije izrađeno |

## Backup

1. `php artisan projektrack:backup:key`. Redove `BACKUP_PUBLIC_KEY` i `BACKUP_SIGNING_KEY` stavite u `.env`. Tajni ključ i ključ za provjeru stavite u trezor lozinki, nikada na server.
2. Od tada cron svake noći upisuje šifrovani, potpisani backup u `storage/backups` (čuva se 14 dana). `php artisan projektrack:backup` ga upisuje odmah. Bez `BACKUP_SIGNING_KEY` backup nije potpisan; komanda i sistemska provjera na to upozoravaju.
3. Redovno kopirajte backupe van servera, zajedno s jednom kopijom datoteke `.env`: backup je ne sadrži, a bez `APP_KEY` su šifrovane vrijednosti izgubljene.

Sistemska provjera upozorava kada je najnoviji backup stariji od 26 sati ili nije potpisan, a na MySQL-u ili MariaDB-u kada tabela ne podržava transakcije (MyISAM): tu se neuspjelo vraćanje ili ažuriranje ne može poništiti.

Vraćanje, u praznu instalaciju iste verzije (`.env` stare, `php artisan migrate --force`, ne `projektrack:install`): `php artisan projektrack:restore <file> --key-file=<file with the secret key> --verify-key=<verify key>` (datoteka backupa, datoteka s tajnim ključem i ključ za provjeru), zatim obrišite datoteku s ključem. Vraćanje provjerava potpis prije nego što išta pročita, pa se odbija backup koji je neko drugi napisao vašim javnim ključem. Backup napravljen prije ključeva za potpis traži `--unsigned` umjesto `--verify-key`; dok je `BACKUP_SIGNING_KEY` postavljen, i `--accept-unsigned`. Revizijski zapis bilježi da li je vraćeni backup bio potpisan. Potpis pomaže samo kada je javni ključ procurio bez `.env`: ko ima `.env` (ili server), ima i ključ za potpis. Backupi Docker instalacije još nisu potpisani. Mailovi koji su bili u redu čekanja kada je backup napravljen označavaju se kao neuspjeli; pošaljite ih ponovo iz fakture. Ne na PostgreSQL. Isprobajte vraćanje jednom prije nego što se oslonite na njega.

## Arhiva izdatih faktura

Kada se izda faktura, storno ili knjižno odobrenje, njegov PDF (i XML e-fakture) čuva se nepromijenjen u `storage/app/private/invoices/<tenant id>/` sa SHA-256 hashom i posljednjim danom do kojeg se mora čuvati. Svako preuzimanje i svaki mail koristi tačno tu datoteku. Rok se računa od kraja kalendarske godine izdavanja: 8 godina za prodavca u Njemačkoj (§14b UStG, §147 AO), 10 godina u Bosni i Hercegovini (privremeno, dok računovođa ne potvrdi, BL-034), 10 godina drugdje.

- `php artisan projektrack:archive:verify` provjerava svaku sačuvanu datoteku prema njenom hashu i navodi svaku promijenjenu ili nedostajuću datoteku; izlazni kod tada nije 0. `--tenant=<slug>` provjerava jednu firmu. Pokrenite ga nakon vraćanja backupa ili preseljenja u novi folder.
- Fakture izdate prije ove verzije još nemaju sačuvanu datoteku. Provjera ih navodi kao "još nema originala" bez greške; datoteka se sačuva pri sljedećem preuzimanju.
- Projektrack nikada ne briše ove datoteke i odbija obrisati zapis prije njegovog posljednjeg dana. Firma sa sačuvanim originalima ne može se obrisati iz baze. Brisanje nakon posljednjeg dana je dokumentovan, evidentiran korak operatera, nikada automatski.
- Neka `storage/app` bude u backupu i kopirajte ga pri svakom preseljenju (vidi gore).

## Noviji ZIP

Na običnom hostingu još nema automatskog ažuriranja.

1. Provjerite potpisano izdanje iz starog foldera (`docs/admin/releases.md`), zatim `php artisan projektrack:backup` i kopirajte datoteku van servera.
2. `php artisan down`
3. Raspakujte novi ZIP u novi folder. Iz starog kopirajte `.env` (`cp -p`, da ostane čitljiv samo vama) i `storage/app`.
4. U novom folderu: `php artisan projektrack:install`. Migrira bazu i čuva podatke. Radi samo jedno pokretanje u isto vrijeme i odbija bazu novijeg izdanja. Prije migracije piše backup sa `projektrack:backup` u `storage/backups` i zaustavlja se ako je `BACKUP_PUBLIC_KEY` prazan ili backup ne uspije. Nakon vlastitog backupa (na PostgreSQL-u, ili dump u panelu hostinga) `--without-backup` ga preskače; to se bilježi u revizijski zapis svake firme. Dok pravi backup i migrira, noćni backup preskače svoj red. Ručni `php artisan migrate --force` ima isto zaključavanje i odbija noviju bazu; postojeću bazu s migracijama na čekanju odbija i upućuje na `projektrack:install`, tako da nijedno ažuriranje ne ide bez backupa. Za firmu koja je postojala prije modula: `php artisan projektrack:modules:enable <slug> service_reports` i isto s `invoices` (oba donose ono što im treba).
5. Usmjerite domenu i cron na novi folder.

Ako korak 4 ne uspije: vratite bazu, pokrenite `php artisan up` u starom folderu i zadržite domenu na njemu.

## Noćna provjera faktura

Svake noći `php artisan projektrack:invoices:check` traži praznine i duplikate u brojevima izdanih faktura, storna i djelimičnih storna, te izdane dokumente čiji sadržaj više ne odgovara hashu. Rezultat se prikazuje u doktoru. Nalaz je kritičan: prazninu nikad ne popunjavajte ručno; vratite dokument iz sigurnosne kopije ili dokumentujte razlog.
