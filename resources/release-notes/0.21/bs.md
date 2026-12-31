# Napomene uz izdanje 0.21.0 „Đul“

Stanje: završeno 25.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.21 je korak prema izdanju 1.0: podaci osobe u jednoj datoteci, uklanjanje imena osobe koja je otišla, provjera pristupačnosti svih stranica i lakši početak. Ime nosi po đulu, ruži iz sevdalinki.

## Šta je novo u 0.21

| Oblast           | Sadržaj                                                                                                           |
| ---------------- | ----------------------------------------------------------------------------------------------------------------- |
| Zaštita podataka | **Korisnici** > **Podaci**: sve što čuvate o osobi kao ZIP s čitljivim datotekama                                 |
| Zaštita podataka | Osobi koja je otišla uklonite ime; sati i troškovi i dalje se računaju, izdati dokumenti ostaju kakvi jesu        |
| Zaštita podataka | Koliko godina se ime čuva nakon odlaska osobe određujete u postavkama (10 godina); ranije uklanjanje traži razlog |
| API              | Zaseban pristup za podatke osoba, najviše 30 dana i samo uz kod                                                   |
| Pristupačnost    | Svaka stranica se provjerava za čitače ekrana i kontrast; linkovi su čitljivi i u tamnom prikazu                  |
| Brzina           | Liste, ploče, vremenska linija i izvještaji zadataka ostaju brzi i sa 50.000 zadataka                             |
| Pomoć            | Obilasci kroz zadatke, tokove rada i pravila (upitnik gore)                                                       |
| Dokumentacija    | Pretraga bez interneta i kartica od jedne strane (A4) za svaku ulogu                                              |
| Sigurnost        | Adresa za prijavu sigurnosnih problema vaše instalacije, ako je postavite (`SECURITY_CONTACT`)                    |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti ostaju kakvi jesu.
- Ako prelazite sa 0.16, pročitajte i napomene za 0.17 do 0.20 ispod: ovo ažuriranje sadrži sve.
- Uklanjanje imena se ne može poništiti. Prije toga pitajte svog računovođu koliko dugo se radno vrijeme i troškovi moraju čuvati s imenom.
