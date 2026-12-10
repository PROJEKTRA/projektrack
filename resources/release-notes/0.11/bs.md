# Napomene o izdanju 0.11.3

Stanje: 09.12.2026., odobreno, još nije izdato.

0.11.3 je prvo izdanje nakon 0.9. Donosi sve što je izrađeno od tada: popravke iz 0.9.3, izdanje 0.10 i izdanje 0.11. 0.9.3 i 0.10 nisu izdati zasebno. 0.11.0, 0.11.1 i 0.11.2 su izrađeni, ali nikad izdati; 0.11.3 je 0.11.0 uz sedam popravki.

## Šta je novo u 0.11

| Oblast              | Sadržaj                                                                                                                                                                                                                               |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Ugovori             | Vrijeme se računa na ugovor koji je radni paket imao u trenutku unosa. Paket koji pređe na drugi ugovor više ne nosi svoju historiju sa sobom. Cijene, zaokruživanje, upozorenja o budžetu i servisni izvještaji slijede isto pravilo |
| Radni paketi        | Paket s podpaketima prikazuje svoje brojke i brojke zajedno sa svim paketima ispod sebe                                                                                                                                               |
| Revizijski zapisnik | Novi ekran: pregled, filteri po periodu, osobi i radnji, izvoz kao CSV ili XLSX, provjera lanca dugmetom "Provjeri sada". Dostupno i preko API-ja                                                                                     |
| Korisnici           | Ekran Korisnici prikazuje zaključanu prijavu i preostale minute. Administrator može ukinuti zaključavanje; revizijski zapisnik bilježi ko je to uradio                                                                                |
| Sesije              | Postavke > Sigurnost prikazuje vaše sesije s preglednikom, sistemom i zadnjom aktivnošću. Odjavite ih jednu po jednu                                                                                                                  |
| API tokeni          | Tokeni koji su istekli prije više od 30 dana brišu se svakog dana                                                                                                                                                                     |
| Brend               | Aplikacija za autentifikaciju prikazuje kod pod brendom vaše firme. Mailovi za novu lozinku i potvrdu e-mail adrese potpisani su vašim brendom                                                                                        |
| Zdesna nalijevo     | Razmak između menija i sadržaja u postavkama je na ispravnoj strani                                                                                                                                                                   |
| Izdanja             | Izdanja su potpisana. Ključevi izdanja i ključ licenci su u izdanju, pa se ažuriranja mogu provjeriti, a licence instalirati                                                                                                          |
| Rad sistema         | Vodič za server na `bs`, `en`, `de`: priprema iznajmljenog servera za produkciju, s produkcijskom i testnom instancom, mailom preko porta 587 i ažuriranjima                                                                          |

## Šta je novo u 0.10

| Oblast              | Sadržaj                                                                                                                                                                                                                   |
| ------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Prvi koraci         | Korake s liste prvih koraka možete preskočiti                                                                                                                                                                             |
| Radni paketi        | Vlasnik i zaduženi. Planirani trošak, s planom naspram odobrenog vremena, vrijednosti i troška                                                                                                                            |
| Zbirovi po ugovoru  | Na stranici projekta i preko API-ja: odobreno vrijeme naspram budžeta sati, naplativo vrijeme, prodajna vrijednost, trošak, fakturisano i još nefakturisano. Iznose vide samo osobe koje smiju vidjeti cijene ili fakture |
| Vrijeme             | Dnevni prikaz s tajmerom                                                                                                                                                                                                  |
| Cijene              | Ekrani za cijenu pojedinačnog unosa i za kraj radne uloge. Marža po unosu pokazuje odakle dolazi svaka cijena                                                                                                             |
| Servisni izvještaji | Predlošci izbora po radnom paketu, ugovoru i osobi projekta. Periodi sedmica i kvartal. Ugovor i budžet sati u zaglavlju. Tekstovi na arapskom. Izrada preko API-ja                                                       |
| Valuta              | Valuta projekta se zaključava čim projekat ima odobreno vrijeme, planirani trošak, iznos budžeta ili fakturu                                                                                                              |
| Rad sistema         | Docker edge način: više aplikacija na jednom serveru iza jednog zajedničkog proxyja                                                                                                                                       |

## Šta je novo iz 0.9.3

| Oblast            | Sadržaj                                                                                                                                                                                                                                                                                   |
| ----------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Korisnici         | Deaktivacija korisnika. Njihove sesije, API tokeni i podijeljeni linkovi odmah prestaju važiti                                                                                                                                                                                            |
| Vrijeme           | Ispravka kraja zaboravljenog tajmera. Zaokruživanje i oznaka naplativosti se zamrzavaju pri odobrenju. Mjesec u zaključivanju blokira odobravanja                                                                                                                                         |
| Cijene            | Cijene radnih uloga unutar cijene ugovora ili projekta, cijena po unosu, kraj radne uloge, marža po unosu                                                                                                                                                                                 |
| Fakture           | Vlastiti prefiks i početni broj. Noćna provjera praznina u brojevima i izmijenjenih dokumenata. Word kopija izdate fakture, označena kao kopija. Upozorenja kada se porezna zemlja razlikuje od adrese za fakturu ili kada je vrijeme na fakturi ispravljeno. Jezik nacrta prati klijenta |
| Djelimični storno | E-faktura vrste 381, povlačenje pogrešnog djelimičnog storna uz vlastiti razlog, status "Potpuno umanjeno" kada je cijela faktura umanjena                                                                                                                                                |
| Backup            | Backupi na običnom hostingu su potpisani. Provjera sistema upozorava na propušten ili nepotpisan backup i na tabele bez transakcija                                                                                                                                                       |
| Ažuriranja        | Nijedno ažuriranje ne ide bez backupa. Baza novijeg izdanja se odbija                                                                                                                                                                                                                     |

## Popravke

- **Prvi administrator.** Novi administrator nije mogao postaviti dvofaktorsku prijavu, pa instalacija nije bila upotrebljiva. Popravljeno.
- **Iznosi u nekim valutama.** Za neke valute preglednik je prikazivao iznose sto puta veće i pogrešno spremao unesene iznose. Popravljeno: preglednik koristi decimale koje sprema server.
- **Vrijednosti odgovaraju fakturi.** Prodajne vrijednosti se zaokružuju jednom po radnom paketu i cijeni, kao i stavka fakture.
- **Odobreni servisni izvještaji.** Izvještaj se označava kao zastario kada korekcija promijeni vrijeme koje sadrži, i nakon što je njegov radni paket premješten. Izvještaji osobe koja je napustila projekat i dalje se mogu odobriti i dobiti novu verziju.
- **Dijelovi ugovora se slažu.** Kada se vrijeme paketa ili stavke fakture podijeli na više ugovora, dijelovi uvijek daju ukupan iznos.
- **Provjera sistema.** Nema više lažnog upozorenja o nešifrovanoj vezi s bazom u Docker instalaciji.
- **Brzi unosi na SQLite.** Na običnom hostingu sa SQLite bazom dva unosa u satnicu sačuvana jedan odmah za drugim mogla su završiti greškom servera. Drugi sada čeka da prvi završi.
- **Čisti zapisi.** Kontejneri Docker instalacije pri pokretanju više ne upisuju upozorenja o vlasništvu nad datotekama u zapis.
- **Mail.** Uz `MAIL_REQUIRE_TLS=true` mail preko porta 587 odbija server koji ne nudi šifrovanje, pa lozinke i linkovi za postavljanje nikad ne putuju čitljivi.

## Sigurnost

- Zaključavanje prijave možete ukinuti samo korisnicima koji nemaju više prava od vas, a nikad sebi. Ponovljena zaključavanja i nakon ukidanja traju sve duže.
- "Provjeri sada" više ne javlja prekinut lanac dok se upisuju novi unosi.
- Provjera i izvoz revizijskog zapisnika su ograničeni: jedna provjera po firmi u isto vrijeme, najviše jedna u minuti, i ograničenja izvoza po osobi.
- Izvoz revizijskog zapisnika na webu pokreće se samo sa same stranice. Svaka ručna provjera upisuje se u revizijski zapisnik.
- Sesije na listi imenuju se ključem napravljenim samo za tu svrhu.
- Nijedan odgovor prije prijave ne otkriva softver proxyja.
- Preko API-ja prodajne vrijednosti i trošak traže opseg `rates:read`, fakturisane brojke `invoices:read`, a upis planiranog troška `rates:write`.
- Link za novu lozinku važi 60 minuta i samo jednom. Link koji je istekao ili je iskorišten to odmah kaže i nudi novi, umjesto obrasca koji onda ne uspije. Ispitivanje stranica za novu lozinku u potrazi za računima je usporeno i ograničeno.

## Prije ažuriranja

- **Backup.** Ažuriranje pravi šifrovani backup prije nego što promijeni bazu: `./projektrack update` na Dockeru, `php artisan projektrack:install` na običnom hostingu. Kopirajte backup i van servera.
- **Ugovor postojećeg vremena.** Svaki unos vremena sada pamti svoj ugovor. Ažuriranje ga popunjava za sve postojeće unose, i za odobrene, ugovorom koji njihov radni paket ima na dan ažuriranja. Ništa drugo se u unosima ne mijenja. Odobreni servisni izvještaji ostaju tačno kakvi jesu. Zbirovi po ugovoru i nove verzije izvještaja od tada računaju staro vrijeme na taj ugovor. Ako je paket promijenio ugovor prije ažuriranja, mogu se razlikovati od ranije odobrenog izvještaja.
- **Vrijeme bez ugovora** ostaje bez ugovora, i kada njegov radni paket kasnije dobije ugovor. Budžeti i upozorenja ne skaču.
- **Aplikacije za autentifikaciju.** Kodovi postavljeni ranije zadržavaju stari naziv u aplikaciji. Preimenujte unos u aplikaciji ili ponovo postavite dvofaktorsku prijavu.
- **API tokeni.** Token samo s `projects:read` više ne dobija prodajne vrijednosti, trošak ni fakturisane brojke. Gdje je potrebno, napravite token s opsegom `rates:read` ili `invoices:read`.
- **Docker.** Ažuriranje ne mijenja datoteke u `deploy/docker/`. Preuzmite ih iz provjerenog ZIP-a izdanja: zaglavlja proxyja, postavka baze i `MAIL_REQUIRE_TLS=true` su novi.
- **Obični hosting.** Dodajte `MAIL_REQUIRE_TLS=true` u `.env`.

## Poznata ograničenja

### Prije izdavanja stvarnih faktura

- **Zakonske napomene mora provjeriti računovođa.** Fakture s napomenom ostaju blokirane dok u postavkama ne potvrdite da ih je računovođa provjerio. Isto važi za tekst Word kopije i povlačenja djelimičnog storna.
- Otvorena pitanja za računovođu iz 0.9 su i dalje otvorena.
- Fiskalizacija u Federaciji BiH nije potvrđena. Može se upisati oznaka vanjskog fiskalnog sistema.
- **E-fakture se ne provjeravaju tokom rada.** Testni primjeri prolaze KoSIT i veraPDF u svakom izdanju. Svoje provjerite zvaničnim validatorima prije slanja.
- Korekcija nakon fakture još ne pravi djelimični storno iz vremena. Stranica projekta prikazuje "Previše fakturisano, za knjižno odobrenje"; djelimični storno napravite sami.

### Još nije testirano

- Istovremene izmjene istih podataka od dvije osobe testirane su samo s jednom vezom prema bazi.
- Instalacija kod stvarnog hosting provajdera, vraćanje backupa kod klijenta i edge proxy s javnim certifikatom.
- Arapske tekstove servisnih izvještaja još treba pregledati izvorni govornik.
- Test upotrebljivosti još nije održan.

### Funkcije

- Obični hosting: nema web instalacije ni automatskog ažuriranja.
- Osoba s pravom da mijenja cijenu unosa može je promijeniti i na svojim unosima. Lista za odobravanje to još ne prikazuje.
- Lista sesija radi s drajverom sesija u bazi, koji je zadan. Ostali drajveri zadržavaju "Odjavi ostale sesije".
- XLSX izvoz revizijskog zapisnika sadrži najviše 10.000 unosa. Za više koristite CSV.
- Avansne i završne fakture nisu izrađene.
- Kurs smije biti star najviše 31 dan. Ta granica nije potvrđena.
- Servisni izvještaji imaju samo ugrađene predloške.

## Još planirano

Ciljevi još nisu određeni.

| Planirano                                                                | Cilj                               |
| ------------------------------------------------------------------------ | ---------------------------------- |
| Ažuriranje jednim klikom u pregledniku, web instalacija                  | nije određeno                      |
| Učitavanje predložaka izvještaja                                         | nije određeno                      |
| Avansne i završne fakture                                                | nije određeno, potreban računovođa |
| Djelimični storno iz ispravljenog vremena                                | nije određeno, potreban računovođa |
| Kvote po ulozi, pregled poreznog slučaja, primjer podataka iz aplikacije | nije određeno                      |
| Kopija Docker backupa van servera, kao opcija pri instalaciji            | nije određeno                      |

Nije u 0.11: servisni pult, automatizacija, Gantt, mape puta, wiki, opcionalne AI funkcije, samostalna registracija, ulazne e-fakture.

## Instalacija i ažuriranje

`docs/admin/bs/plain-hosting.md`, `docs/admin/bs/docker.md` ili `docs/admin/bs/server.md`. Prvo provjerite izdanje: `docs/admin/releases.md` (na engleskom). Prvi koraci: `docs/user/bs/`.
