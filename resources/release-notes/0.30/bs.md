# Napomene uz izdanje 0.30.0 „Đurđevak“

Stanje: završeno 28.12.2026, još nije objavljeno.

0.30 je o tome da kažete šta želite umjesto da tražite obrazac. Ime nosi po đurđevku, koji je malen, a lako ga je naći kad mu jednom znate miris.

## Šta je novo u 0.30

| Oblast      | Sadržaj                                                                                                                                                                                                                          |
| ----------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Asistent    | Na svakoj stranici, dugmetom ili sa Ctrl i J (izdanje Business, uz AI). Upišete šta želite i dobijete popunjene obrasce: zadatke, klijente, projekte, vrijeme, troškove, odsustva, nacrte ponuda i faktura, i više njih odjednom |
| Dokumenti   | Dajte asistentu ugovor, upit, račun ili listu. Tekst vidite prije slanja, a ispod svake vrijednosti piše gdje stoji u dokumentu                                                                                                  |
| Firma       | Naziv, adresa, porezni brojevi i bankovni račun vaše firme iz stare fakture ili memoranduma, popunjeni na stranici postavki; prvo podešavanje je otvara                                                                          |
| Fotografije | Račun slikan telefonom, ako vaša firma dopušta slike i ima model koji ih čita                                                                                                                                                    |
| Računi      | Fotografija slikana uspravno telefonom više ne leži na boku                                                                                                                                                                      |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti i odobreno vrijeme ostaju kakvi jesu.
- **Asistent:** ranije se zvao komandni prozor. Ko ga je podesio, zadržava ga za upisane naredbe. Dokumenti i slike su isključeni dok ih administrator ne dozvoli pod **Administracija** > **AI**, svako za sebe.
- **Šta se šalje:** od dokumenta samo tekst koji ostavite, od fotografije sama slika sa svim što je na njoj. Provjerite pokriva li to vaš ugovor s AI pružaocem.
- **Bez AI-ja** se ništa ne mijenja: svaki obrazac ima svoju stranicu.
- **Fotografije koje su već sačuvane** kao računi ostaju kakve jesu. Ako neka leži na boku, dajte je ponovo.
- **Povezane aplikacije** preko API-ja više ne mogu dodati ili ukloniti vezu za pravila niti obrisati potencijalnog klijenta: na stranici to potvrđuje osoba, pa je potreban vlastiti token osobe.
- **CSV za knjigovodstvo:** negativni iznosi kao -119.00 stoje kao broj, bez apostrofa ispred. Ako vaš uvoz uklanja apostrof, to više nije potrebno.
- **Sandučić za ulazne fakture:** čitanje po firmi troši najviše 256 MB memorije, a datoteka koja se ne može pročitati više ne ostaje na serveru. `php artisan projektrack:files:orphans` nalazi datoteke koje su ranije ostale.
- Ako dolazite sa 0.16, pročitajte i napomene za 0.17 do 0.29 ispod: ovo ažuriranje sadrži sve njih.
