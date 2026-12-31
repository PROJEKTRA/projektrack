# Napomene uz izdanje 0.27.0 „Jaglac“

Stanje: završeno 26.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.27 se bavi novcem: kako ga tražite, kako ga računate i kako vidite da je tačan. Ime nosi po jaglacu, koji među prvima najavi proljeće.

## Šta je novo u 0.27

| Oblast                | Sadržaj                                                                                                                                         |
| --------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Firma s jednom osobom | Svoje vrijeme i troškove možete sami odobriti, pa i fakturisati. Prestaje samo kad dođe druga osoba koja može odobravati                        |
| Avans                 | Avansna faktura prije posla i konačna faktura koja je odbija. Za sada samo za prodavce u Bosni i Hercegovini izvan PDV sistema                  |
| Fakture               | Broj ugovora na fakturi i u e-fakturi. Šta s e-fakturom ne valja piše riječima, s linkom do rješenja. Promjena valute nacrta prvo pokaže iznose |
| Vrijeme               | Cijeli mjesec šaljete iz kalendara. Zaokruživanje i najmanje knjiženje postavljate za firmu, klijenta ili ugovor                                |
| Ugovori               | Budžet u iznosu pored sati, s vlastitim upozorenjima                                                                                            |
| Projekti              | Zarada svakog ugovora i radnog paketa, i koliko je posla završeno. Vlastite kategorije usluga s poreznom klasom                                 |
| Cijene sata           | Stranica projekta kaže gdje cijena nedostaje                                                                                                    |
| Izvještaji            | Jedan servisni izvještaj za klijenta preko svih projekata, ili za jednu osobu                                                                   |
| Ponude                | Prilozi uz ponudu, u e-mailu i preko linka                                                                                                      |
| Klijenti              | Historija klijenta: ponude, projekti, izvještaji, fakture, uplate i opomene na jednom mjestu                                                    |
| Troškovi              | Poništena isplata ostaje vidljiva. Isti trošak iz fakture i iz troškova računa se jednom                                                        |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti i odobreno vrijeme ostaju kakvi jesu.
- **Zaokruživanje:** postojeći ugovori zadržavaju svoje pravilo. Novi ugovor, i onaj iz ponude, preuzima pravilo klijenta, a inače firme. Dok pravilo ne postavite, računa se svaka minuta.
- Isplate troškova poništene prije 0.27 vidite samo u revizijskom zapisniku.
- Kod projekata zatvorenih prije 0.27 historija klijenta kao dan zatvaranja pokazuje planirani kraj.
- Ako dolazite sa 0.16, pročitajte i napomene za 0.17 do 0.26 ispod: ovo ažuriranje sadrži sve njih.
