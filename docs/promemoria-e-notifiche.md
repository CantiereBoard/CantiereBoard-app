# Promemoria e notifiche

Un **promemoria** è un avviso impostato su una lavorazione: "ricordamelo il
giorno tale". Alla scadenza diventa una o più **consegne**, una per ogni
destinatario, che compaiono nella campanella e vengono rilanciate per email e
su tutti i **canali di notifica** che il destinatario ha configurato.

Promemoria e consegne sono tabelle distinte perché lo stato di lettura è
personale: lo stesso avviso può essere già letto da uno e non dall'altro.

## Cosa si imposta

Al massimo **un promemoria per lavorazione** — più avvisi sulla stessa cosa sono
rumore. Per questo salvare è sempre un upsert (`PUT`), non c'è una creazione
distinta da una modifica.

| Campo | Significato |
|-------|-------------|
| `notifica_il` | Quando far scattare l'avviso |
| `nota` | Testo libero che finisce in tutti i canali |
| `destinatari` | `autore` (solo chi lo ha impostato) oppure `cantiere` (tutti quelli con cui il cantiere è condiviso) |

L'autore riceve sempre il promemoria, anche quando è rivolto a tutto il
cantiere: chi imposta un avviso vuole riceverlo.

Riprogrammare un promemoria già spedito lo rimette in coda: senza azzerare
`inviato_il`, spostare la data non avrebbe alcun effetto.

## Come vengono spediti

Il comando `promemoria:invia` gira **ogni minuto**, che è la risoluzione con cui
si imposta l'orario. A ogni giro prende i promemoria scaduti, scrive una
consegna per destinatario, marca il promemoria come inviato e **solo dopo aver
chiuso la transazione** tenta email e canali esterni.

L'ordine è deliberato: la notifica in-app viene committata per prima, così il
fallimento di un canale esterno non può annullare un avviso che l'utente
vedrebbe comunque nella campanella.

Il doppio invio è impedito dal blocco di riga più il ricontrollo su
`inviato_il`: se due giri si sovrappongono, il secondo trova il promemoria già
spedito e lo salta.

### Lo scheduler deve essere in esecuzione

Senza un processo che tenga vivo lo scheduler, i promemoria restano in coda per
sempre. Il servizio `scheduler` di [docker-compose.yml](../docker-compose.yml) ci
pensa da solo (`php artisan schedule:work`).

Usa un entrypoint dedicato e non quello di `app`: quello esegue anche
`migrate --seed`, e due container che migrano insieme lo stesso database si
pestano i piedi.

Per verificare che stia girando:

```bash
docker compose logs -f scheduler
docker compose exec app php artisan promemoria:invia   # forza un giro subito
```

### Dove si imposta

Nel dialogo di una lavorazione, riquadro **Promemoria**: si spunta "Avvisami su
questa lavorazione", si sceglie quando, a chi e se mandare anche una email.

Le notifiche arrivate compaiono nella **campanella** in fondo alla barra
laterale, con il numero di non lette. Cliccando una notifica si apre il cantiere
a cui appartiene e la notifica risulta letta.

## I canali di notifica

Un **canale** è un mezzo su cui recapitare un avviso: email, push del browser,
ntfy, Telegram, e in futuro qualunque altro. Ogni utente ne configura quanti ne vuole da
*Impostazioni*, anche **più d'uno insieme** e anche due dello stesso tipo — il
topic dell'ufficio e quello personale.

**I canali sono legati all'utente, non al cantiere.** Non sono una
configurazione di sistema e non stanno nel `.env`: i promemoria sono personali,
uno può impostarne uno "solo per me", e un topic condiviso per cantiere lo
manderebbe a tutti.

> Un canale **di cantiere** — da dare per esempio al committente perché segua
> l'avanzamento — sarebbe un'aggiunta pulita e non fatta: una riga con
> `cantiere_id` invece di `user_id` e un destinatario in più nel dispatcher.

Quando c'è almeno un canale attivo, **ogni** notifica in-app viene rilanciata
lì, indipendentemente dalla scelta sull'email: sono due cose diverse, una è un
archivio e l'altra è un avviso immediato.

### La notifica ha una forma sola

Un promemoria manda **sempre** la stessa cosa — nome della lavorazione,
cantiere, diagramma, date, avanzamento, nota, link — su tutti i canali attivi
del destinatario. Non c'è niente da scegliere quando lo si imposta: dove
riceverlo lo decide chi lo riceve, dalle proprie impostazioni.

L'email ha un formato suo, dedicato (`emails.promemoria`: tabella, pulsante,
oggetto «Promemoria: …») e la manda `PromemoriaInvia` a chi ha il canale email
acceso, **prima** del dispatcher; per quel giro il canale email viene quindi
escluso, o arriverebbero due messaggi per lo stesso avviso. Gli altri canali
ricevono lo stesso contenuto in testo semplice.

Qui c'era una spunta sul promemoria, «manda anche una email»
(`via_email`): si sovrapponeva alla scelta dei canali, e togliendola l'email
arrivava lo stesso — mandata dal canale, che c'è sempre. È sparita con la
migrazione `2026_10_02_000001`; il perché in [D61](decisioni.md).

Un canale si può **sospendere** senza cancellarlo — durante le ferie, o mentre
si capisce perché un bot non risponde: `attivo = false` lo esclude dall'invio e
conserva la configurazione.

Anche i canali **sempre presenti** si sospendono, pur non avendo una riga da
spegnere: la scelta sta nelle preferenze dell'utente
(`users.preferenze.canali_spenti`, vedi `User::vuoleCanale()`) e si commuta con
`PUT profilo/canali/tipo/{tipo}`. Restano in elenco, spenti, perché non si
aggiungono e non si eliminano: quello che si può fare è smettere di riceverli.

### Perché non tre colonne su `users`

La prima versione teneva la configurazione ntfy in `users.ntfy_url`,
`ntfy_username`, `ntfy_password`. Funziona finché il canale è uno solo: al
secondo tipo di servizio servono altre colonne, e a chi ne vuole due dello
stesso tipo si può soltanto dire di no.

Oggi c'è la tabella `canali_notifica`: `user_id`, `tipo`, `configurazione`
(JSON cifrato), `attivo`, `provato_il`. **La forma della configurazione la
decide la classe del canale**, non il database — che non sa cosa sia un token
Telegram, e non deve saperlo.

### Aggiungere un canale è una classe

| Pezzo | Dove |
|---|---|
| L'interfaccia che ogni canale implementa | [`App\Notifiche\Canale`](../src/app/Notifiche/Canale.php) |
| Le implementazioni | [`App\Notifiche\Canali`](../src/app/Notifiche/Canali/) |
| L'elenco dei tipi attivi | [`config/notifiche.php`](../src/config/notifiche.php) |
| Chi smista un messaggio su tutti i canali di un utente | [`App\Notifiche\Notificatore`](../src/app/Notifiche/Notificatore.php) |

Un canale dichiara i **propri campi** con `campi()`: chiave, etichetta, tipo
(`testo` | `url` | `segreto`), se è obbligatorio, l'aiuto e un esempio. L'API li
espone e **l'interfaccia web disegna il modulo da lì**: non sa cosa sia un topic
ntfy né un bot Telegram. Aggiungere un canale nuovo è quindi una classe e una
riga di configurazione, senza toccare frontend né database.

Un canale dichiara anche **come** si configura, con `modo()`:

| Modo | Cosa mostra l'interfaccia | Chi lo usa |
|---|---|---|
| `modulo` | i campi di `campi()` | ntfy, Telegram |
| `dispositivo` | un pulsante che chiede l'iscrizione al browser | le push |
| `account` | una riga fissa con il solo pulsante di prova | l'email |

Un canale `account` **non ha una riga in `canali_notifica`**: non c'è niente da
configurare, e una riga cancellabile contraddirebbe il fatto che non si può
spegnere. Le sue righe le costruisce al volo il controller, e il dispatcher lo
aggiunge sempre in coda ai canali salvati.

I default stanno in [`CanaleBase`](../src/app/Notifiche/Canali/CanaleBase.php),
così aggiungere un metodo all'interfaccia non costringe a riscrivere lo stesso
corpo in ogni classe.

Il messaggio che i canali ricevono è volutamente povero — titolo, testo, un
link. Un messaggio che sfrutta le capacità particolari di un servizio non è più
recapitabile dagli altri.

Insieme al messaggio arriva il **destinatario**, perché per qualche canale *è*
l'indirizzo: l'email va all'utente, non a un valore configurato. Chi ha già
tutto nella propria configurazione lo ignora.

### Push del browser (Web Push)

L'unico canale che **non dipende da nessun servizio terzo**: l'applicazione è
già una PWA installabile, e le push native arrivano su Chrome, Firefox, Edge e
Safari senza account da aprire né costi per messaggio. Il recapito passa dai
servizi dei browser (Google, Mozilla, Apple), ma non c'è niente da concordare
con loro: bastano una coppia di chiavi VAPID generate una volta sola.

#### Non si compila, si concede

È l'unico canale con `modo: 'dispositivo'`: l'iscrizione — un endpoint e due
chiavi — la produce il **browser** dopo che l'utente ha concesso il permesso, e
non è roba che qualcuno digiterebbe. L'interfaccia mostra quindi un pulsante al
posto dei campi, e lo schema porta la chiave pubblica VAPID che serve a
iscriversi.

Il permesso si chiede **al momento del salvataggio**, non aprendo il modulo: una
finestra di sistema che compare senza che l'utente abbia chiesto niente è il
modo migliore per farsi negare il permesso — e una volta negato, il browser non
lo richiede più.

Ne segue che un canale vale **per quel dispositivo**. Averne tre — il telefono,
il computer dell'ufficio, quello di casa — è normale, ed è la ragione per cui
la tabella dei canali non ha mai imposto un canale per tipo.

#### Cosa serve

| Requisito | Perché |
|---|---|
| chiavi VAPID in `src/.env` | identificano il server presso i servizi di push |
| **HTTPS** | i browser non registrano un service worker altrove, salvo `localhost` |
| su iPhone e iPad, **app installata sulla schermata Home** | Safari concede le push solo alle PWA installate (da iOS 16.4) |

```bash
docker compose exec app php artisan webpush:chiavi
# copia le tre righe in src/.env, poi:
docker compose exec app php artisan config:clear
```

Le chiavi si generano **una volta sola e non si cambiano più**: le iscrizioni
già concesse sono firmate con la chiave di allora, e sostituirla le rende tutte
inservibili — ogni utente dovrebbe riattivare le notifiche su ogni suo
dispositivo. Per questo il comando si rifiuta di sovrascriverle senza `--forza`.

#### Perché una libreria e non a mano

Il corpo di una push va cifrato secondo RFC 8291: ECDH su P-256, HKDF,
AES-128-GCM, padding, più un JWT ES256 per VAPID. Sono primitive che PHP ha
tutte, ma è crittografia che o è esatta o tace — un errore non produce un
errore, produce una notifica che non arriva. `minishlink/web-push` la implementa
da anni.

Se la libreria manca, **il canale lo dice** invece di far cadere
l'applicazione: le sue classi si toccano solo dentro `invia()`, mai nelle
firme.

#### Quando l'attivazione non riesce

L'iscrizione la fa il **browser**, e quando fallisce l'errore è suo: arriva in
inglese, dice `Registration failed - push service error` e non dice cosa fare.
Davanti a un utente vale quanto nessun messaggio, e per giunta sembra un guasto
del portale — che in quel momento non è nemmeno stato interpellato.
[`lib/push.js`](../src/resources/js/lib/push.js) li riconosce e li riscrive:

| Cosa dice il browser | Cosa vuol dire | Cosa si dice all'utente |
|---|---|---|
| `push service error` **su Brave** | Brave tiene spento di serie il servizio push di Google, l'unico che Chromium sappia usare | accendere «Use Google services for push messaging» in `brave://settings/privacy` e riavviare, oppure usare Firefox |
| `push service error` altrove | la rete blocca il servizio del browser — rete aziendale, proxy, filtro DNS — o è disattivato nelle impostazioni sulla privacy | provare da un'altra rete o con un altro browser |
| `NotAllowedError` | permesso negato al sito | sbloccarlo dal lucchetto accanto all'indirizzo |
| `InvalidStateError` | c'è già un'iscrizione, ma con un'altra chiave del server | **niente: si rimedia da sé** (vedi sotto) |

Brave si riconosce chiedendoglielo — `navigator.brave.isBrave()` — invece di
elencare tutte le cause possibili sperando che l'utente trovi la sua.

**L'iscrizione vecchia si disdice da sola.** Un dispositivo già iscritto con
un'altra chiave VAPID non può iscriversi di nuovo: il browser rifiuta con
`InvalidStateError` e non sostituisce niente da sé. Succede dopo una
rigenerazione delle chiavi, o se quel browser era iscritto a un'altra
installazione allo stesso indirizzo. L'attivazione disdice quella vecchia e
riprova **una volta sola**: al secondo fallimento la causa è un'altra e va
detta. È anche ciò che rende sopportabile il cambio di chiavi sconsigliato
sopra — resta da rifare su ogni dispositivo, ma almeno si rifà senza incontrare
un errore incomprensibile.

#### Le iscrizioni morte si spengono da sole

Quando l'utente revoca il permesso, disinstalla la PWA o ripulisce i dati del
browser, il servizio di push risponde 404 o 410. Quel fallimento è
**definitivo** — `Esito::scaduto()` — e il dispatcher sospende il canale invece
di riprovare a ogni promemoria fino alla fine dei tempi. L'utente lo trova
sospeso nelle impostazioni, con il motivo, e lo riattiva da quel dispositivo.

### ntfy

[ntfy](https://ntfy.sh) recapita notifiche push sul telefono senza registrazioni
né app proprietarie. Funziona con ntfy.sh e con qualunque istanza self-hosted.

| Configurazione | Autenticazione | Quando si usa |
|---|---|---|
| solo **URL** | nessuna | topic **pubblico**: chiunque conosca il nome può leggerlo e scriverci |
| **URL + utente + password** | HTTP Basic | topic **protetto** con un account ntfy |
| **URL + password**, senza utente | Bearer | topic **protetto** con un access token |

La distinzione fra le ultime due sta tutta nella presenza dell'username, ed è la
convenzione di ntfy stesso: un access token si incolla da solo, senza un utente
a cui appartenere. Nell'interfaccia si lascia vuoto il campo utente e si incolla
il token nel campo password.

Difese specifiche:

- solo `http` e `https`: un valore salvato non deve poter far parlare il backend
  con un altro protocollo (`file://`, `gopher://`) né raggiungere risorse locali;
- titolo e link viaggiano negli header, che devono essere latin-1: i caratteri
  fuori ASCII vengono rimossi invece di rischiare un header non valido.

### Telegram

Serve un **bot**, creato scrivendo a `@BotFather`, e l'**identificativo della
chat** dove scrivere.

Il secondo è la parte che fa sbagliare tutti: Telegram non permette a un bot di
scrivere per primo a uno sconosciuto — è la sua difesa contro lo spam — quindi
l'utente deve mandare `/start` al proprio bot prima che questo possa
rispondergli. L'identificativo si legge aprendo
`https://api.telegram.org/bot<TOKEN>/getUpdates`, oppure chiedendolo a un bot
come `@userinfobot`. Per un gruppo è un numero negativo, e il bot va prima
aggiunto al gruppo.

I messaggi partono con `parse_mode: HTML`, che dà il titolo in grassetto e
chiede in cambio una sola cosa: passare il testo per `htmlspecialchars`. Il
MarkdownV2 di Telegram pretende invece l'escape di quindici caratteri diversi, e
un nome di lavorazione con un trattino o un punto — cioè quasi tutti — farebbe
fallire l'invio con un errore incomprensibile.

Quando Telegram rifiuta un messaggio spiega sempre perché (`chat not found`,
`bot was blocked by the user`, `Unauthorized`). Quei tre casi vengono tradotti
in italiano e **mostrati all'utente**, perché dicono esattamente cosa fare.

### Email

**C'è sempre e non si tocca**: è l'unica riga fissa dell'elenco: non si
aggiunge, non si sospende, non si elimina, e l'unica azione possibile è la
prova. L'email dell'account è il solo recapito che il sistema sa di avere per
certo — è quello con cui si entra — e un promemoria che non arriva da nessuna
parte è un promemoria inutile. Tutti gli altri canali sono aggiunte a questo,
non alternative.

Manda le notifiche **all'indirizzo con cui si accede**, e quell'indirizzo non è
modificabile. Non è una semplificazione ma un requisito: un campo libero
permetterebbe di dirottare le notifiche di un cantiere verso un indirizzo che
nessuno ha mai verificato — basterebbe un minuto davanti alla sessione aperta di
un collega. Chi le vuole altrove inoltra dal proprio programma di posta, che è
il posto giusto per farlo.

Per qualche giorno l'email è stata un canale come gli altri, da aggiungere.
Era sbagliato per due motivi: si poteva eliminare il proprio unico recapito
certo, e la stessa cosa esisteva in due forme — una riga da aggiungere e una
spunta sul promemoria — senza che nessuna delle due fosse *quella giusta*. La
migrazione `2026_08_15_000001` cancella le righe salvate nel frattempo, che
altrimenti farebbero arrivare tutto in doppia copia.

#### Il doppione con `via_email`, e come è finito

L'email è stata per un po' in due posti: una spunta sul promemoria, decisa da
chi lo imposta, e il canale, scelto da chi riceve. Sembravano due scelte
legittime di due persone diverse, e il dispatcher escludeva il canale quando la
spunta aveva già mandato la sua email, per non consegnarne due.

Restava però il caso che nessuno aveva guardato: **con la spunta tolta l'email
arrivava lo stesso**, mandata dal canale. La casella prometteva una cosa e ne
faceva un'altra.

La spunta è stata tolta (migrazione `2026_10_02_000001`, [D61](decisioni.md)):
la forma della notifica non è una scelta di chi scrive, e il mezzo lo decide chi
riceve. L'esclusione del canale email resta, perché l'email dedicata parte
comunque — `Notificatore::inviaA($utente, $messaggio, ['email'])`.

Se la posta non parte, il fallimento è quasi sempre `MAIL_*` non configurato in
`src/.env`: con `MAIL_MAILER=log` le email finiscono in
`storage/logs/laravel.log` invece che nella casella, e la prova del canale lo
dice esplicitamente.

### I segreti

- La configurazione è **cifrata a riposo per intero** (cast `encrypted:array`),
  non solo i campi segreti: sapere quali chiavi di un JSON cifrare vorrebbe dire
  che il database conosce la forma della configurazione, cioè esattamente ciò
  che questa tabella evita. Non è un hash — va riletta in chiaro a ogni invio.
- Un campo dichiarato `segreto` **non torna mai al browser**: l'API espone solo
  `segreti: { token: true }`, cioè se è impostato.
- Salvando, un campo segreto ha tre stati distinti:

  | Campo nella richiesta | Effetto |
  |---|---|
  | assente | lascia invariato il segreto già salvato — permette di correggere un indirizzo senza reincollare un token illeggibile |
  | stringa vuota | cancella il segreto |
  | valorizzato | sostituisce il segreto |

- Lato interfaccia, **una sola condizione** decide se mostrare il campo e se
  spedirlo. Tenere le due cose separate è già costato un bug: il campo si vedeva
  alla prima configurazione ma la spedizione guardava solo il pulsante
  "Sostituisci", che compare unicamente quando un segreto esiste già. Il primo
  token non si poteva salvare, e l'omissione veniva interpretata come "lascia
  com'è" — nessun errore, il canale restava pubblico.

### La prova

`POST /api/profilo/canali/{canale}/prova` invia una notifica di test su quel
canale. È l'unico modo onesto di dire all'utente se la configurazione funziona:
un servizio esterno accetta qualunque cosa gli si salvi addosso e fallisce solo
al primo invio reale, che senza questa prova arriverebbe di notte insieme a un
promemoria vero.

L'esito riporta il **motivo** del fallimento così come lo dà il servizio, non un
generico "non riuscito": è l'unica informazione che permetta di rimediare. Una
prova riuscita si annota in `provato_il`, e cambiare la configurazione lo
azzera — quello che si sapeva riguardava la configurazione di prima.

### Difese comuni

- L'invio **non solleva mai eccezioni** e ha un timeout di 10 secondi: un
  servizio irraggiungibile non deve rallentare né far fallire il giro dei
  promemoria, né impedire agli altri canali di ricevere lo stesso messaggio.
- Un canale è di chi l'ha creato: non c'è condivisione e non c'è controllo di
  organizzazione, ogni utente vede e tocca soltanto i propri.
- Le rotte `profilo/*` sono esenti dal middleware `scrittura`: configurare il
  canale su cui ricevere le proprie notifiche non è scrivere dati
  dell'applicazione, e negarlo a un utente in sola lettura significherebbe dargli
  una campanella che non si spegne mai.

## Un cantiere condiviso si dice a chi lo riceve

Condividere un cantiere con qualcuno gli manda un avviso sui suoi canali —
l'email c'è sempre, più ntfy, Telegram e web push se li ha configurati.

**Perché.** Senza, il cantiere compare nell'elenco di qualcuno che non ha motivo
di guardarlo: chi condivide dà per scontato che l'altro lo veda, l'altro non sa
che c'è, e la cosa si scopre giorni dopo per telefono.

**Solo i cantieri.** Anche imprese e artigiani si condividono, e da lì non parte
niente: è amministrazione dell'anagrafica, succede di continuo e non chiede
niente a nessuno. Un avviso per ognuna insegnerebbe a ignorarli tutti, compresi
quelli che contano. Il meccanismo è comunque generale — `ManagesEntitySharing`
chiama `messaggioDiCondivisione()`, che di suo restituisce `null` — e chi ha
qualcosa da dire lo dichiara, come fa `CantiereController`.

**Solo la prima volta.** Ricondividere lo stesso cantiere per cambiare i
permessi non rimanda niente: si guarda se l'utente c'era già **prima** di
sincronizzare. E a se stessi non si manda niente, il caso di un amministratore
che si aggiunge a un cantiere altrui.

**Non fa fallire la condivisione.** Se il server di posta non risponde, il
cantiere è comunque condiviso e resta scritto nel log. Annullare tutto per un
avviso non partito vorrebbe dire che chi ha una casella rotta non può più
condividere niente.

**Non finisce nella campanella.** Quella oggi contiene le sole consegne dei
promemoria (`promemoria_consegne`, con la foreign key sul promemoria), e
generalizzarla è un'altra cosa: servirebbe una tabella di avvisi e un elenco che
mette insieme due sorgenti. Se serve, si fa — ma è un lavoro suo.

## Il feed iCalendar

Un diagramma pubblicato espone un feed `.ics` a un indirizzo non indovinabile:

```
https://tuodominio.it/calendario/<token>.ics
```

Sottoscrivibile da Nextcloud, iOS, Android, Outlook e Thunderbird. Ogni
lavorazione con date diventa un evento di giornata intera; quelle non ancora
confermate sono marcate `[da confermare]` nel titolo, perché in un calendario
esterno non c'è modo di disegnarle diversamente.

La rotta sta **fuori** dal middleware `module:gantt` e fuori da `/api`: chi ha
sottoscritto il calendario non è un utente autenticato e non ha moduli, e
l'indirizzo deve restare incollabile e finire in `.ics`. A monte, il token può
esistere solo se qualcuno con il modulo attivo lo ha generato.

Revocare la pubblicazione **azzera il token**: chi aveva il vecchio link non
rientra se il diagramma viene ripubblicato. Ripubblicare, invece, non rigenera
un token già esistente, altrimenti i calendari già sottoscritti punterebbero a
un indirizzo morto.

## Perché le notifiche non stanno in un modulo

I promemoria nascono dalla pianificazione, ma le rotte della campanella e delle
impostazioni ntfy sono nella base. Una notifica già recapitata deve restare
leggibile anche se il modulo gantt viene spento: nasconderla lascerebbe un
avviso non letto che l'utente non può più raggiungere.

Per la stessa ragione queste rotte sono esenti dal middleware `scrittura`: un
utente di sola lettura deve poter segnare come lette le proprie notifiche e
configurare il proprio canale, altrimenti si ritroverebbe una campanella che non
si spegne mai.
