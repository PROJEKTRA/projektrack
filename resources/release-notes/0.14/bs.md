# Napomene uz izdanje 0.14.0 „Povelja Kulina bana“

Stanje: 14.12.2026, objavljeno 15.12.2026.

0.14 omogućava da sami dizajnirate fakture i čuvate logo svakog klijenta, a put od ponude do fakture je sada potpun. Ime nosi po povelji iz 1189. godine o slobodnoj trgovini.

## Šta je novo u 0.14

| Oblast                    | Sadržaj                                                                                                                                                                                                                                                                |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Dizajn fakture            | Fakture > Dizajn: boja, font, veličina teksta, položaj i veličina logotipa, strana adrese, redoslijed kolona, tekst iznad i ispod stavki, s pregledom. Za izmjenu su potrebni administrator i svježe unesena lozinka. Izdata faktura zadržava izgled s kojim je izdata |
| Vlastita polja na fakturi | Do 10 vlastitih polja (tekst, broj, datum, izbor), popunjavaju se na nacrtu. Polja za ispis pojavljuju se u PDF-u, Word datoteci i e-fakturi                                                                                                                           |
| Logo klijenta             | Postavljanje, zamjena i uklanjanje logotipa na stranici klijenta                                                                                                                                                                                                       |
| Ponuda novom primaocu     | Ponuda za nekoga ko još nije klijent: **Novi primalac** u dijalogu nove ponude. Po prihvatanju ponude postaje klijent. Podaci primaoca bez narudžbe brišu se nakon zadanog roka (12 mjeseci), uz obavijest 30 dana ranije                                              |
| Faktura iz ponude         | **Napravi fakturu** na prihvaćenoj ponudi: nacrt s istim stavkama i popustima, za period usluge koji izaberete                                                                                                                                                         |
| Popusti i tekstovi        | Popust po stavci i na cijelu fakturu; uvodni i završni tekst te interna napomena po fakturi                                                                                                                                                                            |
| Slanje e-mailom           | Ponude i fakture na upisane adrese, s kopijama, vlastitim naslovom i porukom; uz fakturu jedan dodatni fajl                                                                                                                                                            |
| Liste                     | Pretraga, filteri, redoslijed i izvoz u CSV ili Excel za ponude i fakture, i preko REST API. **Dupliciraj** pravi novu ponudu iz postojeće                                                                                                                             |
| REST API                  | `/api/v1/invoices/design` i `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                        |

## Važno prije ažuriranja

- Ažuriranje mijenja bazu podataka, zato dolazi kao potpisano izdanje.
- Storna i knjižna odobrenja ne preuzimaju tekstove iznad i ispod stavki.
- E-faktura s ovim tekstovima i poljima provjerena je prema XML shemi, ne i zvaničnim XRechnung validatorom.
- Nova ponuda više nema unaprijed izabranog klijenta.
- Uloge administratora, kontrolera i voditelja projekta koje vide klijente dobijaju pravo da unesu novog primaoca (`crm.prospects.create`).
