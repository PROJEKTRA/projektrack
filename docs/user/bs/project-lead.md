# Brzi početak: voditelj projekta

Postavite projekat, odobrite vrijeme i napravite servisni izvještaj. Prijava: vidi brzi početak za zaposlenika.

<!-- help: Projects::Projects Projects::Templates -->
## Kreirajte projekat

1. Otvorite **Projekti** i izaberite **Novi projekat**.
2. Upišite **Naziv** i izaberite **Klijenta**. Klijent nedostaje? Obratite se kontroleru.
3. Izaberite **Model obračuna**. Iz vremena se fakturišu samo **Po utrošenom vremenu** i **Mješovito**.
4. Popunite **Početak**, **Kraj** i **Budžet (sati)** ako su poznati.
5. Postavite **Upozorenje od (%)**: od tog dijela budžeta projekat pokazuje **Budžet skoro potrošen**.
6. Provjerite **Valutu** i izaberite **Sačuvaj**. Sada ste voditelj projekta.

Ugovore unosi kontroler. Zatražite ugovor prije nego što ga dodijelite radnim paketima.

Možete početi i od gotovog plana: **Od predloška** prikazuje spremne projekte, na primjer web-stranicu ili uvođenje softvera. Izaberite **Koristi**, zatim upišite naziv, klijenta i početak. Predložak donosi i tok rada zadataka, kolone ploče i pravila. Pravila su isključena: otvorite **Automatizacija**, pročitajte pravilo i uključite ono što vam odgovara. Da ponovo koristite svoj projekat, otvorite ga i izaberite **Sačuvaj kao predložak**. Ljudi, klijent, upisano vrijeme i iznosi ne ulaze u njega.

Sljedeći projekat liči na prošli? Otvorite ga i izaberite **Kopiraj**. Unesite naziv i početak. Kopija ima radne pakete, prekretnice, veze, zadatke i listu za početak, a svi dani se računaju od novog početka. Ljudi, sati, iznosi i dokumenti se ne kopiraju.

Predložak može reći koje uloge projekat treba. Kada ga koristite, izaberite osobu za svako mjesto ili **Odluči kasnije**.

**Za početak projekta**: ova lista na stranici projekta kaže šta treba riješiti prije početka rada, na primjer početni sastanak. Označite svaku tačku; ostaje zapisano ko je to uradio i kada. **Uredi listu** mijenja tačke. Kada su sve riješene, izaberite **Zatvori listu**. Još nema liste? Izaberite **Dodaj listu za početak**.

<!-- help: Projects::Project -->
## Planirajte radne pakete

1. Otvorite projekat. Pod **Radni paketi** izaberite **Novi radni paket**.
2. Upišite **Naziv**. Poljem **Dio od** smještate paket pod drugi paket.
3. Po potrebi izaberite **Ugovor** i **Kategoriju usluge**.
4. Upišite **Planirane sate**. Isključite **Naplativo** za rad koji ne naplaćujete.
5. Izaberite **Sačuvaj**.
6. Rasporedite pakete strelicama: **Pomjeri gore**, **Pomjeri dolje**, **Pomjeri pod paket iznad**, **Pomjeri nivo više**. Ili prevucite paket za ručicu na početku reda, na tabletu dugim pritiskom: linija pokazuje gdje će stajati, a okvir da ide pod taj paket. Novi broj piše iznad liste, a **Poništi pomjeranje** ga vraća.
7. Paket je završen? Izaberite **Uredi radni paket**, postavite **Status** na **Zatvoren** i izaberite **Sačuvaj**.

Pod **Završeno (%)** upišite koliko je paket gotov, od 0 do 100. Vidi se u listi, na tabli i u planu. Paket koji ima druge ispod sebe uzima procenat od njih, prema planiranim satima; paket bez planiranih sati računa se kao prosjek ostalih.

U dijelu **Radni paketi**, **Ploča** prikazuje pakete koji nemaju potpaketa u tri kolone: nije počelo, u toku i zatvoren. Ko smije mijenjati strukturu projekta zatvara ili ponovo otvara paket prevlačenjem ili izborom **Premjesti u**.

U dijelu **Radni paketi**, **Zalijepi iz tabele** kreira više paketa odjednom. Kopirajte redove u tabeli i zalijepite ih u polje. Kolone se odvajaju tabulatorom, a ako teksta nema tabulatora, tačkom-zarezom. Ispod svake kolone navedite šta sadrži: **Naziv**, **Planirani sati** (1:30, 1,5 ili 2) ili **Nadređeni (WBS šifra)**, šifra paketa koji već postoji, npr. 2.1; prazno znači najviši nivo. Označite **Prvi red je zaglavlje i ne koristi se** ako redovi počinju naslovima kolona. Pregled svaki red označava kao ispravan ili navodi grešku. Odjednom stane najviše 200 redova. Kreiraju se svi redovi ili nijedan: ništa se ne dešava dok svaki red nije ispravan. Nakon lijepljenja, **Poništi** uklanja tačno nove pakete. To radi samo dok se ništa ne oslanja na njih: nema knjiženog vremena, tajmera ni ponavljajućeg knjiženja, nema prekretnice ni zavisnosti, niti paketa ispod njih koji je nastao drugdje. Za njih ne smije biti postavljena ni cijena ni doplata, niti napravljen servisni izvještaj, nijedan nije smio biti uređen ili premješten nakon lijepljenja, a lijepljenje ne smije biti starije od 24 sata (tačno 24 sata je još u redu). Inače kaže zašto i ništa se ne uklanja. Historija projekta čuva nove pakete, lijepljenje i poništavanje.

Radne uloge: u **Uredi radni paket** možete označiti **Radne uloge**. Tada svako ko ima neku od tih uloga na projektu može knjižiti vrijeme na paket, a vrijeme se cijeni po toj ulozi. Imenovani izvršioci uvijek smiju knjižiti, a paket bez uloga otvoren je svakom članu. Uloge postavite na svakom paketu: podređeni paketi ih ne nasljeđuju. Već odobreno vrijeme se ne mijenja.

<!-- help: Projects::Project -->
## Sastavite tim

1. Pod **Tim** izaberite **Osobu** i **Ulogu u projektu**.
2. Izaberite **Član** za ljude koji knjiže vrijeme. Izaberite **Dodaj**.
3. Neko odlazi? Izaberite **Ukloni** pored imena.

Ljudi prvo trebaju račun. Poziva ih administrator.

<!-- help: Timesheets::Approvals -->
## Odobrite vrijeme

1. Otvorite **Odobravanje vremena**. Tu je poslano vrijeme u vašim projektima, nikad vaše.
2. Za mjesec jedne osobe izaberite **Osoba** i **Mjesec**. Red iznad tabele kaže koliko je to unosa i sati. Stranica prikazuje do 500 unosa i kaže koliko ih još ima.
3. Označite unose ili koristite polje u zaglavlju (**Izaberi sve**).
4. Sve je u redu? Izaberite **Odobri**.
5. Nešto nije u redu? Označite unose, upišite **Razlog** i izaberite **Vrati**. Osoba dobija obavijest.

Odobreno vrijeme se ne mijenja. Korekcije knjiži kontroler.

<!-- help: ServiceReports::Reports -->
## Napravite servisni izvještaj

1. Otvorite **Servisni izvještaji** i izaberite **Novi izvještaj**.
2. Izaberite **Projekat** i period s **Od** i **Do**. Predložen je prošli mjesec.
3. Izaberite **Napravi**. Izvještaj sadrži samo odobreno vrijeme. Dok birate, prozor prikazuje izvještaj kako bi bio odštampan, s oznakom **Nacrt** (na uskom ekranu pod **Pregled**); ništa se ne čuva dok ne izaberete **Napravi**.
4. Poruka vam kaže ako unosi iz perioda nisu odobreni. Odobrite ih i napravite novi izvještaj.
5. Preuzmite ga kao **PDF**, **XLSX** ili **CSV**.

Izvještaj se ne mijenja. Nosi pravni naziv vaše firme iz postavki faktura, a ako nije upisan, naziv unesen pri uspostavi Projektracka. Opcija **S iznosima** je za kontrolera.

Pod **Izgled izvještaja** birate šta stoji u izvještaju: osoba, radni paket, radna uloga i kategorija usluge, kako su redovi grupisani, da li je najnoviji dan prvi ili zadnji, te drugi jezik vaših dokumenata. Datum, sati i opis su uvijek tu, a s iznosima i radni paket, jer se iznosi zaokružuju za svaki paket. Izbor nikada ne mijenja zbir: sati i iznosi su isti kao bez njega. Ako izostavite osobu, ni u jednoj datoteci nema imena. Ako označite da se izbor čuva, sljedeći izvještaji ovog klijenta počinju s njim, i oni za sve projekte odjednom i iz automatizacija. Nova verzija izvještaja izgleda kao prethodna.

Kad dvije radne uloge istog radnog paketa imaju istu cijenu, odobreni servisni izvještaj i faktura iz upisanog vremena mogu se razlikovati za jedan cent: izvještaj zaokružuje jednom za svaki radni paket i cijenu, faktura jednom za svaku radnu ulogu. Stranica projekta tada taj cent drži kao nefakturisan. To je prihvaćeno zaokruživanje, a ne greška.

Za sve projekte odjednom izaberite **Svi izvještaji perioda**: **Napravi izvještaje** pravi po jedan za svaki projekat s odobrenim vremenom koji ga još nema, a dugmad ispod ih preuzimaju kao jedan ZIP.

Da odobrene izvještaje perioda pošaljete klijentima, izaberite **Pošalji e-mailom**. Prozor prikazuje svakog klijenta s njegovim izvještajima i kontaktima. Označeni su izvještaji koji još nisu poslani, te kontakti iz zadnjeg e-maila ili oni koji dobijaju fakture; promijenite šta želite. Svaki kontakt dobija jedan e-mail sa svim označenim izvještajima svog klijenta kao PDF, na jeziku dokumenata tog klijenta. Pod **Ne šalje se** vidite izvještaje koji ostaju kod vas, svaki s razlogom, na primjer nije odobren ili je zastario. Lista zatim pokazuje kada je i kome izvještaj poslan. Ako e-mail nije predan serveru za poštu, to piše uz izvještaj i možete ga poslati ponovo. Poslani e-mail se ne može povući.

Jedan izvještaj preko više projekata: pod **Izvještaj za** izaberite **Klijent, svi projekti**, zatim klijenta. Ima zbir za svaki projekat i jedan za sve; iznosi u različitim valutama se nikada ne sabiraju. Uz **Osoba, svi projekti** dobijate vrijeme jedne osobe kod svih klijenata. Na tom izvještaju piše **Samo za internu upotrebu**: ne potpisuje se, ne šalje klijentu i ne fakturiše. Faktura se uvijek pravi za jedan projekat.

Takav izvještaj sadrži samo projekte u kojima smijete praviti izvještaje. Ako drugi imaju vremena u periodu, stranica kaže koliko ih je, bez naziva, i izvještaj se ne može odobriti. Tada ga pravi neko ko ima pravo u svima.


<!-- help: Projects::Projects Projects::Project -->
## Pratite budžet

1. Otvorite **Projekti** i pogledajte **Stanje**: **Dobro**, **Budžet skoro potrošen** ili **Preko budžeta**. Uz druga pravila (vidi dolje) i **Potrebna pažnja** ili **Kritično**, a pored toga piše razlog.
2. Otvorite projekat da vidite knjižene sate po radnom paketu.

Okvir **Plan i ostvarenje** na vrhu projekta sabira njegove radne pakete: odobrene sate od planiranih, procenat završenosti i ono što smijete vidjeti od troška, prihoda i marže. Radni paket pokazuje **Odstupanje od plana** tek kada je gotov ili iznad plana, na primjer +4:00 h (+10%); prije toga pokazuje koliko je preostalo. Budžet sati projekta računa unesene sate, a budžet ugovora odobrene.

<!-- help: Projects::Project -->
## Saznajte kako nastaje brojka i šta nedostaje

Brojka piše "nije poznato" kada u njoj nešto nedostaje. Stranica projekta kaže šta nedostaje i ko to može popraviti.

1. U dijelu **Plan i ostvarenje** izaberite upitnik pored brojke, na primjer **Marža**. Tu piše kako se računa, od kojih je dijelova s iznosima i za koji dan. Primjer: prihod 10.000,00 umanjen za trošak vremena 4.160,00 i za nabavku od dobavljača 300,00 iznosi 5.540,00.
2. Izaberite dio sa strelicom, na primjer trošak vremena, da vidite zbir po radnim paketima. **Prikaži pojedinačne unose** postoji samo za onoga ko smije vidjeti vrijednosti i troškove cijele firme.
3. Ispod brojki otvorite **Šta nedostaje**. Svaki red kaže šta je to, gdje je i ko može popraviti. Ako smijete sami, vidite **Popravi** ili naziv radnog paketa kao link.

| Nedostaje | Šta uraditi |
|---|---|
| Unosi bez vrijednosti ili troška | Odredite cijenu sata, pa unosima dajte vrijednost na stranici marži |
| Radni paketi bez planiranih sati, planiranog troška ili dana | Otvorite radni paket i unesite ih. Paket iznad drugih uzima ih od njih; zatvoren paket se ne traži |
| Osobe bez radnog vremena | Unesite ga u **Odsustva** > **Radni sati (plan)**. Do tada se uzima osam sati od ponedjeljka do petka |
| Dogovorena cijena bez ugovora, vrijeme bez ugovora | Napravite ugovor i navedite ga u radnom paketu |
| Fakture ili troškovi u drugoj valuti | Ostaju kakvi jesu. Uzmite ih u obzir ručno |

- Ono što ne smijete vidjeti ne spominje se: brojke s takvim dijelom nema, a lista ne navodi cijene.
- Osobe bez radnog vremena vidi samo onaj ko vodi projekat ili upravlja odsustvima.
- U novom projektu lista je otvorena i kaže čime početi. Kada ništa ne nedostaje, to piše u jednom redu.

<!-- help: Projects::HealthRules -->
## Odredite kada projekat postaje žut ili crven

Na početku svaki projekat ima jedno pravilo: žuto od udjela koji postavite s **Upozorenje od (%)**, crveno iznad budžeta sati. Firma može dodati pravila, a svaki projekat može imati svoja.

1. Za sve projekte: otvorite **Projekti** > **Stanje projekata** (za one koji upravljaju postavkama). Za jedan projekat: otvorite ga i izaberite **Pravila stanja**.
2. Postavite pravilo na **Uključeno** i upišite obje granice. Žuto dolazi prvo.
3. Sačuvajte. Svjetlo se mijenja odmah; odobreni izvještaji o stanju zadržavaju svoje.

| Pravilo | Šta se računa | Primjer |
|---|---|---|
| Utrošeni sati | Knjiženi sati od budžeta sati | Žuto od 80%, crveno iznad 100% |
| Utrošen novčani budžet | Odobreni sati i prefakturisani troškovi od novčanog budžeta | Žuto od 80%, crveno iznad 100% |
| Marža | Šta ostaje od prihoda nakon troška. Kod dogovorene cijene kao prihod se računa samo ono što je fakturisano | Žuto ispod 20%, crveno ispod 10% |
| Prekretnice koje kasne | Otvorena prekretnica koja najduže kasni | Žuto od 3 dana, crveno od 10 |
| Radni paketi koji kasne | Otvoren radni paket čiji je kraj najdavnije prošao | Žuto od 5 dana, crveno od 15 |
| Trošak na kraju | Koliko je očekivani trošak radnih paketa s planiranim troškom iznad tog plana. Ono što je potrošeno na druge nije uračunato (Business, modul **Kontroling**) | Žuto iznad 5%, crveno iznad 15% |

- Računa se najgore pravilo, a ispod svjetla piše zašto, na primjer „Prekretnica Go-live kasni 4 dana“.
- Kada za maržu ili trošak na kraju nešto nedostaje, na primjer trošak jednog unosa, pravilo se ne računa, a projekat, lista i portfolio to kažu. Dok nema prihoda, nema ni marže.
- Kod novčanog budžeta računa se ono što je poznato: ako je već to previše, svjetlo se mijenja, na primjer „Utrošeno je najmanje 105 % novčanog budžeta“.
- Pored razloga stoji granica, jer 100 % može biti tačno budžet ili malo više.
- Izvještaj o stanju uzima svjetlo svih pravila. Autor to pročita dok ga piše: klijent vidi „Potrebna pažnja“ ili „Kritično“.
- Dok neko pravilo računa novčani budžet, može ga mijenjati samo onaj ko smije vidjeti prodajne vrijednosti.
- **Upozorenje od (%)** u projektu važi samo dok ni firma ni projekat nemaju pravilo za sate.
- Svi koji smiju vidjeti budžet vide isto svjetlo. Razlog o brojkama koje ne smijete vidjeti zove se „Pravilo koje ne smijete vidjeti“, a takvo pravilo može postaviti samo onaj ko te brojke smije vidjeti.
- Zatvoren projekat nikad ne kasni.

<!-- help: Controlling::EarnedValue -->
## Pogledajte koliko će projekat na kraju koštati

Ovo je dio izdanja Business; modul **Kontroling** mora biti uključen.

1. Svakom radnom paketu dajte planirane sate, planirani trošak, početak i kraj, i redovno ažurirajte **procenat završenosti**. Planirani trošak obuhvata vrijeme, nabavke i troškove koji se ne prefakturišu, jer dosadašnji trošak sadrži sve troje.
2. Otvorite projekat i izaberite **Ostvarena vrijednost i prognoza**.
3. **Ostvarena vrijednost** je planirani trošak pomnožen procentom završenosti. **Indeks troška** manji od 1 znači da je obavljeni rad koštao više od plana, a **indeks vremena** manji od 1 da je do danas urađeno manje od plana.
4. **Trošak na kraju** kaže koliko projekat košta ako se ovako nastavi. Bez prava da vidite trošak isto vidite u satima.

Radni paketi bez plana prikazani su odvojeno i navedeni imenom, a navedeno je i šta nedostaje kada neki pokazatelj nije poznat. Računa se samo odobreno vrijeme, pa trošak izgleda bolje nego što jeste dok ima mnogo neodobrenih sati. Radni paket zatvoren ispod 100 posto zadržava svoj procenat: unesite 100 posto kada je završen.

<!-- help: Planning::Project -->
## Planirajte ko radi koliko sati i kada

Ovo je dio izdanja Business; modul **Planiranje** mora biti uključen, a vi trebate pravo **Planirati sate osoba** na projektu.

1. Otvorite projekat i izaberite **Planirani sati** > **Planirati sate**.
2. Izaberite radni paket i osobu, prvi i zadnji dan i sate: ukupno ili za svaku sedmicu.
3. Ispod polja prije čuvanja vidite koliko je za osobu već planirano i šta je previše, te da li je to više nego što radni paket ima. Ipak možete sačuvati.
4. **Okvirno** je za posao koji još nije siguran. Osoba se obavještava kada ga potvrdite.

Ukupni sati stoje na danima kada osoba radi u tom periodu, isto svakog dana: 80:00 na deset dana su 8:00 dnevno. Ako osoba ima odobreno odsustvo dva od tih dana, to je 10:00 na osam dana. Odsustvo odobreno kasnije ništa ne pomjera; otvorite sate i ponovo ih sačuvajte da se rasporede iznova. Plan ne evidentira vrijeme, ništa ne košta i ne mijenja planirane sate radnog paketa.

Kada neko ode iz firme, sati nakon zadnjeg dana ostaju kao otvoren posao s precrtanim imenom, a vi dobijate obavijest. Računaju se ravnomjerno po radnim danima firme. Izaberite **Dati drugoj osobi**; ono što je planirano do zadnjeg dana ostaje osobi koja je otišla. Obrišite sate koji se neće raditi, i na zatvorenom projektu, jer se inače i dalje računaju kao planirani za osobu.

<!-- help: Planning::Capacity -->
## Pogledajte koliko vremena ljudi imaju

1. Otvorite **Kapacitet**. Svaki red je osoba, svaka kolona sedmica: raspoloživi sati, planirani sati i šta je slobodno ili previše. Gore izaberite 12 mjeseci, odjel, projekat ili radnu ulogu.
2. Red **Sve osobe ispod** ih sabira i kaže koliko osoba ima previše, pa dobar zbir nikoga ne sakriva. Po mjesecima se osoba računa i kada samo jedna sedmica ima previše; mjesec kaže koliko je takvih sedmica.
3. Okvirni sati su nacrtani drugom bojom. Bez kvačice kod **Računati i okvirne sate** se ne računaju.

Raspoloživi su radni sati bez praznika, neradnih dana firme i odobrenih odsustava. Zahtjev o kojem još niko nije odlučio ništa ne umanjuje; ko o njemu odlučuje vidi oznaku. Nikada se ne pokazuje zašto neko nije tu.

Šta vidite o drugoj osobi zavisi od firme: raspoložive sate, previše i **na drugim projektima** vidite samo kada firma pokazuje podatke o pojedinim osobama, a vi imate pravo ili vodite odjel. Svaki takav pogled se zapisuje i osoba ga može vidjeti. Inače vidite samo sate planirane na vašim projektima, ravnomjerno raspoređene na radne dane firme. Odjeli su tada prikazani kao opterećenje u koracima od deset posto, mjereno prema radnim satima kao da niko nema odsustvo.

<!-- help: Projects::Portfolio -->
## Pregled svih projekata u portfoliju

1. Otvorite **Projekti** > **Portfolio**. Jedna tabela prikazuje svaki projekat koji smijete otvoriti: klijenta, voditelja projekta, status, **Stanje**, planirane i proknjižene sate, sljedeću otvorenu prekretnicu i vlastita polja koja se prikazuju u listi. Prikazuje se najviše 200 projekata po odabranom redoslijedu, a sume obuhvataju sve; suzite prikaz filterima po statusu i vlastitim poljima.
2. Odaberite **Grupiši po**: **Klijent**, **Voditelj projekta** ili **Status**. Svaka grupa završava redom **Ukupno** s brojem projekata, planiranim i proknjiženim satima i, gdje smijete vidjeti budžet, **Potrošen budžet**.
3. Odaberite naslov kolone za sortiranje, a ponovo za obrnuti redoslijed. Prazne vrijednosti ostaju na kraju.

**Stanje** je isto kao na stranici projekta: **Budžet skoro potrošen** od postavljenog praga budžeta u satima, **Preko budžeta** iznad njega. **Planirani sati** su sati planirani u radnim paketima projekta, **Proknjiženi sati** su proknjiženi sati. **Potrošen budžet** su proknjiženi sati u postotku budžeta projekta u satima (**Budžet (sati)** u projektu); vidite ga samo za projekte čiji budžet smijete vidjeti. U grupi se računaju projekti s budžetom u satima, a prikazuje se samo ako smijete vidjeti budžet svakog od njih. Ako projekat ima više voditelja, prikazuje se onaj koji je prvi dodan. Ista tabela dostupna je preko API-ja kao `GET /api/v1/projects/portfolio`.

<!-- help: Quotes::Quotes Quotes::Quote -->
## Napišite ponudu

Ako je modul **Ponude** uključen, u meniju je stavka **Ponude**.

1. Kliknite **Nova ponuda**, izaberite klijenta i unesite naslov. Za nekoga ko još nije klijent izaberite **Novi primalac** i unesite ime, e-mail i adresu. Ako ne bude narudžbe, podaci se brišu poslije roka postavljenog za modul **Klijenti**; obavijest stiže 30 dana ranije.
2. Kliknite **Uredi** i dodajte stavke. Za **Sati** izaberite ulogu: ona donosi svoju cijenu, i to cijenu dogovorenu s klijentom ako postoji, inače opću. Stavke koje su već u ponudi zadržavaju svoju cijenu. Opcione i alternativne stavke nisu u ukupnom iznosu. Alternativa zamjenjuje posljednju uključenu stavku iznad sebe, zato je stavite odmah ispod nje. Dok kucate, pregled pokazuje kako će ponuda izgledati (pored obrasca, na užem ekranu kao drugi korak); ništa se pri tome ne čuva. Editor je zasebna stranica, kao kod nacrta fakture: **Sačuvaj** i povratak su na vrhu, a izlazak s nesačuvanim izmjenama prvo pita.
3. Kliknite **Sačuvaj** i pročitajte šta piše pod **Prije slanja**.
4. Kliknite **Pošalji** i izaberite kontakte ili upišite druge adrese. Oni dobijaju PDF i link za prihvatanje ili odbijanje. Kopija i skrivena kopija dobijaju samo PDF, svako u zasebnom e-mailu, pa niko ne vidi druge adrese. Možete napisati vlastiti naslov i poruku. Dugmetom **Napravi link** link možete predati sami; prikazuje se samo jednom. **Ugasi linkove** gasi sve linkove ponude. Ponuda odlazi samo onakva kakvu ste vidjeli: ako su se ime ili adresa klijenta, podaci vaše firme, porez ili ukupni iznos promijenili otkako ste otvorili stranicu, ništa se ne šalje, a stranica kaže šta se promijenilo i to pokazuje.

Na cijenama možete raditi i u tabeli: preuzmite **Kalkulacija (XLSX)**, promijenite količinu, trošak, cijenu ili popust, sačuvajte kao XLSX i pod **Kalkulacija** izaberite **Učitaj izmijenjenu kalkulaciju**. Stranica pokazuje svaku izmjenu i novi ukupni iznos prije nego što je preuzmete. Navodi redove kojih ima samo u datoteci ili samo u ponudi i ne dira ih. Ako je neko u međuvremenu izmijenio isti red u ponudi, za svaki odlučujete vi. Ne dodajite i ne brišite kolone; tekstovi i zbirovi iz datoteke se ne čitaju. Poslana ponuda dobija novu verziju. Potrebno je pravo da vidite troškove.

Poslana ponuda se više ne mijenja. **Nova verzija** kreće od nje; kada nju pošaljete, stariji linkovi prestaju raditi. **Dupliciraj** pravi novu ponudu s istim stavkama, za istog ili drugog klijenta.

Kada klijent odgovori telefonom ili na papiru, kliknite **Upiši odluku**. Nakon prihvatanja kliknite **Kreiraj projekat**: dobijate projekat s ugovorom, budžetom, radnim paketom za svaku uslugu i dogovorenim satnicama.

<!-- help: Expenses::Approvals -->
## Odobrite troškove

Otvorite **Troškovi** > **Za odobravanje**. Vidite troškove drugih na projektima koje vodite. Otvorite račun, označite troškove i kliknite **Odobri**, ili unesite razlog i kliknite **Odbij**. O vašim troškovima odlučuje neko drugi, a o troškovima drugih voditelja projekta samo firma.

Odobren trošak se više ne mijenja. Ako je odobren greškom, označite ga pod **Odobreno**, unesite razlog i kliknite **Vrati**. To je moguće dok ga nijedna faktura ne sadrži.

Ko u firmi smije odobravati, troškove označava i kao isplaćene: označite ih pod **Odobreno**, izaberite dan i kliknite **Označi kao isplaćeno**. Dan nije u budućnosti i nije prije odobrenja. Iznosi se ne mijenjaju. **Prikaži** filtrira listu na otvorene ili isplaćene, a **Izvezi CSV** čuva u datoteku ono što je prikazano. Svi prikazuje troškove mjeseca u kojem su nastali, Isplaćeno one isplaćene u prikazanom mjesecu, a Otvoreni svaki odobreni trošak koji još nije isplaćen, iz bilo kojeg mjeseca. Možete dodati referencu isplate (do 120 znakova, na primjer bankovnu referencu); prikazuje se uz dan. Datoteka sadrži ID troška, količinu, cijenu, ko je odobrio i kada, ko je isplatio, račun, referencu te iznos i porez i u najmanjim jedinicama i kao decimalne iznose valute. Za poništenje oznake označite troškove, unesite razlog i kliknite **Poništi isplatu**. Poništena isplata ostaje uz trošak, s danom, referencom, ko, kada i zašto, a računa se samo isplata koja važi. Isplaćen trošak se ne može vratiti dok se oznaka ne poništi.

<!-- help: Work::Backlog Work::Board Work::Reports Work::ProjectSettings -->
## Planirajte zadatke i sprintove

Ako je modul **Zadaci** uključen, meni prikazuje **Zadaci**.

1. Kliknite **Novi zadatak**, izaberite projekat i tip. Epik sadrži zadatke, a podzadatak pripada zadatku.
2. Poredajte zadatke pod **Backlog**: prevucite ih ili koristite strelice.
3. Kliknite **Novi sprint**, unesite početak i kraj i premjestite zadatke u njega. **Pokreni sprint** ga pokreće danas; projekat ima samo jedan sprint u toku.
4. Pod **Ploča** izaberite **Uredi ploču**: kolone, najveći broj zadataka u koloni i da li prikazuje sve otvorene zadatke (Kanban) ili samo sprint u toku (Scrum).
5. Na kraju kliknite **Zatvori sprint** i izaberite gdje idu otvoreni zadaci. **Izvještaji** prikazuju burndown svakog sprinta i koliko tim prosječno završi.

**Prikaz** iznad ploče određuje šta kartica pokazuje, boju ruba, široke ili zbijene kartice i redove. Pamti se na vašem uređaju; **Podijeli s timom** čini da to vide i drugi dok ne odaberu svoj pogled. U **Uredi ploču** određujete i koliko dana završena kartica ostaje na Kanban ploči. **Izvještaji** pokazuju i, za zadnjih dvanaest sedmica, koliko je zadataka bilo u kojoj fazi i koliko dana je trajao svaki završeni zadatak. Na telefonu ili tabletu pritisnite i zadržite karticu, pa je prevucite. Kad su redovi po osobi, prioritetu ili nadređenom zadatku, kartica prevučena u drugi red preuzima osobu, prioritet ili nadređeni zadatak tog reda. Kolona, red i mjesto mijenjaju se zajedno: ako tok rada ili vaša prava odbiju jedan dio, ništa se ne mijenja, kartica ostaje gdje je bila, a poruka kaže zašto.

Za izmjenu više zadataka odjednom označite ih u listi i kliknite **Izmijeni zadatke**. Svaki zadatak se mijenja zasebno; poruka navodi one koji nisu izmijenjeni i zašto.

Je li neko greškom upisao lozinku u zadatak? Prvo je uklonite iz samog zadatka. Zatim na stranici zadatka otvorite **Historija** i pored zapisa izaberite **Ukloni stari tekst**. To važi za naslov, opis i vlastita polja, zapis po zapis. Zapis ostaje, s osobom i vremenom; tekst je trajno uklonjen, i tamo gdje ga drugi zapisi istog polja ponavljaju. To može uraditi ko u projektu smije brisati zadatke. Revizijski zapisnik čuva da je to urađeno. Lozinku ipak promijenite: drugi su je mogli vidjeti.

Obrisani zadaci i komentari trajno se uklanjaju nakon 90 dana. Zadatak s knjiženim vremenom zadržava broj i naslov.

<!-- help: Work::Deleted -->
## Vratite obrisani zadatak

**Obriši** na stranici zadatka ne pita prije brisanja, jer ga možete poništiti.

1. Upravo ste ga obrisali? Izaberite **Poništi** u poruci koja se pojavi.
2. Kasnije otvorite **Zadaci** > projekat > **Backlog** i na dnu izaberite **Obrisani zadaci**. Lista pokazuje ko je i kada obrisao koji zadatak.
3. Pored zadatka izaberite **Vrati**.

To je moguće 90 dana, za svakoga ko u projektu smije brisati zadatke. Zadatak se vraća s brojem, komentarima, datotekama i vezama. Ako je nadređeni zadatak obrisan, stoji samostalno; ako je njegov sprint zatvoren ili ga više nema, otvoren zadatak ide u backlog. Zadatak koji ima zadatke ispod sebe ne može se obrisati. Knjiženi sati se ne diraju.

<!-- help: Projects::Plan -->
## Plan kroz vrijeme

Otvorite projekat, zatim **Plan**. Radne pakete, zadatke i prekretnice vidite kao trake kroz vrijeme.

1. Povucite traku da je pomjerite ili njene krajeve da promijenite trajanje. Datume možete i upisati pored nje ili koristiti strelice na tastaturi.
2. Izaberite **Nova prekretnica** za dan do kojeg nešto mora biti dostignuto.
3. Povucite tačku pored trake na drugu traku za zavisnost, ili izaberite **Zavisnost**. Crvena isprekidana strelica znači: ovi datumi se ne uklapaju. Ništa se ne pomjera samo.
4. Izaberite **Izvoz** za PDF za štampu ili sliku.

Radni paket koji ima pakete ispod sebe uvijek ih obuhvata. U **Zadacima** imate i prikaze **Kalendar** i **Vremenska linija**.

<!-- help: Projects::History -->
## Pogledajte ko je šta mijenjao

Otvorite projekat, zatim **Historija**. Vidite, od najnovijeg, kada su i ko je kreirao ili izmijenio projekat, njegove ugovore i radne pakete, i koja su polja izmijenjena. Historija čuva nazive polja, ne i njihove stare i nove vrijednosti. Polje koje ne smijete vidjeti, na primjer novčani budžet bez prava da ga vidite, prikazano je kao **Ograničeno polje**. Vlastito polje vaše firme koje ne smijete vidjeti izostavlja se u potpunosti. Historiju može otvoriti svako ko može otvoriti projekat.

<!-- help: Projects::StatusReports -->
## Napišite izvještaj o stanju

Otvorite projekat, zatim **Izvještaji o stanju**, pa **Novi izvještaj**. Odaberite period i zdravlje projekta te napišite postignuća, rizike i sljedeće korake. Pored vašeg teksta stranica prikazuje evidentirane, odobrene i planirane sate te prekretnice perioda. Dok je izvještaj **Nacrt**, ove brojke su žive i možete ga mijenjati ili brisati. **Odobri** zapečaćuje izvještaj: brojke se upisuju onakve kakve su u tom trenutku i nakon toga se ni izvještaj ni brojke ne mogu mijenjati ni brisati. Za ispravku napravite **Novu verziju** odobrenog izvještaja, koja počinje kao novi nacrt. Dok je izvještaj nacrt, stranica prikazuje i sate **evidentirane do kraja perioda** (svi dani do posljednjeg dana perioda, i oni prije njega) te u napomeni koliko ih je **uneseno nakon završetka perioda**, sa njihovim satima: ti naknadni unosi uključeni su u brojku. Stavka se računa po danu prvog unosa; spojena s drugom ili izmijenjena stavka zadržava taj dan. Ono što je takvim starijim stavkama nakon kraja perioda **dodano ili oduzeto** stoji u posebnoj napomeni; vrijeme premješteno na drugi radni paket računa se kao oboje. Izmjene se sabiraju po osobi, danu i radnom paketu i navodi se samo ostatak: ono što je vraćeno ne računa se, a 3:00 sata koja su obrisana i ponovo unesena kao 4:00 računaju se kao 1:00 sat dodan. Radna uloga na to ne utiče. Za periode koji su završili prije nego što je ovo uvedeno, napomena navodi dan od kojeg su izmjene poznate. Ako ispravke svedu naknadne minute na nulu ili manje, napomena navodi stavke bez sati. Period se zatvara krajem svog posljednjeg dana u vremenskoj zoni firme. Odobreni izvještaj ih ne prikazuje i zadržava zapečaćene brojke; napravite **Novu verziju** da biste prikazali naknadne unose. Sati **do trenutka izvještaja** su ukupni sati projekta do vremena navedenog na izvještaju; sati **za dane perioda** su samo sati odrađeni od prvog do posljednjeg dana perioda, oba uključena. Izvještaj odobren prije nego što su se sati perioda prikazivali ima samo ukupne sate do trenutka izvještaja. U izvještaju o stanju nema novčanih iznosa. Uz pravo slanja, **Pošalji e-poštom** na odobrenom izvještaju šalje njegov PDF, napravljen iz zapečaćenih brojki, kontaktima kupca koji imaju adresu e-pošte: odaberite do pet i po želji dodajte kratku napomenu. Nikog drugog nije moguće navesti, izvještaj se može poslati na najviše 50 adresa dnevno (od vas najviše 100 ukupno), ispod izvještaja stranica pokazuje koliko je poruka poslano i kada je poslana posljednja te navodi poruke koje nisu mogle biti poslane, na primjer jer je kontakt u međuvremenu uklonjen, a slanje se bilježi bez adresa. Poslana poruka se ne može povući.

Evidentirani sati uključuju i vrijeme koje još nije odobreno i vrijeme vraćeno na ispravku. Odobreno znači odobreno na evidenciji vremena; to nisu sati za naplatu niti fakturisani sati, pa izvještaj nije dokaz za naplatu. Sati perioda se dodjeljuju prema danu kada je rad obavljen, a ne prema danu evidentiranja ili odobravanja. Ukupni sati vrijede za vrijeme navedeno na izvještaju, a ne za kraj perioda, pa nisu jednaki zbiru perioda. Vrijeme evidentirano, odobreno ili ispravljeno nakon odobravanja izvještaja nije u njemu: odobrite izvještaj nakon što je vrijeme perioda odobreno i mjesec zaključan, a ako se nešto promijeni, napravite novu verziju. Dok nacrt još ima vrijeme svog perioda koje nije odobreno, stranica kaže koliko je to stavki i ponavlja to pri odobravanju; odobravanje je i dalje moguće.

Kada administrator uključi AI za izvještaje o stanju, nacrt u dijalogu za uređivanje ima **Predloži tekst**. Popunjava postignuća, rizike i sljedeće korake koji su još prazni, na osnovu brojki, prekretnica i prethodnog izvještaja; tekst koji ste napisali ostaje kakav jest i ništa se ne čuva dok ne pritisnete Sačuvaj. Izvještaj ide vašem klijentu, zato prijedlog uvijek pročitajte i ispravite prije nego što ga sačuvate i odobrite: može biti pogrešan ili nepotpun. AI je opcionalan i svaki prijedlog se bilježi.

<!-- help: Automation::Rules Automation::Rule Automation::Runs AutomationPro::Approvals AutomationPro::Approval -->
## Neka pravila rade za vas

Administrator uključuje modul Automatizacija. Otvorite **Automatizacija > Novo pravilo**.

1. Izaberite šta pokreće pravilo, na primjer "Zadatak mijenja status", i za koji projekat. Pravila za cijelu firmu prave administratori.
2. Pod **Samo ako** napišite uslov jezikom pretrage zadataka, na primjer `prioritet = visok`. Prazno znači za sve. Za fakture, odsustva i vrijeme uslove birate s liste, na primjer „Iznos (bruto) je najmanje 5000 BAM“. Svi moraju biti ispunjeni. Iznosi se porede samo u istoj valuti, zato za svaku valutu napravite posebno pravilo. Sati su svi predani sati te sedmice, i kad je predajete u dijelovima.
3. Dodajte korake: dodijeli, promijeni status, komentariši, napravi zadatak, obavijesti nekoga. Riječi kao `{{task.key}}` popunjavaju se same. Polja postavljate ili praznite korakom „Izmijeni polja zadatka“, i ona koja je dodala firma. Polje koje projekat ne koristi se izostavlja i navodi u dnevniku. Korak ne može postaviti rok prije početka; pravilo se ne sačuva dok se to ne uskladi. Komentar koji napiše pravilo navodi to pravilo.
4. **Isprobaj** pokazuje šta bi pravilo uradilo, ali to ne radi. Izaberite nešto što se desilo u posljednjih 30 dana ili sami upišite vrijednosti. Za svaki uslov piše šta se tražilo, kolika je bila vrijednost i da li je ispunjen. **Zadnjih 30 dana** kaže koliko puta bi se pravilo pokrenulo i koliko bi e-poruka poslalo. Nudi se samo ono što smijete vidjeti, a onoga od prije nadogradnje nema. Vrijednosti uz događaj su one od tada; zadatak se traži kakav je danas.
5. Sačuvajte, pa uključite.

Pravilo smije samo ono što smije njegov vlasnik. Ko ga sačuva ili uključi, postaje vlasnik. Dnevnik ispod pravila pokazuje svako pokretanje. Pravilo koje radi prečesto zaustavlja se, a vi dobijate obavijest. Kad se pravila cijele firme pokrenu više od 10.000 puta u jednom danu, miruju dok ih ne bude manje; ostaju uključena, a administratori dobijaju obavijest. Naslov koji je pravilo napisalo riječima AI ne šalje se nikome van firme dok naslov ne promijenite ili ga neko ne odobri. Pokretanje koje čeka nastavlja se s pravima onoga ko je bio vlasnik pravila kad je počelo.

I ponude mogu pokrenuti pravila: poslana, prihvaćena, odbijena, tri dana prije posljednjeg dana bez odgovora i istekla bez odgovora. Uslovi su neto iznos i klijent. Spremna su dva predloška: **Pitati za ponudu prije nego što istekne** i **Obavijestiti voditelja projekta kada je ponuda prihvaćena**. Kada se pravilo nije pokrenulo, njegov dnevnik kaže koji uslov nije ispunjen i kolika je bila vrijednost.

Projekti pokreću pravila kada se naprave, stave na čekanje, nastave ili zatvore; uslovi su klijent i način obračuna. U koraku **Napravi zadatak** izaberite **Projekat u kojem se to dogodilo** da zadatak bude u tom projektu. To radi predložak **Napraviti prve zadatke novog projekta**. Kada se zadatak promijeni, pravilo mogu pokrenuti i vaša vlastita polja.

Pravila se pokreću i kada se napravi nacrt fakture ili faktura stornira, kada se odsustvo odbije ili otkaže i kada se vrijeme odobri ili vrati. Vrsta odsustva i razlog odbijanja se nikada ne navode. Vrijeme o kojem se odlučuje zajedno je jedan događaj po osobi, sa svim satima.

Tri uslova važe za svako pravilo: **Kada se dogodilo** (dani, sati, praznici), **Uloga onoga ko je to uradio** i **Ugovor projekta**. Računaju se vrijeme i praznici firme, i to kada se dogodilo, a ne kada se pravilo pokreće. Isprobavanje i dnevnik kažu samo da li je uloga jedna od izabranih, a ne koju ulogu ima kolega. Za noć izaberite **je izvan vremena** sati tokom dana.

**Šta su pravila uradila**, dugme na stranici pravila, pokazuje pokretanja svih pravila čiji dnevnik smijete čitati, najnovija prva. Filtrirajte po rezultatu, danima, pravilu ili zapisu, na primjer `PORT-12`. Historija zadatka vodi do pokretanja koje ga je promijenilo. Gdje je korak bio o nečemu što ne smijete vidjeti ili čega više nema, piše samo da je korak izvršen. Pokretanje se prikazuje po pravilu kakvo je tada bilo: izostavljena su ona iz vremena kad je pravilo pripadalo drugom projektu ili pitalo nešto što ne smijete znati. Pokretanja se čuvaju 90 dana, preskočena 7. Pokretanja od prije nadogradnje ne nalaze se po zapisu.

Pravila koja se pokreću "Ručno" vide se kao dugme u zadatku.

**Napredna automatizacija** (Business) dodaje pravila po rasporedu, ako/inače, čekanje, odobrenja, e-poštu i druge sisteme. Na stranici novog pravila počnite od predloška: on popuni pravilo, a vi izaberete osobu ili projekat koji nedostaje. Koraci **Pošalji e-poštu** i **Pošalji drugom sistemu** traže posebno pravo. Ako vam se ne nude, obratite se administratoru.

Uz **Naprednu automatizaciju** korak **Zadržati vrijednost za kasnije korake** čuva kratak tekst za korake iza njega, i preko čekanja: dajte mu ime, na primjer `narudzba`, i napišite `{{kept.narudzba}}` tamo gdje vam treba. Zapisnik kaže samo da je nešto sačuvano, a ne šta. Vrijednost s riječima od AI izlazi iz firme tek kad neko odobri upravo te riječi. Odgovor na odobrenje može pokrenuti posebno pravilo: odobreno, odbijeno ili bez odgovora na vrijeme. Pravilo saznaje predmet i ishod, nikad komentar, a predmet samo kad njegov vlasnik smije vidjeti o čemu je bilo prvo pravilo.

Uz **Naprednu automatizaciju** i modul Ponude, korak **Napravi nacrt ponude** pravi nacrt za klijenta s jednom stavkom: tekst, količina i cijena. Porez i tekstove uzima od firme, kao i ponuda koju sami započnete. Vlasnik pravila mora smjeti praviti ponude. Ništa se ne šalje: osoba otvara nacrt, provjerava ga i šalje.

Kad vas pravilo pita za odobrenje, dobijate obavijest i vidite to na početnoj stranici. Otvorite **Odobrenja** pa odobrite, ili odbijte uz razlog. Stranica svima koji su pitani pokazuje tekstove koji idu van nakon potvrde, s primaocima i cijenama; šalju se kako tu pišu, i kad neko u međuvremenu promijeni zadatak. Odobrenje nije provjera druge osobe: pitan može biti i vlasnik pravila, ali ne za odgovor AI ako je pitan još neko. Bez odgovora na vrijeme važi kao ne. Pitanje se briše godinu dana nakon odgovora; u revizijskom zapisniku ostaje šta je odlučeno. 
Odobrenje može pitati u najviše pet koraka, jedan za drugim: u koraku **Zatraži odobrenje** kod daljnjih koraka izaberite **Dodaj još** i svakom dajte osobe i dane. U jednom koraku dovoljno je jedno da ili se moraju složiti svi. Niko nije pitan prije nego što dođe na red; jedno ne završava sve. **Prikaži sve korake** pokazuje ko je šta rekao i ko dolazi poslije. Ako se u međuvremenu promijeni nešto što bi se poslalo, odobrenje u više koraka počinje ispočetka, a već pitani pročitaju zašto. Nakon deset početaka staje: pokrenite pravilo ponovo kad tekstovi budu konačni. Ko je pokrenuo pravilo nije pitan o vlastitom zahtjevu; ako korak ne navodi nikog drugog, pravilo staje. Ta osoba vidi pitanje, ishod i razloge, ali ne i tekst koji se šalje nakon odgovora da. Zamjenik kojeg navodi neki korak odgovara samo za sebe. Na samom zadatku stoji samo **Čeka odobrenje**, bez imena.

Korak može pitati i klijenta: pod **Ko se pita** izaberite **Kontakti klijenta** i napišite pitanje tačno onako kako će ga pročitati. Bez adrese pitanje ide onome ko je poslao zahtjev; druge adrese moraju biti kontakti klijenta tog zahtjeva ili projekta kojem zadatak pripada. O privatnom zahtjevu pita se samo osoba koja ga je poslala. Svaki kontakt dobije e-mail s vlastitim linkom, a ko ima nalog u portalu za klijente pitanje nađe i tamo na prvoj stranici. Vide samo taj tekst, a ne druge korake, imena ni bilješke. Otvaranje linka ne odlučuje ništa. Iza njega upišu ime i izaberu **Da**, ili **Ne** uz razlog; stranica kaže da ne može provjeriti ko su. Odgovor se čuva s imenom, vremenom i upravo prikazanim tekstom i nikad se ne mijenja. Nakon godinu dana briše se zajedno s odobrenjem; dnevnik čuva odluku. Kad se uklone podaci kontakta, brišu se ime, adresa i komentar, a odluka ostaje. Ako se tekst promijeni prije odgovora, klijent je pitan ponovo. Kad se kontakt ukloni, dobije drugu adresu ili izgubi pristup portalu, link prestaje važiti, a vlasnik pravila dobije obavijest, i onda kad e-mail nije mogao biti poslan. Za pitanje klijentu treba isto pravo kao za slanje e-pošte, a riječi koje je napisao AI stižu do klijenta tek kad ih osobe iz firme odobre u koraku prije. Isto vrijedi za web adresu koja dođe s umetnutom riječju, na primjer s naslovom zahtjeva.

<!-- help: Product::Products Product::Product -->
## Planirajte proizvod preko više projekata

**Proizvod** (izdanje Business) okuplja projekte svih timova koji ga grade. Otvorite **Proizvodi**.

1. Izaberite **Kreiraj proizvod**. Unesite naziv, kratku oznaku za liste, odgovornu osobu i projekte. Vi ste predloženi kao odgovorna osoba.
2. Projekat radi za jedan proizvod. Ako već radi za drugi, stranica navodi taj proizvod.
3. **Odaberi projekte** na stranici proizvoda mijenja ih kasnije. Projekti koje ne smijete otvoriti nisu navedeni; ostaju u proizvodu kad sačuvate.
4. **Zatvori proizvod** ostavlja sve čitljivo i niko ga ne može mijenjati. Projekti i zadaci ostaju kakvi jesu. **Ponovo otvori** to poništava.

Ko ima pravo "Pregledati proizvode", vidi svaki proizvod. Od njegovih projekata svako čita samo one koje smije otvoriti.

**U čemu proizvod broji**: pod **Uredi proizvod** izaberite bodove, veličine XS do XL, sate ili broj zadataka. Svi zbirovi proizvoda koriste tu mjeru. Promjena ne mijenja nijedan zadatak, a bodovi nikad ne postaju sati. Firma u Postavkama određuje koliko bodova vrijedi koja veličina. Gdje proizvod broji u veličinama, zadaci imaju polje **Veličina**. Zbir kaže iz koliko zadataka dolazi; **Prikaži one bez procjene** nabraja ostale.

<!-- help: Product::Goals -->
## Napišite ciljeve i pratite napredak koji niko ne upisuje

Otvorite proizvod, zatim **Ciljevi**. Cilj kaže šta proizvod treba postići.

1. Izaberite **Napiši cilj**: naslov, zašto, razdoblje i odgovorna osoba. Cilj može stajati ispod drugog; postoje dva nivoa.
2. U inicijativi izaberite **Cilj** kojem služi.
3. Napredak je završeni posao od cijelog posla tih inicijativa i ciljeva ispod. Niko ga ne upisuje. "Još nema posla" znači da se nema šta brojati, a ne 0 posto. Odbačene inicijative se ne broje. Odbačeni cilj ne ulazi u cilj iznad njega.
4. **Zaključi cilj** kaže kako je završio: postignut, nije postignut ili se odustalo, uz jednu rečenicu zašto. Napredak tog dana se čuva i kasnije promjene zadataka ga ne mijenjaju. **Ponovo otvori** broji iznova. Ako ispravite kako je završio, ostaje napredak dana kada je zaključen.

<!-- help: Product::Initiatives Product::Initiative -->
## Okupite epike više timova u inicijativu

**Epik** drži zadatke jednog projekta. **Inicijativa** je veliki plan sa epicima i pojedinačnim zadacima više projekata. Otvorite proizvod, zatim **Inicijative**.

1. Izaberite **Kreiraj inicijativu** i unesite naslov, početak, kraj i odgovornu osobu.
2. Izaberite **Dodaj epike i zadatke**. Epik se broji sa svim svojim zadacima, pa se njegov zadatak ne može dodati još jednom.
3. Zadatak ili epik je najviše u jednoj inicijativi. Ako je već u drugoj, stranica pita da li da ga premjesti. Zadatak koji dobije epik druge inicijative prelazi s njim u nju.
4. Stranica pokazuje koliko je posla završeno, a pored planiranih dana i prvi i zadnji dan zadataka. Kaže i kad posao traje nakon planiranog kraja.
5. Izbrisana inicijativa može se vratiti 90 dana. Njeni epici i zadaci u svakom slučaju ostaju.

Stranica epika ili zadatka pokazuje inicijativu kojoj pripada.

<!-- help: Product::Roadmap -->
## Pokažite plan kao mapu puta

Otvorite proizvod, zatim **Mapa puta**. Stranica **Proizvodi** ima mapu puta svih proizvoda.

1. **Vremenska linija** pokazuje inicijative kao trake, a izdanja kao oznake, po mjesecima ili kvartalima. Traku pomjerite ili rastegnite mišem. Tastaturom: dođite na traku, strelicom je pomjerite za mjesec (uz Shift samo njen kraj), zatim Enter da ostane ili Escape da se vrati. **Promijeni dane** otvara isto kao obrazac.
2. Inicijative bez dana stoje na listi **Bez dana**. **Odredi dane** ih stavlja na vremensku liniju.
3. **Sada, sljedeće, kasnije** pokazuje smjer bez obećanih dana. Karticu pomjerite mišem, prstom ili preko **Premjesti**. Izaberite redove po cilju, proizvodu, timu ili osobi. Inicijativa dva tima stoji u oba reda, a u broju iznad kolone broji se jednom.
4. Kolona se bira ručno. Kad dani kažu nešto drugo, kartica to napiše, a ništa se ne pomjera samo.
5. Filteri i izgled stranice mogu se sačuvati pod **Sačuvani pogledi**, za vas ili za sve.

<!-- help: Product::RoadmapShares -->
## Podijelite mapu puta s klijentom

Otvorite mapu puta i pritisnite **Podijeli**. Dugme vide samo osobe koje smiju dijeliti mape puta.

1. Označite stavke koje se smiju pokazati vani. Na početku nije nijedna. Oznaka važi odmah, i za linkove koji su već poslani. Od tada ono što se tamo čita (naslov, dane, stanje, kolonu i cilj) mijenjaju samo osobe koje smiju dijeliti mape puta. Ko smije upravljati proizvodima, i dalje može ukloniti stavku.
2. Izaberite šta se vidi pored naslova: datumi po kvartalu ili danu, stanje, proizvod, cilj. Na početku ništa od toga nije uključeno.
3. Pregled je stranica klijenta, riječ po riječ. Nikad ne kaže da postoje i druge stavke.
4. Upišite za koga je link, koliko dana važi i, ako želite, lozinku. **Napravi link** pokazuje adresu jednom: kopirajte je i pošaljite.

Ispod vidite svaki link s posljednjom posjetom i možete ga povući. Povlačenje i skidanje oznake rade i kad je licenca istekla. Link prestaje i kad se zatvori račun osobe koja ga je napravila.

<!-- help: Product::Backlog Product::Order -->
## Poredajte jedan backlog preko svih projekata proizvoda

Otvorite proizvod, zatim **Backlog**. Pokazuje otvorene zadatke svih njegovih projekata u jednom redoslijedu.

1. Prevucite zadatak na drugo mjesto ili izaberite **Premjesti**: jedno mjesto gore ili dolje, na vrh, na kraj ili na mjesto po broju. Redoslijed unutar svakog projekta ostaje kakav jeste.
2. Recite koliko je zadatak razrađen: **Novo**, **U razgovoru** ili **Spremno**. Pod **Uredi proizvod** birate šta zadatak treba prije nego što je spreman: opis, kontrolna lista s kriterijima prihvatanja, procjena. Bez toga ostaje kako je bio, a stranica kaže šta nedostaje.
3. Filtrirajte po projektu i stanju da vidite šta je spremno za početak.
4. Ko smije redati zadatke projekta može preuzeti redoslijed proizvoda, ovdje pod **Redoslijed u projektima** ili u backlogu projekta. Prvo vidite stara i nova mjesta. Isti dan se to može poništiti.

Zadaci projekata koje ne možete otvoriti se ne prikazuju.

<!-- help: Product::Releases Product::Release -->
## Planirajte izdanje i stavite zadatke u njega

Otvorite proizvod, zatim **Izdanja**.

1. Izaberite **Planiraj izdanje**. Unesite naziv, verziju, početak i planirani dan.
2. Na stranici izdanja izaberite **Dodaj zadatke**. Zadatke i epike nađete po oznaci ili riječima naslova. Epik donosi sve svoje zadatke koji nemaju vlastito izdanje.
3. **Izdanje** možete postaviti i u zadatku, ili za više zadataka odjednom u listi zadataka. Zadatak je najviše u jednom izdanju.
4. Da zadatke izvadite, označite ih i izaberite **Izvadi iz izdanja**.
5. **Odustani od izdanja** pita kuda idu otvoreni zadaci: u drugo izdanje ili u backlog. Završeno ostaje i nijedan zadatak se ne briše.

Ko smije mijenjati zadatak, smije ga staviti u izdanje. Datume izdanja mijenja samo ko smije upravljati proizvodima. Svaka promjena stoji u historiji zadatka i izdanja. Projekat napušta proizvod tek kad nijedan njegov zadatak nije u otvorenom izdanju ili inicijativi.

Brojke broje zadatke projekata koje smijete otvoriti. Ako vaša firma prikazuje cijele brojke, stranica kaže kad je uračunat i posao u drugim projektima.

**Izdanje je izašlo**: izaberite **Izdaj**, unesite stvarni dan (danas ili ranije) i recite gdje idu otvoreni zadaci. Stranica čuva koliko je završeno od svega planiranog i koliko dana je bilo kasnije ili ranije. Kasnije promjene zadataka to ne mijenjaju. Greškom? Isti dan **Vrati** ponovo otvara izdanje, sa zadacima koji su premješteni ili bez njih, dok bilješke nisu objavljene.

**Posao iz dana u dan**: stranica izdanja pokazuje sav posao i završeni posao za svaki dan, pa se vidi i novi posao, a ne samo završeni. **Šta je ostalo** okreće sliku, **Tabela** pokazuje brojeve. Nakon dvije sedmice završenog posla stranica procjenjuje kraj prema tempu zadnje četiri sedmice. Kad je izdanje izašlo, slika ostaje kakva je bila tog dana. Ako unesete raniji dan, slika završava tim danom. Tempo broji samo ono što je završeno u tim sedmicama. Bez procjene otvorenih zadataka nema procijenjenog kraja. Kod više od 5.000 zadataka dani se ne crtaju, a brojke ostaju potpune.

**Posao i vrijeme tima**: dok izdanje tek dolazi, njegova stranica poredi otvoreni posao s vremenom koje tim ima.

- Proizvod koji broji u **satima** pokazuje sate osoba u njegovim projektima do planiranog dana i koliko ih je previše ili koliko ostaje. U njima su radna vremena, praznici i odobrena odsustva. Posao za druge projekte nije u njima.
- **Postavi vrijeme** kaže koliko svog vremena svaka osoba ima za ovo izdanje. 0 znači da osoba ne radi na njemu.
- Proizvod koji broji u **bodovima** ili **zadacima** pokazuje koliko sprintova treba prema tempu zadnja tri i koliko ih je ostalo.
- Otvoreni zadaci bez procjene su navedeni i nisu ni u jednoj brojci. Dok ih ima, stranica nikad ne kaže da stane.
- Odsustva se računaju kao prosjek cijelog tima, pa niko ovdje ne saznaje ko je odsutan. Kad su osim vas manje od dvije osobe, nema brojke.

<!-- help: Product::Notes -->
## Napišite bilješke o izdanju

Otvorite izdanje, zatim **Bilješke**.

1. **Napravi nacrt** stavlja naslove završenih zadataka u grupe: novo, bolje, popravljeno. Oznaka zadatka, imena osoba, otvoreni zadaci i zadaci s oznakom "internal" nisu u njemu. Firma može u Postavkama izabrati drugu oznaku.
2. Dotjerajte rečenice i izaberite **Sačuvaj nacrt**. Ako kasnije ponovo napravite nacrt, vaš tekst ostaje, a novo stoji pored njega. Pročitajte nacrt prije objave: u naslovu može stajati nešto što nije za klijente. Ako je neko drugi u međuvremenu sačuvao nacrt, vaš se ne čuva, a njegov ostaje.
3. Napišite tekst za svaki jezik firme. **Objavi** nabraja one koji nedostaju; možete objaviti i bez njih.
4. Objavljena verzija ostaje kakva jeste. Ispravka postaje verzija 2, a obje se mogu čitati.

Gdje je AI uključen, **Napravi rečenice** predlaže tekst. Koristi se samo ako ga prihvatite i ništa se ne objavljuje samo. Ko smije samo vidjeti proizvod čita objavljene bilješke, a ne nacrt.

<!-- help: Product::Ideas Product::Idea -->
## Skupljajte ideje i glasajte

Otvorite proizvod, zatim **Ideje**.

1. **Predloži ideju** traži samo naslov. Dok pišete, prikazuju se slične ideje: glasajte za jednu od njih ako kaže isto.
2. Dugme sa strelicom je vaš glas. Pritisnite ga ponovo da ga povučete. Svako ima jedan glas, a ko predloži ideju, glasao je za nju.
3. Ako je klijent tražio, navedite klijenta i kontakt. Ništa im se ne šalje. Ko ne smije vidjeti klijente čita samo koliko ih je tražilo.
4. Datoteke, na primjer skica, dodaju se na stranici ideje.

Ko smije odlučivati o idejama postavlja stanje: nova, razmatra se, planirana, urađena ili odbijena. Do tada autor može mijenjati tekst.

**Odgovorite na ideju**: otvorite je i pritisnite **Odluči**. Izaberite stanje i napišite odgovor; odbijena ideja ga mora imati. Prozor pokazuje ko će saznati: osobe iz firme dobijaju obavijest, a kontakti koji su tražili dobijaju mail na jeziku svog klijenta. Isključite kontakt koji ga ne treba dobiti. Mail sadrži naslov, stanje i odgovor, i ništa drugo.

**Interna napomena** je drugo polje. Čitaju je samo oni koji odlučuju o idejama i nije ni u jednom mailu. Kad je ideja urađena, objavljene bilješke izdanja mogu poslužiti kao odgovor.

**Ideje klijenata**: uz modul **Servisni centar** kontakti vaših klijenata mogu u portalu slati ideje za proizvod. Na stranici ideja pritisnite **Ideje klijenata** i uključite to za proizvod. Za to je potrebno pravo odlučivanja o idejama.

- Šta je šta: **ideja** je želja za proizvod. Ono što ne radi, ili pitanje, jeste **zahtjev** i pripada Servisnom centru. To i portal kaže klijentima.
- Uz ideju iz portala stoji njen klijent, za sve koji smiju vidjeti klijente. Svi iz te firme s pristupom portalu čitaju njen tekst, stanje i odgovor. Riječi klijenta niko ne mijenja.
- Ako na ideji svog tima navedete klijenta, klijent od toga ne vidi ništa.
- **Pokaži svim klijentima** na stranici ideje: napišite naslov za van. Svi klijenti u portalu tada čitaju taj naslov, stanje i odgovor i mogu podržati ideju. Nikad ne čitaju tekst, datoteke, internu napomenu ni ko je tražio. Prozor pokazuje šta čitaju; provjerite ima li u tome imena koja nisu za druge.
- Da li klijenti vide broj glasova određuje se za svaki proizvod. Bez toga vide samo svoj glas.
- Novo stanje i odgovor klijenti u portalu čitaju čim sačuvate. Kontakt koji je samo glasao nudi se za mail, ali nije označen. Kad kontaktu ukinete pristup, njegove ideje i glasovi ostaju, a mail mu više ne ide.
- S jednog naloga može se poslati 10 ideja u jednom satu.

**Pretvori u posao**: od ideje pravi epik, zadatak ili inicijativu. Naslov i tekst se preuzimaju, a možete ih prije toga izmijeniti. **Poveži posao** pokazuje na zadatak koji već postoji. Ideja i posao se zatim međusobno prikazuju: zadatak kaže iz koje je ideje i koliko glasova ona ima, a nikad koji je klijent tražio. Stanje ideje se mijenja samo ako to označite.

<!-- help: ServiceDesk::TargetReport -->
## Pokažite klijentu koliko je rokova ispunjeno

Otvorite **Servisni centar** > **Ispunjeni rokovi**. Dio je Business izdanja. Stranica odgovara na jedno pitanje: koliko ste se često držali obećanog roka? Rok se postavlja u **Vrijeme servisa**; ova stranica samo broji.

1. Izaberite dane, na primjer prošli mjesec. Svaki klijent i ugovor ima svoj red, za projekte koje vidite.
2. "38 od 40, 95,0 %" znači: izbrojano je 40 prvih odgovora, a 38 je stiglo na vrijeme. Zahtjev koji je još otvoren, a rok mu je istekao, broji se kao zakašnjeli. Onaj koji još ima vremena ne broji se nigdje.
3. Rok se broji na dan kada je ispunjen ili na dan kada je istekao. Svaki zahtjev mjeri se rokom s kojim je počeo, i kada su rokovi u međuvremenu promijenjeni. Drugi prioritet mijenja rok samo dok nije propušten. Zahtjev riješen bez odgovora broji se kod rješenja, ne kod prvih odgovora. Zahtjev koji je pravilo zatvorilo jer niko nije odgovorio računa se kao riješen tog dana, a ono što je pravilo napisalo nije prvi odgovor.
4. Kod manje od 10 nema procenta: rekao bi više nego što se zna.
5. **2 zakašnjela** otvara te zahtjeve: za koliko kasne i zašto im je vrijeme stajalo. "0:00 radnih sati servisa" znači da je odgovor stigao nakon kraja radnog vremena.
6. **Kao datoteka** daje iste brojeve za tabelu, s vremenskom zonom i danom kada je napravljena. Ponovno otvaranje zahtjeva ili premještanje na drugi ugovor mijenja i ranije mjesece. Sačuvajte datoteku koju ste poslali.

Brojki po osobi nema, i to je namjerno.

<!-- help: ServiceDesk::RatingReport -->
## Pogledajte koliko su klijenti zadovoljni

Otvorite **Servisni centar** > **Zadovoljstvo**. Dio je izdanja Business. Stranica pokazuje šta su kontakti odgovorili kada su pitani o zatvorenom zahtjevu. Administrator uključuje pitanje u **Postavkama portala**.

1. Izaberite dane, na primjer one prošlog mjeseca. "85 % zadovoljno, Odgovorilo 20 od 50" znači: poslano je 50 pitanja, odgovorilo je 20 osoba, a 17 ih je izabralo 4 ili 5 od 5.
2. Ispod stoje isti brojevi za svakog klijenta i svaku vrstu zahtjeva, i za svaki mjesec ako ste ih izabrali više. Izaberite ime da vidite samo njega.
3. Spisak počinje onima koji su najmanje zadovoljni, s komentarom. Broj vodi do zahtjeva.
4. Pitanje se računa u mjesecu u kojem je zahtjev zatvoren. Ako neko promijeni odgovor, računa se samo posljednji. Pitanje čiji e-mail nije stigao ne računa se. Prošli mjesec se još može promijeniti: odgovor se može dati ili promijeniti 14 dana nakon pitanja.
5. Za manje od 10 odgovora nema postotka: rekao bi više nego što se zna.
6. **Kao datoteka** daje brojeve za tabelu, bez komentara.

Vidite klijente projekata koje vidite. Brojeva po osobama namjerno nema: ocjena se odnosi na zahtjev, ne na onoga ko je na njemu radio.
