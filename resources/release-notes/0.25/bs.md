# Napomene uz izdanje 0.25.0 „Ljubičica“

Stanje: završeno 25.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.25 pomaže firmi u prvim danima: uloge, osobe, prvi klijent i prva faktura. Ime nosi po ljubičici, jednom od prvih cvjetova na bosanskim livadama u proljeće.

## Šta je novo u 0.25

| Oblast         | Sadržaj                                                                                                                                                                                                                                                                          |
| -------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Uloge          | **Administracija > Uloge i prava** jednostavnim riječima kaže šta koja uloga smije i gdje je pravo osjetljivo. Prava dajete i oduzimate, ulogu kopirate pod novim nazivom, a program gledate kao uloga ili osoba, bez ikakve izmjene. Nove su servisni agent i vlasnik proizvoda |
| Podešavanje    | Osnovni podaci firme su na jednoj stranici: država, valuta, jezik, vremenska zona i PDV status. Na drugoj su praznici i uobičajena sedmica. Prazna firma može početi s primjerima podataka i ponovo ih ukloniti                                                                  |
| Osobe          | Pozivnica navodi projekte nove osobe. S jedne liste pozivate do 200 osoba, a lista se provjerava prije slanja. Nova osoba jednom provjeri ime, jezik i vremensku zonu                                                                                                            |
| Klijenti       | Dok unosite klijenta, rečenica kaže koji će porez imati faktura i zašto. PDV broj klijenta iz EU provjeravate jednim klikom u javnom registru, ako je firma to uključila, a odgovor ostaje kao dokaz. Uvoz čita i tabele (XLSX)                                                  |
| Fakture        | Neto, popust, porez i ukupan iznos vidite dok unosite stavke nacrta                                                                                                                                                                                                              |
| PDV status     | PDV status firme važi od određenog dana. Usluga prije tog dana zadržava stari porez, i na fakturi napisanoj kasnije                                                                                                                                                              |
| Pretraga       | Pretraga nalazi i kontakte, ponude i fakture, svakome samo ono što smije vidjeti                                                                                                                                                                                                 |
| Zadaci         | Obrisani zadatak vraćate s **Poništi**, ili u roku od 90 dana s liste obrisanih zadataka projekta                                                                                                                                                                                |
| Vlastita polja | Kada sačuvate polja projekata, više se ne gube polja koja ne smijete vidjeti, a historija ih više ne navodi                                                                                                                                                                      |
| Lozinke        | Nova lozinka od jedne ili dvije vrlo česte riječi se odbija                                                                                                                                                                                                                      |
| API            | Osobama, ulogama, osnovnim podacima firme, praznicima, uobičajenom sedmicom i primjerima podataka upravljate i preko API-ja                                                                                                                                                      |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti ostaju kakvi jesu.
- Je li vaša firma u Bosni i Hercegovini u sistemu PDV-a? Tada je za fakturu bez poreza firmi u EU potreban PDV broj klijenta. Bez njega se faktura ne može izdati. Brojeve koji nedostaju upišite na vrijeme; obrazac klijenta kaže kada broj nedostaje.
- Lista klijenata pokazuje čiji porezni status ne odgovara državi. Dok se to ne ispravi, faktura im se ne izdaje.
- Je li se PDV status vaše firme promijenio dok su usluge od prije promjene još čekale fakturu? Verzije do 0.24 mogle su na takvu fakturu staviti pogrešan porez, a ispravka starije fakture mogla je trošak oporezovati dva puta. Provjerite te fakture s računovođom.
- Do 0.24 je izbor druge regije praznika pomjerao i planirane sate prošlih mjeseci. Sada promjena važi od određenog dana.
- Tokeni za API: za uloge i osobe treba područje `core:people`; takav token važi najviše 30 dana. Za postavljanje uobičajene sedmice i praznika treba `core:admin`.
- Vrlo česte riječi se odbijaju kao nove lozinke. Postojeće lozinke i dalje rade.
- Ako prelazite sa 0.16, pročitajte i napomene za 0.17 do 0.24 ispod: ovo ažuriranje sadrži sve.
