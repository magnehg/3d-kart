# 3d-kart

Oppdatereren for kart.magnehg.no (mappen `oppdatering/`, PHP 8 uten rammeverk). Den tar imot webhooken fra GitHub når en
utgivelse `vX.Y` publiseres i det private repoet `magnehg/stokkoykartet`, og legger ut kartene og forsiden. Se `README.md`.
Repoet er offentlig.

## Regler
- Skriv alt på norsk bokmål, både koden, kommentarene, dokumentasjonen og samtalen.
- Ingen hemmeligheter i kode, git, logger, svar eller minne. Hemmeligheten til webhooken og GitHub-tokenet står bare i
  `kart.magnehg.no/kart-nokler.php` under `kart_oppdatering`, og den fyller brukeren ut selv. Spør ikke etter dem.
- Ikke kontakt kart.magnehg.no eller andre produksjonssystemer, med ett unntak (brukeren 12.12.2026): etter en utgivelse
  kan statussiden https://kart.magnehg.no/oppdatering/ leses med én GET for å se at den er lagt ut. Aldri POST til
  webhooken, og ikke prøv å omgå One.com sin beskyttelse.
- Kontrakten med utgivelsen i stokkoykartet (`.github/workflows/utgivelse.yml`): taggen `vX.Y`, vedleggene
  `stoksund-X.Y.zip`, `halten-X.Y.zip` (mappen for området øverst), `forside-X.Y.html` og `sjekksummer-X.Y.txt`
  (sha256sum-format). Endres den, må begge repoene endres sammen.
- Signaturen (`X-Hub-Signature-256`) sjekkes før alt annet. Webhooken svarer 202 straks og gjør jobben etterpå
  (GitHub venter høyst 10 s).
- Oppdatereren rører aldri `konfig.php`, `kart-nokler.php` og bufrene i `data/` (`opp_urort()` i `oppdatering/lib/pakke.php`),
  og sletter bare filer den selv la ut i forrige utgivelse.
- `github_url` og `las_vent` i konfigurasjonen er bare for testing.
- Funksjoner som webhotell kan slå av (`set_time_limit`, `ignore_user_abort`), kalles bare etter `function_exists()`.
- Test med `php verktoy/test.php` (lokale tjenere på portene 9150–9153, et etterlignet GitHub-API og ekte zipfiler fra
  `../stokkoykartet/verktoy/lag-zip.py`). Den skal bestå før endringer sjekkes inn.
