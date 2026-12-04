# Traduzioni

CantiereBoard è nato in italiano. L'interfaccia si può tradurre in altre lingue,
e chiunque può correggere o completare una traduzione con una pull request,
senza toccare il codice.

> **English summary.** Translations live in
> [`src/resources/js/i18n/`](../src/resources/js/i18n/), one JSON file per
> language. `it.json` is the source; every other file translates its keys.
> Missing keys fall back to Italian, so partial translations are fine. Fix or
> add a translation by editing `en.json` (or adding a new file) and opening a
> pull request; run `npm run traduzioni` to see what is missing. Contributions
> need the [CLA](../CLA.md).

## A che punto siamo

| Parte | Stato |
|---|---|
| Cornice dell'app: menu, intestazione, avvisi, pagina di accesso | ✅ italiano, inglese |
| Bollino della posizione in «Sono in cantiere» | ✅ italiano, inglese |
| Tutte le altre pagine e i componenti | ⏳ testo italiano scritto nel componente |
| Messaggi del server (errori, validazione), PDF, Word, mail | ⏳ solo italiano |
| Dati che arrivano dal server: nomi dei moduli, ruoli, account della demo | ⏳ solo italiano |

Le pagine non ancora passate per le traduzioni restano in italiano in qualunque
lingua si scelga. Si portano una alla volta: vedi *Portare una pagina* qui sotto.

## Come funziona

- **vue-i18n** ([`i18n/index.js`](../src/resources/js/i18n/index.js)), lo
  standard di Vue: lo conoscono i contributor e lo leggono gli strumenti di
  traduzione (Weblate, Crowdin, l'estensione *i18n Ally* di VS Code).
- **Un file JSON per lingua**, con le frasi annidate per zona dell'interfaccia:
  `nav.cantieri`, `login.accedi`, `posizione.bloccata`.
- **L'italiano è la lingua di partenza.** `it.json` ha tutte le chiavi, gli
  altri file le traducono. Una chiave che manca si mostra in italiano: una
  traduzione a metà è utilizzabile, e si può completare un pezzo alla volta.
- **Chiavi, non frasi.** La chiave dice dove sta il testo, non lo ripete: chi
  corregge una frase italiana non deve toccare il codice né le altre lingue.
- **La scelta si ricorda nel browser**, non sull'utente: vale già sulla pagina
  di accesso, prima di sapere chi sei. Al primo accesso si parte dalla lingua
  del browser, se è disponibile. La tendina sta in fondo alla pagina di accesso
  e in fondo al menu.
- Ogni chiamata all'API porta l'intestazione `Accept-Language` con la lingua
  scelta: il server oggi la ignora, ma è il gancio per tradurre i suoi messaggi.

## Correggere o completare una traduzione

1. Apri il file della lingua, per esempio
   [`src/resources/js/i18n/en.json`](../src/resources/js/i18n/en.json).
2. Correggi il testo **a destra** dei due punti. Non cambiare le chiavi a
   sinistra: il codice le cerca per nome.
3. Lascia com'è quello che sta fra graffe — `{ora}`, `{quanto}`: è il posto
   dove il programma mette un valore. Puoi spostarlo nella frase, non
   tradurlo.
4. Lancia il controllo (serve solo Node, anche fuori da Docker):

   ```bash
   cd src
   npm run traduzioni          # riepilogo per lingua
   npm run traduzioni -- en    # le frasi inglesi ancora da tradurre
   ```

   Esce con errore se una chiave non esiste in italiano o se i segnaposti fra
   graffe non sono gli stessi. Una frase mancante non è un errore.
5. Apri una pull request (serve il [CLA](../CLA.md), come per il codice).

Il glossario conta più della frase singola: «cantiere» è *site*, «impresa» è
*contractor*, «artigiano» *tradesperson*, «tecnico» *professional*, «studio»
*firm*. Se una parola ricorre, usala sempre uguale — è quello che fa sembrare
una traduzione fatta da una persona sola.

## Aggiungere una lingua

1. Copia `it.json` in `<codice>.json` (codice ISO a due lettere: `de.json`,
   `fr.json`) e traducilo, anche solo in parte.
2. In [`i18n/index.js`](../src/resources/js/i18n/index.js) importalo e
   aggiungilo a `LINGUE`, con il nome della lingua scritto nella lingua stessa
   («Deutsch», non «Tedesco»: chi la cerca la riconosce anche se il resto della
   pagina non lo capisce) e a `messages`.
3. `npm run traduzioni`, poi la pull request.

## Portare una pagina (per chi sviluppa)

1. Nel componente: `import { useI18n } from 'vue-i18n'` e
   `const { t } = useI18n()`.
2. Ogni testo visibile diventa `t('zona.chiave')`, nel template
   `{{ t('zona.chiave') }}`, negli attributi `:aria-label="t('…')"`. I valori
   si passano come segnaposti: `t('app.demo.testo', { ora })`, mai
   incollando pezzi di frase — l'ordine delle parole cambia da lingua a lingua.
3. Aggiungi le chiavi a `it.json` e, se puoi, a `en.json`. Una zona per pagina
   o componente (`cantieri.*`, `verbali.*`).
4. Aggiorna la tabella *A che punto siamo* qui sopra.

Non serve portare tutto insieme: una pagina portata a metà funziona, con le
frasi non ancora portate in italiano. Conviene però portare una pagina intera
in un colpo, perché una pagina mezza inglese e mezza italiana si legge peggio
di una tutta italiana.

## Prossimi passi

- **Weblate.** Per chi traduce senza sapere cos'è una pull request: un'istanza
  di [Weblate](https://weblate.org) (gratuita su hosted.weblate.org per i
  progetti liberi) legge i file JSON dal repository e apre lei le pull request.
  Il formato dei file è già quello che si aspetta (*JSON nested*, `it.json`
  come lingua di partenza); resta da creare il progetto e collegarlo.
- **I messaggi del server.** Laravel ha già le sue traduzioni in `src/lang/`;
  basta un middleware che imposti la lingua da `Accept-Language` e portare i
  messaggi in `lang/en/*.php`. Poi le mail e i PDF, che vanno nella lingua di
  chi li **riceve**, non di chi preme il pulsante: questo chiede una scelta in
  più, ed è il motivo per cui non è stato fatto insieme al resto.
- **Date e numeri.** `lib/format.js` scrive date e importi all'italiana; con
  la lingua attiva `Intl` li formatterebbe per ciascuno.
