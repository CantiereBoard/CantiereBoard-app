# Architettura

## Stack

| Livello | Tecnologia |
|---------|-----------|
| API | Laravel 12, PHP 8.2, autenticazione a token Sanctum |
| Frontend | Vue 3 (`<script setup>`), vue-router, Pinia, nessuna libreria di componenti |
| Database | MariaDB 10.11 |
| Infrastruttura | Docker Compose: `web` (nginx), `app` (PHP-FPM), `db`, `node` (Vite, solo in sviluppo) |

Il frontend è una SPA servita da un unico template Blade
([`resources/views/app.blade.php`](../src/resources/views/app.blade.php)); tutto
il resto passa da `/api`.

## I tre livelli di autorizzazione

Ogni richiesta autenticata attraversa tre filtri indipendenti. Sono cumulativi:
passare uno non esime dagli altri.

```
richiesta
   │
   ├─▶ 1. TENANT      OrganizationScope     "questo dato è della tua organizzazione?"
   │
   ├─▶ 2. MODULO      middleware module:    "hai il modulo che possiede questa rotta?"
   │
   └─▶ 3. RUOLO       middleware scrittura  "il tuo ruolo ti permette di scrivere?"
       + PERMESSI     BelongsToUsers        "sei proprietario o ti è stato condiviso?"
```

1. **Tenant** — [`OrganizationScope`](../src/app/Models/Scopes/OrganizationScope.php)
   è uno scope globale Eloquent: filtra ogni query sull'organizzazione
   dell'utente prima ancora che il controller giri. Vedi
   [multi-tenancy.md](multi-tenancy.md).
2. **Modulo** — [`EnsureModuleIsEnabled`](../src/app/Http/Middleware/EnsureModuleIsEnabled.php)
   protegge interi gruppi di rotte. Vedi [moduli.md](moduli.md).
3. **Ruolo e permessi** — il ruolo globale dice *che genere di cose* puoi fare,
   la condivisione per entità dice *su quali oggetti*. Vedi
   [ruoli-e-permessi.md](ruoli-e-permessi.md).

Il principio dietro a tutti e tre è lo stesso: **il controllo sta a monte del
controller**. Un permesso dimenticato in un metodo non deve poter diventare una
falla, quindi la barriera è nel middleware o nello scope, non in un `if`.

## Base e moduli

### Cosa sta nella base

- Autenticazione, profilo, gestione utenti, organizzazioni.
- **Anagrafiche condivise**: `cantieri`, `imprese`, `artigiani` e le loro
  associazioni (`cantiere_impresa`, `cantiere_artigiano`) e condivisioni
  (`cantiere_user`, `impresa_user`, `artigiano_user`).

### Cosa sta in un modulo

Tutto ciò che è specifico di un modo di lavorare:

| Modulo | Entità proprie |
|--------|----------------|
| `sicurezza` | `document_types`, `documents`, `verbali`, checklist, dashboard scadenze |
| `gantt` | `gantt`, `lavorazioni`, `lavorazione_dipendenze`, feed `.ics` |

Un modulo si aggancia alle anagrafiche con una foreign key: `gantt.cantiere_id`
punta al cantiere condiviso, e le lavorazioni si assegnano a imprese e artigiani
con una relazione polimorfa sugli alias già registrati in
[`AppServiceProvider`](../src/app/Providers/AppServiceProvider.php). Il modulo
dipende dall'anagrafica, mai il contrario.

### La regola per decidere dove va una cosa nuova

> Se spegnendo il modulo l'entità dovesse continuare a esistere per gli altri
> moduli, allora appartiene alla base.

Un cantiere senza il modulo sicurezza è ancora un cantiere: va nella base. Un
documento di conformità senza il modulo sicurezza non significa niente: va nel
modulo.

## Struttura delle cartelle

```
src/
├── app/
│   ├── Enums/Ruolo.php               # i quattro ruoli globali
│   ├── Support/Moduli.php            # accesso al registro dei moduli
│   ├── Models/
│   │   ├── Organization.php          # il tenant
│   │   ├── Scopes/                   # OrganizationScope
│   │   └── Concerns/
│   │       ├── BelongsToOrganization.php   # isolamento per tenant
│   │       └── BelongsToUsers.php          # proprietà e condivisione
│   ├── Http/Middleware/
│   │   ├── EnsureModuleIsEnabled.php  # alias 'module'
│   │   ├── EnsureUserHasRole.php      # alias 'ruolo'
│   │   ├── EnsureUserCanWrite.php     # alias 'scrittura'
│   │   └── EnsureUserIsAdmin.php      # alias 'admin'
│   └── Console/Commands/              # admin:crea, org:crea, org:moduli
├── config/modules.php                 # REGISTRO DEI MODULI
├── routes/api.php                     # rotte, raggruppate per modulo
└── resources/js/
    ├── router/index.js                # meta.module su ogni rotta
    ├── stores/auth.js                 # ruolo e moduli dell'utente
    └── views/                         # una vista per pagina
```

## Il profilo utente restituito dalle API

`GET /api/me` e `POST /api/login` restituiscono tutto ciò che serve alla SPA per
costruire il menu senza ulteriori chiamate:

```json
{
  "id": 1,
  "name": "Amministratore",
  "email": "admin@gsc.local",
  "role": "superadmin",
  "role_label": "Super amministratore",
  "is_admin": true,
  "is_superadmin": true,
  "can_write": true,
  "organization": { "id": 1, "nome": "ERPbunt", "slug": "default" },
  "moduli": ["core", "sicurezza"],
  "moduli_dettaglio": [
    { "chiave": "core", "nome": "Base", "icona": "⚙️", "rotta": "cantieri", "core": true },
    { "chiave": "sicurezza", "nome": "Sicurezza cantieri", "icona": "🦺", "rotta": "dashboard", "core": false }
  ]
}
```

`is_admin` è un accessore calcolato dal ruolo, non una colonna: esiste per
compatibilità con il codice che ragiona ancora in termini di "è un
amministratore?".

## Debiti noti

| Cosa | Perché | Dove si risolve |
|------|--------|-----------------|
| `CantiereDetail.vue` carica `/cantieri/{id}/checklist`, che è una rotta del modulo sicurezza, pur essendo la pagina di un'entità condivisa | La pagina è nata quando esisteva un modulo solo | Va divisa in schede (Anagrafica / Sicurezza / Pianificazione). **Tampone attuale:** chi non ha il modulo sicurezza viene rimandato alla pianificazione dello stesso cantiere, che è l'unica vista che può usare |
| Il diagramma non si modifica trascinando le barre | Il trascinamento fatto bene — aggancio alla griglia, vincoli, annulla — è un lavoro a sé | L'API è già pronta: manca solo l'interazione. Vedi [port-buntgant.md](port-buntgant.md) |
| Manca la vista calendario mensile delle lavorazioni | Nell'originale la dava FullCalendar; qui servirebbe scriverla o aggiungere la dipendenza | Il flag `mostra_in_calendario` sui diagrammi esiste già ed è pronto a servirla |
