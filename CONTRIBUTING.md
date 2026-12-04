# Contribuire a CantiereBoard

Grazie per l'interesse. Poche regole, tutte con una ragione pratica dietro.

## Prima di tutto: il CLA

CantiereBoard è distribuito sotto AGPL-3.0 e, in parallelo, sotto licenza commerciale
(vedi [LICENSING.md](LICENSING.md)). Perché questo doppio regime possa reggere,
ogni contributo esterno deve essere accompagnato dalla firma del
[Contributor License Agreement](CLA.md) — una riga da aggiungere a
[`.github/CLA-signatures.md`](.github/CLA-signatures.md).

Continui a essere proprietario del tuo codice: il CLA concede al titolare del
progetto una licenza ampia, non gli cede il copyright.

Le pull request senza firma non possono essere unite, per quanto valide siano.

## Ambiente di sviluppo

```bash
cp .env.example .env          # personalizza le credenziali
docker compose up -d          # db + app + web
docker compose run --rm --no-deps node sh -c "npm install && npm run build"
docker compose exec app php artisan migrate
docker compose exec app php artisan admin:crea
```

L'app risponde su <http://localhost:8080>. Per lavorare sul frontend con
ricaricamento a caldo, avvia anche il container Vite:

```bash
docker compose --profile dev up -d node
```

Dopo ogni modifica a file `.vue`, `.js` o `.css` in produzione ricordati di
ricompilare il bundle, altrimenti l'app continua a servire gli asset vecchi.

## Struttura a moduli

CantiereBoard è organizzato in moduli attivabili per singolo utente. Il registro è in
[`src/config/modules.php`](src/config/modules.php): per aggiungerne uno, dichiaralo
lì e proteggi le sue rotte con il middleware `module:<chiave>`. La convenzione
completa è documentata nel commento in testa a quel file.

## Convenzioni di codice

- **Lingua** — il dominio applicativo (nomi di tabelle, modelli, rotte,
  interfaccia) è in italiano; i termini tecnici di Laravel e Vue restano in
  inglese. I commenti sono in italiano e spiegano il *perché*, non il *cosa*.
- **Backend** — Laravel 12, PHP 8.2+, PSR-12. Le autorizzazioni passano dai
  Policy e dai middleware, mai da controlli sparsi nei controller.
- **Frontend** — Vue 3 con `<script setup>`, Pinia per lo stato, nessuna
  libreria di componenti: gli stili stanno in `resources/js/bootstrap.css`.
- **Migration** — mai modificare una migration già rilasciata; aggiungine una
  nuova. Ogni migration che tocca dati esistenti deve preservarli e avere un
  `down()` funzionante.
- **Nomi italiani, nomi espliciti.** L'inflector di Laravel conosce solo
  l'inglese: da `impresa` deriva `impresas`, da `mansionabile` deriva
  `mansionabiles`. Ogni volta che un nome è italiano vanno indicati a mano
  `$table` sul modello, il nome della **tabella pivot** nelle relazioni
  molti-a-molti e i `parameters()` sulle rotte. Non si vede in fase di scrittura:
  si vede in produzione, come «Base table or view not found».

## Traduzioni

Le frasi dell'interfaccia stanno in `src/resources/js/i18n/`, un file JSON per
lingua; l'italiano è la lingua di partenza. Per correggere una traduzione o
aggiungerne una non serve l'ambiente di sviluppo: si modifica il file, si lancia
`npm run traduzioni` in `src/` e si apre una pull request. Tutto in
[docs/traduzioni.md](docs/traduzioni.md) (con un riassunto in inglese).

Il testo nuovo nei componenti va scritto con `t('…')` e la chiave in `it.json`,
non dentro il template: vedi «Portare una pagina» nella stessa guida.

## Pull request

Una PR per argomento, con una descrizione che spieghi il problema risolto.
Se cambia il comportamento visibile, aggiorna il README nello stesso commit.
