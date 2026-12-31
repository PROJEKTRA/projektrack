# Brzi početak: administrator

Postavite firmu u jednom navratu. Instalacija i ažuriranje: `docs/admin/plain-hosting.md`. Vaša uloga zahtijeva dvofaktorsku autentifikaciju: vidi brzi početak za zaposlenika. Neki ekrani prvo traže kod iz aplikacije za autentifikaciju. Svaki kod vrijedi jednom; bez telefona koristite kod za oporavak.

<!-- help: admin/Users -->
## Korisnici i uloge

1. Otvorite **Korisnici** i izaberite **Pozovi**.
2. Upišite **Ime** i **E-mail**, izaberite jednu ili više **Uloga**. Sa **Dodaj projekat** osoba je odmah član projekta, s ulogom koju izaberete; vidite projekte čije članove uređujete. Zatim **Pošalji pozivnicu**. Mail navodi uloge i projekte.
3. Osoba dobija e-mail s linkom za postavljanje lozinke. Link važi 7 dana. Ako ga osoba nije iskoristila na vrijeme, izaberite **Pošalji pozivnicu ponovo**. Ako mail ne stigne, izaberite **Postavi lozinku**: račun je odmah aktivan, a lozinku osobi dajete lično ili telefonom, nikada mailom. Pri prvoj prijavi osoba mora odabrati vlastitu lozinku.
4. Provjerite kolonu **Drugi faktor**. Obavezan je za uloge **Administrator**, **Kontroler** i **Porezni savjetnik**. Ako osoba izgubi ili zamijeni telefon, izaberite **Resetuj dvofaktorsku**: osoba se odjavljuje svuda, dobija obavijest mailom i pri sljedećoj prijavi ponovo postavlja drugi faktor.
5. Kasnije koristite **Uredi**: ime, e-mail i uloge. Stara adresa dobija obavijest o promjeni. Vlastite podatke mijenjate u Postavkama, a posljednji administrator zadržava ulogu.
8. Kada neko ode, izaberite **Deaktiviraj** i potvrdite. Osoba se više ne može prijaviti; otvorene sesije, API tokeni i dijeljeni linkovi osobe odmah prestaju važiti. Podaci ostaju, a licenca osobu više ne broji. **Ponovo aktiviraj** to poništava. Ne možete deaktivirati sebe, posljednjeg administratora ni nekoga čije uloge imaju više od vaših.

| Uloga | Za |
|---|---|
| Administrator | Sve u firmi |
| Kontroler | Klijenti, ugovori, cijene, zaključenje mjeseca, fakture |
| Voditelj projekata | Kreiranje projekata, klijenti (pregled) i njihovi kontakti |
| Zaposlenik | Knjiženje vlastitog vremena |
| Servisni agent | Zadaci svih projekata, vlastito vrijeme, klijenti (pregled) |
| Vlasnik proizvoda | Planiranje zadataka u svim projektima, vlastito vrijeme |
| Vanjski saradnik | Knjiženje vlastitog vremena |
| Porezni savjetnik (samo čitanje) | Vanjski porezni savjetnik: fakture, njihov izvoz i izvodi otvorenih stavki, banka s prilozima i blagajnom te primljene e-fakture. Ne pravi i ne mijenja ništa. Troškovi zaposlenika nisu uključeni. Osoba se broji kao puni korisnik |

Odobravanje i servisni izvještaji dolaze s ulogom u projektu, ne s ulogom ovdje.

Više osoba odjednom? Izaberite **Pozovi s liste**.

1. Pripremite CSV datoteku ili tabelu (XLSX) s naslovima **Ime**, **E-mail** i **Uloge** u prvom redu, najviše 200 redova i 2 MB. Više uloga u jednoj ćeliji odvojite zarezom.
2. Izaberite datoteku, zatim **Provjeri datoteku**. Svaki red pokazuje **Biće pozvan/a**, **Već postoji** ili **Pogrešno**, uz razlog. Još se ništa ne šalje.
3. Izaberite dugme s brojem, na primjer **Pozovi 12 osoba**. Potvrdite svojim kodom i ponovo izaberite dugme. E-mailovi se šalju jedan za drugim.

Pogrešni redovi i osobe koje već postoje se izostavljaju. Ispravite ih i pošaljite istu datoteku ponovo: niko ne dobija drugi e-mail. Red s ulogom koja ima više prava od vaših je pogrešan. Ako vaš plan nema dovoljno mjesta, niko se ne poziva, a stranica kaže koliko mjesta nedostaje. Datoteka ne sadrži projekte: osobe dodajte u tim na samom projektu.

Trebate nekoga za projekat? Pod **Više** izaberite **Vještine i jezici** i zabilježite šta osoba zna i koje jezike govori. Polje **Ime, adresa, vještina ili jezik** iznad liste je zatim pronalazi po tome. Osoba vidi unose na svom profilu, a dio su i izvoza njenih podataka. Bilježite samo ono što posao traži.

Pod **Više** > **Prvi i posljednji dan** unesite od kada do kada je osoba u firmi. Radni sati se računaju samo između tih dana, na primjer u satima sprinta: ako je prvi dan srijeda, sedmica ima tri dana. Prazan dan znači da nije poznat. Račun ostaje otvoren i poslije posljednjeg dana; deaktivirajte i njega. Oba dana vidi samo onaj ko upravlja korisnicima, a dio su izvoza podataka osobe. Prekovremeni sati se računaju kao i prije.

Ako se uređaj izgubi, **Ukloni pristupne ključeve** pod **Više** ukida prijavu svim pristupnim ključevima osobe. Isto radi i poništavanje dvofaktorske autentifikacije.

<!-- help: admin/Departments -->
## Odjeli

Pod **Korisnici** > **Odjeli** grupišete ljude, na primjer „Dizajn“ sa šest osoba i voditeljem. Osoba je najviše u jednom odjelu: ko je izabran iz drugog, prelazi ovamo.

Zatim jedan odjel možete gledati pod **Korisnici**, u kalendaru tima i pod **Odsustva > Radni sati (plan)**. Tu ljudi stoje jedan ispod drugog s planom, knjiženim i prekovremenim satima u godini; klik na ime otvara osobu.

Odjel nikome ne daje prava: šta neko smije vidjeti i uraditi, određuju uloge. Jedini izuzetak je voditelj: on smije vidjeti iskorištenost svog tima ako je firma prikazuje. Zato niko ne može sebe postaviti za voditelja ako već nema pravo da vidi iskorištenost drugih. U kalendaru tima nude se samo odjeli u kojima je neko koga smijete vidjeti; ko tamo vidi kolegu, može saznati i njegov odjel, pa naziv odjela ne treba odavati ništa povjerljivo. Kad obrišete odjel, njegovi ljudi ostaju, bez odjela.

<!-- help: admin/Roles admin/Role -->
## Uloge i prava

Otvorite **Uloge i prava**. Svaka uloga pokazuje čemu služi, koliko ljudi je ima i traži li drugi faktor. **Sve uloge jedna pored druge** pokazuje prava kao tabelu.

1. Otvorite ulogu. Svako pravo ima objašnjenje, a oznaka pored njega kaže zašto je osjetljivo, na primjer **Novac** ili **Izlazi iz firme**. Prava koja otvaraju cijene, troškove i iznose stoje prva.
2. Označite ili uklonite prava. Traka na dnu pokazuje šta dajete, a šta oduzimate. **Sačuvaj izmjene** važi od sljedećeg klika svih s tom ulogom.
3. Treba vam nešto drugo? Izaberite **Kopiraj**, upišite naziv i promijenite prava. Vlastitu ulogu brišete kada je niko više nema. Uloge koje su došle s programom ostaju.
4. **Pogledaj kao** pokazuje program onako kako ga vidi ta uloga. Isto dugme stoji u **Korisnici** pored svake osobe i tada važe i njeni projekti. Dok gledate, ništa se ne može promijeniti. Stranice o vama, kao sati, odsustva i poruke, ostaju vaše. Odobravanja prikazuju ono što i inače smijete vidjeti. **Završi pregled** vraća vaša prava.

Možete dati samo pravo koje imate i sami. Administrator može dati svako. Uloge u projektima su na istoj stranici i važe samo u projektu u kojem ih neko ima. Šta je ko promijenio i ko je gledao kao ko, stoji u revizijskom zapisniku.

Programi koriste `/api/v1/roles` i `/api/v1/project-roles`, s tokenom za područje `core:people`. Takav token važi najviše 30 dana.

<!-- help: admin/PersonData -->
## Podaci osobe i osoba koja je otišla

Otvorite **Korisnici** i pored osobe izaberite **Podaci**. Za to trebate pravo za zahtjeve o zaštiti podataka (`core.data_requests.manage`), svoju lozinku i kod.

1. Neko pita šta o njemu čuvate? Izaberite **Preuzmi datoteku**. ZIP sadrži po jednu čitljivu datoteku za svako područje: račun, vrijeme, odsustva, troškovi, zadaci i drugo. Sadrži i napomene odsustava i bankovni račun, zato ga dajte samo toj osobi. U njemu su i podaci isključenih modula.
2. Neko je otišao, a želite zadržati samo ono što traži zakon? Prvo deaktivirajte osobu. Stranica zatim navodi šta se briše, šta ostaje bez imena i šta ostaje kako je izdano.
3. Nešto je još otvoreno, na primjer vrijeme koje nije odobreno ili trošak koji nije vraćen? Stranica to navodi. Prvo to završite.
4. Upišite ime osobe i izaberite **Ukloni ime zauvijek**. Liste zatim pokazuju "Bivša osoba" i broj. Sati se i dalje računaju u projektima, izvještajima i fakturama.

To se ne može poništiti. Izdate fakture, odobreni servisni izvještaji i potpisi ostaju kakvi jesu, s imenom koje je na njima odštampano. Ime može stajati i u tekstovima koje su napisali drugi, i u sigurnosnim kopijama dok ih ne zamijene novije. Imena se čuvaju 10 godina, do kraja kalendarske godine nakon odlaska; broj godina mijenjate u **Postavke**. Ranije uklanjanje traži razlog koji ostaje u reviziji. Pitajte svog računovođu koliko dugo vaša država traži ime uz radno vrijeme i troškove.

<!-- help: admin/ContactData -->
## Podaci vanjske osobe

Kontakt klijenta pita šta o njemu čuvate ili želi da ga uklonite? Tražite po adresi e-pošte; svejedno je ima li kontakt nalog u portalu za klijente. Otvorite **Korisnici** i izaberite **Podaci vanjske osobe**. Za to trebate pravo za zahtjeve o zaštiti podataka (`core.data_requests.manage`) i potvrdu identiteta.

1. Popunite polje **Adresa e-pošte osobe** i izaberite **Traži**. Stranica po područjima pokazuje šta je sačuvano pod tom adresom.
2. Izaberite **Preuzmi datoteku** za ZIP s po jednom čitljivom datotekom za svako područje. Dajte ga samo toj osobi.
3. Izaberite **Ukloni trajno** i potvrdite. Ovdje se kod traži svaki put.

- Šta se uklanja: kontakt kod klijenata, te adresa na linkovima, izvještajima o statusu i ponudama iz kojih nije bilo ništa. Iz ponude nije bilo ništa kad nijedna verzija nije prihvaćena, a sve su odbijene ili istekle prije više od 90 dana. Otvoreni linkovi za tu adresu prestaju važiti. U automatizaciji se adresa i puno ime uklanjaju iz dnevnika pravila, iz pitanja za odobrenje i iz onoga što se čuva za isprobavanje pravila; pravilo koje još čeka s tim imenom stane.
- Šta ostaje kao dokaz: kome su poslane fakture, opomene i otvorene ili prihvaćene ponude, s njihovim linkovima, od koga je traženo odobrenje i šta je potpisano.
- Iz portala za klijente uklanjaju se i nalog, poruke, odgovori i datoteke te osobe, te adresa na e-mailovima. Zahtjevi ostaju pod svojim brojem, s oznakom "Bivši kontakt" i evidentiranim vremenom. Odgovori vašeg tima i bilješke ostaju. U vremenu koje je već predato naslov može i dalje stajati u tekstu, a time i na servisnim izvještajima i na stavkama faktura; ostaju i datoteke koje je neko kopirao u zadatak. U datoteci za tu osobu poslane datoteke su navedene samo po nazivu.
- Ako umjesto toga uklonite ime kontakta s nalogom pod **Korisnici**, stranica te osobe kaže isto, i da kontakt kod klijenta ostaje. Njega uklonite ovdje.
- Prije uklanjanja stranica vas upozori kad bi klijent ostao bez ikoga ko prima fakture, kad je privatna osoba i sama klijent i kad adresu koristi neko iz vaše firme. Korisnički račun osobe iz vaše firme se ne dira. Za portal navodi zahtjeve koji su još otvoreni i odgovore u kojima stoji ime: pročitajte ih i po potrebi uklonite tekst.

Uklanjanje se ne može poništiti. Ime i dalje može stajati na dokumentima, u tekstovima i u sigurnosnim kopijama. Ako osoba koristi više adresa, potražite svaku. Adresa ne stoji ni u adresi stranice ni u revizijskom zapisniku; zapisnik čuva ko je to uradio, kada, koliko je zapisa bilo u kojem području i brojeve klijenata.

Programi koriste `POST /api/v1/outside-people/data` i `POST /api/v1/outside-people/remove`, s tokenom za područje `core:privacy`.

<!-- help: admin/Settings -->
## Postavke

1. Otvorite **Postavke** u glavnom meniju. Svaka grupa ima svoje dugme **Sačuvaj**.
2. Pod **Opće** postavite **Jezik organizacije**, **Regionalni format** i **Vremensku zonu**.
3. Pod **Praćenje vremena** postavite **Opis obavezan od (minuta)** (0 isključuje pravilo) i **Upozori od (minuta dnevno)**. Pod **Projekti** postavite **Zaokruži na (minuta)** i **Najmanje knjiženje (minuta)**: važe gdje ni ugovor ni klijent ne kažu drugačije.
4. Pod **Klijenti** postavite **Rok plaćanja novih klijenata (dana)**. Upisuje se pri dodavanju klijenta; postojeći klijenti zadržavaju svoj rok.
5. Pod **Klijenti** uključujete i **Provjera PDV brojeva u javnom registru**. Na početku je isključena i tada se nijedan registar ne kontaktira. Kada je uključena i neko kod klijenta izabere **Provjeri sada**, PDV broj klijenta šalje se registru Evropske komisije (VIES), zajedno s vašim ako je iz zemlje EU. Ako je vaš PDV broj njemački, umjesto toga pita se njemački Savezni centralni porezni ured, a tamo se šalju i naziv i adresa klijenta. Bez tog klika ništa se ne šalje.
6. Radite sami u firmi? Pod **Opće** uključite **Sam odobravam svoje vrijeme i troškove**. Što pošaljete, odmah je odobreno i može se fakturisati, a revizijski zapisnik bilježi da niko drugi nije pregledao. Kada u firmu dođe druga osoba koja može odobravati, postavka se sama isključi i dobijate obavijest; već odobreno ostaje odobreno.

<!-- help: admin/Settings -->
## Potvrda identiteta

Zaštićene stranice traže kod iz aplikacije za autentifikaciju ili rezervni kod (bez dvostruke prijave: vašu lozinku).

- Prijava kodom, rezervnim kodom ili pristupnim ključem računa se kao potvrda. Prijava samo lozinkom ili nalogom drugog pružaoca koji ovdje ne traži kod ne računa se.
- Jedna potvrda otvara sve zaštićene stranice na 15 minuta. Svaka zaštićena radnja pokreće vrijeme iznova, ali nikad duže od 60 minuta od potvrde; tada se potvrda traži ponovo.
- Trajanje mijenjate u **Postavke**, pod **Opće** polje **Potvrda vrijedi (minuta)** (od 5 do 60), pa **Sačuvaj**. Za duže trajanje prvo se traži potvrda.
- Osjetljive radnje traže potvrdu svaki put, ma koliko nedavno ste se prijavili ili potvrdili: storniranje, knjižno odobrenje i ispravka fakture te promjena broja fiskalnog računa nakon izdavanja; svaka izmjena korisnika, njihovih uloga i dvostruke prijave; uklanjanje podataka vanjske osobe; novi API tokeni; konekcije, pružaoci prijave, aplikacije, webhookovi, adresa za chat, postavke, modeli i namjene AI, sanduče za e-fakture i konekcije automatizacije; nova tajna u postavkama; vaš račun za povrat troškova; brisanje potencijalnog klijenta; stranice za brisanje podataka. Jedna potvrda vrijedi za jednu takvu radnju. Ako se pitanje otvori preko obrasca, potvrdite i ponovo pritisnite dugme.
- Izdavanje faktura i pozivanje osoba traže potvrdu jednom: poslije prve radnje 5 minuta nastavljate istu radnju bez novog koda. Poziv uvijek pita kada daje projekte ili ulogu s većom težinom: onu koja traži dvostruku prijavu ili se tiče novca, sigurnosti ili nečega konačnog. Isto važi za poziv iz spiska i ponovo poslan poziv.
- Odmah poslije prijave potvrdu jednom ipak traže: **Sigurnost** u vlastitim postavkama, otvaranje podataka osobe, odobravanje servisnog izvještaja i odluka druge osobe o fakturi ili ponudi.
- Svaka potvrda i svako trajanje koje ona otvori upisani su u revizijski zapisnik.

<!-- help: admin/Settings -->
## Postavke faktura

1. Pod **Fakture** upišite **Pravni naziv na fakturama**, **Ulicu i broj**, **Poštanski broj** i **Grad**.
2. Upišite **Porezni broj** ili **PDV broj** i izaberite **PDV status**.
3. Upišite **Banku**, **IBAN** i **BIC**.
4. Za e-fakture popunite **Kontakt osoba (e-fakture)**, **Telefon (e-fakture)** i **E-mail (e-fakture)**.
5. Neka računovođa provjeri zakonske napomene. Tek tada uključite **Zakonske napomene potvrdio računovođa**. Bez toga se ne može izdati faktura s napomenom, na primjer prijenos porezne obaveze.
6. Izaberite **Sačuvaj**. Brojevi faktura se dodjeljuju bez praznina po godini. Prefiks, prvi broj i oblik možete podesiti ovdje.

<!-- help: admin/Languages admin/Strings admin/Brand -->
## Jezici i brend

1. Otvorite **Jezici**. Pod radnjama izaberite **Aktiviraj** ili **Deaktiviraj**.
2. Za vlastite izraze izaberite **Uredi tekstove**. Zadržite polja u vitičastim zagradama.
3. Treba vam drugi jezik? Izaberite **Kopiraj jezik**, zatim **Izvezi**, prevedite i **Uvezi**.
4. Otvorite **Brend**. Postavite **Naziv proizvoda**, **Ime pošiljaoca e-maila**, **Logo**, **Ikonu kartice preglednika** i **Primarnu boju**, zatim **Sačuvaj**. Ikona je zasebna kvadratna slika, pa je široki logo ne kvari; bez nje kartica pokazuje logo.

Pod **Vlastite adrese** unesite **Impresum**, **Privatnost** i **Uslove korištenja**, samo s https. Stoje na dnu prijave i svake stranice koju klijent otvori preko linka, te u meniju svake osobe. **Pomoć** prima adresu s https ili e-mail adresu i stoji u pomoći programa. Što ostavite prazno, ne prikazuje se.

S licencom izdanja Enterprise, ili licencom s dodatkom za to, možete isključiti **Prikaži red o proizvođaču**. Kad licenca istekne, red se vraća. **O aplikaciji** uvijek pokazuje licence programa i njegovih dijelova, u svakom izdanju.

Français, Español, العربية i فارسی nose oznaku **Pregled**: mašinski su prevedeni i još nisu provjereni. Aktivirajte jedan i osobe ga mogu izabrati u svom profilu. Ne može biti jezik organizacije, a dokumenti za klijente ga nikad ne koriste. Tekstovi koje promijenite pod **Uredi tekstove** koriste se odmah. Izvozi za računovodstvo, datoteka za banku i ono što šalju pravila tada koriste jezik organizacije. Za vlastitu verziju za osobe kopirajte pregled kao regionalni jezik, na primjer `fr-FR`; za organizaciju i njene dokumente i takva kopija važi kao pregled.

Datume u drugom kalendaru ili brojeve drugim ciframa bira svaka osoba za sebe: **Postavke** > **Profil** > **Regionalni format**. Organizacija može izabrati samo cifre.

Zakonske napomene na fakturama: među tekstovima jezika potražite `legal_notice` i izmijenite rečenicu. Svaki porezni slučaj ima svoju rečenicu, a za izmjenu je potrebno pravo izmjene zakonskih napomena. Nove fakture je koriste, izdate zadržavaju svoj tekst. Svaku izmjenu neka potvrdi vaš računovođa.

Bočna traka je tamna. Ako je i vaš logo taman, označite **Svijetla pozadina iza loga**. **Logo na bočnoj traci** odmah pokazuje kako izgleda, i s datotekom koju ste upravo izabrali. Dokumenti se ne mijenjaju.

<!-- help: ServiceReports::Templates -->
## Word obrasci za servisne izvještaje

Klijent želi servisni izvještaj u svom obliku? Otvorite **Servisni izvještaji** i izaberite **Word obrasci**. Potrebno je pravo za izmjenu postavki firme.

1. Pod **Počnite od obrasca koji radi** izaberite jezik i **Preuzmi obrazac**.
2. Izmijenite ga u programu za tekst: logo, fontove, tekst, zaglavlje i podnožje. Slike umetnite kao PNG ili JPEG; crteži u formatu SVG se ne primaju. Oznake za podatke, na primjer `${number}`, ostavite kakve jesu. Spisak na kraju stranice kaže šta koja znači i koje su obavezne.
3. `${rows}`, `${sums}` i `${signature}` trebaju svako svoj red. Program tu stavlja svoje tabele, pa svaka datoteka sadrži isto.
4. Pod **Učitaj obrazac** izaberite datoteku, zatim klijenta i jezik, ili sve. Izaberite **Sačuvaj obrazac**.
5. Izaberite **Primjer** i pogledajte datoteku s izmišljenim podacima prije nego što sljedeći izvještaj ode.

Izvještaj uzima najbliži obrazac: svog klijenta na svom jeziku, zatim obrazac klijenta, jezika i na kraju onaj za sve. Novi zamjenjuje stari za isti izbor. Odobreni izvještaji zadržavaju svoje datoteke, i kad obrazac promijenite ili uklonite.

Programi za tekst ponekad ostave u datoteci dijelove na koje ništa u dokumentu ne upućuje, na primjer iz starije verzije. Stranica kaže koliko ih ima. Nijedan izvještaj ih ne izdaje, ni iz obrasca koji ste ranije učitali.

Obrazac važi samo za DOCX datoteku. PDF zadržava izgled programa, a e-mailom se šalje upravo PDF. Izvještaj o jednoj osobi nikad ne koristi obrazac.

Odbijaju se datoteke s makroima, komentarima ili praćenim izmjenama, sa skrivenim tekstom (i u fusnotama ili skrivenim stilom), s tekstom u isključenom zaglavlju ili podnožju, sa slikama ili poljima koja se uzimaju s drugog mjesta i datoteke veće od 5 MB. Poruka kaže šta treba izmijeniti.

<!-- help: admin/License Licensing::Orders Licensing::Order -->
## Licenca

1. Otvorite **Licenca**. Bez licence instalacija radi kao **Community**, bez ograničenja broja korisnika ili vremena.
2. Za licencu pošaljite **ID instance** davaocu licence.
3. Izaberite **Datoteku licence** ili zalijepite **Tekst licence**, zatim **Instaliraj licencu**. Provjerava se bez veze s internetom.
4. Ako Business želite prvo isprobati, izaberite **Pokreni 30 dana**. To je moguće jednom po instalaciji; nakon toga se funkcije paketa Business mogu samo čitati, a vaši podaci ostaju.
5. Za više korisnika izaberite **Dodaj korisnike**: pošaljite tekst davaocu licence, zatim instalirajte novu datoteku licence.

**Prodaja licenci** (samo na instalaciji davaoca licence): **Nova narudžba** pravi nacrt fakture. Na narudžbi **Dodaj korisnike** i **Produži sada** prave sljedeći nacrt; licenca se mijenja kad je plaćen.

<!-- help: admin/Doctor -->
## Provjera sistema

1. Otvorite **Provjera sistema** i izaberite **Provjeri sada**.
2. Nakon minute ponovo učitajte stranicu. Prvo riješite **Kritično**, zatim **Upozorenje**. Uz svaki problem stoji šta uraditi.

**Licenca** i **Provjera sistema** vide se samo administratorima firme koja upravlja instalacijom.

<!-- help: admin/Updates -->
## Ažuriranja

Vidi se samo administratorima firme koja upravlja instalacijom.

1. Otvorite **Ažuriranja**. Stranica prikazuje verziju koja radi, a ako je traženje uključeno, i novije verzije i sigurnosna obavještenja.
2. Preuzmite ZIP nove verzije sa `SHA256SUMS` i `SHA256SUMS.sig`. Sve tri datoteke stavite u folder `storage/releases` pomoću upravitelja datotekama kod vašeg hosta. Ne mijenjajte im naziv.
3. Izaberite **Provjeri**. Rezultat se pojavljuje nakon minute: da li je izdanje potpisao proizvođač, šta nedostaje na serveru, koliko traje ažuriranje i šta mijenja.
4. Ako još nema ključa za sigurnosne kopije, izaberite **Napravi ključ za sigurnosne kopije** i sačuvajte datoteku van servera. Vidite je samo jednom.
5. Izaberite **Ažuriraj sada** i unesite lozinku. Ostavite stranicu otvorenu. Stranice se za sve zatvaraju na nekoliko minuta, a zatim radi nova verzija.
6. Ako je sve u redu, izaberite **Sve je u redu: izbriši povratak**. Nakon 24 sata to se dešava samo.

Ako nešto ne uspije, prethodna verzija sama ponovo radi sa podacima od prije, a vi dobijate e-mail.

**Ručno**, na primjer sa PostgreSQL:

1. Napravite sigurnosnu kopiju i kopirajte je sa servera: `php artisan projektrack:backup`
2. Zatvorite stranice: `php artisan down`
3. Raspakujte ZIP u novi folder. Iz starog kopirajte `.env` i `storage/app`.
4. U novom folderu: `php artisan projektrack:install`
5. Domenu i planer usmjerite na novi folder.

Ako korak 4 ne uspije, vratite bazu iz sigurnosne kopije i u starom folderu pokrenite `php artisan up`.

<!-- help: Absences::Manage Absences::Approvals Absences::WorkingTime Absences::Overtime Absences::UsualTimes -->
## Odsustva

1. U **Admin > Moduli** uključite **Odsustva**. U vođenom podešavanju ili preko **Praznici i uobičajena sedmica** u **Odsustva > Dani odmora i praznici** izaberite praznike firme i sate uobičajene sedmice. Dane odmora u godini upišite u **Admin > Postavke**.
2. U **Odsustva > Dani odmora i praznici** upišite dane pojedine osobe, dane iz prošle godine i druge praznike ako ih ima.
3. Uobičajena sedmica je plan za sve koji nemaju vlastito radno vrijeme. Oboje važi od jednog dana: sati predati prije njega i zaključani mjeseci zadržavaju svoj plan. Odsustva poslije tog dana broje se iznova, a koga se tiče, dobija obavijest.
4. Dane koje vlada proglasi neradnim dodajte pod **Neradni dani firme**. U Federaciji BiH dan poslije Nove godine ili Praznika rada dodaje se sam ako je jedan od ta dva dana nedjelja; drugi praznici se ne prenose.

Regiju praznika izaberite u **Praznici i uobičajena sedmica**: Federacija Bosne i Hercegovine, Republika Srpska, jedna od 16 njemačkih saveznih zemalja (uz poseban izbor za Augsburg, katolička mjesta Bavarske te mjesta s Tijelovom u Saskoj i Tiringiji; općina zna u šta spada), Sjedinjene Države (savezni, Kalifornija, Florida, Illinois, Massachusetts, New Jersey, New York, Pennsylvania, Teksas ili Washington) ili **Bez praznika**. Na vrijeme u praznike te regije ide i praznični dodatak tamo gdje je dogovoren: pogledajte svoje cijene kad sa saveznih praznika SAD pređete na jednu državu. Za jednu osobu koja radi drugdje izaberite njene vlastite pod **Praznici** u **Odsustva > Dani odmora i praznici** > **Uredi**; **Kao firma** zadržava izbor firme. Tabele sadrže dane koje navodi zakon. U Republici Srpskoj dan poslije Nove godine ili Praznika rada dodaje se ako je drugi od ta dva dana nedjelja. Drugi vjerski praznici i praznici drugih gradova nisu u tabelama: upišite ih pod **Neradni dani firme**. Računaju se za odsustva, ali ne daju doplatu za praznik.

Odobravaju osobe s pravom `absences.approve` u ulozi na nivou firme, po zadanom administratori i kontroleri. Vođenje projekta nije dovoljno. One otvaraju **Odsustva** > **Za odobriti**, označe zahtjeve i kliknu **Odobri**, ili upišu razlog i kliknu **Odbij**. O njihovom odsustvu odlučuje neko drugi. Odsustvo koje je počelo otkazuje se u **Tim**: kliknite na dan te osobe i upišite razlog.

Da jedna osoba odlučuje za drugu, pod **Odsustva > Dani odmora i praznici** > **Uredi** izaberite **Ko odobrava**. Ta osoba ne treba drugo pravo. Dok je odsutna, odlučuje i zamjena iz njenog odsustva. Ako u postavkama uključite **Potvrditi odobrenja izabranih osoba**, zadnju riječ ima neko s pravom za cijelu firmu.

Pod **Ko odobrava** možete izabrati i **Voditelji projekata**: tada odlučuje onaj ko vodi neki projekat te osobe, a dovoljan je jedan. Ko nema projekat, ili sve svoje projekte vodi sam, pita sve s pravom odobravanja. Voditelj odlučuje samo o osobama koje je u projekat dodao neko s pravom da bira članove u cijeloj firmi, zadano administratori i kontroleri. Nijedan voditelj ne dobija pravo odlučivanja o osobi tako što je doda: kada voditelj nekoga doda ili drugu osobu učini voditeljem, to se ovdje ne računa i odlučuju svi s pravom odobravanja. Isto važi za sve koji su bili u projektu prije verzije 0.29, i za osobe i za voditelje. Da se to promijeni, administrator u projekat još jednom dodaje i osobu i voditelja, svakog s istom ulogom; ništa drugo se za njih ne mijenja. Ovaj izbor ne važi ni za osobu koja smije praviti projekte ili birati njihove članove: o njoj odlučuju svi s tim pravom.

Ako u postavkama modula uključite **Zamjenici odobravaju vrijeme i troškove**, zamjenik naveden u odobrenom odsustvu može odobriti i vrijeme i troškove koje smije odobriti odsutna osoba, od prvog do zadnjeg dana odsustva. Zamjenik nikad ne odlučuje o svom vremenu ni svojim troškovima i ne dobija nijedno drugo pravo: ni isplatu troškova ni pristup projektima. Ako uloga odsutne osobe traži dvofaktorsku prijavu, treba je i zamjenik. U zapisniku stoji ko je odlučio i za koga. Slobodno pola dana daje pravo za cijeli dan. Ko se vrati ranije, ili onaj ko odlučuje o njegovim odsustvima, prekida to s **Završi zamjenu**: odsustvo ostaje kakvo jeste. Postavka je isključena dok je ne uključite. Uz Naprednu automatizaciju postavka vrijedi i za odobrenja koja traže pravila; kad zamjenik ne smije odgovoriti jer je zahtjev ili pravilo njegovo, obavijest dobije vlasnik pravila.

**Prenesi** u **Odsustva > Dani odmora i praznici** svima pretvara preostale dane prošle godine u **Iz prošle godine**. Dani iz zahtjeva o kojima još niko nije odlučio navedeni su prije toga i ne prenose se. Ako takav zahtjev kasnije bude odbijen ili otkazan, stranica za svaku osobu nudi ostatak; ništa se ne mijenja dok to ne izaberete. Ako neko nakon prijenosa uzme dane stare godine, stranica kaže da je ostalo manje i ispravlja broj za tu osobu, pa se nijedan dan ne računa dvaput. Prije potvrde prozor pokazuje koliko dana se prenosi i navodi: čiji se ručno upisani broj zamjenjuje, ko je došao tokom prošle godine bez vlastitog broja (za njega se računa cijeli odmor firme) i ko je uzeo više nego što je imao (od nove godine se ništa ne oduzima). Za osobe dodane u novoj godini ništa se ne prenosi: upišite šta donose sa sobom. Prenositi možete od decembra. Da li preostali dani propadaju, pitanje je zakona i ugovora, a ugovor ne može dati manje od zakona: provjerite prije nego što ih pustite da propadnu. Preneseni dani mogu isteći i tokom godine; Projektrack ih ne briše i nikoga ne upozorava.

Ako u postavkama modula uključite **Odsustvo po satima**, godišnji odmor, lični razlozi i slobodno za prekovremene sate mogu se uzeti i od jednog do drugog vremena u istom danu. Sati se računaju kao dio dana koji osoba radi: uz dan od 8 sati, 2 sata su četvrtina dana; uz dan od 6 sati, 6 sati je cijeli dan. Osoba treba radno vrijeme, vlastito ili uobičajenu sedmicu. Sati nemaju zamjenika, a u kalendaru tima osoba se tog dana računa kao da je na poslu. Sati preko ponoći trebaju po jedan zahtjev za svaki dan. Osoba se računa kao da je na poslu i kad sati ispune cijeli dan. U nekim zemljama, na primjer u Njemačkoj i Bosni i Hercegovini, zakonski godišnji odmor uzima se po danima. Projektrack ne zna koji su to dani i ne provjerava to: godišnji odmor po satima odobrite samo osobama koje imaju više dana nego što zakon daje, i samo iz tih dana. Kad postavite drugo radno vrijeme, prozor pokazuje koliko je ostalo prije i poslije; dani ostaju dani, pa ako osoba radi više ili manje dana u sedmici, novi godišnji odmor za tu godinu upišite ručno. Svaki dio godine računajte za sebe: ono što je ranije stečeno ostaje. Odsustva po satima računaju se ponovo kao dio novog dana, i osoba dobija obavijest.

Pravo `absences.view_reasons` dajte samo onima koji smiju znati za bolovanje. Ako niko drugi ne smije odobriti odsustvo neke osobe, ono je odmah odobreno i to piše u zapisniku. Ko upisuje dane odmora vidi koliko je kome ostalo, pa uz kalendar tima može razlikovati odmor od drugih odsustava.

Pod **Odsustva > Radni sati (plan)** izaberite osobu i **Postavi radno vrijeme**: sate svakog dana u sedmici od određenog dana. Stranica od tada prikazuje plan, knjižene i prekovremene sate do jučer. Praznici i neradni dani firme nemaju plan. Odobrena odsustva se računaju kao odrađena, a **Slobodno za prekovremene sate** troši prekovremene sate. **Promijeni prekovremene sate** dodaje prenesene ili oduzima isplaćene sate. Vaše radno vrijeme postavlja neko drugi. Kad je neko otišao, saldo se završava njegovim posljednjim danom, a to je dan kad ste osobu deaktivirali. Slobodni dani za prekovremene sate nakon tog dana i dalje ih troše, a sati koje isplatite kasnije i dalje se računaju. Ako je posljednji radni dan bio drugi, ispravite to s **Promijeni prekovremene sate**; osoba ostaje u listi. Ako nekoga ponovo aktivirate, za vrijeme između nema sati za rad.

Firme u Sjedinjenim Američkim Državama imaju i **Odsustva > Prekovremeni za plate**: knjižene sate po radnoj sedmici, redovne, jedan i po puta i dvostruko plaćene. Najprije svakoj osobi unesite status, a zaposlenom s pravom na prekovremene i pravila koja važe: savezna (preko 40 sati sedmično) ili pravila Aljaske, Kalifornije ili Kolorada. Savezno pravilo važi i u većini drugih država; prozor ih navodi. Connecticut, Kentucky, Nevada, Oregon, Portoriko i Rhode Island imaju vlastita pravila koja Projektrack ne podržava: te sate obračunajte sa svojim obračunom plata. Pojedine djelatnosti mogu imati druge granice, a konačnu riječ ima vaš obračun plata.

## Ponude

1. Uključite **Ponude** u **Admin > Moduli**. Podaci vaše firme dolaze iz postavki faktura.
2. U **Admin > Postavke** podesite koliko dana važi nova ponuda i njen završni tekst, na primjer uslove plaćanja.
3. Ako velike ponude treba odobriti druga osoba, unesite iznos u polje **Ponude od ovog iznosa treba odobriti druga osoba**, a isto za fakture u njihovim postavkama. Dok ne unesete iznos, isključeno je. Najmanje dvije osobe trebaju pravo **Odobravanje ponuda drugih** odnosno **Odobravanje faktura drugih**; administratori i kontroleri ga imaju. Kad kasnije promijenite ili uklonite iznos, morate potvrditi identitet, i to se upisuje u revizijski zapisnik. Svaki dokument se mjeri zasebno: više malih za isti posao se ne sabira, ali djelimična storna jedne fakture se sabiraju. Iznos je u valuti firme, koja se nakon prve ponude, fakture ili kursa više ne može promijeniti. Velike popuste ne vidi: računa se samo ono što nakon njih ostane. Odobrenje znači da je druga osoba pogledala dokument; to nije pravna ni porezna provjera.

Troškovi, marža i kalkulacija (XLSX) su samo za osobe s pravom `rates.view_cost`. Administratori, kontroleri i voditelji projekata podrazumijevano vide sve ponude.

<!-- help: Expenses::Rates -->
## Troškovi

1. Uključite **Troškovi** u **Administracija > Moduli**.
2. Otvorite **Troškovi** > **Naknade** i dodajte koliko vrijedi kilometar i dan na putu. Bez naknade ih niko ne može unijeti. Za novi iznos završite staru naknadu i dodajte novu; troškovi zadržavaju naknadu svog dana. Naknada unesena greškom može se obrisati dok je nijedan trošak ne koristi.

Projektrack ne poznaje zakonske iznose. Pitajte svog računovođu koje dnevnice i kilometraža su neoporezive.

Odobreni troškovi koje plaća klijent idu na fakturu: otvorite nacrt i kliknite **Dodaj troškove**. Faktura obračunava svoj porez. PDV s računa se izostavlja samo ako ga vaša firma odbija: kada ste u sistemu PDV-a, kada je račun u valuti vaše države i, u Bosni i Hercegovini, ne za hotel i obroke. Sve ostalo se fakturiše po plaćenoj cijeni. Pitajte računovođu za prolazne stavke, koje Projektrack ne fakturiše bez poreza.

O troškovima voditelja projekta odlučuje samo osoba s pravom odobravanja u firmi; dva voditelja istog projekta ne mogu odobravati jedan drugom.

Trošak koji je već na izdatoj fakturi skida se stornom ili ispravkom fakture, a ne djelimičnim stornom: on ostavlja trošak fakturisanim.

<!-- help: Dunning::Levels -->
## Opomene

Potrebno je izdanje Business.

1. Uključite **Opomene** u **Administracija > Moduli**.
2. Otvorite **Opomene** > **Nivoi opomena**. Predloženi nivoi važe tek kada ih sačuvate. Za svaki nivo unesite dane nakon dospijeća, dane za plaćanje, naknadu i godišnju zateznu kamatu. Tekstovi koje ostavite prazne su tekstovi Projektracka.

Pitajte pravnika ili poreznog savjetnika koje naknade i kamate smijete naplatiti. Projektrack to ne provjerava. Kamata teče od dana nakon dospijeća na iznos koji je otvoren na dan opomene, s 365 dana u godini. Naknada i kamata se traže samo u dopisu; sama faktura se ne mijenja.

<!-- help: Workflow::Workflows Workflow::Workflow Work::Types Work::Fields -->
## Zadaci i tokovi rada

Uključite **Zadaci** i **Tokovi rada** u **Administracija** > **Moduli**.

1. Otvorite **Tokovi rada**. Isporučeni se ne mogu obrisati; **Novi tok rada** pravi vaš vlastiti iz šablona.
2. Izmijenite statuse i prelaze i izaberite **Objavi**. Ako uklonite status u kojem ima zadataka, izaberite status koji ih preuzima. Zadaci uvijek prate objavljenu verziju.
   - **Ko**: svako, izvršilac, onaj ko je prijavio zadatak, osobe s odabranom ulogom na projektu ili samo voditelj projekta. Voditelj projekta može svaki korak.
   - **Ne osoba koja je uradila prethodni korak**: provjera u četiri oka. Važi i za voditelja projekta i za pravila. Ako koraka još nije bilo, računa se osoba koja je napravila zadatak. Kod koraka koji uradi pravilo računaju se i vlasnik pravila i ko je pritisnuo dugme. Zadatak koji dobije drugi tip kreće ispočetka ako bi njegov status tražio ovu provjeru. Ko smije mijenjati tokove rada ili tipove zadataka, može promijeniti i ovu provjeru; to ostaje u zapisniku. Gdje bi zadaci zaobišli provjeru, voditelj projekta ne može izabrati drugi tok rada.
   - **Prvo je potrebno**: šta zadatak mora imati, npr. opis, upisano vrijeme ili vlastito polje. Polje koje se za taj zadatak ne traži ne sprečava korak.
   - **Prvo je potrebno: Odobrenje** (uz Naprednu automatizaciju): korak niko ne može uraditi ručno, ni na ploči, ni za više zadataka odjednom, ni programom. Stranica zadatka umjesto toga nudi **Zatraži odobrenje**. Ko odobrava, određuje jedno pravilo pod **Automatizacija**, iz predloška **Zatraži odobrenje promjene**; bez takvog pravila, ili ako odgovaraju dva, niko nije pitan i stranica to kaže. To pravilo može postaviti samo ko smije mijenjati tokove rada. Nakon posljednjeg odobrenja zadatak prelazi dalje u ime osobe koja ga je dala. Niko ne odobrava korak koji je sam zatražio i svako se računa jednom. Odbijanje je konačno za taj zahtjev: poslije njega zatražite ponovo. Ako niko ne odgovori na vrijeme, korak može otvoriti samo odobrenje koje pravilo traži pod **Inače**. Zadatak koji dobije tip s drugim tokom rada kreće ispočetka ako je njegov status tamo iza odobrenja. Ako se Napredna automatizacija kasnije isključi, korak ostaje zatvoren i tok rada to kaže: ponovo je uključite ili uklonite taj uslov.
   - **Obavijesti**: ko dobija obavijest o koraku. Svako dobija jednu, i samo ko smije vidjeti zadatak. Ko uradi korak, ne dobija je.

   Pod **Verzije** otvarate raniju verziju. **Vrati** je stavlja u obrazac kao prijedlog; tek kada izaberete **Objavi**, postaje nova verzija. Ranije verzije ostaju.

   U **Dijagramu** status pomjerate mišem, prstom ili tipkama sa strelicama. Povucite od kružića na rubu jednog statusa do drugog da dodate prelaz; naziv mu dajete u listi. Raspored se čuva kada objavite.
3. Otvorite **Zadaci** > **Tipovi zadataka** i izaberite tok rada za svaki tip. Ako promijenite tok rada, svi zadaci tog tipa prelaze na njega: u status istog naziva, inače u prvi iz iste grupe.

Projekat može koristiti druge tipove i tokove rada i ima vlastitu skraćenicu u brojevima zadataka: **Zadaci** > projekat > **Postavke**.

Pod **Zadaci** > **Vlastita polja** dodajete ono što vaša firma želi znati o zadatku: tekst, broj, datum, osobu ili izbor iz liste. Izaberite tipove i projekte za koje se polje traži; ako ništa ne izaberete, važi za sve. Obavezno polje mora biti popunjeno u svakom novom zadatku. Vrsta polja se ne mijenja; izbor koji uklonite više se ne nudi, ali ostaje u zadacima koji ga imaju.

Obrisani zadaci i komentari trajno se uklanjaju nakon 90 dana. Zadatak s knjiženim vremenom zadržava broj i naslov, pa se i dalje vidi za šta je vrijeme bilo.

<!-- help: ServiceDesk::Settings ServiceDesk::Kinds ServiceDesk::Targets -->
## Servisni centar i portal za klijente

Uz modul **Servisni centar** kontakti vaših klijenata šalju zahtjeve u vlastitom portalu. Svaki zahtjev postaje zadatak, a vaš tim na njega odgovara u tom zadatku. Nalozi klijenata ne koštaju ništa: ne računaju se u osobe vaše licence.

**Prvi koraci servisnog centra** stoje iznad redova dok svaki korak nije završen ili preskočen: projekat za zahtjeve, vrste zahtjeva, e-mail sandučad, vrijeme servisa i prvi kontakt. Svaki korak vodi na svoju stranicu. Izaberite **Preskoči korak** za onaj koji vam ne treba, na primjer sandučad ako klijenti pišu samo na portalu; **Ponovo otvoriti** ga vraća. Kasnije koraci stoje pod **Servisni centar** > **Postavke portala**.

Ako prvo želite razgledati, izaberite **Dodaj primjer**: izmišljeni klijent sa tri vrste zahtjeva i četiri zahtjeva, označena sa **Primjer**. Niko ne dobija e-mail ni obavijest, nijedan rok ne teče, a vrste se ne nude na portalu. **Ukloni primjer** ga uklanja; ono što koristite ili ste promijenili ostaje kao vaše i program ga navodi. Za primjer su potrebna prava za postavljanje portala, vrste zahtjeva i mijenjanje klijenata.

1. Otvorite stranicu klijenta pod **Klijenti**. U dijelu **Portal za klijente** izaberite **Odredi projekat**: novi zahtjevi tog klijenta postaju zadaci u njemu, u radnom paketu koji izaberete. Paket određuje kojem ugovoru pripada vrijeme. Naslove zadataka čitaju svi koji vide projekat, zato je najbolje imati zaseban projekat za zahtjeve. Bez projekta zahtjevi čekaju pod **Servisni centar** > **Za svrstavanje** dok ga neko ne izabere.
2. Pored kontakta izaberite **Pozovi**. Osoba dobija e-mail s linkom za postavljanje lozinke; važi 7 dana. **Pošalji ponovo** pravi novi link, a stari prestaje važiti. Adresa vaših zaposlenih ne može se koristiti.
3. Kontakt vidi samo svoje zahtjeve. Za nekoga kome treba pregled označite **Vidi sve zahtjeve klijenta**.
4. **Servisni centar** > **Vrste zahtjeva**: za svaku vrstu napišite naziv i do 20 pitanja na jezicima svojih klijenata. Pitanje može popuniti vlastito polje zadatka. **Kako klijent vidi** pokazuje obrazac prije nego što ga sačuvate. Bez vrsta portal nudi opći zahtjev.
5. **Servisni centar** > **Postavke portala**: tekst koji dočekuje klijente, da li čitaju samo tim ili i ime onoga ko odgovara, da li im za prijavu treba drugi korak i šta čitaju za svaki status vaših zadataka. U polju **Dani u kojima klijenti mogu ponovo otvoriti zatvoren zahtjev** određujete koliko dugo se nudi **Nije riješeno**; 14 dana ako ne promijenite, 0 za nikad. **Ograničenja** sprečavaju da jedna osoba ili jedan pokvaren uređaj zaustavi servisni centar za sve: zahtjevi i poruke jednog računa u satu, novi zahtjevi jednog pošiljaoca e-mailom u danu i e-mailovi svih klijenata u danu. Na portalu tekst ostaje u obrascu i stranica kaže kad se može nastaviti; e-mailovi preko ograničenja čekaju pod **Nepoznati pošiljaoci**. Datoteke klijenata imaju polovinu vašeg prostora, pa za vaše datoteke uvijek ima mjesta. Obavijest dobijate jednom dnevno kad se ograničenje dosegne i kad je zauzeto 80 % te polovine.
6. **Servisni centar** > **Dodaj red**: red za sve, na primjer hitni zahtjevi jednog klijenta, s vlastitim redoslijedom. **Novi**, **Moji**, **Čekaju klijenta** i **Za svrstavanje** uvijek postoje. Svako u redu nalazi samo zahtjeve projekata koje vidi.
7. **Servisni centar** > **Vrijeme servisa**: u kojem roku odgovarate i rješavate. Prvo dodajte **Radno vrijeme servisa**: sedmicu, vremensku zonu, praznike jedne regije i vlastite dane, na primjer do podne 24. decembra. Bez kalendara odsustava unesite praznike kao vlastite dane; isto uradite s praznicima koje kalendar ne zna, na primjer vjerskim. Zatim **Dodaj rokove**: minute do prvog odgovora i do rješenja za svaki prioritet, za sve klijente, za jednog klijenta ili za jedan ugovor. Ugovor ima prednost pred klijentom, a klijent pred svima; ugovor vrijedi ako traje na dan kada zahtjev stigne. Rok od 60 minuta uz servis do 16:00 znači: što stigne u petak u 15:30, ima rok u ponedjeljak u 08:30. Otvoreni zahtjevi zadržavaju rokove s kojima su stigli. Mijenjaju ih samo drugi prioritet, dok nisu propušteni, i radni paket drugog ugovora. Do tada iskorištene minute se i dalje računaju. Vrijeme koje se u satima rada servisa nikad ne dostigne odbija se. Bez rokova ništa se ne prikazuje kao zakašnjelo. U **Postavke portala** označite statuse u kojima **Rok miruje**, na primjer dok se čeka naručeni dio; dok zahtjev čeka klijenta, uvijek miruje. Oznaka važi od sada, i za zahtjeve koji su već u tom statusu. Kada promijenite radno vrijeme servisa, otvoreni zahtjevi se od tog trenutka računaju po novom. Za to je potrebno pravo **Upravljanje rokovima odgovora**. Klijenti nikada ne vide rokove.
8. **Automatizacija** > **Novo pravilo**: predajte zahtjeve dalje prije nego što neko prekasno primijeti. Pravilo može početi kada **Rok zahtjeva ističe uskoro**, kada **Rok zahtjeva je istekao** i kada **Niko nije preuzeo zahtjev neko vrijeme**; to vrijeme postavljate uz rokove pod **Niko ga nema nakon**, ono je samo za vaš tim i nije obećanje klijentu. Korak **Predaj zahtjev redu ili osobi** daje ga dalje, odmah ili nakon još minuta servisa dok je još otvoren. U redu ga niko nema dok ga neko tamo ne preuzme. Primjer: red "Drugi nivo" s oznakom **Sadrži samo ono što mu pravilo preda** i s **Voditeljem reda**; pravilo "istekao" postavlja najviši prioritet, obavještava voditelja i nakon 60 minuta predaje zahtjev tom redu. Vrijeme koje miruje ni ovdje se ne broji. Historija zahtjeva kaže koje pravilo je to uradilo. Zahtjev bez projekta ne pokreće pravila; o njegovim rokovima saznaje ko vodi projekat klijenta.
9. Zahtjeve može dodjeljivati i pravilo, da nijedan ne čeka dok neko pogleda. Pod **Servisni centar** > **Promijeni red** označite **Osobe u redu** i izaberite voditelja. Zatim dodajte pravilo: počinje kada je **Zahtjev klijenta je stigao u svoj projekat**, a korak **Dodijeli zahtjev unutar reda** daje ga nekome **redom** ili **najmanje zauzetom**: onome ko ima najmanje otvorenih zahtjeva. Možete navesti drugi i treći način ako niko ne odgovara. Ko je odsutan, napustio je projekat ili ne smije raditi na zahtjevima, preskače se i zadržava svoje mjesto u redoslijedu; niko ne čita zašto. Ako ga niko ne može preuzeti, ostaje u redu, a voditelj dobija obavještenje. Što neko već ima, ostaje kod njega. U istom koraku možete prvo tražiti pravu osobu: **osobu zaduženu za klijenta** (birate je pod **Uredi** na stranici klijenta, i izvan reda), nekoga **s vještinama koje vrsta zahtjeva traži** (označite ih pod **Vrste zahtjeva**; dolaze s profila osoba iz vaših redova) ili nekoga **ko govori jezik kontakta**. Kada redoslijed jednom zatraži vještine, zahtjev ne dobija niko bez njih: ostaje u redu, a voditelj čita šta nedostaje. Kada zadužena osoba ode, **Klijenti** navodi klijente za koje niko nije zadužen. Klijenti čitaju ime svoje osobe samo ako u **Postavkama portala** uključite **Prikaži klijentima ko je zadužen za njih**.
10. Neko ide na godišnji odmor? Uključite **Zamjenici preuzimaju zahtjeve** u **Postavkama portala**. Radi uz odobreno odsustvo od cijelih dana koje navodi zamjenika (modul **Odsustva**). Prvog dana zamjenik dobija jednu poruku i zahtjeve čiji rok ističe prije povratka; ostali ostaju. Što se toj osobi u međuvremenu dodijeli, i zahtjevi na koje klijent odgovori, idu zamjeniku, a historija kaže umjesto koga. Po povratku ih osoba jednim klikom na stranici servisnog centra preuzima nazad ili ostavlja tamo; ništa se ne pomjera samo. Ako zamjenik ne smije otvoriti zahtjev, zahtjev ostaje, a voditelj reda dobija obavještenje. Ako je i zamjenik odsutan, zahtjev se vraća u red. Voditelj reda ima zamjenika na isti način. Svi čitaju samo do kada je neko odsutan, nikada zašto.
11. Klijenti ne odgovaraju? Pod **Automatizacija** > **Novo pravilo** krenite od **Podsjeti klijente koji ne odgovaraju**. Pravilo počinje kada **Zahtjev čeka odgovor klijenta**. Čeka onoliko radnih dana koliko odredite, a zatim piše kontaktu na njegovom jeziku. Dani su oni iz vašeg vremena servisa: praznici i neradni dani se ne računaju, a van radnog vremena servisa ništa se ne šalje. Kada klijent odgovori, pravilo završava. Kada piše neko iz vašeg tima, dani počinju ispočetka. **Zatvaranje je drugi korak i na početku je isključeno:** prvo u **Postavkama portala** uključite **Pravila smiju zatvarati zahtjeve klijenata koji ne odgovaraju**, a onda se nudi i **Podsjeti i zatvori zahtjeve bez odgovora**. Pravilo zatvara samo zahtjev za koji je klijent prije toga podsjećen, a obavijest kaže kako se ponovo otvara: ko odgovori u roku koji ste za to odredili, otvara isti zahtjev, a kasnije nastaje novi koji navodi stari. Zahtjevi najvišeg prioriteta ostaju otvoreni, osim ako ih pravilo izričito navodi. Za takvo pravilo treba pravo odgovaranja klijentima. **U čemu je razlika?** Ovaj podsjetnik traži odgovor na zahtjev; opomena za fakturu traži uplatu i ima svoju stranicu.
12. Koliko su vaši klijenti zadovoljni? U **Postavkama portala** uključite **Pitaj klijente koliko su zadovoljni**, za sve ili samo za neke vrste zahtjeva. 24 sata nakon zatvaranja zahtjeva njegov kontakt dobija jedno pitanje na svom jeziku, e-mailom i u portalu: jedan od pet stepeni i komentar, ako želi. Otvaranje linka ne računa ništa, računa se samo dugme, pa antivirusni program ne daje ocjenu. Odgovor se istim linkom može mijenjati 14 dana. Ako se zahtjev ponovo otvori prije isteka 24 sata, niko se ne pita, kao ni o zahtjevu koji je pravilo zatvorilo jer odgovor nije stigao. Svaka osoba se pita najviše jednom u 30 dana, a **Ne pitajte me više** prekida pitanja za tu adresu; ostali e-mailovi i dalje stižu. Stranica zahtjeva pokazuje odgovor ili zašto niko nije pitan, a onaj ko ima zahtjev dobija obavještenje. Iza linka stoje samo broj i naslov, a u portalu svako vidi samo svoju ocjenu. **U čemu je razlika?** Ocjena kaže kako se klijent osjeća u vezi sa zahtjevom; **Ispunjeni rokovi** kažu da li ste održali obećano vrijeme. Odnosi se na zahtjev, ne na osobu iz vašeg tima.
13. AI može razvrstavati zahtjeve po vrsti, redu i prioritetu. Prvo dopustite upotrebu **Razvrstavanje zahtjeva** pod **Administracija** > **AI**; dok to ne uradite, isključena je. Od tada vaš tim na stranici zahtjeva može tražiti prijedlog. Da ga ima svaki novi zahtjev, dodajte pravilo: počinje kada je **Zahtjev klijenta je stigao u svoj projekat**, a korak je **Neka AI razvrsta zahtjev**. Počnite sa **Samo predloži**: osoba preuzima jednim klikom. Stranica pravila kaže koliko je od posljednjih 100 odgovora preuzeto ili ostavljeno bez izmjene; kad je to dovoljno dobro, izaberite **Postavi samo**. Korak vidi samo onaj ko smije pustiti AI da radi sama (na početku administratori). AI sama nikad ne zamjenjuje vrstu ni red koje je neko izabrao, i bira samo s vaših spiskova: odgovor s bilo čim drugim se odbacuje. Ako je AI isključena, preko ograničenja ili ne odgovori, zahtjev ipak stiže, slijedi sljedeći korak pravila, a zapisnik kaže zašto ništa nije razvrstano. Zahtjevi bez projekta ne pokreću pravilo.

Osobe klijenta na portalu nalaze **Pomoć**: kako se piše, prati zahtjev i zaustavljaju e-mailovi. Mogu otvoriti samo portal. Nikad ne vide bilješke, komentare, procjene, cijene, datoteke zadatka ni druge klijente. Da to provjerite, otvorite **Administracija** > **Korisnici** i pogledajte program očima te osobe.

Ko je poslao pozivnicu, dobija obavijest kad je prihvaćena. Kontaktima se na prvoj stranici nudi drugi korak za prijavu; mogu izabrati **Ne sada**.

**Zatvori nalog** odmah odjavljuje osobu i zaustavlja sve e-mailove. Zahtjevi ostaju kod klijenta; izaberite ko od sada dobija odgovore. Zahtjevi koje smije vidjeti samo podnosilac ne predaju se; program kaže koliko ih je. Ako uklonite kontakt ili deaktivirate nalog pod **Korisnici**, pristup i e-mailovi također prestaju. Nalog deaktiviran pod **Korisnici** može ponovo pozvati samo onaj ko smije upravljati korisnicima, i s novom adresom. Nalog zatvoren s **Zatvori nalog** može ponovo otvoriti svako ko smije pozivati. Ko je koristio portal, ne može se obrisati pod **Korisnici**, samo deaktivirati.

Prije nego što odgovorite, stranica zahtjeva kaže ako kod klijenta to niko ne bi pročitao: ni nalog ni e-pošta ne dolaze ni do koga.

Projekat u kojem su zahtjevi jednog klijenta ne može preći drugom klijentu: njihovo vrijeme bi platio pogrešan. Zatvorite ga i otvorite novi projekat. Ako je projekat klijenta zatvoren ili je već ranije prešao drugom klijentu, novi zahtjevi čekaju pod **Servisni centar** dok ne izaberete projekat. Zadatak zahtjeva koji smije vidjeti samo podnosilac zove se "Zahtjev" i broj, jer naslov čitaju svi u projektu. Kada arhivirate klijenta, zatvaraju se svi njegovi nalozi; program prije toga pita. Kontakt koji dobije drugu adresu i dalje se prijavljuje starom dok ne pozovete novu. Zahtjevi koje smije vidjeti samo podnosilac ostaju uz stari nalog; program kaže koliko ih je.

Tekst koji ne smije stajati u poruci, npr. lozinka, uklanja se na stranici zahtjeva s **Ukloni tekst**. Obje strane tada čitaju kada je uklonjen. Za to je potrebno pravo **Postavljanje portala i redova**.

**Kad licenca istekne**, zaposleni i klijenti i dalje mogu čitati sve zahtjeve. Ništa novo se ne može poslati: **Odgovori** i **Novi zahtjev** nestaju, a klijenti čitaju da vam se obrate direktno, uz adresu za pomoć iz stranice **Brend**. Klijentima ne odlazi nijedan e-mail. I dalje možete oduzeti ono što ste dali: **Zatvori nalog**, isključivanje opcije **Vidi sve zahtjeve klijenta** i **Ukloni tekst** rade. E-mailovi ostaju u sandučetu i postaju zahtjevi s vremenom kada su stigli čim licenca opet važi. Rokovi koji su u međuvremenu istekli pokazuju se kao propušteni; o starima niko ne dobija obavijesti. **Kad isključite modul**, program prvo kaže koliko otvorenih zahtjeva i računa na portalu to pogađa. Klijenti tada ne mogu ući; zadaci i njihovo vrijeme ostaju. Nakon ponovnog uključenja sve je kao prije.

### Zahtjevi iz programa i obavijesti drugim sistemima

**Čemu služi:** Vaš nadzor sistema primijeti kvar prije klijenta. Sam ga prijavi, a zahtjev ide istim putem kao svaki drugi: u projekat klijenta, s rokom za odgovor. U drugom smjeru, drugi sistem može odmah saznati da se zahtjev promijenio.

- **Program prijavljuje kvar:** na svom nalogu napravite API token s pristupom **Odgovaranje na zahtjeve klijenata i postavljanje servisnog centra**. Program šalje klijenta, vrstu, naslov i tekst. Na zahtjevu piše da je došao **putem programa (API)**, a nijedan kontakt ne dobija e-mail, osim ako ga program navede i zatraži potvrdu. Kontakti koji vide sve zahtjeve klijenta čitaju ga na portalu. Ako vrsta nešto pita, i program mora odgovoriti. Ako program istu prijavu pošalje ponovo s istim ključem, i dalje postoji samo jedan zahtjev. Token može isto što i njegova osoba, ništa više.
- **Drugi sistem dobija obavijest:** dodajte webhook (vidi "Prijava, aplikacije i webhookovi") s događajima **Zahtjev klijenta: kreiran**, **javni odgovor**, **riješen** ili **rok probijen**. Javni odgovor nosi svoj tekst, jer ga klijent već ima. Izaberite samo adresu kojoj ga smijete povjeriti. Ako tekst kasnije uklonite, nestaje i iz poziva koje program čuva, ali ne i iz drugog sistema.
- **Ostaje unutra:** interne bilješke i zahtjevi koje smije vidjeti samo podnosilac. Nijedan webhook ne govori o njima, ni njihov broj.

**U čemu je razlika?** **Javni odgovor** ide klijentu; **interna bilješka** je komentar zadatka za vaš tim. Programi za svako koriste drugu adresu, pa ništa ne izlazi zbog pogrešne postavke. Kako se radi: `docs/api/developer-guide.md`.

<!-- help: ServiceDesk::Mailboxes -->
## Zahtjevi e-mailom

Klijenti mogu pisati i na vašu adresu, na primjer u sanduče samo za podršku. Za to je potrebno pravo **Upravljanje poštanskim sandučićima za zahtjeve**, a stranica traži vašu lozinku.

1. Otvorite **Servisni centar** > **E-mail sandučad** i izaberite **Dodaj sanduče**. Unesite adresu na koju klijenti pišu, server e-pošte (IMAP), korisničko ime i lozinku. Neki pružaoci traže posebnu lozinku za aplikacije.
2. **Testiraj** samo provjerava vezu. **Testiraj i sačuvaj** čuva sanduče kad veza radi. Lozinka se čuva šifrovana i više se ne prikazuje.
3. Pod **I e-mailovi od** možete izabrati dan. Ako ostane prazno, čitaju se samo e-mailovi koji stignu od sada.
4. Izaberite **Pošalji probni e-mail**. Kad se vrati, stranica kaže da slanje i primanje rade.

Do 5 sandučadi čita se svakih 5 minuta. U sandučetu se ništa ne mijenja. Sanduče koje se čita za e-fakture ne može se koristiti ovdje. Ako se sanduče ne može čitati 30 minuta, svi s ovim pravom dobijaju obavijest, i još jednu kad ponovo radi. Stranica kaže koji server odbija i zašto.

E-mail kontakta postaje zahtjev njegovog klijenta. Pošiljalac dobija potvrdu, najviše 5 na sat. E-mail veći od 15 MB ne preuzima se: stranica prikazuje pošiljaoca i naslov, a vi ga čitate u sandučetu. Programi, datoteke s dvostrukim nastavkom i druge datoteke koje nisu dozvoljene ostaju u sandučetu; zahtjev ih navodi s razlogom. Isto važi za sliku s više od 25 megapiksela (20 za PNG i WebP) i kada slike u jednom e-mailu zajedno imaju više od 75.

Ako e-mail klijentu ne može biti dostavljen, obavijest o tome stiže na adresu s koje vaši e-mailovi odlaze. Da je vidite uz zahtjev, dodajte tu adresu ovdje kao sanduče ili je proslijedite u neko od njih.

<!-- help: AutomationPro::Connections -->
## Povežite druge sisteme

Uz modul Napredna automatizacija otvorite **Veze**.

- **Odlazna**: unesite https adresu. Pravila mogu slati na nju. Tajna se prikazuje jednom; primalac njome provjerava zaglavlje `X-Signature`: `t=<vrijeme>,v1=<HMAC-SHA256 od "<vrijeme>.<sadržaj>">`.
- **Dolazna**: jednom dobijate adresu. Drugi sistem na nju šalje JSON s poljima `title`, `text`, `from` i `link`, a pravilo s okidačem "Javlja se drugi sistem" preuzima. Uz **Pozivi moraju biti potpisani** jednom dobijate i ključ: svaki poziv tada treba zaglavlje `X-Signature`, napravljeno kao za odlazne pozive, staro najviše 5 minuta, i svako važi jednom.

Bez potpisa pravilo može pokrenuti svako ko ima adresu. Piše li pravilo na adresu iz polja `from`? Onda tražite potpis ili postavite listu dozvoljenih domena za dijeljenje: inače pozivalac bira ko dobija e-poštu od vas. Ako adresa procuri, obrišite vezu i napravite novu.

Adresa odlazne veze čuva se šifrirana; stranica pokazuje samo njen host. Primalac može odgovoriti s najviše 1 MB. Duži odgovor prekida poziv i korak se računa kao neuspješan.

Ko smije dopustiti pravilima da šalju prema van, ima pravo `automation_pro.send`. Ono važi za korake **Pošalji e-poštu** i **Pošalji drugom sistemu**. Bez tog prava osoba i dalje može praviti pravila, ali ne s ova dva koraka. U novim firmama imaju ga administratori i voditelji projekata. Ažuriranjem na 0.24 jednom ga je dobila svaka uloga koja je smjela upravljati pravilima. Uloga kojoj se kasnije oduzme ne dobija ga ponovo.

<!-- help: AutomationPro::Accounts -->
## Neka pravila rade kao račun koji nije ničiji

Pravilo smije ono što smije njegov vlasnik. Kad ta osoba ode, pravilo stane. Uz modul Napredna automatizacija pravilo za cijelu firmu može umjesto toga raditi kao **servisni račun**.

1. Otvorite **Servisni računi**, dajte računu naziv i izaberite uloge. Možete dati samo uloge čija prava i sami imate, a nikad ulogu administratora. Dajte ih samo onoliko koliko pravila trebaju: najbolja je posebna uloga za to.
2. Otvorite pravilo. Pod **Radi kao** izaberite račun i pritisnite **Postavi kao ko radi**.

Takvim računom se niko ne može prijaviti. Nema lozinku, adresu ni token, ne treba licencu i nema ga ni na jednom spisku ljudi. Nikad ga niko ne pita za odobrenje. Poruka za **Vlasnik pravila** tada ne stiže nikome i korak ne uspije: umjesto toga izaberite ljude. Historija zadatka navodi račun i pravilo.

Ko takvo pravilo mijenja ili uključuje, treba pravo **Koristiti i uređivati servisne račune** i sva prava koja račun ima. Isključiti ga može svako ko uređuje pravila firme. Povezana aplikacija ga može samo isključiti. Kad korak ne uspije ili se račun više ne može koristiti, obavijest dobijaju svi administratori, jer nema vlasnika. Pravilo bez upotrebljivog računa miruje dok ne postavite da radi kao osoba ili kao drugi račun.

Firma može imati pet računa. Pravljenje, izmjena i brisanje, kao i postavljanje pravila da radi kao račun, svaki put traže vašu lozinku i upisuju se u revizijski zapisnik. Povezane aplikacije to ne mogu. S nadogradnjom na 0.33 administratori jednom dobijaju novo pravo.

<!-- help: Ai::Ai -->
## AI

Dok vi to ne želite, pružaocu AI ne šalje se ništa. Sve radi i bez AI.

1. Pod **Administracija** > **Moduli** uključite **AI** i otvorite **AI**. Potvrdite lozinku.
2. Izaberite **Dodaj model**. Unesite adresu, naziv modela, svoj ključ i cijene svog pružaoca. Ključ se više ne prikazuje. Model u vlastitoj mreži prvo dopušta onaj ko održava server: `AI_INTERNAL_ORIGINS` u `.env`.
3. Izaberite **Koristi AI**, pročitajte obavijest i potvrdite je. Odredite koliko je poziva dnevno i koliki je trošak mjesečno dopušten, za firmu i za svaku osobu. Svaka namjena može imati svoja ograničenja. Unesite cijene pružaoca: bez njih je trošak 0 i ograničenja troška ne djeluju. Ono što pita pravilo računa se firmi i namjeni, a ne osobi. Prije poziva rezerviše se najviši mogući trošak. Ako se poziv prekine nakon slanja i odgovor ne stigne, taj iznos ostaje uračunat: pružalac ga ipak može naplatiti.
4. Pod **Za šta se koristi** uključite ono što trebate, s modelom i podacima koji se smiju slati. **Isprobaj** traži od modela jednu riječ.

Svaka izmjena postavki, modela i namjena svaki put traži potvrdu identiteta. **Isprobaj** je ne traži.

**Sakrij lične podatke prije slanja** zamjenjuje imena korisnika i klijenata, e-mail adrese, telefone i IBAN. To važi i za neaktivne klijente; modul **Klijenti** pritom mora biti uključen. Ime koje Projektrack ne poznaje ostaje u tekstu, zato dopustite samo podatke koje smijete prenijeti i provjerite treba li vam ugovor o obradi podataka.

Vidite ko je koristio AI, za šta i po kojoj cijeni. Tekstovi se ne čuvaju. Uputstva modelu su tekstovi s nastavkom `_prompt` pod **Administracija** > **Jezici**.

Uz naprednu automatizaciju korak **Pitaj AI** nudi se osobama s pravom "AI u pravilima". Stavite iza njega **Zatraži odobrenje** kad njegov odgovor ide u e-mail, webhook ili fakturu: inače pravilo tu staje.

Uz servisni centar, namjena **Nacrt odgovora klijentu** piše nacrte koje osoba čita i šalje. Za to poruke vaših klijenata idu pružaocu: navedite to u obavijesti o privatnosti za klijente prije nego što je uključite.

Upotreba **Razvrstavanje zahtjeva** šalje naslov i prvi tekst zahtjeva i nazive vaših vrsta i redova. Interne bilješke, cijene i podaci ugovora nikad ne idu. U **Postavkama portala** možete napisati **Napomenu o AI i podacima**: klijenti je čitaju tamo gdje pišu novi zahtjev.

Za **Asistenta** (izdanje Business) uključite modul **Asistent**, a zatim pod **Za šta se koristi** sve što od ovoga želite. Prozor asistenta postoji samo uz prvu stavku: dokumenti i slike trebaju i nju. Dokumenti i slike su na početku isključeni i tamo gdje je asistent već ranije podešen:

- **Asistent**: ono što ljudi upišu. Podaci: **Naredbe upisane asistentu**.
- **Asistent: dokumenti**: tekst dokumenta koji osoba da. Osoba vidi tekst i može ga skratiti prije slanja. Sama datoteka se ne šalje i ne čuva, osim kad osoba uz trošak sačuva račun.
- **Asistent: fotografije i skenovi**: šalje se sama slika, jer je čita model. Na slici se ništa ne može sakriti, šta god ste izabrali gore. Potreban je model koji čita slike; modeli samo za tekst uglavnom odgovore greškom.

Asistent sam ne može ništa uraditi. Ono što osoba potvrdi prolazi iste provjere i prava kao na stranici.

<!-- help: admin/Modules -->
## Uključite i isključite dijelove

Otvorite **Moduli** i izaberite **Uključi** ili **Isključi**. Podaci modula ostaju i kad je isključen. Neki moduli trebaju drugi modul, a neki licencu izdanja Business; stranica to kaže.

<!-- help: admin/Integrations -->
## Prijava, aplikacije i webhookovi

Otvorite **Povezivanje**.

1. **Prijava drugim nalozima**: upišite adresu, Client ID i tajnu svog OpenID Connect servisa, a kod njega upišite adresu koja je ovdje prikazana. Tako niko ne dobija novi račun: ljude i dalje pozivate, a svako svoj nalog povezuje jednom u **Postavke** > **Povezani računi**.
2. **Aplikacije (OAuth 2.0)**: registrujte program koji ljude pita za pristup. Radi s pravima te osobe, u okviru onoga što ovdje dozvolite, i nikad ne radi ono za šta treba svježa lozinka, na primjer izdavanje faktura.
3. **Webhookovi**: https adresa koja se poziva kad se nešto desi. Poziv kaže šta se desilo s čim, a ne šta je unutra; samo javni odgovor na zahtjev nosi svoj tekst. Zaglavlje `X-Signature` provjerite tajnom. Adresa se čuva šifrirana, a ponovo se prikazuje samo njen host. Odgovorite s najviše 1 MB; uz duži odgovor poziv se računa kao neisporučen.
4. **Chat**: adresa dolaznog webhooka jedne sobe vašeg chat alata. Tada pravila mogu koristiti korak **Pošalji u chat**. Adresa se čuva šifrirana, a ponovo se prikazuje samo njen host; **Pošalji probnu poruku** pokazuje stiže li. Bez adrese se ništa ne šalje. Korak mogu koristiti samo osobe koje smiju upravljati postavkama, a u deset minuta ode najviše 30 poruka; ostale se zadržavaju. Rade samo javne https adrese, a tekst ide kao običan tekst: oznake, veze i spominjanja se onemogućavaju.

Tajne se prikazuju jednom. REST API je opisan u `docs/api/openapi.json`.

<!-- help: admin/Audit -->
## Revizijski zapisnik

Otvorite **Revizijski zapisnik** da vidite ko je šta uradio i kada. Filtrirajte po osobi, radnji i danu i izvezite kao CSV ili XLSX. Zapisi se ne mogu mijenjati. **Provjeri sada** dokazuje da nijedan ne nedostaje; ako provjera ne uspije, ostavite bazu kakva jeste i javite se operateru.

<!-- help: admin/ExternalSharing -->
## Vanjsko dijeljenje

Linkove za dijeljenje i e-mailove s dokumentima, na primjer ponude, fakture, opomene, zahtjeve za potpis i e-mailove automatizacija, možete ograničiti na adrese odabranih domena.

1. Otvorite **Postavke** i upišite **Dozvoljene domene za vanjsko dijeljenje**, odvojene zarezom, na primjer `example.com, partner.example`, pa **Sačuvaj**. Poredi se samo domena iza znaka @, bez obzira na velika i mala slova. Poddomene se navode posebno. Prazno znači bez ograničenja.
2. Od tada se slanje na adresu druge domene odbija porukom koja navodi dozvoljene domene, a odbijanje se upisuje u revizijski zapisnik (domena i broj, nikad adresa). E-mail koji je čekao kad ste promijenili pravilo također se ne šalje. Korak automatizacije koji šalje e-mail na adresu izvan pravila ne uspijeva i to piše u zapisniku izvršavanja.
3. Otvorite **Vanjsko dijeljenje** da vidite otvorene linkove poslane ili kopirane za adresu izvan dozvoljenih domena. Odaberite **Opozovi** za jedan ili **Opozovi sve**. Osoba ih više ne može otvoriti; svaki opoziv je u revizijskom zapisniku.

Dok je pravilo postavljeno, kopiranje linka ponude ili zahtjeva za potpis traži adresu kojoj je link namijenjen; adresa izvan dozvoljenih domena se odbija, a adresa se čuva uz link. Program ne može provjeriti kuda ga zatim pošaljete. Ranije kopirani linkovi nemaju adresu i ne provjeravaju se. Pravilo ne vrijedi za pozivnice vlastitih zaposlenih.

<!-- help: admin/SignInNetworks -->
## Prijava samo s vaših mreža

Ako vaša firma radi samo sa stalnih mjesta, dozvolite ulaz samo odatle. Ukradena lozinka tada drugdje ne vrijedi ništa.

1. Otvorite **Mreže za prijavu** i potvrdite lozinku. Stranica pokazuje adresu s koje sada dolazite.
2. Odaberite **Dodaj mrežu**. Za prvu je već upisana vaša adresa. Svakoj dajte naziv, na primjer ured. Unesite jednu adresu (`203.0.113.7`) ili cijelu mrežu (`203.0.113.0/24`, `2001:db8:10::/48`), pa **Sačuvaj mreže**.

- Prvo pitajte svog internet provajdera da li vaša adresa ostaje ista. Ako se mijenja, unesite mrežu iz koje dolazi ili ostanite bez liste.
- Lista bez vaše vlastite adrese se odbija, pa sebi ne možete zatvoriti pristup s te stranice.
- Ako stranica pokazuje adresu interne mreže (na primjer `10.0.0.7` ili `192.168.1.20`), traži potvrdu da se server koristi samo unutar vaše vlastite mreže. Ako se može otvoriti i s interneta, ne potvrđujte: tada možda svi izgledaju kao da dolaze s te jedne adrese, pa lista nikoga ne zadržava. Prvo pitajte onoga ko vodi server.
- S drugog mjesta svako dobija isti odgovor kao za pogrešnu lozinku, i s pristupnim ključem ili preko drugog davaoca. Revizijski zapisnik navodi adresu kao razlog kada je lozinka bila tačna: tada je možda zna još neko, pa postavite novu.
- Ko s otvorenom sesijom napusti mrežu, mora se ponovo prijaviti.
- Lista važi i za goste firme, tokene i povezane aplikacije. Program s vlastitom adresom treba tu adresu na listi.
- Klijenti s nalogom za portal, podijeljeni linkovi, potpisi i odgovori na ponude rade odakle god.
- Ljudi koji rade na terenu trebaju VPN firme koji vodi kroz jednu od tih mreža.

Ako ured dobije novu adresu i niko više ne može ući, onaj ko vodi server jednim redom u `.env` ponovo pušta sve, vidi upute za instalaciju.

<!-- help: admin/Addresses -->
## Adresa radnog prostora

Vaši ljudi i kupci mogu otvarati radni prostor na adresi vaše domene, na primjer `projekti.vasa-firma.example`. Treba vam pristup postavkama domene kod provajdera gdje ste je registrovali.

1. Otvorite **Adresa**, unesite adresu pod **Dodaj adresu** i odaberite **Dodaj**. Još ništa ne otvara.
2. Kod provajdera domene napravite dva unosa koja stranica pokazuje: TXT unos, koji dokazuje da je domena vaša, i CNAME unos, koji vodi ovamo. **Kopiraj** preuzima svaku vrijednost.
3. Odaberite **Provjeri sada**. Može proći do sat vremena dok novi unosi postanu vidljivi; tada provjerite ponovo. Od tog trenutka adresa otvara vaš radni prostor.
4. Odaberite **Postavi kao glavnu** ako je linkovi u e-porukama trebaju koristiti. Ranije poslani linkovi rade dok god je njihova adresa na listi.

Adresa treba i certifikat. Da li dolazi sam, zavisi od servera; pitajte onoga ko ga vodi. Otvorite novu adresu jednom prije nego što je postavite kao glavnu. Na novoj adresi ljudi se ponovo prijavljuju. Ako se prijavljujete preko davaoca identiteta ili povezujete usluge kao što je kalendar, dodajte im i adresu za preusmjeravanje koju program tamo pokazuje, jer sadrži adresu radnog prostora.

**Ukloni** odmah gasi adresu. Glavna adresa i ona koju upravo koristite ne mogu se ukloniti. Nakon uklanjanja možete obrisati i njene unose kod provajdera domene.

Jednom sedmično program provjerava kuda vode vaše adrese. Ako neka dva puta zaredom vodi drugdje, administratori dobijaju obavijest. Provjerite unose kod provajdera domene ili uklonite adresu ako je više ne koristite. Ništa se ne uklanja samo. Zaštitna usluga ispred adrese izgleda isto; tada ne morate ništa uraditi.

<!-- help: Invoices::Design -->
## Dizajn fakture

Otvorite **Fakture** > **Dizajn**. Prvo potvrdite lozinku.

1. Odaberite raspored, boju, font i veličinu slova. U rasporedu **Vlastiti** birate i gdje stoje logotip i adresa klijenta.
2. Promijenite redoslijed kolona stavki. Samo redni broj se može izostaviti.
3. Dodajte tekst iznad stavki i ispod ukupnih iznosa. **Tekst zaglavlja** i **Tekst podnožja** su običan tekst do četiri reda i 200 znakova, za fakture, ponude i izvještaje o radu: zaglavlje na vrhu prve stranice, podnožje ispod podataka o firmi na svakoj stranici. Čuvaju se, pečate uz dokument i vraćaju kao i ostatak izgleda, a stoje i na stornima i djelimičnim stornima.
4. Dodajte vlastita polja, na primjer mjesto troška. Popunjavaju se na svakom nacrtu preko **Dodatna polja**; na fakturi i u e-fakturi pojavljuju se samo polja označena za štampu.
5. Primjer pored obrasca (od širine 1024 piksela; na užim ekranima pod **Pregled**) prati vaš izbor dok mijenjate izgled, prije nego što ga sačuvate. Vlastita polja prikazuje kako su zadnji put sačuvana, a njegov kod za uplatu ne sadrži ništa za platiti. **Prikaži primjer** ga otvara u zasebnoj kartici.
6. **QR kod za uplatu**: odaberite bez koda, kod generisan iz fakture ili vlastitu sliku koju vam je dala banka. Generisani kod štampa se na fakturama u eurima s računom (IBAN) iz zemlje SEPA područja i sadrži iznos i broj fakture. Vlastita slika (PNG ili JPG) štampa se takva kakva je; prvo je provjerite aplikacijom svoje banke. Djelimični storni, storna i Word kopija nemaju kod. Bankovni računi u Bosni i Hercegovini još nisu u SEPA: učitajte kod koji vam je dala banka.

U podnožju svake stranice fakture stoje naziv i adresa firme, porezni broj, PDV broj, banka i broj računa.

**Ponude i servisni izvještaji.** Na vrhu stranice izaberite **Za**: ponude i servisni izvještaji izgledaju **Isto kao fakture** dok ne isključite tu kvačicu i ne date im vlastitu boju, font, veličinu slova, položaj i veličinu logotipa, tekst zaglavlja i tekst podnožja (prazan tekst preuzima se s faktura); historija navodi koji se dokument promijenio, a **Vrati zadani dizajn** djeluje na izabrani dokument.

**Izgledi za klijente.** Pod **Za** > **Klijenti** možete sačuvati do 20 izgleda s vlastitim nazivom, za klijente koji vas poznaju po drugom izgledu. Izaberite izgled na stranici klijenta (**Izgled dokumenata**) ili na nacrtu fakture ili ponude: prvo važi izgled nacrta, zatim izgled klijenta, pa izgled firme. Izgled klijenta imaju i njegovi servisni izvještaji (PDF), opomene i otpremnice. Mijenja se samo izgled: naziv, adresa, porezni podaci, banka i redoslijed ostaju isti, i logotip je isti. Kada obrišete izgled, stranica prije toga kaže koliko ga klijenata ima; oni preuzimaju izgled firme, a izdate fakture, poslane ponude i odobreni izvještaji zadržavaju svoj. Faktura napravljena iz ponude ima izgled klijenta, a ne onaj izabran na ponudi. Obrisan izgled se ne može vratiti iz historije.

**Historija.** Svaka promjena izgleda čuva dizajn kakav je bio prije, s vremenom i osobom; na stranici je zadnjih deset. Promjena rasporeda na stranici općih postavki također se čuva. **Vrati** vraća jednu verziju, a **Vrati zadani dizajn** postavlja isporučeni dizajn; dizajn koji ste imali ostaje u historiji. Vaša polja i učitani kod za uplatu ostaju.

Obavezni sadržaj i zakonske napomene isti su u svakom dizajnu. Izdata faktura zadržava dizajn i vrijednosti s kojima je izdata. PDF ponude i potvrde narudžbe prati izbor fonta, veličine fonta, boje i logotipa (položaj logotipa samo u rasporedu **Vlastiti**) i ima isto podnožje na svakoj stranici; poslana ponuda zadržava dizajn s kojim je poslana. Dok je fakturisanje uključeno, PDF servisnog izvještaja prati isti izbor, tekst zaglavlja i podnožje; odobren izvještaj zadržava izgled s kojim je odobren (Word, Excel i CSV se ne mijenjaju).

<!-- help: Projects::Fields -->
## Vlastita polja na projektima

Otvorite **Projekti** > **Vlastita polja**. Potrebno vam je pravo za izmjenu postavki.

1. Odaberite **Dodaj polje**, unesite **Naziv** i odaberite **Vrstu**: tekst, broj, datum ili izbor iz liste (jedan izbor po redu). Vrsta se kasnije ne može mijenjati.
2. Označite **Obavezno** da se polje traži pri izradi projekta i kad god se polje šalje iz obrasca projekta. Isto vrijedi kad projekat nastaje iz predloška ili prihvaćene ponude: dijalog traži polje, a vrijednost koja nedostaje odbija se uz naziv polja. Ako je obavezno polje ograničeno, takav projekat mogu pokrenuti samo osobe koje ga smiju vidjeti; za sve ostale pokretanje se odbija i ništa se ne kreira.
3. Označite **Ograničeno** za vrijednosti koje mogu čitati i mijenjati samo osobe koje smiju vidjeti budžet projekta. Ostali ne vide polje i ne mogu po njemu filtrirati.
4. Označite **Prikaži kao kolonu u listi projekata** da se vrijednost vidi u listi. Iznad liste možete filtrirati po poljima; filter zadržava projekte s tačno tom vrijednošću.
5. Strelicama promijenite redoslijed, zatim **Sačuvaj**.

Polja se popunjavaju u obrascu projekta, a mijenjati ih smije ko smije mijenjati projekat. Polje koje uklonite nestaje iz svih projekata zajedno sa vrijednostima. Svaka izmjena polja i njihovih vrijednosti upisuje se u revizijski zapisnik, s nazivom polja, nikad s vrijednošću.

Ograničena polja ostaju zatvorena za osobe koje ne smiju vidjeti budžet. Ako smijete mijenjati postavke, ali ne i vidjeti budžet, ova stranica samo kaže da postoje i druga polja; kada sačuvate, ona ostaju kakva jesu. **Historija** projekta izostavlja svako vlastito polje koje čitalac ne smije vidjeti, bez naznake da nešto nedostaje, i nakon što je polje preimenovano ili uklonjeno. Revizijski zapisnik i dalje navodi nazive polja.

Vlastita polja mogu imati i radni paketi i ugovori: izaberite ih pod **Polja za**. Nalaze se u prozoru radnog paketa ili ugovora i slijede ista pravila. Novo polje na ugovorima nikada ne mijenja izdanu fakturu.

<!-- help: Projects::Categories -->
## Kategorije usluga

Otvorite **Projekti** > **Kategorije usluga**. Potrebno vam je pravo za izmjenu postavki.

1. Svaki radni paket može imati kategoriju, a servisni izvještaji sabiraju sate svake od njih. Šest kategorija dolazi s programom. Upišite **Naziv** da neku nazovete drugačije, ili otvorite **Drugi nazivi u pojedinim jezicima** za jezike vaših dokumenata.
2. Izaberite **Dodaj kategoriju** za vlastitu, na primjer obuku ili prevođenje.
3. Označite **Sakrivena za nove radne pakete** za ono što vam ne treba. Radni paketi koji je imaju zadržavaju je. Kategorija koja dolazi s programom ili se koristi ne može se obrisati.
4. Strelice određuju redoslijed u kojem ih radni paketi nude.
5. Ako vaša država ima više poreznih klasa za usluge, izaberite **Poreznu klasu**. Uzimaju je stavke fakture nastale iz vremena ove kategorije, a vrijeme s različitim klasama nikad ne dijeli stavku. Koja usluga ima koju stopu odlučujete vi i vaš porezni savjetnik. Nacrt fakture kaže kada stavka vremena ima drugu klasu osim standardne.
6. Izaberite **Sačuvaj**.

Odobreni izvještaji, nacrti i izdane fakture ostaju kakvi jesu.

<!-- help: admin/Setup admin/Basics -->
## Prvo podešavanje

U novoj firmi otvara se samo, jednom, kada administrator prvi put dođe na **Nadzornu ploču**. Kasnije na **Nadzornoj ploči** pod **Prvi koraci** odaberite **Prvo podešavanje**. Prikazuje korake prvog podešavanja redom i šta je urađeno. Sa **Otvori** korak radite na njegovoj stranici, a **Preskoči korak** ga izostavlja; to vrijedi za cijelu firmu. Vratite se kad god želite: link ostaje dok je neki korak otvoren.

Prvi korak su **Osnovni podaci firme**: država, valuta, jezik, vremenska zona i PDV status na jednoj stranici. Kad promijenite državu, valuta i vremenska zona se same usklade; ništa se ne čuva prije **Sačuvaj**. Valuta ostaje ista čim u programu ima iznosa, a država čim je izdat neki dokument s porezom. Stranica tada kaže zašto.

Kad se PDV status promijeni, upišite prvi dan novog statusa. Dok nema dokumenata, dan može ostati prazan; status tada važi od početka. Za usluge prije tog dana porez se računa po starom, i kad fakturu pišete kasnije. Ako se status mijenja usred perioda usluge, za sate ili dogovorene dijelove napišite jednu fakturu do tog dana i jednu od tog dana; za jedan završen posao kao period unesite dan završetka. Faktura unaprijed čeka dok novi status ne počne važiti. Ako su fakture za vrijeme od tog dana već izdate, stranica ih navodi i pita prije čuvanja; ispravite ih nakon toga ili prvo pitajte računovođu. Pogrešan dan ispravljate tako što za isti dan vratite stari status, pa unesete ponovo.

Želite prvo razgledati program, prije vlastitih podataka? Dok firma nema nijednog klijenta ni projekta, stranica podešavanja nudi okvir **Primjeri podataka**.

1. Izaberite **Dodaj primjere**. Dobijate tri izmišljena klijenta, dva projekta s radnim paketima i petnaest zadataka. Nazivi klijenata i projekata završavaju sa "(primjer)". Ne nastaju osobe, sati, iznosi ni dokumenti i ne šalje se nijedan e-mail.
2. Isprobajte program s njima.
3. Izaberite **Ukloni primjere** i potvrdite. To se ne može poništiti; vaši podaci ostaju.

Ne pretvarajte primjere u stvarne podatke i ne knjižite stvarne sate na njih: ako nešto vaše zavisi od primjera ili su klijent, kontakt, projekat, paket ili zadatak izmijenjeni, ništa se ne uklanja, a stranica navodi šta smeta. Obrišite to ili vratite kako je bilo. Kontrolne liste i drugi dodaci na primjeru uklanjaju se s njim. Ako do tada nemate vlastitog klijenta ili projekta, njihovi brojevi ponovo kreću od 1. Revizijski zapisnik čuva ko je dodao i uklonio primjere.

<!-- help: admin/DataReset -->
## Brisanje podataka (pregled)

Operater ga uključuje za jednu firmu sa `DATA_RESET_COMPANY=<oznaka firme>` na serveru (samo na instalaciji s jednom firmom) i daje pravo jednom administratoru s dvostrukom prijavom komandom `php artisan projektrack:data-reset:grant <e-mail> --company=<oznaka>` (`...:revoke` ga oduzima; nova lozinka, adresa ili drugi faktor ga poništavaju). Ta osoba otvara `/admin/data-reset` preko adrese (stranica nije u meniju) i potvrđuje lozinku. Odaberite područja i osobe koje ostaju; pregled pokazuje šta bi brisanje obrisalo, a šta zadržalo. Ništa se ne briše.
