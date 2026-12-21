# Brzi početak: kontroler

Od klijenta do plaćene fakture. Vaša uloga zahtijeva dvofaktorsku autentifikaciju: vidi brzi početak za zaposlenika.

<!-- help: Crm::Companies Crm::Company -->
## Klijent i ugovor

1. Otvorite **Klijenti**, izaberite **Novi klijent** i upišite **Naziv** i **Adresu za fakturisanje**.
2. Pod **Porez** izaberite **Porezni status**. Upišite **PDV broj** ili **Porezni broj**.
3. Pod **Fakturisanje** postavite **Jezik dokumenata**, **Valutu**, **Rok plaćanja (dana)** i **Format fakture**.
4. Dodajte kontakt s e-mailom i uključite **Prima fakture**. Izaberite **Sačuvaj**.
5. Otvorite projekat pod **Projekti** i izaberite **Novi ugovor**.
6. Upišite **Broj**, **Vrstu ugovora**, **Budžet (sati)** i **Zaokruži na (minuta)**. Izaberite **Sačuvaj**.

<!-- help: Rates::Rates Rates::Surcharges -->
## Cijene

1. Otvorite **Cijene sata** i izaberite **Nova cijena**.
2. Izaberite **Važi za**, zatim **Cijenu po satu**, **Valutu** i **Od**. Izaberite **Sačuvaj**.
3. Važi najuža cijena. Odredite cijene prije odobravanja vremena.
4. Cijenu zatvarate s **Završi**. Odobreno vrijeme koje ima vrijednost je zadržava.

Cijena može važiti i za jedan **Ugovor**, a na projektu, klijentu ili ugovoru i samo za jednu radnu ulogu (**Samo za radnu ulogu**). Cijena ugovora važi za radne pakete povezane s tim ugovorom; cijena dogovorena na radnom paketu, na primjer iz ponude, ostaje.

Cijena u drugoj valuti nego projekat? Pod **Kursna lista** izaberite **Novi kurs**. Kurs smije biti najviše 31 dan stariji od radnog dana. BAM i EUR su fiksni.

Doplate za subotu, nedjelju, praznike, noćni rad i dežurstvo: otvorite **Cijene sata** > **Doplate** i izaberite **Nova doplata**. Unesite posto od cijene ili iznos po satu i za koga važi. Praznik zamjenjuje vikend, a noćni rad i dežurstvo se dodaju. Vrijeme nema tačan sat, zato za noćni rad ili dežurstvo koristite poseban radni paket. Unesite 0 ako klijent ne plaća doplatu. Klijent vidi doplatu u izvještaju i na fakturi. Praznici dolaze iz modula **Odsustva**, prema regiji osobe koja je radila.

<!-- help: Signoff::Signoffs -->
## Potvrda klijenta

Ako je modul **Potvrda klijenta** uključen, u meniju vidite **Potvrda klijenta** sa svim odobrenim izvještajima o uslugama.

1. Izaberite **Pošalji klijentu**, označite kontakte i pošaljite, ili izaberite **Napravi link** i sami predajte link.
2. Klijent čita izvještaj bez korisničkog računa, upiše komentar ili ga odobri svojim imenom. Vi dobijate obavijest.
3. **Historija** pokazuje ko je šta i kada uradio. IP adresu i otisak izvještaja vide osobe s pravom `signoff.view_evidence`.
4. **Povuci** gasi sve linkove. Ako se vrijeme u izvještaju promijeni, više se ne može odobriti: napravite novu verziju i zatražite ponovo.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Ulazne fakture

Ako je modul **Ulazne e-fakture** uključen, u meniju vidite **Ulazne fakture**. Čita XRechnung kao XML i ZUGFeRD ili Factur-X kao PDF. PDF bez podataka fakture se odbija.

1. Izaberite fajl i **Učitaj**, ili neka dobavljači šalju fakture u vaše sanduče za e-fakture.
2. Pročitajte fakturu. **Molimo provjerite** navodi šta se ne slaže, kupca koji niste vi i drugu fakturu s istim brojem. To vas nikad ne zaustavlja.
3. Provjerite prijedlog projekta, radnog paketa i vrste troška, izmijenite ga ili dodajte redove, zatim izaberite **Potvrdi troškove**. Ono što izostavite ne pripada nijednom projektu.
4. Nije za vas? Izaberite **Odbij** i navedite razlog. Fajl ostaje sačuvan, a ako je to bila greška, troškove možete potvrditi i kasnije.

Projekat pokazuje potvrđene troškove kao **Trošak dobavljača** pored troška sati, onima koji smiju vidjeti troškove. Pregled **Marža** računa samo sate. Firme koje ne odbijaju ulazni PDV knjiže iznos s porezom, a kod poreza druge države to rade svi.

Administrator postavlja sanduče pod **Sanduče za e-fakture**: server e-pošte, korisničko ime i lozinku sandučeta koje služi samo za fakture. Nove poruke se čitaju svakih 15 minuta. Na ovu adresu može pisati svako: prije plaćanja uporedite bankovni račun.

<!-- help: Timesheets::Periods -->
## Zaključenje mjeseca i korekcije

1. Otvorite **Zaključenje mjeseca** i idite na mjesec. Provjerite koliko unosa nije odobreno.
2. Odobreno vrijeme nije tačno? Izaberite **Ispravi**, upišite **Tačno vrijeme** i **Razlog**, zatim **Sačuvaj**. Vlastito vrijeme ne možete ispraviti.
3. Izaberite **Zaključaj mjesec**. Više ne prima knjiženja, izmjene ni korekcije.
4. Nešto treba izmijeniti? Izaberite **Otključaj mjesec** i navedite **Razlog**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Faktura iz vremena

1. Otvorite **Fakture**, kliknite **Nova faktura** i izaberite **Iz vremena**.
2. Izaberite **Projekat**, **Usluga od** i **Usluga do**, zatim **Napravi nacrt**.
3. Provjerite stavke. S **Uredi** dodajete vlastite.
4. Riješite sve pod **Prije izdavanja fakture:**.
5. Izaberite **Izdaj fakturu**. Potvrdite kodom iz aplikacije za autentifikaciju; vraćate se na nacrt.
6. Ponovo izaberite **Izdaj fakturu** i potvrdite. Faktura dobija broj i više se ne mijenja.

Prije izdavanja možete otvoriti **Pregled**: nacrt kao PDF sa oznakom „Nacrt“ preko stranice i bez broja. Ništa se ne pohranjuje i broj se ne troši; to nije važeća faktura.

Bez vremena s projekta? Pod **Nova faktura** izaberite **Slobodna faktura**. Prihvaćena ponuda bez fakture nalazi se pod **Iz ponude**. Nepotreban nacrt: **Više**, zatim **Odbaci nacrt**.

<!-- help: Invoices::Recurring -->
## Ponavljajuće fakture

Za paušale, održavanje i pretplate otvorite **Fakture** > **Ponavljajuće fakture** i kliknite **Nova ponavljajuća faktura**.

1. Unesite naziv, klijenta, prvi dan prvog perioda, ritam i stavke. Prvi dan može biti u prošlosti: svaki period od tada dobija nacrt.
2. Izaberite da li nacrt nastaje na početku perioda ili nakon njega.
3. Kada nacrt nastane, dobijate obavijest. Provjerite ga i izdajte kao i inače; ništa se ne izdaje samo od sebe.

Nove cijene važe od sljedećeg nacrta. Za kraj unesite posljednji dan nekog perioda kao **Posljednji dan**. Ako nacrt nije mogao nastati, razlog piše u listi, a Projektrack pokušava ponovo svaki sat. Nacrt koji obrišete ne nastaje ponovo.

Ako nacrt nastaje na početku perioda, fakturišete unaprijed. Pregled to navodi, a fakturu možete izdati odmah. Da li porez nastaje s fakturom ili s uplatom zavisi od države: pitajte jednom svog poreznog savjetnika.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Slanje, e-faktura, uplata

1. Preuzmite **PDF**. Kod formata **ZUGFeRD** XML je u njemu. **XRechnung** dodaje dugme **XML**. **Pregled** otvara isti dokument u prozoru preko stranice; gdje ga preglednik ne može prikazati (mnogi telefoni), prozor nudi preuzimanje. Postoji i kod ponuda, statusnih i servisnih izvještaja te opomena.
2. Izaberite **Pošalji e-mailom**. Kontakti koji primaju fakture su označeni; po potrebi dodajte druge adrese, kopije, vlastiti naslov i poruku ili jedan dodatni fajl (do 10 MB). Svaka adresa dobija zasebnu poruku. **Poslano e-mailom** pokazuje stanje, a **Pošalji ponovo** ponavlja neuspjelu poruku. Kod XRechnung se šalje i XML.
3. Izaberite **Evidentiraj uplatu** i upišite **Iznos** i **Datum**. Moguće su djelimične uplate.
4. **Otvorene stavke** pokazuju šta nije plaćeno i dane kašnjenja.

XRechnung zahtijeva **Leitweg-ID** i kontakt klijenta s e-mailom te vaše kontakt podatke i **IBAN** u postavkama. E-fakture još nisu provjerene zvaničnim validatorima: provjerite ih prije upotrebe.

Editor nacrta (**Uredi**) mijenja sve odjednom i sprema jednim klikom: period, stavke, uvodni i završni tekst (zadani dolazi iz dizajna fakture), popust na cijeli nacrt, broj narudžbe i mjesto isporuke te vlastita polja. Popust se može dati i po stavci (**Popust %**). **Interna napomena** je samo za vaš tim i može se mijenjati i kasnije. Iznad liste možete pretraživati, filtrirati, poredati i **Izvesti CSV**.

<!-- help: Dunning::Dunning -->
## Opomenite za dospjele fakture

Ako je modul **Opomene** uključen, u meniju je stavka **Opomene**.

1. **Dospjele fakture** pokazuju za svaku fakturu posljednju i sljedeću opomenu. Označiti možete one kojima je sljedeća opomena na redu.
2. Kliknite **Napravi i pošalji**: kontakti koji primaju fakture dobijaju dopis i fakturu. Sa **Samo napravi** preuzimate PDF pod **Izdate opomene** i šaljete ga sami.
3. Faktura je sporna? Kliknite **Zaustavi opomene** i unesite razlog. Opomene se ne šalju do tog dana ili dok ne kliknete **Ponovo uključi opomene**.

Prvo upišite uplate: opomena traži iznos koji je u tom trenutku otvoren. Izdata opomena se nikad ne mijenja.

Naknada i kamata traže se u dopisu, ali se ne dodaju na fakturu, pa **Otvorene stavke** pokazuju samo iznos fakture. Ono što po njima stigne knjižite u računovodstvu. Kamata teče nakon posljednjeg dana za plaćanje; rok koji pada na vikend ili praznik pomjera se na sljedeći radni dan. Privatni klijenti u nivoima opomena imaju svoju stopu kamate: bez nje se od njih kamata ne traži.

<!-- help: Invoices::Invoice -->
## Storno

1. Otvorite izdatu fakturu i izaberite **Storniraj fakturu**. Potvrdite kodom iz aplikacije za autentifikaciju.
2. Izdaje se storno s vlastitim brojem. Vrijeme se može ponovo fakturisati.
3. Evidentirana je uplata? Prvo je poništite negativnom uplatom. **Evidentiraj uplatu** se vidi samo dok postoji otvoren iznos.

<!-- help: Invoices::Invoice -->
## Ispravka, kopija i valuta

1. Izdata faktura se ne mijenja. Izaberite **Ispravi** i potvrdite kodom iz aplikacije za autentifikaciju: faktura se stornira stornom s vlastitim brojem i otvara se novi nacrt s njenim stavkama. Ispravite nacrt i izdajte ga. Vrijeme i izvještaj o radu ostaju uz novi nacrt, koji navodi fakturu koju zamjenjuje; ako odbacite nacrt, mogu se ponovo fakturisati.
2. **Kopiraj** pravi novi nacrt s istim klijentom i stavkama iz bilo koje fakture, kao predložak. Nacrt se mijenja do izdavanja.
3. Na nacrtu s ručnim stavkama izaberite **Valuta** (BAM, EUR ili USD): sve cijene se preračunavaju po današnjem kursu. BAM i EUR imaju fiksni kurs 1,95583; za USD prvo unesite kurs pod **Cijene**. Kurs se ispisuje na fakturi, s danom kursa. Nacrt iz vremena ili izvještaja o radu ostaje u valuti projekta; kopirajte ga da promijenite valutu.

<!-- help: Rates::Rates Rates::Margin -->
## Cijene uloge i jednog unosa

1. Cijena projekta može važiti samo za jednu radnu ulogu: pod **Samo za radnu ulogu** izaberite ulogu. Osobe u toj ulozi je dobijaju prije cijene za sve na istom nivou.
2. Radna uloga završava na određeni dan: vrijeme poslije toga uzima cijene bez uloge.
3. Uz pravo postavljanja cijene unosa, jedan unos vremena dobija vlastitu cijenu prije odobrenja. Nakon odobrenja njegova vrijednost je zamrznuta.
4. **Marža** prikazuje vrijednost, trošak i maržu svakog unosa pod **Po unosu**.

<!-- help: Rates::Rates -->
## Više radnih uloga jedne osobe u projektu

1. Otvorite **Cijene sata**, pronađite **Radne uloge u projektima** i izaberite **Dodaj u projekat**. Izaberite osobu, projekat i radnu ulogu. Ponovite to za svaku ulogu u kojoj osoba radi na tom projektu.
2. Svakoj ulozi dajte cijenu s **Nova cijena**: pod **Važi za** izaberite projekat, a pod **Samo za radnu ulogu** ulogu. Uloga bez cijene ima poruku **Nema cijenu za ovu ulogu: naplaćuje se po ostalim cijenama**.
3. Osoba sada knjiži u jednom redu za svaku ulogu. Uloga ostaje uz unos, vidi je ko odobrava vrijeme, a nose je i servisni izvještaj i stavka fakture napravljene iz vremena.
4. Prva uloga na listi je glavna. Ona važi gdje nijedna uloga nije izabrana: za vrijeme knjiženo iz zadatka, ponavljajuća knjiženja, vrijeme knjiženo bez mreže i vrijeme knjiženo prije nego što su uloge dodijeljene.
5. **Ukloni** oduzima ulogu. Knjiženo vrijeme je zadržava, ali se u njoj više ne može knjižiti novo.

Zaokruživanje i minimalno vrijeme računaju se jednom za svaku osobu, radni paket, ulogu, dan i ugovor, jer je svaka uloga stavka s vlastitom cijenom.

<!-- help: Invoices::Invoice -->
## Prije izdavanja, brojevi i djelimični storno

1. Nacrt navodi **Provjerite prije izdavanja:** kada se porezna zemlja razlikuje od adrese za fakturisanje ili kada je vrijeme na nacrtu ispravljeno nakon izrade. Za fakturisanje ispravke napravite novi nacrt.
2. **Izdaj fakturu** izdaje tačno ono što ste vidjeli. Ako se u međuvremenu nešto promijenilo, nacrt traži da ponovo pogledate.
3. Nacrt se izdaje na jeziku dokumenata koji klijent ima u tom trenutku.
4. U postavkama fakturisanja postavite **Prefiks broja fakture** i **Prvi broj fakture** (bez vlastite godine samo prije prve fakture), i isto za storna. Bez vlastitog formata dva prefiksa moraju biti različita, a prefiks koji je druga serija već koristila ove godine se odbija. Za nastavak serije iz drugog sistema unesite **Godinu prvih brojeva** (ova ili sljedeća) uz prve brojeve: vrijede samo za tu godinu, jednako za fakture i storna, i ne mogu se više mijenjati kada je izdat broj te godine. Kada brojevi postoje, novi prvi broj bez godine se odbija jer ne bi ništa promijenio. **Format broja fakture** (i storna) sastavlja se od `{prefix}`, `{year}` ili `{yy}` i `{number}` ili `{number:3}` (najmanje tri cifre), spojenih znakom `-`, `/` ili bez znaka, na primjer `{prefix}-{year}-{number:3}` daje RE-2026-003. Godina je obavezna, a brojevi kreću iznova svake godine. Novi format vrijedi za dokumente izdate poslije; izdati dokumenti zadržavaju svoj broj. Ponude imaju svoj prefiks, format i prvi broj u postavkama ponuda. Znak `/` u broju postaje `-` u imenu datoteke. Projektrack osigurava da se nijedan broj ne izda dvaput i da nijedan ne bude preskočen unutar godine; brojeve vašeg ranijeg sistema ne može provjeriti. Prije promjene formata usred godine pitajte računovođu.
5. Pogrešan djelimični storno: otvorite ga, izaberite **Povuci djelimični storno** i navedite razlog. Storno sa vlastitim brojem ga povlači; ništa se ne briše. Faktura je ponovo otvorena. Potpuno umanjena faktura prikazuje **Potpuno umanjeno**.
6. Svaki izdani dokument može se preuzeti kao **Word**. Word datoteka je kopija i to piše ispod naslova; PDF ili e-faktura ostaje mjerodavni dokument.
7. Izdavalac iz BiH: na nacrtu upišite **Broj fiskalnog računa** prije izdavanja. Broj upisan poslije čuva se uz dokument, ali se ne štampa na njemu.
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

Za prihvaćenu ponudu dugme **Napravi fakturu** pravi nacrt s istim stavkama i popustima; ako postoji projekat, sati se fakturišu iz unesenog vremena.

## Bankovni računi i izvodi

Otvorite **Banka** (prvo uključite modul).

1. Odaberite **Novi račun**, upišite naziv i valutu te IBAN (ili domaći broj računa ako ga nema). IBAN se provjerava po brojevima i čuva šifriran.
2. Otvorite račun i odaberite **Uvezi izvod**. Izvod uzmite iz svog online bankarstva u formatu CAMT.053 (XML), do 10 MB.
3. Transakcije se pojavljuju onako kako ih je banka prijavila. Poslije se ne mogu mijenjati ni brisati. Datoteka uvezena dvaput ne dodaje ništa; dvije jednake uplate istog dana ostaju dvije.
4. Datoteka se odbija, uz razlog, kada nije izvod, pripada drugom računu ili valuti, preklapa se s već uvezenim izvodom ili ne nastavlja stanje prethodnog ili sljedećeg izvoda. Prvo uvezite izvod koji nedostaje.

Ovu stranicu vide samo administratori i kontroleri: izvodi pokazuju privatna plaćanja. Uparivanje: za svaku primljenu uplatu stranica predlaže fakturu koju najvjerovatnije plaća: **Jasno** kada je broj fakture u svrsi plaćanja i iznos je jednak otvorenom, **Broj se slaže** kada se iznos razlikuje (djelimična uplata), **Slaže se samo iznos** kada tačno jedna otvorena faktura ima taj iznos. Ništa se ne knjiži dok ne pritisnete **Potvrdi**; uplata se tada upisuje na fakturu s datumom banke. Uplata iznad otvorenog iznosa ostavlja ostatak nedodijeljen. **Poništi** knjiži negativnu uplatu; oboje ostaje u historiji. Potrebno je pravo uparivanja i pravo upisa uplata na fakturama. Uplate u drugoj valuti od fakture se ne uparuju.
