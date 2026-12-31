# Napomene uz izdanje 0.28.0 „Šeboj“

Stanje: završeno 26.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.28 se bavi onim što izlazi iz vaše firme i onim ko o tome odlučuje: dokumenti se provjere i pregledaju prije slanja, a posao ne staje kad je neko odsutan. Ime nosi po šeboju iz starih sevdalinki.

## Šta je novo u 0.28

| Oblast      | Sadržaj                                                                                                                                                 |
| ----------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| E-fakture   | Prije izdavanja provjeravaju se po službenim pravilima EN 16931 i XRechnung, gdje je servis za to postavljen. Odbijanje piše riječima                   |
| Fakture     | Drugi pogled prije nego što faktura ili opomena ode na novu adresu. Tekst i dodatni prilozi e-mailova mogu se brisati nakon roka koji izaberete         |
| Izvještaji  | Birate šta stoji u servisnom izvještaju, redoslijed i jezik. Odobrene izvještaje perioda šaljete klijentima e-mailom, nakon pregleda                    |
| Ponude      | Izmijenjenu kalkulaciju (XLSX) učitate nazad u ponudu. Svaku izmjenu i novi zbir vidite prije nego što se računa                                        |
| Ugovori     | Planirani sati radne uloge za svaki mjesec, svaki kvartal ili cijeli ugovor, s onim što je iskorišteno i preostalo                                      |
| Projekti    | Radni paket prevučete na njegovo mjesto i možete to poništiti. Nacrt izvještaja o stanju navodi vrijeme dodano ili oduzeto nakon perioda                |
| Vrijeme     | Zadaci kao redovi u sedmici. Uz Ctrl+K knjižite vrijeme s bilo koje stranice                                                                            |
| Odobravanje | Zamjenik odobrava vrijeme i troškove dok je neko odsutan, ako to dopustite                                                                              |
| Odsustva    | Kalendar tima za jedan projekat i za cijelu godinu. Prijenos odmora navodi dane iz otvorenih zahtjeva. Voditelji projekata mogu odlučivati o odsustvima |
| Liste       | Filteri i sačuvani pogledi za troškove koji čekaju odobrenje, servisne izvještaje i kalendar tima, s prošlim mjesecom koji se pomjera                   |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti i odobreno vrijeme ostaju kakvi jesu.
- **Službena provjera e-faktura:** potreban je KoSIT servis koji pored programa postavlja onaj ko vodi vaš server. Po zadanom je isključena. Ranije izdate e-fakture nikad nisu provjerene po službenim pravilima.
- **Jezik izvještaja:** sada ga možete izabrati. Faktura je na jeziku klijenta, pa se izvještaj s iznosima na drugom jeziku ne može fakturisati. Napravite novu verziju: ona je opet na jeziku klijenta.
- **Slanje izvještaja:** potrebno je novo pravo „Slanje servisnih izvještaja“. Administratori, kontroleri i voditelji projekata koji smiju odobravati izvještaje dobijaju ga s ažuriranjem, a uloge koje ste sami napravili ne dobijaju. Provjerite ko ima te uloge.
- **Zamjenici:** vrijeme i troškove odobravaju tek kad to uključite u postavkama odsustava. Do tada odlučuju samo o odsustvima.
- **Nove adrese:** faktura ili opomena traži drugi pogled, a po potrebi i lozinku, ako je adresa nova za klijenta ili je dodana u zadnja 24 sata. To važi i za prvu fakturu klijentu kojeg ste upravo dodali. Programi koji koriste REST API šalju takve adrese u `confirmed_recipients`; bez toga se odbijaju.
- **Preneseni odmor:** prije 0.28 osobe koje su došle tek u novoj godini dobile su dane cijele prethodne godine. Provjerite prijenos iz januara i takve brojeve ispravite ručno. Ako se dani promijene nakon prijenosa urađenog prije 0.28, stranica izmjenu nudi tek kad prijenos uradite ponovo. To zamjenjuje ručno upisane brojeve; prozor ih prije toga navodi.
- **E-mailovi faktura:** tekst i dodatni prilozi brišu se samo ako postavite rok: 72 do 96 mjeseci u Njemačkoj, inače 120, računajući od kraja godine. Bez roka sve ostaje.
- Ako dolazite sa 0.16, pročitajte i napomene za 0.17 do 0.27 ispod: ovo ažuriranje sadrži sve njih.
