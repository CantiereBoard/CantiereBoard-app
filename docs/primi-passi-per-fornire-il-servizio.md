# Primi passi per fornire il servizio

Il riepilogo di cosa serve per offrire CantiereBoard come servizio: chiunque
apre il proprio studio con un piano gratuito e passa poi a uno a pagamento.
Raccoglie quanto deciso e suggerito il 2026-12-13; i dettagli stanno nei
documenti a cui rimanda.

## Dove siamo

**Fatto** (commit `76adc30` e `e15e49a`, decisione D71):

- **L'iscrizione autonoma**, accesa da `ISCRIZIONE_APERTA` nel `.env` di
  `src/`. Spenta di suo, sempre spenta in demo. La pagina di accesso mostra
  «Apri il tuo studio gratis» solo quando è accesa.
- **Il modulo chiede nome, studio ed email, non la password.** Lo studio nasce
  subito con il piano `free` e la persona ne è amministratrice, ma entra solo
  scegliendo la password dal link che riceve: così l'email è verificata senza
  un passaggio in più.
- **La risposta è la stessa per un'email nuova e per una già registrata**
  (che riceve il link di recupero), per non rivelare chi usa il programma.
  Un campo nascosto e dieci iscrizioni all'ora per indirizzo IP frenano i
  programmi automatici.
- **I limiti dei piani** in [`config/piani.php`](../src/config/piani.php):
  `free` vuol dire un utente e due cantieri, archiviati compresi. Al terzo
  cantiere o al secondo utente il modulo risponde che serve un piano
  superiore. Un'organizzazione senza piano, o con un piano che lì non compare,
  non ha limiti: le installazioni e gli studi esistenti non cambiano.
- **Uno studio nasce da un servizio solo** (`NuovaOrganizzazione`), usato dal
  pannello Organizzazioni e dall'iscrizione.

**Da fare:** i pagamenti e il cambio automatico di piano, descritti in
[pagamenti.md](pagamenti.md).

## I passi, in ordine

### 1. Provare su bunt

Il codice è su `main`, quindi arriva prima su bunt (vedi [bunt.md](bunt.md)).
Dopo il backup e il `git pull`:

```
docker compose run --rm --no-deps node sh -c "npm ci && npm run build"
docker compose exec app php artisan optimize:clear
```

Per provare l'iscrizione su bunt, `ISCRIZIONE_APERTA=true` in `src/.env` e di
nuovo `docker compose exec app php artisan optimize:clear`. Poi spegnerla, se
bunt non deve accettare iscritti.

### 2. Portarlo su app

app è l'installazione che vende il servizio e segue il ramo `stabile`: ci si
arriva promuovendo `main` (`git push origin main:stabile`) e dando gli stessi
comandi del passo 1 nella cartella di app.

### 3. Prima di aprire le iscrizioni su app

- **La posta vera**: `MAIL_MAILER=smtp` con un server che consegni davvero.
  Con `log` il link per la password non parte e chi si iscrive non entra mai.
- **`APP_URL` giusto**: il link nella mail si costruisce da lì.
- **L'informativa privacy compilata** (le variabili della sezione «Informativa
  privacy e cookie» del `.env`): il modulo chiede di averla letta.
- Poi `ISCRIZIONE_APERTA=true` in `src/.env` e `docker compose exec app php
  artisan optimize:clear`.

### 4. Decidere i piani

- Quanto comprende il gratuito: oggi un utente e due cantieri, si cambia in
  `config/piani.php`.
- Come si chiamano e quanto costano i piani a pagamento. Per il codice basta
  un'etichetta che non compaia in `config/piani.php`, per esempio `pro`.
- Finché i pagamenti non sono automatici, chi paga si passa a mano: si scrive
  `pro` nel campo piano dello studio, dal pannello Organizzazioni.

### 5. I pagamenti

Lo schema, la scelta fra Stripe e Paddle e la questione della fattura
elettronica sono in [pagamenti.md](pagamenti.md). In breve: pagina di
pagamento del fornitore, avviso automatico al server, il server scrive
`piano`. Per partire da soli la raccomandazione è **Paddle**, che fattura lui
ai clienti e risparmia il collegamento con lo SdI.

## Punti aperti

- **Studi mai confermati.** Chi si iscrive e non apre mai il link lascia uno
  studio vuoto. Un comando pianificato potrebbe eliminarli dopo qualche
  giorno, con `EliminazioneOrganizzazione`.
- **Il campo piano del pannello è testo libero.** Un errore di battitura
  (`fre` invece di `free`) toglie i limiti senza avvisare; una tendina con i
  piani conosciuti lo eviterebbe.
- **La consegna delle mail.** Le iscrizioni dipendono interamente dalla
  posta: conviene un servizio di invio con SPF e DKIM configurati sul
  dominio, perché il link non finisca nello spam.
