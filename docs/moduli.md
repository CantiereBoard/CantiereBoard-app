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

## Abilitazione a due livelli

Un modulo è utilizzabile **solo se entrambi i livelli lo consentono**:

| Livello | Tabella | Chi decide | Significato |
|---------|---------|-----------|-------------|
| Organizzazione | `module_organization` | il piano commerciale | cosa il cliente ha diritto di usare |
| Utente | `module_user` | l'amministratore | cosa la singola persona può usare, entro quel limite |

Il motivo dei due livelli: un downgrade di piano deve chiudere l'accesso a
tutti immediatamente, senza dover ripassare utente per utente. E, all'inverso,
un cliente che paga per due moduli deve poter dare a un collaboratore solo uno
dei due.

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

7. **Documentazione** — aggiorna la tabella dei moduli in
   [architettura.md](architettura.md) e nel [README](../README.md).

## Stato dei moduli

| Chiave | Nome | Edition | Stato |
|--------|------|---------|-------|
| `core` | Base | community | ✅ completo |
| `sicurezza` | Sicurezza cantieri | community | ✅ completo |
| `gantt` | Pianificazione e Gantt | community | ✅ utilizzabile; mancano trascinamento e vista calendario — vedi [port-buntgant.md](port-buntgant.md) |
