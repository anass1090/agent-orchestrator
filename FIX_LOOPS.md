# Loops en fix-loops in de pipeline

Hoe de pipeline omgaat met fouten van de agent, waar loops kunnen ontstaan, wat ze begrenst en welke verbeteringen besproken zijn.

## Het verloop van een run

```
setup → plan → build → checks → (fix → checks)* → commit → push → merge → cleanup
```

De checks draaien in vaste volgorde en stoppen bij de eerste die faalt:

1. `./vendor/bin/pint --test`
2. `./vendor/bin/phpstan analyse`
3. `php artisan test`

## Twee soorten zelfcorrectie

### 1. Extern: de fix-loop van de pipeline

Deze loop zit in `Pipeline::fixLoop()` (`app/Pipeline/Pipeline.php`). De **pipeline** beslist dat er gerepareerd moet worden, niet de agent.

```
build klaar
   ▼
checks: pint → phpstan → tests
   │
   ├─ alles groen ───────────────► geslaagd (checks_passed)
   │
   └─ check faalt
        ▼
     al max. aantal fixes gedaan? ──ja──► mislukt (max_fix_attempts)
        │ nee
        ▼
     fix_attempts + 1
     fix-agent start in dezelfde sessie als build (--resume)
     en krijgt de foutoutput van de check mee
        ▼
     checks opnieuw
        │
        ├─ groen ───────────────► geslaagd
        ├─ exact dezelfde fout ─► mislukt (repeated_failure)
        └─ andere fout ─────────► nog een fix-ronde
```

- **Wanneer zitten we in de fix-loop?** Zodra een check met een exit code ≠ 0 eindigt.
- **Hoe zie je het?** In de fasestrook verschijnen `fix 1`, `pint 1`, `tests 1`, enz. (het getal is de poging). Het veld `fix_attempts` van de run telt op.
- **Maximum:** `PIPELINE_MAX_FIX_ATTEMPTS`, standaard 3.
- **"Exact dezelfde fout":** `FailureFingerprint` haalt tijden, geheugengebruik, paden en kleurcodes uit de check-output en maakt er een hash van. Is die hash na een fix gelijk aan die ervoor, dan heeft de fix niets opgelost en stopt de pipeline meteen, in plaats van tokens te blijven verbruiken.

### 2. Intern: de agent test zichzelf tijdens de build

De build-prompt (`resources/prompts/build.system.md`) zegt:

> Zorg dat alle drie slagen. Je mag ze zelf draaien om je werk te controleren.

Tijdens de build gebeurt daardoor vaak:

```
build (één Claude-sessie)
  ✎ schrijft code
  $ php artisan test        ← agent draait zelf de tests (Bash)
  ✗ 2 tests falen
  ✎ past code aan
  $ php artisan test
  ✓ groen
   ▼
pipeline-checks: alles groen → telt als "in één keer goed"
```

Deze loop is **onzichtbaar** voor de pipeline: hij gebeurt binnen de build-sessie, via Bash-commando's die op de run-pagina verborgen zijn, en `fix_attempts` blijft 0.

**Gevolg voor de metrics:** "in één keer goed" betekent *"de agent leverde werkende code op voordat de pipeline controleerde"*, niet *"de agent maakte geen fouten"*. Een deel van de correcties die je aan de fix-loop zou toeschrijven, doet de agent al zelf.

## Kan de agent eindeloos in een loop blijven?

Nee, niet eindeloos. Elke agent-fase heeft een timeout (`config/pipeline.php`, `timeouts`). Daarna wordt het proces gestopt en mislukt de run met `agent_timeout`.

| Fase | Timeout | Env-variabele |
|---|---|---|
| plan | 15 min | `PIPELINE_TIMEOUT_PLAN` |
| build | 30 min | `PIPELINE_TIMEOUT_BUILD` |
| fix | 15 min per poging | `PIPELINE_TIMEOUT_FIX` |
| check | 10 min | `PIPELINE_TIMEOUT_CHECK` |

Het slechtste geval per run is ongeveer 15 + 30 + 3 × 15 = **90 minuten** agent-tijd.

Runs die stoppen omdat de 5-uurslimiet van het Claude-abonnement bereikt is, tellen op de metrics-pagina niet mee: ze zeggen niets over de agent.

## Besproken verbeteringen (nog niet doorgevoerd)

1. **Vast model instellen.** `PIPELINE_MODEL` is leeg, dus Claude Code kiest het standaardmodel van het abonnement (mogelijk Opus). Met bijvoorbeeld `PIPELINE_MODEL=sonnet` gaan er meer runs in dezelfde limiet, en is in het onderzoek duidelijk welk model gemeten is.
2. **Kostenplafond per sessie.** Met `PIPELINE_MAX_BUDGET_USD` (bijv. `2`) stopt Claude Code zelf als de geschatte kosten van een sessie dat bedrag bereiken. Een losgeslagen loop wordt dan eerder gestopt dan door de timeout. De run eindigt als mislukt met `error_max_budget_usd`. Nog niet getest of dit ook werkt met een abonnement.
3. **Kortere build-timeout voor testruns,** bijvoorbeeld `PIPELINE_TIMEOUT_BUILD=1200` (20 min).
4. **De interne loop meten.** Elk Bash-commando van de agent en het resultaat (ok/error) staat al als event in de database. Een extra metric "zelfcontrole tijdens build" kan tellen hoe vaak de agent zelf tests/pint/phpstan draaide en hoe vaak die faalden, zodat interne en externe zelfcorrectie naast elkaar zichtbaar worden.
5. **Frontend controleren.** De checks controleren alleen PHP. Een vierde check `npm run build` laat de pipeline in ieder geval zien of de frontend nog compileert. Tot die tijd moet de frontend-wijziging met de hand in `final.diff` worden nagekeken.
