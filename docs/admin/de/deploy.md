# Ein Release mit GitHub Actions ausliefern

Für Betreiber, die ihren eigenen Projektrack-Server von GitHub aus aktualisieren. Die Aktualisierung selbst macht `deploy/docker/projektrack update` ([Aktualisierungen](docker.md#aktualisierungen)); der Workflow `.github/workflows/deploy.yml` bringt nur ein signiertes Release auf den Server und startet es dort. Funktioniert von jedem Rechner mit `gh` oder im Browser über den Reiter Actions; auf dem Rechner ist nichts Geheimes nötig.

## Kurz

| Was | Wie |
|---|---|
| Staging | Automatisch: Das Veröffentlichen eines Releases (`deploy/release/approve.sh`) aktualisiert Staging. Pre-Releases nicht, ebenso Tags, die älter als der Workflow sind (bis v0.14.0): diese von Hand mit `target=staging` starten. |
| Live | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=production`, dann den Lauf freigeben. |
| Nur prüfen | `gh workflow run deploy -R PROJEKTRA/projektrack -f version=vX.Y.Z -f target=check` |
| Lauf verfolgen | `gh run watch -R PROJEKTRA/projektrack` |

Der Server lehnt Live ab, solange Staging nicht dasselbe Release fährt. Ein Release, das schon läuft, ändert nichts.

## Was ein Lauf macht

1. Lädt `SHA256SUMS`, `SHA256SUMS.sig` und `projektrack-X.Y.Z.image.txt` des veröffentlichten Releases.
2. Kopiert sie per SSH nach `/srv/deploy/projektra/projektrack/X.Y.Z/` auf dem Server, als Deploy-Benutzer, der nur `sudo deploy` ausführen darf.
3. Führt `sudo deploy projektrack X.Y.Z provjera|staging|produkcija` aus (prüfen, Staging, Live). Der Server prüft die Signatur mit der laufenden Version und führt `./projektrack update` in der Staging- oder Live-Instanz aus: Sicherung, Snapshot, Wartungsmodus, Migration, Gesundheitsprüfung, Rücksprung bei Fehler. Von der SSH-Sitzung gelöst: Ein Verbindungsabbruch stoppt die Aktualisierung nicht und setzt sie nicht zurück.
4. Übergibt das Token des Laufs (`packages: read`) über stdin, nur zum Laden des Images dieses Releases. Es wird auf dem Server nicht gespeichert.

Ein Release, in dem sich `compose.yaml` oder andere Host-Dateien geändert haben, ist nicht abgedeckt: Diese Dateien zuerst von Hand aus dem Release-ZIP kopieren, wie in [Server vorbereiten](server.md).

## Einmalige Einrichtung

Server (als Administrator): ein Deploy-Benutzer mit eigenem SSH-Schlüssel, in `AllowUsers` erlaubt, dem sudo nur `/usr/local/sbin/deploy` erlaubt; der Handler `/usr/local/lib/deploy/projektra/projektrack/deploy` läuft als Eigentümer der Instanz. Den privaten Schlüssel im Passwortmanager aufbewahren.

GitHub, Umgebungen `staging` und `production` (Platzhalter ersetzen):

```
gh api -X PUT repos/PROJEKTRA/projektrack/environments/staging
gh api -X PUT repos/PROJEKTRA/projektrack/environments/production
foreach ($e in 'staging','production') {
  cmd /c "gh secret set DEPLOY_SSH_KEY -R PROJEKTRA/projektrack -e $e < %USERPROFILE%\.ssh\<Deploy-Schlüssel>"
  gh variable set DEPLOY_HOST -R PROJEKTRA/projektrack -e $e -b '203.0.113.10'
  gh variable set DEPLOY_USER -R PROJEKTRA/projektrack -e $e -b '<Deploy-Benutzer>'
  gh variable set DEPLOY_KNOWN_HOSTS -R PROJEKTRA/projektrack -e $e -b '203.0.113.10 ssh-ed25519 AAAA...'
}
```

Die `known_hosts`-Zeile aus einer geprüften Verbindung nehmen, nicht aus einem ungeprüften `ssh-keyscan`. Danach unter Settings, Environments, `production` sich selbst als Required reviewer eintragen, damit jeder Live-Lauf auf Freigabe wartet.

## Wenn etwas scheitert

- Das Log des Laufs zeigt die Ausgabe von `./projektrack update` und den Zustand beider Instanzen.
- Auf dem Server: `sudo deploy projektrack status` als Deploy-Benutzer oder `sudo journalctl -t deploy` als Administrator.
- Eine unterbrochene Aktualisierung hinterlässt `.update-state`; siehe [Aktualisierungen](docker.md#aktualisierungen).
