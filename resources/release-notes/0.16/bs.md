# Napomene uz izdanje 0.16.0 „Ris“

Stanje: 16.12.2026, još nije odobreno.

0.16 olakšava pisanje faktura i smiruje ekrane. Ime nosi po risu, stidljivoj mački bosanskih šuma.

## Šta je novo u 0.16

| Oblast              | Sadržaj                                                                                                                                                                                                                                         |
| ------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Nacrt fakture       | Jedan editor za period, stavke, tekstove, popust, reference i vlastita polja, sprema se u jednom koraku ili nikako                                                                                                                              |
| Nacrt fakture       | Ukupan iznos stoji na vrhu; Izdaj fakturu, Uredi i Dodaj troškove su vidljivi, ostalo je pod Više                                                                                                                                               |
| Fakture na telefonu | Količina i cijena stavke stoje ispod opisa                                                                                                                                                                                                      |
| Liste               | Fakture i ponude: prvo pretraga, status i kupac; redoslijed i datumi pod Više filtera                                                                                                                                                           |
| Izgled              | Ikone u debljini linije marke, kratak odziv na pritisak i lagana ivica na glavnom dugmetu                                                                                                                                                       |
| Ploča zadataka      | Kad su redovi po osobi, prioritetu ili nadređenom zadatku, kartica prevučena u drugi red preuzima osobu, prioritet ili nadređeni zadatak                                                                                                        |
| Nacrt fakture       | Pregled kao PDF s oznakom „Nacrt“, bez broja i bez ičega spremljenog                                                                                                                                                                            |
| Projekti            | Historija projekta: ko je šta i kada promijenio, iz zapisnika promjena                                                                                                                                                                          |
| Projekti            | Lijepljenje radnih paketa iz tabele, s pregledom i poništavanjem u roku od 24 sata                                                                                                                                                              |
| Administracija      | Pravilo vanjskog dijeljenja: ponude, zahtjevi za potvrdu, fakture, opomene i poruke automatizacije idu samo na dozvoljene domene                                                                                                                |
| Izgled              | Nova polja, kartice, tabele i nadzorna ploča; forme u dijalogu drže naslov i dugmad na mjestu                                                                                                                                                   |
| Nadzorna ploča      | Moji zadaci s narednih sedam dana i vlastite posljednje obavijesti                                                                                                                                                                              |
| Zadaci              | Klik na zadatak u listi ili na ploči otvara ga u panelu sa strane, sa statusom i komentarima                                                                                                                                                    |
| Projekti            | Portfolio: tabela svih projekata s grupisanjem, sortiranjem i filterima                                                                                                                                                                         |
| Projekti            | Vlastita polja projekta, po želji ograničena na one koji vide budžet                                                                                                                                                                            |
| Automatizacija      | Pravilo može poslati kratku poruku u chat alat firme (isključeno dok ne upišete adresu)                                                                                                                                                         |
| Fakture, BiH        | Mjesto izdavanja i broj fiskalnog računa na fakturi; iznos u KM na fakturi u EUR; napomene i na bosanskom                                                                                                                                       |
| Fakture, BiH        | Izdavalac van PDV-a: napomene za firme u inostranstvu; za firme iz EU i prenos porezne obaveze                                                                                                                                                  |
| Zadaci              | Izvršilac, prioritet i rok mijenjaju se direktno u panelu sa strane                                                                                                                                                                             |
| Zadaci na tabletu   | Ploča i kalendar rade prstom, uspravno i položeno; tabele zauzimaju manje mjesta                                                                                                                                                                |
| Ponude              | Pet dana prije isteka ponude bez odluke, autor i pošiljalac dobiju obavijest                                                                                                                                                                    |
| Obavijesti          | Datumi su napisani onako kako ih čitalac piše                                                                                                                                                                                                   |
| Odsustva            | Onaj ko odobrava vidi na koliko je traženih dana već upisano radno vrijeme                                                                                                                                                                      |
| Zadaci              | Gdje se bira osoba, vidi se ko danas nije tu i do kada                                                                                                                                                                                          |
| Lista zadataka      | Filteri po prioritetu, roku i prijavitelju, naslovi grupa, štampa, raspon datuma, izbor polja, tipke na ploči, pomjeranje datuma, kopiranje linka s filterima, unos u jednom redu, sortiranje po koloni, početak i radni paket za više zadataka; filter po danima kreiranja i izmjene, grupe po projektu i na ploči, tipke na backlogu |
| Odobravanje vremena | Vidi se kada je cijena sata unesena ručno                                                                                                                                                                                                       |
| Ploča               | Unos zadatka u jednom redu, sklapanje redova                                                                                                                                                                                                    |

- Broj fiskalnog računa možete upisati i u **Uredi** na nacrtu (ko smije izdavati fakture).
- Izdavalac iz BiH van PDV-a: od 90.000 KM izdatih faktura u godini nacrt upozorava na prag od 100.000 KM, kao i kad bi ga sam nacrt dostigao.
- Polja u formama imaju vidljivu liniju na dnu.

## Prije ažuriranja

- Ažuriranje ne mijenja podatke vaših faktura. Izdane fakture ostaju kakve jesu.
- Ažuriranje dodaje jednu praznu kolonu radnim paketima (odakle su zalijepljeni); nijedan podatak se ne mijenja.
- Kartica prevučena u drugi red mijenja se samo ako smijete dodjeljivati ili uređivati zadatke tog projekta; inače ćelija ne svijetli.
- Ploča tiketa servisnog deska još ne postoji, jer ne postoji ni modul.
- Izdavalac iz BiH: rok čuvanja od deset godina računa se od kraja poslovne godine; već pohranjeni dokumenti zadržavaju svoj datum.
- Izdavalac iz BiH van PDV-a: e-faktura firmi iz EU traži PDV broj klijenta.
- Ažuriranje dodaje i nove tabele za vlastita polja projekata i adresu chata.
- Ažuriranje dodaje i jednu praznu kolonu verzijama ponuda (dan kada je poslan podsjetnik); nijedan podatak se ne mijenja.
