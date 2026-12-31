# Napomene uz izdanje 0.17.0 „Stećak“

Stanje: završeno 24.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.17 uvodi banku u program i skraćuje put do fakture. Ime nosi po stećcima, srednjovjekovnim kamenim spomenicima Bosne i Hercegovine.

## Šta je novo u 0.17

| Oblast             | Sadržaj                                                                       |
| ------------------ | ----------------------------------------------------------------------------- |
| Banka              | Bankovni računi i uvoz izvoda iz datoteka CAMT.053, MT940 ili CSV             |
| Banka              | Uplate se predlažu za fakture i troškove; ništa se ne knjiži bez potvrde      |
| Banka              | Datoteka za prijenos troškova i računi uz bankovne transakcije                |
| Banka              | Potvrda više jasnih prijedloga odjednom i ručna podjela uplate                |
| Banka              | Uplatilac se može zapamtiti kao klijent; ostaje prijedlog koji potvrdite      |
| Blagajnička knjiga | Unosi se samo dodaju, mjesec se zaključava, izvoz u CSV i PDF                 |
| Fakture            | Jedno dugme Nova faktura, i iz prihvaćene ponude; kartice statusa s brojem    |
| Fakture            | Vlastiti formati brojeva, QR kod za plaćanje, bankovni troškovi, podnožje     |
| Fakture            | Spremljeni tekstovi, katalog proizvoda i usluga, zaliha po želji              |
| Katalog            | Izvoz i uvoz CSV; stavke kataloga i kao redovi ponude                         |
| Dizajn             | Historija izgleda s vraćanjem; po jedan red zaglavlja i podnožja              |
| Dizajn             | Fakture, ponude i servisni izvještaji po želji sa svojim izgledom             |
| Uređivač           | Nacrt fakture i ponude na svojoj stranici, s pregledom pored                  |
| Prozor za komande  | Business, uz podešen AI: jedna komanda, jedan prijedlog koji potvrđujete      |
| Rok plaćanja       | Rok po nacrtu fakture u danima ili kao datum; zadani rok za nove klijente     |
| Banka              | Uplata u BAM ili EUR uparuje se s fakturom u drugoj valuti, uz potvrdu        |
| Dizajn             | Zaglavlje i podnožje do četiri reda, po želji posebni za ponude i izvještaje  |
| Uloge              | Uloga poreznog savjetnika: vidi fakture i banku i ništa ne mijenja            |
| Meni               | Polje za pretragu na vrhu s prečicom; tanka linija označava trenutnu stranicu |
| Ponude             | Potvrda narudžbe i otpremnice; prihvatanje i nacrt fakture u jednom koraku    |
| Ponude             | PDF ponude i potvrde narudžbe prati izgled iz dizajna fakture                 |
| Cijene i uloge     | Cijene po ugovoru, cijene uloge po klijentu, radne uloge na paketima          |
| Cijene i uloge     | Stranica Radne uloge: pregled, preimenovanje, povlačenje i brisanje           |
| Dokumenti          | Pregled u prozoru stranice; pregled uživo dok uređujete nacrt                 |
| Nadzorna ploča     | Brze radnje i rezultat perioda po mjesecima                                   |
| Postavljanje       | Vođeno postavljanje i kratko upoznavanje s programom                          |
| Sigurnost          | Jedna potvrda vrijedi neko vrijeme; osjetljive radnje traže novu              |
| Brend              | Ikona kartice preglednika, odvojeno od logotipa                               |
| Projekti           | Stanje i budžet sati vide samo oni koji smiju vidjeti budžet                  |
| Dijeljenje         | Uz uključeno pravilo kopirani link navodi kome je namijenjen                  |

- Periodična faktura se može postaviti iz ugovora o paušalu ili održavanju.
- Valuta nacrta fakture stoji uz iznose, s napomenom kada klijent sada ima drugu.
- Ako za artikal vodite zalihu, otpremnica je umanjuje, a povlačenje otpremnice je vraća.

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti ostaju kakvi jesu.
- Vodič za postavke otvara se sam samo firmama koje nastanu od sada; postojeće se ne preusmjeravaju.
- Nova uloga poreznog savjetnika nikome nije dodijeljena dok je sami ne dodijelite.
- Uključite modul Banka pod Administracija > Moduli. Njegova prava dobijaju administratori i kontroleri; vlastite uloge ne dobijaju ništa.
- Izdavalac iz BiH: faktura se može izdati samo s brojem fiskalnog računa.
- Izdavanje i storniranje fakture te izmjene osoba, uloga, tajnih i bankovnih podataka traže potvrdu svaki put. Za ostale zaštićene dijelove jedna potvrda vrijedi onoliko koliko postavite (od 5 do 60 minuta, zadano 15).
- Svako jednom vidi kratko upoznavanje s programom, i osobe koje ga već koriste.
- Stanje i budžet sati su skriveni od osoba bez prava na uvid u budžet, i preko API-ja.
- Novi servisni izvještaji i PDF statusnih izvještaja više ne pokazuju budžet sati.
- Dok je pravilo dijeljenja postavljeno, kopiranje linka traži adresu.
- Na radnom paketu s radnim ulogama knjiže samo osobe koje imaju jednu od njih ili su na njemu imenovane.
- Rečenicu o bankovnim troškovima provjerite sa svojim računovođom prije upotrebe.
