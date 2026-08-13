# Promemoria e notifiche

Un **promemoria** è un avviso impostato su una lavorazione: "ricordamelo il
giorno tale". Alla scadenza diventa una o più **consegne**, una per ogni
destinatario, che compaiono nella campanella e possono essere rilanciate per
email e su ntfy.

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
| `via_email` | Se spedire anche una email, oltre alla notifica in-app |
| `destinatari` | `autore` (solo chi lo ha impostato) oppure `cantiere` (tutti quelli con cui il cantiere è condiviso) |

L'autore riceve sempre il promemoria, anche quando è rivolto a tutto il
cantiere: chi imposta un avviso vuole riceverlo.

Riprogrammare un promemoria già spedito lo rimette in coda: senza azzerare
`inviato_il`, spostare la data non avrebbe alcun effetto.

## Come vengono spediti

Il comando `promemoria:invia` gira **ogni minuto**, che è la risoluzione con cui
si imposta l'orario. A ogni giro prende i promemoria scaduti, scrive una
consegna per destinatario, marca il promemoria come inviato e **solo dopo aver
chiuso la transazione** tenta email e ntfy.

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

## Il canale ntfy

[ntfy](https://ntfy.sh) recapita notifiche push sul telefono senza registrazioni
né app proprietarie.

**Il canale è legato all'utente, non al cantiere.** Ognuno configura il proprio
da *Impostazioni*: non è una configurazione di sistema e non sta nel `.env`. La
ragione è che i promemoria sono personali — uno può impostarne uno "solo per me",
e un topic condiviso per cantiere lo manderebbe a tutti.

> Un topic **di cantiere** — da dare per esempio al committente perché segua
> l'avanzamento — sarebbe un'aggiunta pulita e non fatta: una colonna su
> `cantieri` e un destinatario in più nel dispatcher.

Quando un canale è configurato, **ogni** notifica in-app viene rilanciata anche
lì, indipendentemente dalla scelta sull'email: sono due cose diverse, una è un
archivio e l'altra è un avviso immediato.

### I tre modi supportati

| Configurazione | Autenticazione | Quando si usa |
|---|---|---|
| solo **URL** | nessuna | topic **pubblico**: chiunque conosca il nome può leggerlo e scriverci |
| **URL + utente + password** | HTTP Basic | topic **protetto** con un account ntfy |
| **URL + password**, senza utente | Bearer | topic **protetto** con un access token |

La distinzione fra le ultime due sta tutta nella presenza dell'username, ed è la
convenzione di ntfy stesso: un access token si incolla da solo, senza un utente
a cui appartenere. Nell'interfaccia si lascia semplicemente vuoto il campo
utente e si incolla il token nel campo password.

L'API restituisce la modalità in uso (`nessuno`, `pubblico`, `utente-password`,
`token`) così l'interfaccia può dire all'utente cosa sta usando **senza mai
mostrare il segreto**.

### Il segreto

- È **cifrato a riposo** (cast `encrypted` su `users.ntfy_password`). Non è un
  hash: va riletto in chiaro a ogni invio per costruire l'header.
- **Non torna mai al browser**: la colonna è in `$hidden` e l'API espone solo
  `ha_password: true|false`.
- Salvando, il campo password ha tre stati distinti:

  | Campo nella richiesta | Effetto |
  |---|---|
  | assente | lascia invariato il segreto già salvato — permette di cambiare l'URL senza reinserirlo |
  | `null` o stringa vuota | cancella il segreto: il topic torna pubblico |
  | valorizzato | sostituisce il segreto |

- Cancellando l'URL vengono azzerati anche utente e segreto: senza indirizzo
  sarebbero credenziali orfane.

- Lato interfaccia, **una sola condizione** decide se mostrare il campo del
  segreto e se spedirlo: `!ha_password || cambiaSegreto`. Tenere le due cose
  separate è già costato un bug — il campo si vedeva alla prima configurazione
  ma la spedizione guardava solo il pulsante "Sostituisci", che compare
  unicamente quando un segreto esiste già. Il primo token non si poteva
  salvare, e l'omissione veniva interpretata come "lascia com'è": nessun
  errore, il canale restava pubblico.

### La prova

`POST /api/profilo/ntfy/prova` invia una notifica di test. È l'unico modo onesto
di dire all'utente se le credenziali funzionano: un topic protetto accetta la
configurazione e fallisce solo al primo invio reale, che senza questa prova
arriverebbe di notte insieme a un promemoria vero.

### Difese

- Solo `http` e `https`: un valore salvato non deve poter far parlare il backend
  con un altro protocollo.
- Titolo e link viaggiano negli header, che devono essere latin-1: i caratteri
  fuori ASCII vengono rimossi invece di rischiare un header non valido.
- L'invio **non solleva mai eccezioni** e ha un timeout di 10 secondi: un canale
  irraggiungibile non deve rallentare né far fallire il giro dei promemoria.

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
