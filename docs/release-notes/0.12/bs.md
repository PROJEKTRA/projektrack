# Napomene uz izdanje 0.12.0

Stanje: 10.12.2026, nacrt, još nije odobreno. Čeka računovođu (tekst napomena), generalnu probu na stagingu i odobrenje vlasnika proizvoda.

0.12 omogućava prvu stvarnu upotrebu: prvi zaposlenik, prvi klijent i prva faktura firme PROJEKTRA u Projektracku.

## Šta je novo u 0.12

| Oblast | Sadržaj |
|---|---|
| Fakture | Broj i naziv projekta na PDF-u, Word kopiji i e-fakturi (BT-11), i na stornima i knjižnim odobrenjima |
| Dizajn fakture | Postavke > Fakturisanje > Dizajn fakture: Classic, Modern ili Business, s logom i bojom firme. Svaka izdana faktura zadržava svoj dizajn |
| Uzorak fakture | Prije prve fakture uzorak odabranog dizajna s Vašim podacima prodavca i izmišljenim kupcem; ništa se ne numeriše niti čuva |
| Prijenos porezne obaveze | Fakture iz Bosne i Hercegovine firmama u EU nose napomenu o prijenosu porezne obaveze uz napomenu o izvozu. Kupci u Njemačkoj zadržavaju svoju njemačku rečenicu |
| Pozivnice | Novi korisnici dobijaju vlastitu pozivnicu: ko poziva, uloge, link koji važi 7 dana. Admin > Korisnici je može poslati ponovo |
| Korisnici | Uređivanje imena, e-maila i uloga osobe. Slanje linka za novu lozinku; lozinku ne vidi niko. Brisanje osobe bez evidentiranih podataka. Istekla pozivnica se može poslati ponovo |
| Korisnici | Satnica i radna uloga direktno iz Admin > Korisnici. Zadnja prijava svake osobe, s linkom na njene prijave u revizijskom zapisniku |
| Moduli | Admin > Moduli uključuje i isključuje module za organizaciju, uz ono što svaki traži. I preko API-ja |
| Nadzorna ploča | Grafikoni sati po sedmici (naplativo i nenaplativo, lično ili tima) i neto fakturisanog po mjesecu, svaki s prikazom kao tabela |
| Servisni izvještaji | "Grafikon" prikazuje obračunato vrijeme izvještaja po osobi i po radnom paketu. I preko API-ja |
| Provjera sistema | Upozorava kada mailovi ne napuštaju server ili red čekanja stoji, i šalje probni mail |
| Prvi koraci | Traži podatke prodavca prije prve fakture. Servisni izvještaji se po pravilu prave s iznosima |
| Projekti | Deaktivirana osoba se više ne nudi niti dodaje kao član projekta |

## Popravke

- Otvorene pozivnice i linkovi za lozinku prestaju važiti uz novu lozinku, novu adresu ili deaktivaciju; najviše jedna pozivnica u minuti po osobi.
- Paket tekstova koji kasno odgovori više ne skriva tekstove modula na prvoj stranici nakon prijave.
- Nadzorna ploča ostaje brza i s mnogo unosa vremena.
- Ažurirana biblioteka za datume (nesbot/carbon 3.15.2) zbog dva objavljena sigurnosna upozorenja.

## Napomene za ažuriranje

- Ažuriranje mijenja bazu (pozivnice, ugovor unosa vremena). Instalirajte ga kao potpisano izdanje: `./projektrack update`.
- Nacrt fakture pregledan prije ažuriranja se jednom odbija kao izmijenjen; ponovo otvorite pregled i izdajte ga.

## Poznata ograničenja

- Tekst napomena za BiH i kategorija e-fakture za izvoz u EU čekaju računovođu.
- Avansne i konačne fakture nisu izgrađene.
- Pozivanje korisnika još nije u API-ju (API može otključati korisnika).

## Planirano

| Planirano | Cilj |
|---|---|
| Cijene licenci po modulu i paketi | 0.13 |
| Računovodstveni paket (prvo obračun plata) i upravljanje zalihama, kao opcioni moduli | nakon 1.0 |
| Avansne i konačne fakture | nije određeno, treba računovođa |

## Instalacija i ažuriranje

`docs/admin/bs/server.md`, `docs/admin/docker.md` ili `docs/admin/bs/plain-hosting.md`. Prvo provjerite izdanje: `docs/admin/releases.md`.
