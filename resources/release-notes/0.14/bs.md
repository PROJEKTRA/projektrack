# Napomene uz izdanje 0.14.0

Stanje: 14.12.2026, još nije odobreno.

0.14 omogućava da sami dizajnirate fakture i čuvate logo svakog klijenta.

## Šta je novo u 0.14

| Oblast                    | Sadržaj                                                                                                                                                                                                                                                                |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Dizajn fakture            | Fakture > Dizajn: boja, font, veličina teksta, položaj i veličina logotipa, strana adrese, redoslijed kolona, tekst iznad i ispod stavki, s pregledom. Za izmjenu su potrebni administrator i svježe unesena lozinka. Izdata faktura zadržava izgled s kojim je izdata |
| Vlastita polja na fakturi | Do 10 vlastitih polja (tekst, broj, datum, izbor), popunjavaju se na nacrtu. Polja za ispis pojavljuju se u PDF-u, Word datoteci i e-fakturi                                                                                                                           |
| Logo klijenta             | Postavljanje, zamjena i uklanjanje logotipa na stranici klijenta                                                                                                                                                                                                       |
| REST API                  | `/api/v1/invoices/design` i `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                        |

## Važno prije ažuriranja

- Ažuriranje mijenja bazu podataka, zato dolazi kao potpisano izdanje.
- Storna i knjižna odobrenja ne preuzimaju tekstove iznad i ispod stavki.
- E-faktura s ovim tekstovima i poljima provjerena je prema XML shemi, ne i zvaničnim XRechnung validatorom.
