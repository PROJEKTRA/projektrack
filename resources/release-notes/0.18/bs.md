# Napomene uz izdanje 0.18.0 „Runolist“

Stanje: završeno 24.12.2026, objavljeno u izdanju 0.29.0 od 28.12.2026.

0.18 uvodi račune vaših dobavljača u evidenciju i skraćuje početak rada s mnogo klijenata. Ime nosi po runolistu, malom cvijetu visokih planina Bosne i Hercegovine.

## Šta je novo u 0.18

| Oblast             | Sadržaj                                                                                     |
| ------------------ | ------------------------------------------------------------------------------------------- |
| Fakture dobavljača | Ručni unos papirne ili obične PDF fakture, zajedno s datotekom (Business)                   |
| Fakture dobavljača | Uplata iz banke koja navede broj i cijeli iznos se predlaže, a vi je potvrđujete (Business) |
| Fakture dobavljača | Jednu ili više faktura označite kao plaćene ručno, za gotovinu ili drugi račun (Business)   |
| Klijenti           | Uvoz klijenata iz CSV datoteke, s provjerom prije snimanja                                  |
| Vrijeme            | Radnu ulogu birate i na zadatku, bez interneta i kod ponavljajućih knjiženja                |
| Ponude             | Uloga dolazi s cijenom dogovorenom s klijentom                                              |
| Radni izvještaji   | Puni naziv vaše firme, kao na fakturi                                                       |

- Vrijeme uneseno bez interneta ostaje u ulozi koju ste imali tog dana, i kad je uloga u međuvremenu uklonjena.
- Pretraga ili prijedlog koji stigne kasno više vas ne odjavljuje i ne sakriva obavijest.
- Iznosi na ekranu pišu se na bosanskom kao na dokumentima: 1.117,50 BAM.
- Na vodoravnom tabletu forma za knjiženje vremena na zadatku ostaje u svojoj kartici.
- I kad je neki modul isključen, možete dodijeliti ulogu administratora ili kontrolora i mijenjati voditelje projekata.

## Prije ažuriranja

- Prvo napravite sigurnosnu kopiju. Izdati dokumenti ostaju kakvi jesu.
- Ako prelazite sa 0.16, pročitajte i napomene za 0.17 ispod: ovo ažuriranje sadrži oboje.
- Fakture dobavljača od prije ažuriranja prikazuju se kao otvorene dok ih ne označite kao plaćene. Odaberite ih sve na listi i označite u jednom koraku.
- Radni izvještaj napravljen prije ažuriranja, a još neodobren, može imati dva naziva vaše firme. Napravite ga ponovo prije odobravanja.
- Klijentu čiji je PDV broj samo tekst, na primjer „nema“, broj treba ispraviti pri sljedećem uređivanju.
