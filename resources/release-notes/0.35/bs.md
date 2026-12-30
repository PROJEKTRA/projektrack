# Napomene uz izdanje 0.35.0 „Lavanda“

Stanje: u pripremi, još nije objavljeno.

0.35 je o tome da posao vidite cijelog: od zahtjeva klijenta, preko projekta, do proizvoda koji gradi više timova. Ime nosi po lavandi, koja se bere strpljivo, a miriše dugo. Izdanje donosi i sve iz 0.30 do 0.34.

## Šta je novo u 0.35

| Oblast                   | Sadržaj                                                                                                                                                                                                                                               |
| ------------------------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Zahtjevi klijenata       | **Servisni centar** (izdanje Business): vaši klijenti šalju zahtjeve u vlastitom portalu i tamo čitaju odgovore. Vaš tim ih rješava kao zadatke, s redovima, pretragom, internim bilješkama i radnim vremenom servisa. Nalozi klijenata se ne plaćaju |
| Vrijeme na zahtjevu      | Minute upišete odmah na zahtjevu, a odatle idu u servisni izvještaj i u fakturu                                                                                                                                                                       |
| Proizvodi                | Jedan proizvod okuplja projekte više timova (izdanje Business): ciljevi, inicijative, mapa puta, izdanja s bilješkama i zajednički backlog                                                                                                            |
| Ideje                    | Kolege predlažu i glasaju, a uz ideju stoji koji ju je klijent tražio. Dobra ideja jednim klikom postaje zadatak, a odgovor stiže onima koji su pitali                                                                                                |
| Mapa puta za klijenta    | Link s pregledom prije slanja. Vani se vidi samo ono što ste označili                                                                                                                                                                                 |
| Plan i ostvarenje        | Na vrhu projekta: koliko je sati i novca otišlo od planiranog i šta ostaje. Uz **Kontroling** (izdanje Business) i procjena koliko će projekat na kraju koštati                                                                                       |
| Iskorištenost            | Koliko ste svog vremena unijeli i koliko je otišlo za klijente. Na početku svako vidi samo svoje; firma odlučuje hoće li prikazati i timove, i svi za to saznaju                                                                                      |
| Drugi pogled             | Ponuda ili faktura od iznosa koji sami odredite ide dalje tek kad je pogleda i odobri još neko                                                                                                                                                        |
| Pravila                  | Sada prate i ponude, projekte, fakture i odsustva. Pravilo možete isprobati na nečemu što se zaista desilo, a na jednom mjestu piše šta su sva pravila uradila                                                                                        |
| Asistent                 | Na svakoj stranici, dugmetom ili sa Ctrl i J (izdanje Business, uz AI). Upišete šta želite ili date dokument, a dobijete popunjen obrazac koji pregledate i sačuvate                                                                                  |
| Ponude                   | Klijentu ide tačno ono što ste vidjeli. Ako se u međuvremenu promijeni adresa, porez ili iznos, program stane i kaže šta je drugačije                                                                                                                 |
| Instalacija i ažuriranje | Program se instalira na stranici, bez komandne linije. Nove verzije i sigurnosna obavještenja vide se pod **Ažuriranja**, a na običnom hostingu se odatle može i ažurirati                                                                            |
| Prijava                  | Firma može dozvoliti prijavu samo sa svojih mreža, na primjer iz ureda                                                                                                                                                                                |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju i prekopirajte je sa servera. Izdati dokumenti i odobreno vrijeme ostaju kakvi jesu.
- **E-mailovi na čekanju:** sačekajte da se red isprazni prije nego što počnete.
- **Word obrasci:** obrazac sa skrivenim tekstom, ili s tekstom u isključenom zaglavlju, više se ne prima. Otvorite svoje obrasce i takav tekst izbrišite.
- **Docker:** s ovim izdanjem kopirajte i foldere `deploy/docker` i `deploy/edge`, pa pokrenite `docker compose up -d`. Popravljeni web server, baza i keš stižu samo s njima. Na serveru s jednim procesorom prvo upišite `APP_CPUS=1` i `DB_CPUS=1` u `.env`.
- **IPv6:** prije nego što objavite AAAA zapis, svaka firma koja je ograničila prijavu na svoje mreže treba dodati i svoju IPv6 mrežu. Inače joj cijeli ured ostaje vani.
- **Običan hosting:** na ovo izdanje prelazite još ručno, kao i do sada. Dugme **Ažuriraj sada** imate od sljedećeg ažuriranja, uz MySQL, MariaDB ili SQLite. SQLite datoteka iz foldera `database` mora do tada u `storage`.
- Ako dolazite s 0.29, pročitajte i napomene za 0.30 ispod; s 0.16 ili kasnije, sve od 0.17 naovamo. Ovo ažuriranje sadrži sve njih.

## Poslije ažuriranja

- **Novi moduli:** Servisni centar, Proizvodi i Kontroling miruju dok ih administrator ne uključi pod **Administracija** > **Moduli**.
- **Budžeti:** pregledajte budžete od 1.666 sati i više i one od 100.000.000 i više. Ranije se iznos s previše cifara mogao upisati u pogrešnoj jedinici.
- **Pravila:** otvorite spisak pravila. Pravilo po rasporedu čiji je vlasnik otišao sada stane; uključite ga i postaje vaše. Pravilo s cijenom koju program ne može pročitati je označeno: otvorite ga i ponovo sačuvajte.
- **Odobrenja:** ono što je zatraženo prije ažuriranja i dalje možete odobriti, ali pravilo koje čeka odgovor neće znati o čemu je bila riječ. Voditelji projekata više ne vide šta su radile starije verzije pravila.
- **Povratak na staru verziju:** kad ubuduće ažurirate na stranici, vratiti se možete 24 sata. Time se briše sve što je nakon ažuriranja uneseno, u svim firmama na tom serveru, a poslani e-mailovi ostaju poslani. Za to vrijeme na istom disku leže šifrovana kopija podataka i njen ključ. Kad vidite da je sve u redu, izbrišite povratak.
- **Nove verzije:** ako uključite provjeru, a 14 dana ne stigne ništa novo, stranica to kaže. To nije greška vašeg servera.
- **Red o proizvođaču** na dnu stranica možete sakriti samo uz izdanje Enterprise ili dodatak za vlastiti brend.
