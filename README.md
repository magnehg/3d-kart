# 3d-kart: automatisk oppdatering av kart.magnehg.no

Dette repoet har **oppdatereren** for kartene på https://kart.magnehg.no (Stokkøya i 3D og Halten og Froan i 3D).
Kartene selv ligger i et eget, privat repo (`magnehg/stokkoykartet`). Når en ny versjon av kartene gis ut der, sender
GitHub en webhook til oppdatereren, som henter utgivelsen og legger den ut på webhotellet. Vanlige pusher til `main`
legges ikke ut; bare utgivelser.

## Hvordan det henger sammen

1. I `magnehg/stokkoykartet` pushes en tagg `vX.Y` (f.eks. `v0.23`), eller actionen *Utgivelse* kjøres for hånd med versjonen.
   Actionen (`.github/workflows/utgivelse.yml`) sjekker at versjonen er den samme som i koden, lager
   `stoksund-X.Y.zip`, `halten-X.Y.zip`, `forside-X.Y.html` og `sjekksummer-X.Y.txt` og gir ut utgivelsen `vX.Y`
   med filene som vedlegg.
2. GitHub sender hendelsen *release published* til `https://kart.magnehg.no/oppdatering/`.
3. Oppdatereren (mappen `oppdatering/` her) sjekker signaturen, svarer 202 med en gang og gjør jobben etterpå:
   - henter utgivelsen og vedleggene med GitHub-API-et (med et token, siden repoet er privat),
   - sjekker sha256 for hver fil mot `sjekksummer-X.Y.txt` og mot sjekksummen GitHub selv oppgir for vedlegget
     (feltet `digest`), og sjekker zipfilene (ingen absolutte stier, ingen `..`,
     ingen symlenker, alt under mappen for området, rimelig størrelse),
   - tar sikkerhetskopi av hvert område i `oppdatering/sikkerhetskopier/` (de 3 siste beholdes),
   - skriver bare filene som er endret (via en midlertidig fil og rename), sletter filer den selv la ut i forrige
     utgivelse og som ikke er med lenger, og skriver forsiden til `kart.magnehg.no/index.html`,
   - ruller alt tilbake fra sikkerhetskopiene hvis noe feiler underveis, og fører en journal (`tilstand/journal.json`)
     mens filene skrives, så en jobb som PHP stopper midt i, rulles tilbake av neste jobb.

Hendelser som ikke er *release published*, et annet repo, utkast, forhåndsutgivelser (*pre-release*) og tagger som ikke
er `vX.Y`, svarer 200 og ignoreres. En forhåndsutgivelse kan derfor brukes til å prøve utgivelsen uten at den legges ut.

Oppdatereren rører aldri `kart-nokler.php`, `konfig.php` eller bufrene i `data/` (navn med `-cache`, `.lock`, `.del`,
`.ny-`, `.tmp` og mappen `data/historisk-cache/`). Filer som er lagt på webhotellet for hånd, blir liggende; bare filer
som oppdatereren selv la ut i forrige utgivelse, kan slettes. Første gang slettes ingenting. Samme versjon to ganger
gjør ingenting, og en eldre versjon enn den som er installert, legges ikke inn.

Områdene i konfigurasjonen kan ikke hete `oppdatering`, `forside`, `status`, `siste`, `journal`, `las`, `logg`,
`nedlasting`, `tilstand` eller `sikkerhetskopier` (de brukes av oppdatereren selv). Alle områdene i konfigurasjonen må
være med i utgivelsen: mangler ett vedlegg, legges ingenting ut (heller ikke de andre områdene).

Webhotellet ser slik ut:

```
kart.magnehg.no/
  index.html          forsiden (skrives av oppdatereren når "forside" er på)
  kart-nokler.php     nøklene, også konfigurasjonen til oppdatereren
  stoksund/           Stokkøya i 3D
  halten/             Halten og Froan i 3D
  oppdatering/        oppdatereren fra dette repoet
    index.php         webhooken (POST) og statussiden (GET)
    lib/              logikken
    tilstand/         logg, status og fillistene per område (lages av seg selv, sperret)
    sikkerhetskopier/ sikkerhetskopiene (lages av seg selv, sperret)
```

## Engangsoppsett

1. **Last opp `oppdatering/`** fra dette repoet til `kart.magnehg.no/oppdatering/` (med `.htaccess` og `lib/`).
   Webhotellet trenger PHP 8 med curl og ZipArchive. Mappene `tilstand/` og `sikkerhetskopier/` lages av seg selv.
2. **Lag en hemmelighet** til webhooken, f.eks. med `php -r 'echo bin2hex(random_bytes(32)), "\n";'`. Den må ha minst
   32 tegn; er den kortere, svarer oppdatereren 503 («ikke satt opp») på alle webhooker.
3. **Lag et token** på GitHub: Settings → Developer settings → Personal access tokens → *Fine-grained tokens* →
   *Generate new token*. Velg bare repoet `magnehg/stokkoykartet` og bare tillatelsen *Contents: Read-only*
   (Metadata: Read-only kommer med av seg selv). Sett en utløpsdato du husker å fornye.
4. **Legg inn konfigurasjonen** i `kart.magnehg.no/kart-nokler.php` under nøkkelen `kart_oppdatering`. Filen har en
   PHP-sperre på første linje og JSON under. La første linje stå som den er, og legg nøkkelen ved siden av de andre
   (eksempelet viser formatet):

   ```
   <?php http_response_code(404); exit; ?>
   {
     "...": "nøklene som står der fra før",
     "kart_oppdatering": {
       "hemmelighet": "<hemmeligheten fra punkt 2>",
       "github_token": "<tokenet fra punkt 3>",
       "repo": "magnehg/stokkoykartet",
       "omrader": ["stoksund", "halten", "trondheim", "trondelag", "norge"],
       "forside": true
     }
   }
   ```

   `repo`, `omrader` og `forside` kan utelates (verdiene over er standard). Med `"forside": false` skrives ikke forsiden.
   Hemmeligheten og tokenet skal bare stå her, aldri i koden, git eller e-post.

   **Sjekk at JSON-en er gyldig før du lagrer** (f.eks. at det er komma mellom nøklene og ingen komma etter den siste).
   Er den ugyldig, slutter både oppdatereren (503) og AIS i kartene å virke, fordi begge leser den samme filen.
5. **Legg inn webhooken** i `magnehg/stokkoykartet` → Settings → Webhooks → *Add webhook*:
   - Payload URL: `https://kart.magnehg.no/oppdatering/` (**med** skråstrek på slutten, eller
     `https://kart.magnehg.no/oppdatering/index.php`; uten skråstrek svarer webhotellet 403, og GitHub følger ikke
     omdirigeringer)
   - Content type: `application/json`
   - Secret: hemmeligheten fra punkt 2
   - *Let me select individual events* → kryss bare av for **Releases** (ta bort *Pushes*)
   - Active: på

   GitHub sender en *ping* med en gang; under *Recent Deliveries* skal den ha svaret 200 og `OK`.
6. Åpne `https://kart.magnehg.no/oppdatering/` i nettleseren: «Oppsett» skal være «I orden» (ellers står det hva som mangler eller er galt i `kart-nokler.php`, uten verdiene), og resultatet «Ingen oppdatering ennå».
7. **Slå på *Immutable releases*** i `magnehg/stokkoykartet` → Settings → General → Releases. Da kan vedleggene ikke
   byttes ut etter at utgivelsen er publisert. `sjekksummer-X.Y.txt` ligger i den samme utgivelsen som zipene og verner
   bare mot feil under overføringen; sjekksummen GitHub oppgir per vedlegg (`digest`), er det oppdatereren også sjekker,
   og den kan ikke endres i en uforanderlig utgivelse. Uten dette kan den som har skrivetilgang til repoet (eller et
   misbrukt token med *contents: write*), bytte ut et vedlegg og sjekksumfilen sammen.
8. **Filer fra tidligere opplastinger for hånd** blir aldri slettet automatisk (oppdatereren sletter bare filer den selv
   har lagt ut). Filer som ikke er med i den første utgivelsen som legges ut (f.eks. `js/terreng-fliser.js` fra 0.22,
   som ikke er med i 0.23), må slettes for hånd én gang.

## Gi ut en ny versjon

I `magnehg/stokkoykartet`: sett en ny versjon i `api.php` (`KART4_VERSJON`) og `index.html` (`#opphav`), skriv avsnittet
`## X.Y` i `ENDRINGER.md` og push til `main`. Actionen *Utgivelse* ser at versjonen ikke har en tagg, lager taggen `vX.Y`
og utgivelsen. Pusher uten ny versjon gir ingen utgivelse. Taggen kan også pushes for hånd:

```
git tag v0.23
git push origin v0.23
```

eller kjør actionen *Utgivelse* under Actions med versjonen og «Lag taggen». Når actionen er ferdig og utgivelsen er publisert, legges
den ut i løpet av noen sekunder. Resultatet står på `https://kart.magnehg.no/oppdatering/` (siste versjon, tidspunkt og
resultat) og i `oppdatering/tilstand/logg.txt` på webhotellet. Under *Recent Deliveries* for webhooken skal svaret være
202 (`Mottatt.`); selve jobben kjøres etter svaret, så feil i den står bare i loggen og på statussiden. Viser
*Recent Deliveries* *timed out* i stedet for 202, er det fordi webhotellet ikke lukket svaret tidlig (f.eks. uten
`fastcgi_finish_request` eller med komprimering av svaret); jobben går likevel, og statussiden avgjør om den lyktes.
Tidspunktene i loggen og på statussiden er norsk tid.

En utgivelse som allerede er lagt ut, kan sendes på nytt fra *Recent Deliveries* (*Redeliver*); den gjør da ingenting.

## Tilbakerulling

- **Automatisk:** feiler noe mens filene skrives, rulles alle områdene og forsiden tilbake, og statussiden viser
  «Feil under utleggingen (rullet tilbake)».
- **Hvis jobben ble avbrutt** (PHP ble stoppet av tidsgrensen, minnet eller en omstart hos webhotellet): da kan ikke
  oppdatereren rulle tilbake med en gang. Statussiden står da på «Pågår …», og loggen slutter etter «Vedleggene er
  lastet ned …». Et område kan ha en blanding av gamle og nye filer. Send leveringen på nytt med *Redeliver* under
  *Recent Deliveries*: neste jobb finner journalen, ruller tilbake til sikkerhetskopien («Forrige jobb … ble avbrutt»
  i loggen), rydder bort midlertidige filer og legger så ut utgivelsen på nytt.
- **Til en tidligere versjon:** oppdatereren legger ikke inn eldre versjoner. Gi i stedet ut en ny versjon med den
  gamle koden (f.eks. en `v0.24` som er lik `v0.22`), eller pakk ut en sikkerhetskopi for hånd.
- **For hånd fra sikkerhetskopien:** `oppdatering/sikkerhetskopier/<omrade>-<tid>.zip` har områdets filer (uten
  nøkler og bufre) slik de var før hver oppdatering, og `forside-<tid>.html` den forrige forsiden.
  1. Pakk ut zipen i mappen for området (f.eks. `stoksund/`) med filbehandleren på webhotellet. Pakker ikke
     filbehandleren ut zip, last den ned, pakk den ut på PC-en og last opp filene med FTP.
  2. Filer som den nyere versjonen la til, blir liggende (å pakke ut fjerner ingenting); slett dem for hånd om de
     er i veien.
  3. Forsiden: kopier `forside-<tid>.html` til `kart.magnehg.no/index.html`.
  4. Slett `oppdatering/tilstand/<omrade>.json` for hvert område du har rullet tilbake, og `oppdatering/tilstand/forside.json`
     hvis du har rullet tilbake forsiden. Da leses versjonen fra `KART4_VERSJON` i områdets `api.php`, ingenting slettes
     ved neste utgivelse, og forsiden skrives ikke over med en eldre versjon enn områdene. Statussiden viser den
     installerte versjonen per område og for forsiden.

## Testing

```
php verktoy/test.php
```

Testen trenger PHP 8 (CLI med curl og zip), Python 3 og repoet `magnehg/stokkoykartet` ved siden av dette
(`../stokkoykartet`, eller `--stokkoykartet <sti>`). Den lager ekte zipfiler med `verktoy/lag-zip.py` i kartrepoet
(og flytter dem straks ut), eller bruker ferdige zipfiler med `--zipper <mappe>`. Så starter den tre lokale tjenere
(`php -S` på portene 9150–9153, endres med `--port`): en falsk webrot med oppdatereren, et etterlignet GitHub-API
(`verktoy/test-github.php`), en etterlignet lagring som API-et sender videre til, og en webrot til der
`set_time_limit` og `ignore_user_abort` er slått av. Testen sender signerte webhooker og
sjekker blant annet:

- feil eller manglende signatur (401, ingenting endres), for kort hemmelighet (503), ping, annet repo,
  forhåndsutgivelser, tagger som ikke er `vX.Y`,
- en riktig utgivelse (filene på plass, `kart-nokler.php`, `konfig.php` og bufrene urørt, sikkerhetskopi, forsiden),
- samme versjon igjen (ingenting skjer) og en eldre versjon (avvist),
- feil sjekksum, et vedlegg som ikke stemmer med sjekksummen GitHub oppgir, zip med `..`, absolutt sti eller symlenke
  (avvist, ingenting endres), og en fil som oppgir feil størrelse i zipen (stoppet og rullet tilbake),
- filer fjernet i en ny utgivelse (slettes bare når oppdatereren la dem ut selv),
- feil midt i (alt rulles tilbake), en jobb som drepes med `kill -9` mens filene skrives (neste jobb ruller tilbake),
  et webhotell som har slått av `set_time_limit`, låsen og to samtidige webhooker,
- at forsiden ikke skrives over med en eldre utgivelse når `forside.json` mangler,
- at tokenet aldri sendes til lagringen, og at hemmeligheten og tokenet aldri står i loggen, tilstanden eller svarene.

Alt ligger i en midlertidig mappe som slettes etterpå (`--behold` lar den ligge). Testen kontakter ikke GitHub eller
kart.magnehg.no.

## Lisens

Apache 2.0, se `LICENSE`.
