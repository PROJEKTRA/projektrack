# Napomene uz izdanje 0.29.0 „Kadifa“

Stanje: završeno 28.12.2026, objavljeno 28.12.2026.

0.29 se bavi dokumentima koji izgledaju onako kako ih vaši klijenti žele i vremenom koje se računa onako kako je zaista bilo. Ime nosi po kadifi pred bosanskim kućama.

## Šta je novo u 0.29

| Oblast     | Sadržaj                                                                                                                                   |
| ---------- | ----------------------------------------------------------------------------------------------------------------------------------------- |
| Izvještaji | Vlastiti Word obrasci za servisne izvještaje, za klijenta, jezik ili oboje. Redove i zbirove upisuje program, pa DOCX kaže isto što i PDF |
| Dokumenti  | Izgledi s imenom: boja, font, logo i tekstovi za pojedine klijente ili za jedan nacrt fakture ili ponude                                  |
| Fakture    | Kopirana ili ispravljena faktura čuva iznos vremena do centa i prikazuje ga kao sate i minute                                             |
| Odsustva   | Odsustvo po satima za godišnji odmor, lične razloge i slobodno za prekovremene sate, ako to dopustite. Saldo pokazuje dane i sate         |
| Tim        | Odjeli s voditeljem, da kalendar tima, sate godine i listu korisnika gledate za jedan od njih                                             |
| Praznici   | Još šest država SAD i praznici koje imaju samo neka mjesta u Bavarskoj, Saskoj i Tiringiji                                                |
| Klijenti   | Brojevi telefona kontakata prikazuju se u obliku njihove zemlje, a dodir poziva broj                                                      |

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti i odobreno vrijeme ostaju kakvi jesu.
- **Odsustvo po satima:** isključeno je. Uključite ga u postavkama odsustava. U nekim zemljama se zakonski godišnji odmor uzima po danima, a program to ne provjerava: sate odobrite samo iz dana preko njega.
- **Saldo odmora:** ostaje kakav jeste. Kad osobi promijenite radno vrijeme, prozor sada pokazuje odmor prije i poslije.
- **Word obrasci:** obrazac s makroima, komentarima ili slikama i dijelovima s drugog mjesta se odbija, a stranica kaže zašto. Pogledajte primjer prije nego što izvještaj ode klijentu. PDF zadržava izgled programa.
- **Odjeli:** služe samo za pregled i nikome ne daju prava.
- **Praznici u SAD:** program računa dane kad su uredi te države zatvoreni. Vaša firma može dogovoriti druge dane: upišite ih kao neradne dane firme. U Kaliforniji se praznik od 31. marta od 2027. pomjera na 10. april. Pogledajte odsustva preko 31. marta 2027. zatražena prije ažuriranja: uzimaju jedan dan manje nego što treba.
- **Prekovremeni sati u SAD:** stranica prekovremenih sati navodi države čija vlastita pravila program ne poznaje. Tamo provjerite ručno.
- **Praznici pojedinih mjesta u Njemačkoj:** ponovo izaberite regiju ako je vaša firma u Augsburgu, u katoličkom mjestu Bavarske ili u mjestu Saske ili Tiringije koje slavi Tijelovo.
- **Red čekanja:** ako dolazite sa 0.20 do 0.28, prije ažuriranja pustite da se red čekanja isprazni: pravila za odsustva koja tamo čekaju broje dane na stari način.
- **Povezane aplikacije** preko API-ja više ne mogu dodati ili ukloniti vezu za pravila niti obrisati potencijalnog klijenta: na stranici to potvrđuje osoba, pa je potreban vlastiti token osobe.
- **CSV za knjigovodstvo:** negativni iznosi kao -119.00 stoje kao broj, bez apostrofa ispred. Ako vaš uvoz uklanja apostrof, to više nije potrebno.
- **Sandučić za ulazne fakture:** čitanje po firmi troši najviše 256 MB memorije, a datoteka koja se ne može pročitati više ne ostaje na serveru. `php artisan projektrack:files:orphans` nalazi datoteke koje su ranije ostale.
- **Voditelji koji odlučuju o odsustvima:** gdje za osobu izaberete voditelje projekata, računaju se samo projekti u koje ju je dodao administrator ili kontroler. Ako ju je dodao voditelj, ili je u projektu bila prije ovog ažuriranja, odlučuju svi s tim pravom. Da odlučuju voditelji, dodajte u projekat još jednom i osobu i voditelja.
- Ako dolazite sa 0.16, pročitajte i napomene za 0.17 do 0.28 ispod: ovo ažuriranje sadrži sve njih.
