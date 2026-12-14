# Moduli

## Il registro

[`src/config/modules.php`](../src/config/modules.php) è la **sola fonte di
verità** su quali moduli esistono. L'elenco dipende dal codice effettivamente
installato, non dal database: una tabella di registro potrebbe andare fuori
sincrono con la versione distribuita, un file di configurazione no.

Campi di ogni voce:

| Campo | Significato |
|-------|-------------|
| `nome` | Etichetta mostrata nell'interfaccia |
| `descrizione` | Una riga per la schermata di gestione utenti |
| `icona` | Emoji usata nel menu e nel lanciatore |
| `edition` | `community` (AGPL, sempre disponibile) o `enterprise` (richiede licenza commerciale) |
| `core` | Se `true` il modulo non è disattivabile: è il tronco comune |
| `rotta` | Nome della route Vue a cui punta la voce di menu |

## Abilitazione a tre livelli

Un modulo si usa **solo se tutti e tre i livelli lo consentono**:

| Livello | Dove | Chi decide | Domanda |
|---------|------|-----------|---------|
| Organizzazione | `module_organization` | il piano commerciale | il cliente ha diritto di usarlo? |
| Utente | `module_user` | l'amministratore | questa persona può usarlo? |
| Cantiere | `cantieri.moduli` | il proprietario del cantiere | su questo cantiere lo si usa? |

I primi due sono **concessioni** — dicono chi ha diritto a cosa, hanno una
scadenza, riguardano la vendita. Un downgrade di piano deve chiudere l'accesso a
tutti immediatamente senza ripassare utente per utente; e un cliente che paga
per due moduli deve poter dare a un collaboratore solo uno dei due.

Il terzo è una **scelta d'uso**: non tutti i cantieri si seguono allo stesso
modo, e su una piccola manutenzione può servire la documentazione senza alcun
cronoprogramma. Per questo non ha una tabella pivot ma una colonna JSON:
non c'è niente da datare né da fatturare.

`cantieri.moduli` a `null` vale **«tutti i moduli disponibili»**. È il valore dei
cantieri creati prima che la scelta esistesse e il predefinito dei nuovi: chi non
apre mai quel riquadro non deve trovarsi qualcosa di spento.

Spegnere un modulo su un cantiere lo nasconde **a tutti quelli con cui è
condiviso**, non solo a chi lo spegne — per questo la scelta è riservata al
proprietario (e a chi amministra). I dati restano: riaccendendolo tornano com'erano.

Il controllo lato API non è una barriera di sicurezza — chi ha il modulo vedrebbe
gli stessi dati su un altro cantiere — ma serve a tenere insieme quello che
l'interfaccia mostra e quello che l'API accetta. Per il modulo gantt basta un
punto solo, `Gantt::isVisibleTo()`, che copre diagrammi, lavorazioni, dipendenze
e promemoria.

> **Attenzione all'ordine dei caricamenti.** Una pagina che chiede dati di un
> modulo per-cantiere deve prima sapere quali moduli quel cantiere usa: la
> scheda carica il cantiere e *poi* checklist e verbali, non in parallelo.
> Chiedere in parallelo significa partire alla cieca e prendersi un 403
> legittimo. Le chiamate che dipendono da un modulo assorbono comunque il 403
> come «questa parte non è in uso qui», perché fra un caricamento e un clic la
> scelta può essere cambiata.

I moduli `core` sono impliciti: non compaiono in nessuna delle due tabelle e non
sono mai revocabili.

Il calcolo vive in [`User::moduliAttivi()`](../src/app/Models/User.php):

```
moduli utente = core ∪ (moduli dell'organizzazione ∩ moduli concessi all'utente)
```

Il **superadmin** fa eccezione e ha sempre tutti i moduli del registro:
amministra l'installazione, non un tenant.

## Come si protegge un modulo

### Lato API

Le rotte del modulo stanno in un gruppo con il middleware `module:`:

```php
Route::middleware('module:sicurezza')->group(function () {
    Route::get('cantieri/{cantiere}/checklist', [CantiereController::class, 'checklist']);
    // ...
});
```

Se il modulo non è attivo la richiesta muore con un 403 prima di raggiungere il
controller. Questa è la barriera vera.

**Quando il middleware non basta.** I verbali sono di due specie sulla stessa
tabella e sulle stesse rotte: quelli di sopralluogo appartengono a `sicurezza`,
quelli di cantiere a `verbali`. Quale modulo serva dipende dal `tipo` della
singola riga, che una regola sulle rotte non può guardare, e le rotte stanno
quindi fuori dai gruppi. Il controllo lo fa il controller —
`VerbaleController::assicuraAccesso()` — e fa i tre controlli per intero: il
cantiere si vede, il cantiere usa quel modulo, **e chi sta guardando ce l'ha**.
Quel terzo è quello che di norma farebbe il middleware, e dimenticarlo
lascerebbe leggere i sopralluoghi a chi ha solo i verbali di cantiere.

### Lato frontend

Ogni rotta dichiara il modulo che le serve:

```js
{ path: '/tipi-documento', name: 'tipi-documento', component: DocumentTypes,
  meta: { module: 'sicurezza' } },
```

e la guardia in [`router/index.js`](../src/resources/js/router/index.js) rimanda
al lanciatore dei moduli se manca. È solo comodità: serve a non mostrare pagine
che darebbero errore, non a proteggere i dati.

Nel menu, le voci di un modulo stanno dentro `v-if="auth.hasModule('...')"`.

## Aggiungere un modulo

1. **Dichiaralo** in `config/modules.php` con una chiave stabile. La chiave
   finisce nel database e nelle rotte: non va più cambiata.

2. **Migrazioni** — se il modulo ha entità proprie, dai loro `organization_id`
   e il trait `BelongsToOrganization`. Se si agganciano a un'anagrafica
   condivisa, usa una foreign key verso `cantieri` / `imprese` / `artigiani`
   invece di duplicare l'entità.

3. **Rotte API** — raggruppale sotto `module:<chiave>` in `routes/api.php`.

4. **Rotte Vue** — aggiungi `meta: { module: '<chiave>' }` in
   `resources/js/router/index.js`.

5. **Menu** — aggiungi la sezione in `App.vue` dentro `v-if="auth.hasModule(...)"`.

6. **Concessione** — il modulo diventa assegnabile automaticamente nella
   schermata Utenti; per concederlo a un'organizzazione:
   `php artisan org:moduli <slug> --attiva=<chiave>`.

7. **Esportazione** — se il modulo aggiunge dati o file al cantiere, entrano
   nell'archivio ZIP: [`EsportazioneCantiere`](../src/app/Services/EsportazioneCantiere.php),
   con il proprio `in_array('<chiave>', $moduli, true)` e una sezione nella
   scheda HTML. Un fascicolo a cui manca un pezzo è peggio di nessun fascicolo,
   perché nessuno va a controllare cosa non c'è.

8. **Eliminazione** — se il modulo **salva file sul disco**, aggiungi un metodo
   a [`EliminazioneCantiere`](../src/app/Services/EliminazioneCantiere.php). Le
   righe del database se ne vanno da sole con `cascadeOnDelete`, i file no: un
   `file_path` che sparisce dalla tabella lascia il file dov'è, per sempre.
   Attenzione ai derivati — un DWG o un DXF ne lasciano due, l'originale e il
   DXF normalizzato; una planimetria PDF uno solo.

9. **Documentazione** — aggiorna la tabella dei moduli in
   [architettura.md](architettura.md) e nel [README](../README.md).

> I passi 7 e 8 sono quelli che si dimenticano, perché non servono a far
> funzionare la funzionalità: si scoprono mesi dopo, quando l'export che si
> consegna al committente risulta incompleto o quando il disco si riempie di
> file di cui nessuno sa più niente. Vanno fatti **prima** di dire che il
> modulo è finito.

## Stato dei moduli

| Chiave | Nome | Edition | Stato |
|--------|------|---------|-------|
| `core` | Base | community | ✅ completo |
| `sicurezza` | Sicurezza cantieri | community | ✅ completo |
| `gantt` | Pianificazione e Gantt | community | ✅ utilizzabile; mancano trascinamento e vista calendario — vedi [port-buntgant.md](port-buntgant.md) |
| `disegni` | Disegni | community | ✅ utilizzabile in sola visualizzazione — vedi [disegni.md](disegni.md) |
| `verbali` | Verbali di cantiere | community | ✅ completo — vedi [verbali.md](verbali.md) |
| `aggiornamento` | Aggiornamento CSP/CSE | community | ✅ completo — vedi [aggiornamento.md](aggiornamento.md) |
| `psc` | PSC e fascicolo | community | ✅ utilizzabile — vedi [psc.md](psc.md); fuori per ora il computo della sicurezza e la planimetria di cantiere |
| `segnalazioni` | Segnalazioni | community | ✅ completo — vedi [segnalazioni.md](segnalazioni.md) |
| `fotografie` | Fotografie | community | ✅ completo — vedi [fotografie.md](fotografie.md) |
| `kanban` | Kanban dello studio | community | ✅ completo — le cose da fare in studio di tutti i cantieri in quattro colonne (da fare, in corso, in attesa, fatte); può essere la pagina iniziale, a scelta di ognuno dalle Impostazioni |
| `cose_personali` | Le mie cose da fare | community | ✅ completo — l'elenco personale fuori dai cantieri, con gli elenchi di Nextcloud o di un altro server CalDAV letti e spuntati sul server. Vedi [cose-personali.md](cose-personali.md) |
| `giornata` | La mia giornata | community | ✅ completo — l'agenda di un giorno ora per ora, con le ore scelte nelle Impostazioni; impegni dalle cose da fare, dalle scadenze, dagli eventi o a mano; telefonate in un riquadro a parte, con ora facoltativa; sotto, in trasparenza, le lavorazioni del giorno e i calendari personali iCal. Vedi [giornata.md](giornata.md) |
