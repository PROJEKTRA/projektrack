# Isporuka izdanja preko GitHub Actions

Za administratore koji vlastiti Projektrack server ažuriraju s GitHuba. Samo ažuriranje radi `deploy/docker/projektrack update` ([Ažuriranja](docker.md#ažuriranja)); workflow `.github/workflows/deploy.yml` samo donosi potpisano izdanje na server i tamo ga pokreće. Radi s bilo kojeg računara s `gh` ili iz kartice Actions u pregledniku; na računaru ne treba ništa tajno.

## Ukratko

| Šta | Kako |
|---|---|
| Staging | Automatski: objava izdanja (`deploy/release/approve.sh`) ažurira staging. Pre-release izdanja ne, ni tagovi stariji od workflowa (do v0.14.0): njih pokrenite ručno s `target=staging`. |
| Produkcija | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=production`, zatim odobrite pokretanje. |
| Samo provjera | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=check` |
| Praćenje | `gh run watch -R PROJEKTRA/projektrack` |

Server odbija produkciju dok staging ne radi isto izdanje. Izdanje koje već radi ništa ne mijenja.

## Šta pokretanje radi

1. Preuzima `SHA256SUMS`, `SHA256SUMS.sig` i `projektrack-X.Y.Z.image.txt` objavljenog izdanja.
2. Kopira ih preko SSH-a u `/srv/deploy/projektra/projektrack/X.Y.Z/` na serveru, kao deploy korisnik koji smije pokrenuti samo `sudo deploy`.
3. Pokreće `sudo deploy projektrack X.Y.Z provjera|staging|produkcija`. Server provjerava potpis verzijom koja radi i pokreće `./projektrack update` u staging ili produkcijskoj instanci: backup, snimak, režim održavanja, migracija, provjera stanja, povratak pri grešci. Odvojeno od SSH veze: prekid veze ne zaustavlja i ne vraća ažuriranje.
4. Token pokretanja (`packages: read`) predaje preko stdin, samo za preuzimanje imagea ovog izdanja. Na serveru se ne čuva.

Izdanje u kojem su se promijenili `compose.yaml` ili druge datoteke hosta nije pokriveno: te datoteke prvo ručno kopirajte iz ZIP-a izdanja, kao u [Priprema servera](server.md).

## Jednokratna postavka

Server (kao administrator): deploy korisnik s vlastitim SSH ključem, dozvoljen u `AllowUsers`, kojem sudo dozvoljava samo `/usr/local/sbin/deploy`; handler `/usr/local/lib/deploy/projektra/projektrack/deploy` radi kao vlasnik instance. Privatni ključ čuvajte u menadžeru lozinki.

GitHub, okruženja `staging` i `production` (zamijenite zamjenske vrijednosti):

```
gh api -X PUT repos/PROJEKTRA/projektrack/environments/staging
gh api -X PUT repos/PROJEKTRA/projektrack/environments/production
foreach ($e in 'staging','production') {
  cmd /c "gh secret set DEPLOY_SSH_KEY -R PROJEKTRA/projektrack -e $e < %USERPROFILE%\.ssh\<deploy ključ>"
  gh variable set DEPLOY_HOST -R PROJEKTRA/projektrack -e $e -b '203.0.113.10'
  gh variable set DEPLOY_USER -R PROJEKTRA/projektrack -e $e -b '<deploy korisnik>'
  gh variable set DEPLOY_KNOWN_HOSTS -R PROJEKTRA/projektrack -e $e -b '203.0.113.10 ssh-ed25519 AAAA...'
}
```

Red za `known_hosts` uzmite iz veze koju ste provjerili, ne iz neprovjerenog `ssh-keyscan`. Zatim u Settings, Environments, `production` dodajte sebe pod Required reviewers, da svako pokretanje za produkciju čeka odobrenje.

## Kada nešto ne uspije

- Log pokretanja pokazuje izlaz `./projektrack update` i stanje obje instance.
- Na serveru: `sudo deploy projektrack status` kao deploy korisnik, ili `sudo journalctl -t deploy` kao administrator.
- Prekinuto ažuriranje ostavlja `.update-state`; vidi [Ažuriranja](docker.md#ažuriranja).
