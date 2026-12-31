# Napomene uz izdanje 0.20.0 „Zumbul“

Stanje: završeno 25.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.20 prepušta softveru da pazi na način rada: pravila gledaju iznose i sate, a korak u toku rada kaže ko ga smije uraditi, šta je za njega potrebno i ko dobija obavijest. Ime nosi po zumbulu, jednom od prvih cvjetova u bosanskoj bašti.

## Šta je novo u 0.20

| Oblast         | Sadržaj                                                                                                                                                  |
| -------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Tokovi rada    | Korak može biti samo za onoga ko je prijavio, za osobe s ulogom ili za nekog drugog od osobe iz prethodnog koraka                                        |
| Tokovi rada    | Korak može tražiti opis, datum početka, sprint, oznaku, upisano vrijeme ili vlastito polje                                                               |
| Tokovi rada    | Korak može obavijestiti onoga ko je prijavio, izvršioca, voditelja projekta ili osobe s ulogom                                                           |
| Tokovi rada    | Otvorite raniju verziju i vratite je; pomjerajte statuse na dijagramu i crtajte prelaze                                                                  |
| Automatizacija | Pravila za račune, odsustva i vrijeme imaju uslove, npr. "iznos je najmanje 5.000 KM"                                                                    |
| Automatizacija | Korak koji mijenja zadatak postavlja datume, procjenu, bodove, sprint, radni paket, oznake i vlastita polja, a većinu i prazni; historija navodi pravilo |
| AI             | Ograničenja mjesečnog troška, za svaku osobu i za svaku upotrebu                                                                                         |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti ostaju kakvi jesu.
- Ako prelazite sa 0.16, pročitajte i napomene za 0.17, 0.18 i 0.19 ispod: ovo ažuriranje sadrži sve četvoro.
- Vaši tokovi rada i pravila rade kao i prije. Novi uslovi su prazni dok ih ne postavite.
- Pravila projekta za odsustva i vrijeme do sada se nikada nisu izvršavala, iako ste ih mogli sačuvati. Nakon ažuriranja se izvršavaju. Otvorite **Automatizacija** u projektu i provjerite da li ih još želite.
