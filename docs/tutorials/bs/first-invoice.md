# Od prvog klijenta do prve fakture

Dodajete klijenta, radite za njega jedan sat i šaljete fakturu. Traje oko četvrt sata. Isprobavate s izmišljenim imenima? Tada stanite nakon pregleda u koraku 8 i odbacite nacrt: izdana faktura ima pravi broj i ostaje.

Potrebna su vam prava administratora, neko ko odobrava vaše vrijeme i podaci vaše firme u postavkama faktura.

## 1. Dodajte klijenta

1. Otvorite **{crm:title}** i izaberite **{crm:new}**.
2. Unesite **{crm:field.name}** i adresu pod **{crm:section.billing}**.
3. Pod **{crm:section.tax}** izaberite **{crm:field.tax_status}**. Rečenica ispod kaže kako bi se faktura oporezovala. Firmi u Bosni i Hercegovini treba i PDV broj ili JIB.
4. Izaberite **{crm:save}**.

## 2. Napravite projekat

1. Otvorite **{projects:title}** i izaberite **{projects:new}**.
2. Unesite **{projects:field.name}** i pod **{projects:field.company}** izaberite svog klijenta.
3. Izaberite **{projects:save}**. Otvara se stranica projekta, a vi ga vodite.

## 3. Navedite šta treba uraditi

1. Na stranici projekta izaberite **{projects:new_package}**.
2. Unesite **{projects:field.name}**, na primjer "Savjetovanje", i izaberite **{projects:save}**.

Vrijeme se knjiži na radne pakete, zato svaki projekat treba barem jedan.

## 4. Odredite cijenu sata

1. Otvorite **{rates:title}** i izaberite **{rates:new}**.
2. Pod **{rates:field.kind}** uzmite **{rates:kind.sales}**, a pod **{rates:field.scope}** izaberite **{rates:scope.company}** i svog klijenta.
3. Unesite **{rates:field.rate}** i dan od kojeg važi, zatim izaberite **{rates:save}**.

## 5. Knjižite jedan sat

1. Otvorite **{timesheets:title}**. Red je radni paket, kolona je dan.
2. Kliknite na polje današnjeg dana u redu svog projekta i upišite `1`. Čuva se čim napustite polje.
3. Ispod tabele, u polje **{timesheets:note}**, upišite šta ste radili.

## 6. Pošaljite i odobrite

1. Izaberite **{timesheets:submit}**.
2. Niko ne odobrava svoje vrijeme. Zamolite kolegu ili kolegicu s pravom odobravanja da otvori **{timesheets:approvals.title}**, označi unos i izabere **{timesheets:approvals.approve}**.

Samo odobreno vrijeme dolazi na fakturu. Radite sami? Tada sat upišite kao stavku slobodne fakture: **{invoices:new_kind.free}** u sljedećem koraku.

## 7. Napravite fakturu iz vremena

1. Otvorite **{invoices:title}**, izaberite **{invoices:new}** i zatim **{invoices:new_kind.time}**.
2. Izaberite projekat i period, zatim **{invoices:create}**.
3. Nacrt pokazuje sat, cijenu, porez i razlog za porez.

## 8. Provjerite i izdajte

1. Izaberite **{invoices:draft.preview}** i pročitajte fakturu onako kako će je vidjeti klijent.
2. U Bosni i Hercegovini izaberite **{invoices:fiscal}** i unesite broj fiskalnog računa.
3. Izaberite **{invoices:finalize}**. Potvrđujete kodom iz svoje aplikacije. Faktura dobija broj i više se ne mijenja.

## 9. Pošaljite je i evidentirajte uplatu

1. Izaberite **{invoices:send.title}** ili sami predajte PDF.
2. Kada novac stigne, izaberite **{invoices:pay}** i unesite iznos. Faktura je plaćena.
