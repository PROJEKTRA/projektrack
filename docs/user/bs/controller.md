# Brzi početak: kontroler

Od klijenta do plaćene fakture. Vaša uloga zahtijeva dvofaktorsku autentifikaciju: vidi brzi početak za zaposlenika.

<!-- help: Crm::Companies Crm::Company Crm::History -->
## Klijent i ugovor

1. Otvorite **Klijenti**, izaberite **Novi klijent** i upišite **Naziv** i **Adresu za fakturisanje**.
2. Pod **Porez** izaberite **Porezni status**. Upišite **PDV broj** ili **Porezni broj**.
3. Pod **Fakturisanje** postavite **Jezik dokumenata**, **Valutu**, **Rok plaćanja (dana)** i **Format fakture**.
4. Dodajte kontakt s e-mailom i uključite **Prima fakture**. Izaberite **Sačuvaj**.
5. Otvorite projekat pod **Projekti** i izaberite **Novi ugovor**.
6. Upišite **Broj**, **Vrstu ugovora**, **Budžet (sati)** i **Zaokruži na (minuta)**. Izaberite **Sačuvaj**.

Telefon kontakta upišite kako želite: čuva se kako je upisan. Za Bosnu i Hercegovinu, Njemačku, Austriju i Sjedinjene Američke Države stranica ga prikazuje u obliku te države, čitaocima iz drugih država s pozivnim brojem države, a dodir na broj poziva. Broj bez pozivnog broja mjesta ili države, ili broj koji program ne može razlučiti, prikazuje se kako je upisan. Iza broja može stajati napomena. Od dva broja s kosom crtom između njih poziva se prvi: bolje je dodati drugi kontakt ili drugi broj napisati kao napomenu u zagradi.

Zaokruživanje i najmanje knjiženje računaju se pri odobravanju, za sve što jedna osoba u jednom danu knjiži za isti posao. Važi najbliže pravilo: ugovor, inače klijent, inače firma, i to za oba posebno. Primjer: firma zaokružuje na 15 minuta, klijent na 30, a jedan ugovor na 6. Od 35 minuta fakturiše se 45, kod tog klijenta 60, a po tom ugovoru 36. Isto važi za vrijeme na zahtjevima servisnog centra: tri zahtjeva od po 10 minuta uz zaokruživanje na 15 su 30 fakturisanih minuta u jednom danu, a 45 u tri dana. Izvještaj zahtjeve jednog dana navodi u jednom redu, bez minuta svakog od njih.

Pravilo firme postavlja administrator u postavkama pod **Projekti**. Pravilo klijenta stoji na njegovoj stranici pod **Zaokruživanje fakturisanog vremena**, uz pravo na ugovore cijele firme. Novi ugovor kaže **Kao klijent** i pokazuje vrijednost koja važi; možete izabrati drugu. Tako je i s ugovorom koji nastane iz ponude. Ako klijent plaća zaokruženo vrijeme, napišite to u ponudi: ona sama o tome ne govori. Ugovori od ranije zadržavaju svoje pravilo. Odobreno vrijeme se nikada ne mijenja, ni kada se za isti dan kasnije odobri još vremena.

Ugovor može imati i **Budžet (iznos)**, bez poreza i u valuti projekta. Vidite ga uz pravo na budžete i na cijene sata. U njega se računaju odobreno naplativo vrijeme po svojim cijenama i odobreni troškovi koje plaća klijent. Trošak pripada projektu: ugovoru se računa samo kada projekat nema drugi ugovor. Ono što se ne može uračunati stoji uz brojke, na primjer vrijeme bez cijene ili iznos u drugoj valuti.

**Upozorenja (procenti)** kažu pri kojem dijelu budžeta se obavještavaju vođe projekta i oni koji vode ugovore, posebno za sate i posebno za iznos: do pet brojeva, na primjer 50, 80. Bez broja niko ne dobija obavijest. Budžet nikada ne zaustavlja rad.

**Planirani sati** ispod ugovora kažu koliko sati on ima: **Cijeli ugovor** svaki mjesec ili svaki kvartal, na primjer deset sati podrške mjesečno, ili jedna radna uloga svaki mjesec, svaki kvartal ili za cijelo trajanje (za cijeli ugovor to je njegov budžet sati). Za cijeli ugovor stranica pokazuje i ono što je upisano, a još nije odobreno; isto stoji na svakom zahtjevu servisnog centra čiji je zadatak na tom ugovoru. Odobreno vrijeme računa se za mjesec svog dana, i kada se kasnije ispravi; novi mjesec počinje u ponoć po vremenskoj zoni firme. Na zahtjevu ove sate čita ko smije vidjeti budžete i ko vodi projekat; svi ostali čitaju samo koga da pitaju kada se potroše. Ugovor koji je istekao, zatvoren je ili još nije počeo ne nudi sate: to piše na zahtjevu i na stranici projekta, a stranica i dalje pokazuje šta je iskorišteno. Pravilo može početi kada se sati troše, na primjer da zatraži odobrenje. Stranica projekta tada pokazuje iskorištene i preostale sate ovog mjeseca, ovog kvartala ili ugovora. Računa se odobreno radno vrijeme prije zaokruživanja; vrijeme bez radne uloge računa se za prvu ulogu koju je osoba dobila u projektu, a osoba bez uloge se ne računa ni za jednu. Preostali sati se ne prenose, a ugovor koji počinje usred mjeseca ima pune sate tog mjeseca. Upozorenja ugovora važe i za ove sate, jednom za svaki period. Ovo je planiranje unutar vaše firme: ne stoji ni na jednom dokumentu i nikoga ne sprečava da upiše vrijeme. Radna uloga koja ima sate u ugovoru ne može se obrisati.

Dok unosite porezne podatke, rečenica pod **Porez** kaže kako bi se faktura ovom klijentu danas oporezovala i zašto. Ako nešto nedostaje, na primjer PDV broj, to piše; klijenta ipak možete sačuvati. Ako državi bolje odgovara drugi porezni status, **Preuzmi** ga upisuje. To je samo pregled: faktura ponovo odlučuje na svoj dan. Vidite ga uz pravo za izmjenu poreznih podataka, kada su uključene ponude ili fakture. Za uslugu bez poreza iz Bosne i Hercegovine firmi u EU potreban je PDV broj klijenta.

Ako lista klijenata kaže da neki imaju porezni status koji ne odgovara državi, izaberite **Prikaži ih**, otvorite svakog i ispravite porezni status. Do tada im se faktura ne izdaje. **Prikaži sve** vraća cijelu listu.

Je li PDV broj firme iz druge zemlje EU ispravan? Pitajte javni registar. Administrator to uključuje u postavkama.

1. Otvorite klijenta i pronađite **PDV broj u javnom registru**.
2. Izaberite **Provjeri sada**. Tekst uz dugme kaže šta se šalje i kome.
3. Pogledajte stanje: **Važeći**, **Važeći, ali pod drugim nazivom**, **Nije važeći** ili **Nije provjeren**. Kod drugog naziva uporedite naziv i adresu s klijentom. Kad registar navede dane od kojih do kojih broj važi, oni stoje u odgovoru, a faktura se cijeni po danu usluge. Ako registar ne odgovori, o broju se ne zna ništa: pitajte ponovo kasnije.

Odgovor se čuva kao dokaz: kada, ko, u kojem registru, s **Referencom** ako je ima, a pod **Odgovor kako je stigao** i original. Firma u Bosni i Hercegovini dobija odgovor bez reference. Ako se promijeni broj, naziv ili adresa klijenta ili vaš vlastiti broj, klijent ponovo važi kao neprovjeren; stari dokaz ostaje. Odgovor nikada ne mijenja porez i nikada ne zaustavlja fakturu. Ništa se ne pita samo od sebe, ni pri čuvanju, uvozu ili izdavanju.

Više klijenata odjednom: pod **Klijenti** izaberite **Uvezi CSV**. Prima CSV datoteku i tabelu (XLSX), najviše 2 MB, 500 redova i 60 kolona, s nazivima kolona u prvom redu. CSV datoteka je u UTF-8. Iz tabele se čita prvi list, bez lozinke; brojevi se uzimaju kako ih vidite, pa poštanski broj kao 01067 zadržava nulu. **Provjeri datoteku** pokazuje nove redove, one koji već postoje i one s greškom, uz razlog; ništa se još ne čuva. Pod **Kolone** izaberite koja kolona šta sadrži; potrebni su naziv, ulica i grad. **Uvezi nove klijente** zatim kreira samo nove. Klijent s istim nazivom ili PDV brojem nikada se ne mijenja, ni kada je arhiviran. Dužu listu podijelite na više datoteka. Klijenti se čuvaju po 50: ako se uvoz prekine, poruka kaže koliko ih je kreirano; pošaljite istu datoteku ponovo i uvoz se nastavlja.

Uporedite **Pročitano redova** sa svojom listom. CSV datoteka s navodnikom (") koji nije zatvoren odbija se, uz liniju u kojoj je otvoren. Što datoteka ne sadrži, počinje s vrijednostima novog klijenta: vaša država, vaša valuta, vaš rok plaćanja. Ako datoteka ima kolonu za državu, svaki red je mora imati. Firma u inostranstvu prepoznaje se po PDV broju; bez njega red ima grešku dok kolona **Porezni status** ne kaže šta je klijent. Provjera pokazuje koliko novih klijenata ima koji porezni status. Ove kolone sadrže oznake: država dva slova (BA, DE), porezni status `domestic`, `eu_business`, `non_eu_business`, `private`, `exempt` ili `public_sector`, vrsta `customer`, `prospect`, `partner` ili `supplier`, format fakture `pdf`, `zugferd`, `xrechnung_cii` ili `xrechnung_ubl`. Bez kolone **Porezni status** fizičko lice u vašoj državi unosi se kao domaći klijent. Uvezeni kontakt prima fakture; e-mail bez osobe čuva se pod nazivom klijenta.

Upitnik pored polja kaže čemu polje služi, s primjerom.

**Kako fakture stižu** kaže kako ovaj klijent želi fakture: **E-mailom**, **U portalu klijenta** ili **Na papiru**. Bez izbora je to e-mail.

**Historija** na stranici klijenta pokazuje u jednoj listi šta se s njim desilo: poslane i prihvaćene ili odbijene ponude, početak i zatvaranje projekata, odobrene servisne izvještaje, izdate, poslane, plaćene i stornirane fakture, opomene te otvorene, zatvorene i ponovo otvorene zahtjeve, najnovije prvo. Izaberite vrstu ili godinu; adresa stranice čuva izbor. Vidite samo ono što vaša prava dozvoljavaju. Zahtjev stoji s brojem i naslovom, nikad s porukama ili bilješkama; onaj koji smije vidjeti samo osoba koja ga je poslala ima samo broj. Pročitajte zahtjeve prije nego što nazovete zbog fakture. Oni su dio izdanja Business. Za projekte zatvorene prije ove verzije kao dan stoji planirani kraj, ako je prošao.

<!-- help: Rates::Rates Rates::Surcharges Rates::WorkRoles -->
## Cijene

1. Otvorite **Cijene sata** i izaberite **Nova cijena**.
2. Izaberite **Važi za**, zatim **Cijenu po satu**, **Valutu** i **Od**. Izaberite **Sačuvaj**.
3. Prvo važi cijena postavljena za jedan unos vremena, zatim najuža cijena. Odredite cijene prije odobravanja vremena. Dok nijedna cijena ne važi za projekat, to piše na njegovoj stranici.
4. Cijenu zatvarate s **Završi**. Odobreno vrijeme koje ima vrijednost je zadržava.
5. Prodajna cijena mora biti veća od 0: rad koji ne naplaćujete označite u radnom paketu kao nenaplativ. Trošak može biti 0.

Osoba može na projektu raditi u drugoj radnoj ulozi nego u firmi. Vrijednost vremena tada uzima ulogu na projektu, a trošak ulogu u firmi.

Cijena može važiti i za jedan **Ugovor**, a na projektu, klijentu ili ugovoru i samo za jednu radnu ulogu (**Samo za radnu ulogu**). Cijena ugovora važi za radne pakete povezane s tim ugovorom; cijena dogovorena na radnom paketu, na primjer iz ponude, ostaje.

Cijena u drugoj valuti nego projekat? Pod **Kursna lista** izaberite **Novi kurs**. Kurs smije biti najviše 31 dan stariji od radnog dana. BAM i EUR su fiksni.

Doplate za subotu, nedjelju, praznike, noćni rad i dežurstvo: otvorite **Cijene sata** > **Doplate** i izaberite **Nova doplata**. Unesite posto od cijene ili iznos po satu i za koga važi. Praznik zamjenjuje vikend, a noćni rad i dežurstvo se dodaju. Vrijeme nema tačan sat, zato za noćni rad ili dežurstvo koristite poseban radni paket. Unesite 0 ako klijent ne plaća doplatu. Klijent vidi doplatu u izvještaju i na fakturi. Praznici dolaze iz modula **Odsustva**, prema regiji osobe koja je radila.

Radne uloge: otvorite **Radne uloge** (u meniju uz **Cijene sata** ili istoimenu karticu). Za svaku ulogu vidite ko je ima i od kada, projekte na kojima neko radi u njoj, broj dodijeljenih radnih paketa i gdje se još navodi. Pretraga radi po ulozi, osobi ili projektu. Ko ima ulogu mijenjate s **Nova radna uloga**, **Dodijeli osobi**, **Dodaj u projekat**, **Završi** i **Ukloni**.

S **Preimenuj** mijenjate naziv, a s **Povuci** prestajete koristiti ulogu. Povučena uloga se ne može dodijeliti osobi ili paketu niti koristiti za novu cijenu; već knjiženo vrijeme, cijene i izdate fakture je zadržavaju. **Vrati** je ponovo čini dostupnom.

**Obriši** radi samo za ulogu bez historije: bez cijene, vremena ili štoperice, ponavljajućeg knjiženja, stavke ponude i odobrenog vremena osobe dok ju je imala. S njom se uklanjaju dodjele osobama, projektima i radnim paketima, nakon što potvrdite popis. Radni paket bez druge uloge tada je otvoren svima na projektu. Uloga s historijom pokazuje gdje se navodi; umjesto brisanja je povucite.

Cijene kod klijenta i ugovora: stranica klijenta i dijalog ugovora po ulozi pokazuju satnicu koja danas važi i odakle dolazi; **Dodaj cijenu** otvara dijalog cijene s već izabranim nivoom. Vidi ih samo onaj ko upravlja prodajnim cijenama. Cijene pojedine osobe ili radnog paketa nisu na ovoj listi.

<!-- help: Quotes::Quote -->
## Prilozi uz ponudu

Na nacrtu ponude pod **Prilozi** izaberite **Dodaj prilog**: PDF, slike, Word, Excel, tekst ili CSV, do 25 MB po prilogu i najviše 10. Strelice mijenjaju redoslijed. PDF ponude navodi njihova imena, e-pošta ih nosi sa sobom, a stranica iza linka ih nudi za preuzimanje. Ako su zajedno veći od 10 MB, e-pošta nosi samo link i to kaže; kopija (CC, BCC) tada kaže da prilozi nisu uz nju. Nakon slanja prilozi se ne mogu mijenjati; nova verzija ih preuzima i tamo ih možete promijeniti. Kopija ponude (**Kopiraj**) ne preuzima priloge, jer može biti za drugog klijenta. Prilog koji provjera virusa zaključa ne šalje se i ne nudi.

<!-- help: Quotes::Quote -->
## Potvrda narudžbe i otpremnica

Potvrda narudžbe: na prihvaćenoj ponudi **Napravi potvrdu narudžbe** daje prihvaćenim stavkama i iznosu vlastiti broj (OC-...). Pravi se jednom i poslije se ne mijenja; **Pregled potvrde narudžbe** je prikazuje prije toga. Format broja se postavlja u Postavke > Ponude. Kupac mora biti aktivan klijent, a ne potencijalni. Nacrt fakture napravljen iz ponude navodi potvrdu.

Otpremnica: na prihvaćenoj ponudi **Napravi otpremnicu** uzima isporučene količine (upisano je preostalo; 0 izostavlja stavku). Pogrešnu otpremnicu poništite dugmetom **Poništi** uz razlog. Ne prikazuje cijene, dobija svoj broj (DN-...) i navodi se na fakturi napravljenoj iz ponude. Ako je nacrt fakture već navodi, odbacite nacrt prije nego što poništite otpremnicu.

<!-- help: Signoff::Signoffs -->
## Potvrda klijenta

Ako je modul **Potvrda klijenta** uključen, u meniju vidite **Potvrda klijenta** sa svim odobrenim servisnim izvještajima.

1. Izaberite **Pošalji klijentu**, označite kontakte i pošaljite, ili izaberite **Napravi link** i sami predajte link.
2. Klijent čita izvještaj bez korisničkog računa, upiše komentar ili ga odobri svojim imenom. Vi dobijate obavijest.
3. **Historija** pokazuje ko je šta i kada uradio. IP adresu i otisak izvještaja vide osobe s pravom `signoff.view_evidence`.
4. **Povuci** gasi sve linkove. Ako se vrijeme u izvještaju promijeni, više se ne može odobriti: napravite novu verziju i zatražite ponovo.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Ulazne fakture

Ako je modul **Ulazne e-fakture** uključen, u meniju vidite **Ulazne fakture**. Čita XRechnung kao XML i ZUGFeRD ili Factur-X kao PDF. PDF bez podataka fakture se tu odbija: takvu fakturu unesite ručno.

1. Izaberite fajl i **Učitaj**, ili neka dobavljači šalju fakture u vaše sanduče za e-fakture.
2. Pročitajte fakturu. **Molimo provjerite** navodi šta se ne slaže, kupca koji niste vi i drugu fakturu s istim brojem. To vas nikad ne zaustavlja.
3. Provjerite prijedlog projekta, radnog paketa i vrste troška, izmijenite ga ili dodajte redove, zatim izaberite **Potvrdi troškove**. Ono što izostavite ne pripada nijednom projektu.
4. Nije za vas? Izaberite **Odbij** i navedite razlog. Fajl ostaje sačuvan, a ako je to bila greška, troškove možete potvrditi i kasnije.
5. Je li ista kupovina već unesena kao trošak? Stranica to pita. **Isti trošak** znači da se u rezultatu računa samo faktura, **Dva troška** da se računaju oba.

Projekat pokazuje potvrđene troškove kao **Trošak dobavljača** pored troška sati, onima koji smiju vidjeti troškove. Pregled **Marža** računa samo sate. Firme koje ne odbijaju ulazni PDV knjiže iznos s porezom, a kod poreza druge države to rade svi. Porez na promet Sjedinjenih Američkih Država uvijek je dio troška.

Faktura na papiru ili u običnom PDF-u: izaberite **Unesi ručno**, upišite dobavljača, broj, datum, rok plaćanja, valutu, ukupno bez poreza, porez (0 ako ga nema) i ukupno s porezom, a PDF ili fotografiju dodajte ako je imate. Ukupno bez poreza plus porez mora biti ukupno s porezom, inače se ništa ne čuva. Ako dobavljač već ima fakturu s tim brojem, dobijate upozorenje i ništa se ne čuva dok ne pritisnete **Ipak sačuvaj**; u rezultatu se i dalje računa kao jedan trošak. **Država dobavljača** uz vaš porezni status odlučuje da li je porez trošak: ostavite kao u listi firmi ili izaberite drugu državu za stranog dobavljača kojeg nema u listi. Faktura nosi oznaku **Ručni unos** i dalje radi kao primljena. Ne može se mijenjati: pogrešan unos odbijte i unesite ponovo. Knjižno odobrenje se ne može unijeti ručno.

Faktura pokazuje **Plaćanje otvoreno** ili **Plaćeno** s datumom. Plaćena postaje potvrdom isplate na stranici bankovnog računa (pogledajte **Bankovni računi i izvodi**). Za račun plaćen gotovinom, karticom, s drugog računa ili davno izaberite **Označi kao plaćeno** na fakturi, ili ih prvo označite više u listi (**Samo otvorene fakture** pokazuje šta je preostalo, a polje u zaglavlju označava sve). Upišite **Dan plaćanja** i po želji **Napomenu**: kao plaćen se računa cijeli otvoreni iznos, za sve izabrane fakture ili nijednu. Novac se ne prenosi i rezultat se ne mijenja. **Poništi plaćanje** na fakturi je ponovo otvara; plaćanje preko banke poništava se na stranici bankovnog računa. Plaćena faktura se ne može odbiti dok se plaćanje ne poništi.

Jedan račun se u rezultatu računa jednom: isti dobavljač, isti broj (velika slova i razmaci nisu važni), ista vrsta i ista godina izdavanja. Knjižno odobrenje ili račun iz druge godine s tim brojem računa se zasebno.

Administrator postavlja sanduče pod **Sanduče za e-fakture**: server e-pošte, korisničko ime i lozinku sandučeta koje služi samo za fakture. Nove poruke se čitaju svakih 15 minuta. Na ovu adresu može pisati svako: prije plaćanja uporedite bankovni račun.

<!-- help: Timesheets::Periods -->
## Zaključenje mjeseca i korekcije

1. Otvorite **Zaključenje mjeseca** i idite na mjesec. Provjerite koliko unosa nije odobreno.
2. Odobreno vrijeme nije tačno? Izaberite **Ispravi**, upišite **Tačno vrijeme** i **Razlog**, zatim **Sačuvaj**. Vlastito vrijeme ne možete ispraviti. Izuzetak: radite sami i u postavkama je uključeno **Sam odobravam svoje vrijeme i troškove**.
3. Izaberite **Zaključaj mjesec**. Više ne prima knjiženja, izmjene ni korekcije.
4. Nešto treba izmijeniti? Izaberite **Otključaj mjesec** i navedite **Razlog**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Brze radnje i kartice statusa

1. Na **Nadzornoj ploči** velika dugmad na vrhu (**Napiši fakturu**, **Učitaj račun**, **Dodijeli uplate**) jednim klikom otvara pravi dijalog ili stranicu. Vidite samo ono što smijete koristiti. **Učitaj račun** otvara novi trošak.
2. U **Fakturama** kartice **Sve**, **Nacrt**, **Otvorena**, **Dospjele** i **Plaćena** pokazuju koliko faktura sadrže. Kartica zadržava vašu pretragu i ostale filtere; **Otvorena** broji i dospjele.

<!-- help: Invoices::Invoices Quotes::Quotes Projects::Portfolio Work::Board -->
## Sačuvajte pogled na listu

1. Postavite filtere i redoslijed faktura, ponuda, portfolija, troškova za odobravanje, servisnih izvještaja, kalendara tima ili table kako vam treba.
2. Pod **Sačuvani pogledi** izaberite **Sačuvaj ovaj pogled** i dajte mu naziv.
3. Izaberite ko ga vidi: **Samo ja** ili **Svi koji smiju otvoriti ovu listu**.

Izaberite **Prošli mjesec** ili **Ovaj mjesec** umjesto mjeseca po imenu, pa se pogled pomjera s kalendarom: otvoren u avgustu, **Prošli mjesec** je juli. Prikazuje se i izvještaj čiji period samo dodiruje mjesec.

Ko otvori podijeljen pogled, vidi samo ono što mu dozvoljavaju njegova prava. **Stavi na početnu stranu** pokazuje na početnoj strani koliko unosa pogled danas ima, za najviše dvanaest pogleda; table nemaju takvu brojku. Ako filter više ne važi, na primjer jer je klijent uklonjen, pogled se otvara bez njega i to kaže. Pogled mijenja ili uklanja samo onaj ko ga je napravio.

<!-- help: Dashboard -->
## Rezultat perioda

Kartica **Rezultat perioda** na **Nadzornoj ploči** pokazuje prihode, rashode i rezultat po mjesecima za zadnjih 12 mjeseci, neto, u valuti vaše firme. **Prikaži kao tabelu** ispisuje iznose.

- **Prihodi**: izdate fakture po datumu izdavanja, plaćene ili ne. Djelimični storni i storna umanjuju mjesec u kojem su izdati.
- **Rashodi**: odobreni troškovi po danu nastanka, bez poreza koji dobijate nazad. Uz modul **Ulazne e-fakture** i fakture dobavljača koje niste odbili, po datumu izdavanja.
- **Ne računa se**: nacrti, još neodobreni troškovi, iznosi u drugim valutama bez kursa na dokumentu i troškovi koji ovdje nisu evidentirani, kao plaće ili najam. To nije dobit iz vaših poslovnih knjiga.
- **Isti trošak dva puta**: ako je kupovina unesena kao trošak i primljena kao faktura dobavljača, računa se dva puta dok ne odgovorite na pitanje na stranici te fakture. Pita se za odobren trošak s istim iznosom i valutom, najviše 10 dana od datuma fakture. **Isti trošak** znači da se računa samo faktura, **Dva troška** da se računaju oba. Zapisi se ne mijenjaju, a odgovor možete povući. Potrebna su prava obrade ulaznih faktura i odobravanja troškova.
- **Euri kod firme u KM**: faktura u eurima na kojoj piše protuvrijednost u KM računa se po tom fiksnom kursu, i kartica to kaže.
- **Ko je vidi**: samo ko smije vidjeti fakture i odobravati troškove za cijelu firmu, a uz uključen modul i ulazne fakture. Po zadanim pravima to su administratori i kontroleri. Potrebni su **Fakture** te **Troškovi** ili **Ulazne e-fakture**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Izrada fakture

1. Otvorite **Fakture**, kliknite **Nova faktura** i izaberite **Iz vremena**.
2. Izaberite **Projekat**, **Usluga od** i **Usluga do**, zatim **Napravi nacrt**.
3. Provjerite stavke. S **Uredi** dodajete vlastite. Sati po ugovoru s dogovorenom cijenom (fiksna cijena, paušal, održavanje, paket sati) su izostavljeni, a nacrt kaže koliko ih je: dogovoreno se fakturiše po ugovoru. Servisni izvještaj je ono što je klijent odobrio, pa se iz njega ništa ne izostavlja: ako sadrži takve sate, nacrt se odbija i navodi ugovor. Napravite izvještaj samo za ugovor ili radni paket koji se fakturiše po satu.
4. Riješite sve pod **Prije izdavanja fakture:**.
5. Izaberite **Izdaj fakturu**. Potvrdite kodom iz aplikacije za autentifikaciju; vraćate se na nacrt. Za druge fakture u sljedećih 5 minuta ne treba novi kod.
6. Ponovo izaberite **Izdaj fakturu** i potvrdite. Faktura dobija broj i više se ne mijenja.

Prije izdavanja možete otvoriti **Pregled**: nacrt kao PDF sa oznakom „Nacrt“ preko stranice i bez broja. Ništa se ne pohranjuje i broj se ne troši; to nije važeća faktura.

Bez vremena s projekta? Pod **Nova faktura** izaberite **Slobodna faktura**. Prihvaćena ponuda bez fakture nalazi se pod **Iz ponude**. Nepotreban nacrt: **Više**, zatim **Odbaci nacrt**.

**Broj ugovora** stoji na fakturi i u e-fakturi. Upisuje se sam kada je sve vrijeme na nacrtu knjiženo na jedan ugovor; inače ga po potrebi upišite pod **Uredi**.

<!-- help: Invoices::Invoices Invoices::Invoice Quotes::Quote -->
## Avans i konačna faktura

Avansom tražite dio iznosa prije nego što je posao urađen. Za sada je dostupan samo firmama u Bosni i Hercegovini koje nisu u sistemu PDV-a. Ostalima se ne nudi, jer pravila za njih još nisu potvrđena.

1. Izaberite **Nova faktura**, zatim **Avans**. Izaberite projekat ili klijenta.
2. Upišite dogovoreni iznos i postotak, ili samo iznos. Pod **Ugovor ili narudžba na koju se odnosi** upišite na šta se avans odnosi.
3. Izdajte avansnu fakturu kao svaku drugu: dobija broj iz istog niza. Kada novac stigne, evidentirajte uplatu.
4. Kada je posao urađen, napravite fakturu na cijeli iznos. U **Uredi** pod **Odbij avanse** označite avans. Faktura pokazuje cijeli iznos, svaki avans sa brojem i datumom, i koliko je ostalo za platiti.

Iz prihvaćene ponude: na ponudi izaberite **Avans**. Ponuda ostaje otvorena za konačnu fakturu.

- Svaki avans odbija se samo jednom i tek kada je plaćen. Neplaćeni dio prvo stornirajte.
- Jedan avans ne može se podijeliti na više faktura. Uz mjesečno fakturisanje pišite avanse najviše do iznosa jedne fakture.
- Konačnu fakturu ste odobrili u cijelosti i pišete novu? Avans i dalje drži stara faktura, pa vas nacrt na to upozorava i kaže kako da ga oslobodite.
- Avansi su veći od konačne fakture? Prvo vratite razliku djelimičnim stornom avansa.
- Avans koji je odbila izdata faktura ne može se stornirati dok se ne stornira ta faktura. Kada nju stornirate, avans je opet slobodan.

<!-- help: Invoices::Recurring -->
## Ponavljajuće fakture

Za paušale, održavanje i pretplate otvorite **Fakture** > **Ponavljajuće fakture** i kliknite **Nova ponavljajuća faktura**.

1. Unesite naziv, klijenta, prvi dan prvog perioda, ritam i stavke. Prvi dan može biti u prošlosti: svaki period od tada dobija nacrt.
2. Izaberite da li nacrt nastaje na početku perioda ili nakon njega.
3. Kada nacrt nastane, dobijate obavijest. Provjerite ga i izdajte kao i inače; ništa se ne izdaje samo od sebe.

Nove cijene važe od sljedećeg nacrta. Za kraj unesite posljednji dan nekog perioda kao **Posljednji dan**. Ako nacrt nije mogao nastati, razlog piše u listi, a Projektrack pokušava ponovo svaki sat. Nacrt koji obrišete ne nastaje ponovo.

Ako nacrt nastaje na početku perioda, fakturišete unaprijed. Pregled to navodi, a fakturu možete izdati odmah. Da li porez nastaje s fakturom ili s uplatom zavisi od države: pitajte jednom svog poreznog savjetnika.

**Ugovori o paušalu i održavanju:** na projektu, **Postavi mjesečnu fakturu** pored ugovora popunjava dijalog klijentom, brojem ugovora i datumima; iznos upisujete vi. U **Periodičnim fakturama** vidite i koji aktivni ugovori je nemaju. Za period koji počinje prije ugovora ili prelazi njegov kraj ne nastaje nacrt. Zatvoren ugovor dobija nacrte samo za periode do svog datuma završetka, a bez tog datuma nijedan. Razlog stoji kod periodične fakture. Nacrt iz vremena upozorava kada se njegov ugovor već fakturiše na ovaj način.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Slanje, e-faktura, uplata

1. Preuzmite **PDF**. Kod formata **ZUGFeRD** XML je u njemu. **XRechnung** dodaje dugme **XML**. **Pregled** otvara isti dokument u prozoru preko stranice; gdje ga preglednik ne može prikazati (mnogi telefoni), prozor nudi preuzimanje. Postoji i kod ponuda, statusnih i servisnih izvještaja te opomena.
2. Izaberite **Pošalji e-mailom**. Kontakti koji primaju fakture su označeni; po potrebi dodajte druge adrese, kopije, vlastiti naslov i poruku ili jedan dodatni fajl (do 10 MB). Svaka adresa dobija zasebnu poruku. **Poslano e-mailom** pokazuje stanje, a **Pošalji ponovo** ponavlja neuspjelu poruku. Kod XRechnung se šalje i XML. Adresa koja nije kontakt klijenta i nikad nije dobila njegovu fakturu navodi se prije nego što išta ode: provjerite je, označite **Adrese su tačne** i pošaljite ponovo; Projektrack može tražiti i vašu lozinku ili kod.
3. Izaberite **Evidentiraj uplatu** i upišite **Iznos** i **Datum**. Moguće su djelimične uplate.
4. **Otvorene stavke** pokazuju šta nije plaćeno i dane kašnjenja.

Pod **Postavke**, **Fakture** firma može odrediti nakon koliko mjeseci se tekst i dodatni prilog poslanih faktura brišu. Bez toga ništa se ne briše; faktura i zapis kome je i kada poslana ostaju uvijek.

XRechnung zahtijeva **Leitweg-ID** i kontakt klijenta s e-mailom te vaše kontakt podatke i **IBAN** u postavkama. Prije izdavanja Projektrack provjerava zbirove, porez, jedinice i adrese e-fakture prema pravilima formata. Šta nije u redu piše riječima pod **Prije izdavanja fakture:**, a **Riješi** vodi na mjesto gdje se to ispravlja. **Provjere e-fakture** kaže koje se provjere rade; ako vaš server ima i službena pravila, **Provjeri sada** ih pita odmah, a faktura koju ona odbiju se ne izdaje. Ako službena provjera nije odgovorila, izdata faktura to kaže, samo za vašu firmu. Običan PDF se tako ne provjerava.

Editor nacrta (**Uredi**) je zasebna stranica. Mijenja sve odjednom, dok kucate pokazuje pored kako će faktura izgledati (na užem ekranu kao drugi korak), ništa pri tome ne čuva, i čuva jednim klikom: period, stavke, uvodni i završni tekst (zadani dolazi iz dizajna fakture), popust na cijeli nacrt, broj narudžbe i mjesto isporuke te vlastita polja. **Sačuvaj nacrt** čuva izmjene, **Završi** ih sačuva i nastavlja na izdavanje fakture, a izlazak s nesačuvanim izmjenama prvo pita. Popust se može dati i po stavci (**Popust %**). **Interna napomena** je samo za vaš tim i može se mijenjati i kasnije. Iznad liste možete pretraživati, filtrirati, poredati i **Izvesti CSV**. **Rok plaćanja (dana)** je prazan kada vrijedi rok klijenta; upišite broj ili odaberite dan u polju **Datum dospijeća ako se izda danas**, a oba polja ostaju usklađena. Dospijeće fakture računa se u kalendarskim danima od dana izdavanja. Nacrti iz vremena, izvještaja, ponude ili periodične fakture počinju s rokom klijenta.

Ispod stavki editor pokazuje **Neto**, porez za svaku stopu i **Bruto**, uz **Popust** ako ga ima, čim na trenutak prestanete kucati. Dok je stavka nepotpuna, posljednji zbir ostaje, posivljen. Time se ništa ne čuva, a o porezu se odlučuje pri izdavanju fakture. Ako se o porezu još ne može odlučiti, umjesto poreza i zbira stoji razlog.

Kod klijenta koji fakture prima u portalu ili na papiru pored maila stoji **Označi kao predato u portalu** ili **Označi kao poslano na papiru**. Preuzmite datoteku, sami je predajte i zabilježite dan i broj potvrde. Time se ništa ne šalje. Kod XRechnung predajte XML datoteku: ona je faktura. Opomene kažu kada dostava nije zabilježena: s dokazom počinjete sigurnije.

<!-- help: Dunning::Dunning -->
## Opomenite za dospjele fakture

Ako je modul **Opomene** uključen, u meniju je stavka **Opomene**.

1. **Dospjele fakture** pokazuju za svaku fakturu posljednju i sljedeću opomenu. Označiti možete one kojima je sljedeća opomena na redu.
2. Kliknite **Napravi i pošalji**: kontakti koji primaju fakture dobijaju dopis i fakturu. Sa **Samo napravi** preuzimate PDF pod **Izdate opomene** i šaljete ga sami. Ako je neka adresa nova za klijenta, stranica je navodi: provjerite je, označite i pošaljite ponovo.
3. Faktura je sporna? Kliknite **Zaustavi opomene** i unesite razlog. Opomene se ne šalju do tog dana ili dok ne kliknete **Ponovo uključi opomene**.

Prvo upišite uplate: opomena traži iznos koji je u tom trenutku otvoren. Izdata opomena se nikad ne mijenja.

Naknada i kamata traže se u dopisu, ali se ne dodaju na fakturu, pa **Otvorene stavke** pokazuju samo iznos fakture. Ono što po njima stigne knjižite u računovodstvu. Kamata teče nakon posljednjeg dana za plaćanje; rok koji pada na vikend ili praznik pomjera se na sljedeći radni dan. Privatni klijenti u nivoima opomena imaju svoju stopu kamate: bez nje se od njih kamata ne traži.

<!-- help: Invoices::Invoice -->
## Storno

1. Otvorite izdatu fakturu i izaberite **Storniraj fakturu**. Potvrdite kodom iz aplikacije za autentifikaciju.
2. Izdaje se storno s vlastitim brojem. Vrijeme se može ponovo fakturisati.
3. Evidentirana je uplata? Prvo je poništite negativnom uplatom: **Evidentiraj uplatu** se vidi i na plaćenoj fakturi.

<!-- help: Invoices::Invoice -->
## Ispravka, kopija i valuta

1. Izdata faktura se ne mijenja. Izaberite **Ispravi** i potvrdite kodom iz aplikacije za autentifikaciju: faktura se stornira stornom s vlastitim brojem i otvara se novi nacrt s njenim stavkama. Ispravite nacrt i izdajte ga. Vrijeme i servisni izvještaj ostaju uz novi nacrt, koji navodi fakturu koju zamjenjuje; ako odbacite nacrt, mogu se ponovo fakturisati.
2. **Kopiraj** pravi novi nacrt s istim klijentom i stavkama iz bilo koje fakture, kao predložak. Nacrt se mijenja do izdavanja. Redovi vremena zadržavaju iznos u cent dok im ne promijenite sate, cijenu ili popust.
3. Na nacrtu s ručnim stavkama izaberite **Valuta** (BAM, EUR ili USD): sve cijene se preračunavaju po današnjem kursu. BAM i EUR imaju fiksni kurs 1,95583; za USD prvo unesite kurs pod **Cijene** > **Kursna lista**. Pitanje pokazuje kurs, dan kursa i ukupan iznos prije i poslije. Kurs se ispisuje na fakturi, s danom kursa. Stavka čiju cijenu otada niste mijenjali dobija tačno raniju cijenu kad se vratite na prvu valutu; ako to važi za sve stavke, kurs se ne ispisuje. Nacrt iz vremena ili servisnog izvještaja ostaje u valuti projekta; kopirajte ga da promijenite valutu. Valutu zadržava i nacrt s troškovima, nacrt avansa i nacrt iz narudžbe, a stranica kaže zašto. Cijenu dogovorenu u ponudi ili ponavljajućoj fakturi možete preračunati, ali stranica to ne predlaže.

<!-- help: Rates::Rates Rates::Margin -->
## Cijene uloge i jednog unosa

1. Cijena projekta može važiti samo za jednu radnu ulogu: pod **Samo za radnu ulogu** izaberite ulogu. Osobe u toj ulozi je dobijaju prije cijene za sve na istom nivou.
2. Radna uloga završava na određeni dan: vrijeme poslije toga uzima cijene bez uloge.
3. Uz pravo postavljanja cijene unosa, jedan unos vremena dobija vlastitu cijenu prije odobrenja. Nakon odobrenja njegova vrijednost je zamrznuta. Cijena važi za minute koje ste vidjeli. Ako se unosu kasnije dodaju minute, ona prestaje i ponovo važi uobičajena cijena; manje minuta ili drugi tekst je ne mijenjaju. Provjerite unos prije odobrenja i ponovo postavite cijenu ako treba važiti za sve minute. Ko je cijenu postavio, dobija obavijest, a revizijski zapisnik čuva staru. Odobreno vrijeme je drugačije: ako se kasnije ispravi, sve njegove minute zadržavaju cijenu s kojom je odobreno, i ručno postavljenu.
4. **Marža** prikazuje vrijednost, trošak i maržu svakog unosa pod **Po unosu**.
5. Stranica projekta prikazuje **Maržu** svakog ugovora i radnog paketa, u iznosu i procentu, onima koji smiju vidjeti satnice i troškove: prodajna vrijednost manje trošak i ono što su dobavljači fakturisali. Kod fiksne cijene, mjesečnog paušala, održavanja i paketa sati uzima se ono što je do sada fakturisano. Faktura koju pišete slobodno, bez projekta, računa se kada na njoj stoji broj ugovora. Dok neko vrijeme nema vrijednost ili trošak, marža je „nije poznato“, a stranica kaže koliko unosa nedostaje. **Plan i ostvarenje** na vrhu stranice sabira sve to za projekat.
6. Troškovi zaposlenih koje klijent ne plaća stoje pored troška projekta, a ne u njemu. Ako treba da se računaju, unesite prvi dan pod **Administracija** > **Postavke** > **Projekti**, na primjer 2027-01-01: raniji ostaju pored, pa se marže prije tog dana ne mijenjaju.

<!-- help: Rates::Rates -->
## Više radnih uloga jedne osobe u projektu

1. Otvorite **Cijene sata**, pronađite **Radne uloge u projektima** i izaberite **Dodaj u projekat**. Izaberite osobu, projekat i radnu ulogu. Ponovite to za svaku ulogu u kojoj osoba radi na tom projektu.
2. Svakoj ulozi dajte cijenu s **Nova cijena**: pod **Važi za** izaberite projekat, a pod **Samo za radnu ulogu** ulogu. Uloga bez cijene ima poruku **Nema cijenu za ovu ulogu: naplaćuje se po ostalim cijenama**.
3. Osoba sada knjiži u jednom redu za svaku ulogu. Uloga ostaje uz unos, vidi je ko odobrava vrijeme, a nose je i servisni izvještaj i stavka fakture napravljene iz vremena.
4. Prva uloga na listi je glavna. Ona važi gdje nijedna uloga nije izabrana: za vrijeme knjiženo iz zadatka, ponavljajuća knjiženja, vrijeme knjiženo bez mreže i vrijeme knjiženo prije nego što su uloge dodijeljene.
5. **Ukloni** oduzima ulogu. Knjiženo vrijeme je zadržava, ali se u njoj više ne može knjižiti novo.

Zaokruživanje i minimalno vrijeme računaju se jednom za svaku osobu, radni paket, ulogu, dan i ugovor, jer je svaka uloga stavka s vlastitom cijenom.

## Drugi pogled: druga osoba odobrava prije slanja

Kad vaša firma postavi iznos, ponuda ili faktura od tog iznosa ide klijentu tek kad je odobri druga osoba. Ispod tog iznosa ništa se ne mijenja.

1. Na nacrtu pod **Drugi pogled** odaberite **Zatraži odobrenje**. Svi koji smiju odobriti dobiju obavijest, a stoji im i na početnoj stranici.
2. Druga osoba otvori nacrt i odabere **Odobri**, ili **Odbij** s razlogom. Niko ne može odobriti ono što je sam napisao, mijenjao ili za šta je tražio odobrenje; kod ponude to važi za sve njene verzije. Ako su svi s tim pravom radili na nacrtu, administrator daje pravo još jednoj osobi.
3. Nakon odobrenja pošaljite ponudu ili izdajte fakturu kao i uvijek. Faktura tek tada dobija broj.

Odobrenje važi tačno za ono što je bilo prikazano. Kad se promijeni cijena, tekst, porezni slučaj ili dan dospijeća, zatražite ga ponovo. Naknadno se smije dodati samo broj fiskalnog računa. Svako odobrenje važi jednom. Ono ne ističe i ne može se povući: ako se predomislite, javite osobi koja šalje dokument ili promijenite nacrt. Nakon odbijanja se za isti nacrt odobrenje može tražiti ponovo, i od nekog drugog; historija pokazuje oba odgovora.

Odobrenje znači da je druga osoba pogledala dokument. To nije pravna ni porezna provjera.

Kod ponude se računa sve što klijent može odabrati, bez poreza. Kod fakture se računa iznos s porezom, prije odbitka avansa. Ponuda ili faktura u valuti bez kursa iz zadnjih 31 dan uvijek treba odobrenje. Iznos se prije poređenja zaokružuje kao na dokumentu.

**Popusti se prema iznosu ne vide.** Računa se iznos nakon svih popusta. Faktura od 10.000,00 s popustom od 100 % iznosi 0,00 i ne treba odobrenje, a isto važi za fakturu sa stavkom od 10.000,00 i stavkom od -9.500,00. Ako vaša firma želi drugi pogled na velike popuste, dogovorite to: program ga ne traži.

Iznosi u pravilu i u drugom pogledu nisu uvijek isti:

| Dokument | U uslovu pravila | U drugom pogledu |
|---|---|---|
| Završna faktura od 2.340,00 s odbijenim avansom od 1.170,00 | 1.170,00 | 2.340,00 |
| Poslana ponuda od 3.000,00 s opcijom od 2.000,00 | 3.000,00 | 5.000,00 |

Ponuda se mjeri bez poreza, a faktura s porezom. Ako je za obje postavljen iznos 1.000,00, ponuda od 900,00 ne treba odobrenje, a njena faktura od 1.053,00 treba.

Od tog iznosa odobrenje trebaju i storno, ispravka i djelimični storno: prozor to kaže i nudi **Zatraži odobrenje**. Nakon odobrenja ponovite isto, s istim razlogom i istim iznosima. Djelimična storna jedne fakture se sabiraju: od onog koji zajedno s ranijim dostigne iznos, svako treba odobrenje.

Ponavljajuća faktura čeka kao nacrt, a odobrenje se odmah traži od onih koji ga smiju dati. Ono što je izdato prije uključivanja ostaje kako jeste.

<!-- help: Invoices::Invoice -->
## Prije izdavanja, brojevi i djelimični storno

1. Nacrt navodi **Provjerite prije izdavanja:** kada se porezna zemlja razlikuje od adrese za fakturisanje ili kada je vrijeme na nacrtu ispravljeno nakon izrade. Za fakturisanje ispravke napravite novi nacrt. Javlja i kada je registar rekao da PDV broj na ovoj fakturi nije važeći ili ga vodi pod drugim nazivom, ili, dok je provjera uključena, kada firma iz druge zemlje EU nije provjerena u posljednjih 30 dana. Fakturu ipak možete izdati.
2. **Izdaj fakturu** izdaje tačno ono što ste vidjeli. Ako se u međuvremenu nešto promijenilo, nacrt traži da ponovo pogledate.
3. Nacrt se izdaje na jeziku dokumenata koji klijent ima u tom trenutku.
4. U postavkama fakturisanja postavite **Prefiks broja fakture** i **Prvi broj fakture** (bez vlastite godine samo prije prve fakture), i isto za storna. Bez vlastitog formata dva prefiksa moraju biti različita, a prefiks koji je druga serija već koristila ove godine se odbija. Za nastavak serije iz drugog sistema unesite **Godinu prvih brojeva** (ova ili sljedeća) uz prve brojeve: vrijede samo za tu godinu, jednako za fakture i storna, i ne mogu se više mijenjati kada je izdat broj te godine. Kada brojevi postoje, novi prvi broj bez godine se odbija jer ne bi ništa promijenio. **Format broja fakture** (i storna) sastavlja se od `{prefix}`, `{year}` ili `{yy}` i `{number}` ili `{number:3}` (najmanje tri cifre), spojenih znakom `-`, `/` ili bez znaka, na primjer `{prefix}-{year}-{number:3}` daje RE-2026-003. Godina je obavezna, a brojevi kreću iznova svake godine. Novi format vrijedi za dokumente izdate poslije; izdati dokumenti zadržavaju svoj broj. Ponude imaju svoj prefiks, format i prvi broj u postavkama ponuda. Znak `/` u broju postaje `-` u imenu datoteke. Projektrack osigurava da se nijedan broj ne izda dvaput i da nijedan ne bude preskočen unutar godine; brojeve vašeg ranijeg sistema ne može provjeriti. Prije promjene formata usred godine pitajte računovođu.
5. Pogrešan djelimični storno: otvorite ga, izaberite **Povuci djelimični storno** i navedite razlog. Storno sa vlastitim brojem ga povlači; ništa se ne briše. Faktura je ponovo otvorena. Potpuno umanjena faktura prikazuje **Potpuno umanjeno**.
6. Svaki izdani dokument može se preuzeti kao **Word**. Word datoteka je kopija i to piše ispod naslova; PDF ili e-faktura ostaje mjerodavni dokument.
7. Izdavalac iz BiH: faktura se ne može izdati bez **Broja fiskalnog računa** (BF). Upišite ga dugmetom tog naziva na nacrtu. Zakonske napomene se štampaju na engleskom i bosanskom; na dokumentu na njemačkom na njemačkom i bosanskom.
8. Faktura u EUR pokazuje i iznos u KM po kursu 1,95583. Na drugom jeziku dokumenta zakonske napomene stoje i na bosanskom.
9. U postavkama fakturisanja unesite **Registarski broj**, **Registarski sud** i **Direktora ili direktore** ako ih dokumenti moraju pokazivati. Svako polje se štampa na fakturama, ponudama i Word datoteci kada je popunjeno; registarski broj ide u e-fakturu, a sud i direktori kao dodatne pravne informacije. **IBAN**, **BIC** i **E-pošta** kontakta provjeravaju se kada ih promijenite: IBAN po državi, dužini i kontrolnim ciframa, BIC po obliku. Domaći broj računa nije IBAN: upišite ga u polje za banku.
9. Ako niste u sistemu PDV-a, a fakturišete firmi u inostranstvu, faktura navodi da usluga nije oporeziva u BiH, a za firmu iz EU i prenos porezne obaveze. Tekst napomena potvrdite sa svojim računovođom.
10. Ako niste u sistemu PDV-a, nacrt upozorava kad izdate fakture u godini dostignu 90.000 KM (prag je 100.000 KM). Broje se samo fakture izdate u Projektracku; storno prošlogodišnje fakture ne umanjuje ovu godinu. Upozorava i kad bi izdavanje samog nacrta dostiglo 100.000 KM.

<!-- help: Invoices::SalesTax -->
## Porez na promet u SAD

Za firme u Sjedinjenim Američkim Državama. Otvorite **Fakture** > **Porez na promet**.

1. Izaberite **Dodaj stopu**: prvo savezna država, zatim okruzi, gradovi i posebne zone, svaki s prvim ciframa svojih ZIP kodova. Stope preuzmite od porezne uprave savezne države.
2. **Usluge su ovdje oporezive** uključite samo gdje država oporezuje usluge.
3. Unesite samo države u kojima morate naplaćivati porez. Nigdje drugdje se ne obračunava.
4. Stopa se mijenja? Dodajte novu s njenim prvim danom. Izdane fakture zadržavaju svoju.

**Porez na promet po mjestu** daje iznose za vaše prijave. Projektrack ne poznaje zakon i ne predaje prijave: pitajte poreznog savjetnika gdje morate naplaćivati porez.

<!-- help: Invoices::Accounting -->
## Izvoz za računovođu

Otvorite **Fakture** > **Računovodstvo** i izaberite period.

- **CSV** i **XLSX** sadrže sve izdane dokumente i uplate za tabelu. **IIF** je za računovodstvene programe na računaru i sadrži samo vašu valutu.
- **Izvod otvorenih stavki** daje klijentu PDF s onim što je fakturisano, plaćeno i otvoreno.

Za prihvaćenu ponudu dugme **Napravi fakturu** pravi nacrt s istim stavkama i popustima; ako postoji projekat, sati se fakturišu iz unesenog vremena. Kad unosite prihvatanje poslane ponude, **Napravi i nacrt fakture** radi oboje u jednom koraku: unosite ime osobe koja je prihvatila i dan, nacrt se otvara, a potencijalni klijent postaje klijent. Ako se nacrt ne može napraviti, ništa se ne sprema i prikazuje se razlog.

<!-- help: Bank::Accounts Bank::Account -->
## Bankovni računi i izvodi

Otvorite **Banka** (prvo uključite modul).

1. Odaberite **Novi račun**, upišite naziv i valutu te IBAN (ili domaći broj računa ako ga nema). IBAN se provjerava po brojevima i čuva šifriran.
2. Otvorite račun i odaberite **Uvezi izvod**. Izvod uzmite iz svog online bankarstva u formatu CAMT.053 (XML) ili MT940, do 10 MB.
3. Transakcije se pojavljuju onako kako ih je banka prijavila. Poslije se ne mogu mijenjati ni brisati. Datoteka uvezena dvaput ne dodaje ništa; dvije jednake uplate istog dana ostaju dvije.
4. Datoteka se odbija, uz razlog, kada nije izvod, pripada drugom računu ili valuti, preklapa se s već uvezenim izvodom ili ne nastavlja stanje prethodnog ili sljedećeg izvoda. Prvo uvezite izvod koji nedostaje.

Ovu stranicu vide samo administratori i kontroleri: izvodi pokazuju privatna plaćanja. CSV datoteke: ako vaša banka ne nudi CAMT.053 ni MT940, uvezite njen CSV. Odaberite datoteku, pa jednom odaberite koja kolona sadrži datum, iznos (ili uplatu i isplatu u dvije kolone), svrhu i naziv druge strane, te format datuma i decimalni znak. Izbor se pamti za račun. CSV nema stanja, pa je označen kao neprovjeren; stavka koja se nalazi u dvije CSV datoteke koje se preklapaju uzima se jednom. CSV se ne smije preklapati s izvodom koji ima stanja.

Uparivanje: za svaku primljenu uplatu stranica predlaže fakturu koju najvjerovatnije plaća: **Jasno** kada je broj fakture u svrsi plaćanja i iznos je jednak otvorenom, **Broj se slaže** kada se iznos razlikuje (djelimična uplata), **Slaže se samo iznos** kada tačno jedna otvorena faktura ima taj iznos. Prijedlog stoji odmah ispod svoje uplate. Ništa se ne knjiži dok ne pritisnete **Potvrdi**; uplata se tada upisuje na fakturu s datumom banke. Uplata iznad otvorenog iznosa ostavlja ostatak nedodijeljen. **Poništi** knjiži negativnu uplatu; oboje ostaje u historiji. Potrebno je pravo uparivanja i pravo upisa uplata na fakturama. Uplate u drugoj valuti od fakture se ne uparuju. **Razdijeli ručno** na primljenoj uplati koja je otvorena ili djelimično uparena omogućava da po broju ili kupcu odaberete jednu ili više otvorenih faktura u valuti računa i upišete iznos za svaku; stranica pokazuje koliko od uplate preostaje, a **Potvrdi** knjiži sve ili ništa.

BAM i EUR: uplata u jednoj od ovih valuta može platiti fakturu u drugoj po fiksnom kursu 1 EUR = 1,95583 BAM. Predlaže se samo kada svrha plaćanja navodi broj fakture (inače koristite **Razdijeli ručno**), prikazuje se s kursom i danom knjiženja i potvrđuje se pojedinačno, nikada zajedno s drugima. Uplata jednaka preračunatom otvorenom iznosu zatvara fakturu; veća je zatvara i ostavlja ostatak uplate nedodijeljen; manja se preračunava i uvijek ostavlja najmanje 0,01 otvoreno. Ništa se ne otpisuje i ne knjiže se kursne razlike ni bankarske naknade. Druge valute se ne uparuju.

Kada su dva ili više prijedloga **Jasno**, **Potvrdi više odjednom** prikazuje ih kao spisak s ukupnim iznosom; dugme **Proknjiži** zatim upisuje svaku uplatu zasebno. Ona koja se u međuvremenu promijenila ne knjiži se i poruka kaže koliko ih je; dvije uplate za jednu fakturu nikada nisu na spisku. Kada banka navede račun platioca, prije potvrde označite **Zapamti ovog platioca kao ovog kupca**: kasnija uplata s tog računa predlaže se za jedinu otvorenu fakturu tog kupca s istim iznosom (**Zapamćen platilac**), i kada drugi kupac ima fakturu s tim iznosom. To je samo prijedlog: provjerite ga i potvrdite. **Zaboravi zapamćenog platioca** na takvoj uplati ili **Poništi** na uparivanju iz kojeg je naučeno briše to. CSV datoteke ne navode račun platioca.

Povrat troškova: svaka osoba čuva račun za povrat (Troškovi, **Račun za povrat troškova**; traži se lozinka, IBAN se čuva šifrirano i prikazuje samo sa zadnja četiri znaka). Na stranici bankovnog računa panel **Datoteka za prijenos troškova** nabraja osobe s odobrenim troškovima koji još nisu vraćeni. Odaberite ih i dan plaćanja pa napravite datoteku: datoteka SEPA prijenosa za račun u EUR (samo za račune u SEPA području), obična lista za drugu valutu. Ništa se ne šalje i ništa se ne označava kao plaćeno: troškovi ostaju otvoreni dok se uplata ne vidi u izvodu, zato ne pravite drugu datoteku za iste osobe. Osoba čiji su otvoreni troškovi već u ranijoj datoteci označena je datumom te datoteke, a pri odabiru se prikaže upozorenje; datoteku i dalje možete napraviti. Račun promijenjen u zadnjih 7 dana je označen: provjerite ga s osobom prije plaćanja.

Troškovi plaćeni s računa: za isplaćeni novac stranica predlaže odobrene troškove jedne osobe koje ta isplata vraća: sve otvoreno, ono što je bilo otvoreno kada je napravljena datoteka za prijenos ili jedan trošak s tačno tim iznosom. Zbir se mora slagati u cent i biti u valuti računa. **Jasno** znači da je novac otišao na račun koji je osoba sačuvala; **Slažu se ime i iznos** i **Slaže se samo iznos** treba provjeriti. Ništa se ne označava dok ne pritisnete **Označi kao vraćeno**; troškovi tada dobijaju datum knjiženja banke. **Poništi** ih ponovo otvara, a oboje ostaje u historiji. Potrebno je pravo uparivanja i pravo odobravanja troškova za cijelu firmu; vlastiti troškovi vam se ne predlažu. Ako vaša banka više prijenosa knjiži kao jedan zbir, te troškove označite kao vraćene pod **Odobrenja**.

Fakture dobavljača plaćene s računa (potreban je modul **Ulazne e-fakture**): kada isplata navodi broj neplaćene fakture dobavljača i jednaka je njenom cijelom otvorenom iznosu u valuti računa, stranica predlaže tu fakturu. Sam iznos ne predlaže ništa, a kada odgovaraju dvije fakture ili je isti račun već plaćen preko drugog unosa, ne predlaže se nijedna. **Označi kao plaćeno** postavlja fakturu na plaćeno s danom knjiženja banke; **Poništi** je ponovo otvara, a oba zapisa ostaju. Potrebno je pravo uparivanja i pravo raspodjele ulaznih faktura. Djelimična plaćanja, jedna isplata za više faktura i isplate u drugoj valuti još se ne uparuju.

Originalna datoteka izvoda može se preuzeti iz liste izvoda (**Originalna datoteka**); traži se lozinka, a preuzimanje se bilježi u dnevniku.

Računi: na računu banke **Dodaj račun** prilaže PDF ili fotografiju (do 10 MB) uz transakciju; čuva se i ne može se ukloniti. **Samo plaćanja bez računa** pokazuje isplate koje ga još nemaju. Za otvaranje računa traži se lozinka.

<!-- help: Bank::Cash -->
## Blagajnička knjiga

1. Otvorite **Blagajnička knjiga** u meniju ili karticu **Blagajnička knjiga** na stranici banke. **Trenutno stanje** je ono što bi trebalo biti u blagajni.
2. **Novi unos**: unesite datum, **Uplata** ili **Isplata**, iznos, broj dokumenta i svrhu. Datum ne može biti u budućnosti.
3. Stanje se vidi nakon svakog unosa i nikad ne ide ispod nule: unos koji bi ga spustio ispod nule, i onaj datiran unazad, odbija se. Unutar istog dana unosi se računaju redoslijedom kojim ih unosite.
4. Greška se ne uređuje i ne briše. **Ispravi** traži razlog, upisuje storno unos i, po želji, tačan unos. Storno, tačan i prvi unos ostaju. Storno nosi datum prvog unosa, a ako je taj mjesec zaključen, današnji.
5. Kada mjesec završi, **Zaključi mjesec** čuva njegov izvještaj (početno stanje, unosi, završno stanje) s kontrolnom vrijednošću. Nakon toga ništa ne može biti datirano u taj mjesec ni prije njega, i to se ne može poništiti. Mjesece s unosima zaključujte redom.
6. **Izvoz CSV** i **Izvoz PDF** daju prikazani mjesec; traži se vaša lozinka. Mjesec koji nije zaključen tako je označen u PDF-u.

Postoji jedna blagajnička knjiga, u valuti firme. Za upis treba pravo upisa u blagajničku knjigu (administrator i kontroler); ko smije vidjeti banku, smije je čitati.

<!-- help: Invoices::Catalog Invoices::Invoice -->
## Sačuvani tekstovi i proizvodi

Sačuvani tekstovi: u uređivaču nacrta **Sačuvaj kao blok** čuva uvodni ili završni tekst pod nazivom za jezik fakture, a **Umetni sačuvani tekst** ga kopira u polje. Tekst je kopija: promjena ili uklanjanje bloka nikad ne mijenja dokument. Isti sačuvani tekstovi nude se i u uređivaču ponude, na jeziku kupca, osobama koje smiju kreirati i fakture. Olovkom uz blok mijenjate njegov naziv ili tekst. Blokovi se mogu čuvati i za internu napomenu nacrta; ta se napomena nikad ne štampa.

Proizvodi i usluge: pod **Fakture › Proizvodi i usluge** vodite stavke s tekstom, jedinicom, neto cijenom, valutom, jezikom i poreznom klasom. U uređivaču nacrta **Dodaj liniju iz kataloga** dodaje liniju s tim vrijednostima. Linija je kopija: kasnija promjena ili uklanjanje u katalogu nikad ne mijenja nacrt ni izdani dokument.

Uređivač ponude nudi isti izbor **Dodaj liniju iz kataloga**, sa stavkama u valuti ponude i na jeziku kupca, za osobe koje smiju kreirati i fakture. Pozicija je kopija i pamti iz koje je stavke nastala; stavke s negativnom cijenom tamo se ne nude.

Na stranici kataloga **Izvezi CSV** daje sve stavke kao datoteku (UTF-8, tačka-zarez). **Uvezi CSV** dodaje stavke iz takve datoteke s kolonama name, description, unit (piece, hour, day, flat), unit_price, currency, locale i rate_class, najviše 2 MB i 1.000 redova. **Provjeri datoteku** prvo pokazuje greške po redovima. Uvoze se svi redovi ili nijedan. Uvoz samo dodaje: red čiji naziv, jezik i valuta već postoje u katalogu je greška, pa postojeću stavku mijenjajte na stranici.

Zaliha: u prozoru stavke označite **Vodi zalihu ove stavke**. Zaliha se vidi na popisu; izaberite broj da vidite kretanja i da zabilježite **Prijem robe** ili **Ispravku** (smije biti negativna i traži razlog). Kretanje se nikad ne mijenja i ne briše: grešku poništite ispravkom.

Otpremnica umanjuje zalihu za svoje linije koje su uzete iz takve stavke, a poništavanje otpremnice vraća robu. Otpremnica ili ispravka koja bi zalihu spustila ispod nule se odbija, osim ako je kod stavke označeno **Zaliha smije biti ispod nule** (po pravilu isključeno). Količina linije se knjiži onako kako stoji, zato na toj liniji zadržite jedinicu stavke. Stavka s kretanjima se ne može ukloniti; isključite joj zalihu ako je više ne brojite.

<!-- help: Timesheets::TeamUtilization -->
## Pogledajte iskorištenost timova

Otvorite **Radno vrijeme** > **Iskorištenost** > **Iskorištenost timova**. Svaki red je odjel ili cijela firma, a svaka kolona jedan od posljednjih dvanaest završenih mjeseci. Udio je zbir sati za klijente podijeljen zbirom raspoloživih sati, u cijelim procentima, a ne prosjek osoba. Osobe se računaju u odjelu u kojem su bile posljednjeg dana mjeseca. Sati koji još nisu odobreni prikazani su odvojeno gdje ih ima dovoljno osoba.

Na početku svako vidi samo svoju iskorištenost, pa firma ovo prvo mora uključiti pod **Ko vidi podatke o osobama**. Potrebno je i pravo **Vidjeti iskorištenost drugih**, koje na početku nema nijedna uloga. Ko vodi odjel, taj odjel vidi i bez njega. Gdje osim vas manje od 3 osobe imaju sate za klijente, piše **premalo osoba**, a isto piše i kod drugog odjela ako bi se iz njega mogao izračunati skriveni. Ko upravlja postavkama ovdje unosi **cilj u postocima** za firmu ili odjel, a na stranici **Ko vidi podatke o osobama** mijenja da li se prikazuju pojedinačne osobe.

<!-- help: Controlling::Dashboard Controlling::Arrange -->
## Složite vlastiti pregled

**Početna strana** je ista za sve i pokazuje šta vas danas čeka. **Pregled** je vaša vlastita strana pored nje, s brojkama koje najčešće gledate: koliko je projekat donio, koliko je sati uneseno, koliko je tim bio zauzet. Pokazuje samo brojke koje su već u Projektracku i nijednu ne mijenja. To nije knjigovodstvo: za brojke iz faktura pogledajte **Rezultat perioda**, a za jedan projekat njegovu stranu.

1. Na početnoj strani izaberite **Složi vlastiti pregled** (potreban je modul Kontroling).
2. Dajte mu naziv i dodajte kartice. Nude se samo brojke koje smijete vidjeti. Upitnik na kartici kaže šta brojka broji.
3. Za svaku karticu izaberite prikaz (broj, grafikon po mjesecima ili mala tabela), period, da li važi za sve ili za jedan projekat ili klijenta, i širinu. **Ovaj mjesec** se pomjera sam.
4. Karticu pomjerate strelicama, ili tipkama sa strelicama kada je kartica označena. Pregled ima najviše 12 kartica, a pregleda možete imati 10.
5. **Otvaraj ga umjesto početne strane** ga čini prvom stranom koju vidite. Početna strana ostaje jednu karticu dalje. **Kao na početku** uklanja sve vaše preglede.

Svaka kartica se računa iznova za onoga ko gleda, s pravima u tom trenutku. Ako izgubite pravo, kartice jednostavno nema, a vraća se s pravom. **Nije poznato** znači da nešto nedostaje, na primjer unos bez cijene, i nikada ne znači nulu. Iznosi u dvije valute se nikada ne sabiraju. Pogled na podatke pojedinačnih osoba se bilježi, kao i na svakoj drugoj strani.

<!-- help: Controlling::Share Controlling::Offered -->
## Podijelite pregled

Podijelite pregled kada više ljudi treba gledati istu stranu, na primjer voditelji ponedjeljkom. Potrebno je pravo **Dijeliti preglede i izvještaje**.

1. Otvorite svoj pregled i izaberite **Podijeli**.
2. Izaberite **Svi u firmi**, odjele ili osobe, pa sačuvajte. Ispod piše koliko ih dobija pregled i koje kartice neki od njih zbog svojih prava neće vidjeti. Njima se to ne kaže, a vama se ne kaže ko je to.
3. **Prekini dijeljenje** ga odmah uklanja kod svih drugih. Prekid i uklanjanje rade i kada više nemate pravo dijeljenja ili važeću licencu.

**Šta se dijeli, a šta ne:** samo to koje kartice gdje stoje. Nikada brojka. Svaka kartica se računa za onoga ko gleda, pa Amra može vidjeti maržu svih projekata, a Selma samo unesene sate svojih. Niko izvan firme, nijedan klijent i nijedan link ga ne može otvoriti.

Ko dobije pregled, nađe ga pod **Podijeljeno s vama** na početnoj strani, može ga staviti **pored početne strane**, otvarati prvog ili ga **kopirati**. Što kasnije promijenite, mijenja se kod svih; kopija ostaje kakva je bila. Kada vlasnik ode iz firme, onaj ko upravlja postavkama nađe pregled na istom mjestu pod **Vlasnik više nije u firmi** i preuzme ga ili ukloni.

<!-- help: Controlling::Reports -->
## Ponesite izvještaj kao tabelu ili PDF

Otvorite **Izvještaji kontrolinga** u meniju. Pregled služi za gledanje, a izvještaj za nošenje dalje: poreznom savjetniku, na sastanak ili u arhivu. To nije servisni izvještaj za klijenta. Ima ih četiri:

| Izvještaj | Šta kaže | Šta ne kaže |
|---|---|---|
| **Sati po projektima** | unesene, odobrene i naplative sate | da li su fakturisani |
| **Marža po klijentima** | koliko je rad donio, umanjeno za ono što je koštao | dobit: zakup i drugi troškovi firme nisu uračunati |
| **Iskorištenost po mjesecima** | vaše sate za klijente od raspoloživih sati; za odjele uz pravo da ih vidite | bilo šta o drugoj pojedinačnoj osobi |
| **Vrijednost rada po mjesecima** | koliko vrijedi odobreni rad u mjesecu u kojem je urađen | fakture tog mjeseca ili primljeni novac; njegove dvije kolone se nikad ne sabiraju |

1. Izaberite izvještaj, period i, gdje je ponuđeno, jednog klijenta ili projekat, pa **Prikaži**.
2. Izaberite **Tabela (XLSX)** ili **PDF**. Datoteka sadrži ono što prikazuje strana, za sve što smijete vidjeti.

U tabeli su iznosi, sati i procenti brojevi s kojima možete dalje računati. Uz iznos je valuta u koloni pored, a sati su napisani dvaput: kao broj (1,50) i kao sati i minute (1:30). Svaka valuta ima svoj zbir. Polje koje nije poznato je **prazno**, nikada 0, a red ispod tabele kaže koliko ih ima. Kolona koje ne smijete vidjeti nema u datoteci. Svaka datoteka se bilježi u dnevnik s vašim imenom, izvještajem i periodom.

**Tri iznosa koja se lako zamijene:** **Prihodi** na početnoj stranici su zbir izdatih faktura. **Vrijednost vremena** je koliko vrijede odobreni sati, fakturisani ili ne. **Prihod od rada, za maržu** je ta vrijednost za ugovore po satu, a za dogovorenu cijenu ono što je fakturisano, u mjesecu fakture. Zato je marža dogovorene cijene negativna u mjesecu s troškom i bez fakture, a visoka u mjesecu fakture. Svaka datoteka u napomenama prvo kaže šta izvještaj nije.

Primjer: Demo d.o.o. je u prvom tromjesečju donio 10.000,00 BAM i koštao 4.460,00 BAM, pa u marži piše 5.540,00 i pored toga BAM.

<!-- help: Controlling::Schedules -->
## Izvještaji e-poštom

Izvještaj može dolaziti sam, na primjer sati prošle sedmice svakog ponedjeljka u 7:00.

1. Otvorite **Izvještaji kontrolinga**, izaberite **Slanje e-poštom**, pa **Novi raspored**.
2. Izaberite izvještaj, period, kada se šalje i ko ga dobija. **Trećeg radnog dana u mjesecu** računa ponedjeljak do petka bez praznika, pa su i kasni unosi uključeni. Vrijeme je vrijeme firme.
3. Sačuvajte. Spisak pokazuje sljedeće vrijeme, posljednje slanje i koliko osoba sada ne dobija ništa jer nema pravo.

**Ko šta dobija:** svako dobija svoj izvještaj, napravljen u tom trenutku s njegovim pravima. Isti raspored zato Amri može donijeti 40 projekata, a Selmi tri. Ko je izgubio pravo, ne dobija ništa i to mu se ne kaže. Mogu se izabrati samo računi firme; izvještaj za klijenta šaljete sami.

**Šta je u e-pošti:** sati po projektima i vrijednost rada po mjesecima dolaze kao datoteka. **Marža po klijentima** i **Iskorištenost po mjesecima** dolaze samo kao link jer govore o troškovima i ljudima. U tekstu e-pošte nikada nema iznosa. Ko je promijenio adresu e-pošte i još je nije potvrdio, dobija link, a ne datoteku.

Ako server u to vrijeme nije radio, stiže jedna poruka, za dan za koji je bila predviđena. Ako vlasnik rasporeda ode iz firme, više se ništa ne šalje: onaj ko upravlja postavkama i smije otvoriti ove izvještaje dobija obavijest pa raspored preuzme ili ukloni. Ako vlasnik izgubi pravo da gleda ove izvještaje ili da dijeli, drugi ne dobijaju ništa. Za slanje drugima potrebno je pravo **Dijeliti preglede i izvještaje**; sebi smijete slati i bez njega.

<!-- help: Controlling::Revenue -->
## Vidjeti šta je fakturisano i šta se može fakturisati

Ovo je dio izdanja Business; modul **Controlling** mora biti uključen. Potrebna su i prava da vidite fakture i vrijednost vremena.

Otvorite **Prihodi** i izaberite mjesece te da li su redovi klijenti, projekti ili mjeseci. Svi iznosi su neto.

- **Fakturisano** obuhvata svaki izdati dokument u mjesecu njegovog datuma. Knjižno odobrenje ili storno umanjuje mjesec u kojem je izdato, pa se stari mjesec nikad ne mijenja. Avans i njegova konačna faktura zajedno se broje jednom. Prefakturisani troškovi stoje ispod, u svom redu.
- **Odobreno, nije fakturisano** je rad koji danas možete fakturisati, po cijeni utvrđenoj pri odobrenju. Sati na nacrtu su i dalje tu i označeni su. Ugovor s dogovorenom cijenom ovdje ima samo odobrene sate, bez vrijednosti: on donosi ono što fakturišete, a ne ono što je odrađeno.
- **Poslano, još nije odobreno, otprilike** je procjena po cijeni dana rada, prema današnjim pravilima. Vrijeme koje nije poslano ili je vraćeno nije uračunato.

Dobro je znati:

- Dvije kolone sa satima pokazuju današnje stanje, a ne stanje na kraju perioda, i sadrže samo sate: troškovi koje tek treba prefakturisati nisu uračunati. Stariji odobreni sati koji nisu ni na jednoj fakturi navedeni su ispod tabele.
- Ručno napisana faktura i avans ne skidaju sate, pa isti rad može stajati u dvije kolone. Avans se računa kada je izdat.
- Faktura za koju je odobren cijeli iznos zadržava svoje sate: oni se ne nude ponovo. Ako rad treba ponovo fakturisati, umjesto toga stornirajte fakturu.
- Sati slijede današnju vrstu ugovora, i u starim mjesecima. Sati internog projekta bez ugovora nisu prikazani. Ugovor po satu u projektu s fiksnom cijenom ovdje je prikazan, ali se za njega ne može napraviti nacrt iz vremena: napišite fakturu ručno.
- Iznosi se zaokružuju za svaki mjesec, radni paket i cijenu, pa se od fakture ili kontrolne table mogu razlikovati za jedan fening.

Izaberite klijenta da vidite njegove projekte, a projekat da vidite njegove radne pakete. **Napravi fakturu** započinje nacrt. Primjer: od 100:00 odobrenih sati po 100,00 fakturisano je 70:00, a 5:00 čeka odobrenje. Red kaže 7.000,00, 3.000,00 i 500,00.

Da li je faktura **plaćena** drugo je pitanje: pogledajte status u **Fakture**. Ako fakture smijete vidjeti samo u jednom projektu, stranica i njeni zbirovi sadrže samo taj projekat.

<!-- help: Controlling::RevenueForecast -->
## Vidjeti šta će vjerovatno biti fakturisano

Otvorite **Prihodi** > **Očekivani prihodi**. Prikazano je narednih šest mjeseci, svaki dio u svojoj koloni:

- **Odobreno, nije fakturisano, manje avansi**: sati koje danas možete fakturisati, svi u prvom mjesecu. Avans koji još nijedna faktura nije odbila odbija se ovdje, pa iznos može biti ispod nule.
- **Ponavljajuće fakture**: u mjesecu njihovog dana, do kraja ugovora. Nacrt koji čeka broji se dok se ne izda.
- **Preostali planirani sati**: planirani manje odobreni sati otvorenih radnih paketa po satu, raspoređeni na preostale radne dane, po cijeni tog dana. Računa se cijena osobe odgovorne za radni paket, inače ona koja važi za sve.
- **Ostatak dogovorenih cijena**: budžet ugovora manje fakturisano, u mjesecu kraja ugovora. Ugovor s ponavljajućom fakturom stoji samo u toj koloni.

Ono što je trebalo doći ranije stoji u prvom mjesecu kao **zakašnjelo**. Primjer: 3.000,00 odobreno, ponavljajuća faktura od 500,00 i 60:00 planiranih sati po 100,00 čine 9.500,00 u aprilu.

**Nije u zbiru** navodi ono što nema mjesec ili vrijednost: sate bez cijene, radne pakete bez kraja, ugovore bez kraja. Tu stoje i otvorene i prihvaćene ponude: otvorena ponuda nije narudžba. Očekivani prihodi nisu ni primljen novac: kažu šta ćete fakturisati, a ne kada će biti plaćeno.
