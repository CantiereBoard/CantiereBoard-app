# Aggiornamento CSP/CSE

Il modulo `aggiornamento` tiene i corsi di aggiornamento del coordinatore per la
sicurezza e fa il conto dei suoi crediti. Riguarda **una persona**, non un
cantiere: ognuno vede e scrive solo i propri corsi.

## La regola

In **ogni giorno**, i crediti conseguiti nei cinque anni precedenti devono essere
almeno **40**. Non è un quinquennio fisso che si chiude e si riapre: la finestra
scorre, e ogni corso esce dal conto cinque anni dopo la sua data.

| Chi | Cosa succede |
|-----|--------------|
| Fa un corso solo da 40 ore | Una scadenza ogni cinque anni. |
| Fa dieci corsi da 4 ore | Una scadenza ogni volta che il più vecchio esce dalla finestra, e ognuna può farlo scendere sotto quota. |

**L'abilitazione è il primo corso** (ente, data, attestato) e vale da sola i 40
crediti per i suoi cinque anni. Da lì in poi contano i corsi di aggiornamento.
Senza l'abilitazione non si registra nessun corso: il conto non avrebbe un punto
di partenza.

Un corso vale **dalla data dell'attestato fino a cinque anni meno un giorno**: un
corso del 10/03/2021 conta fino al 09/03/2026 compreso. Fra le due letture
possibili si è scelta quella che avvisa un giorno prima invece che uno dopo.

Si registrano solo corsi **già fatti**: una data futura farebbe sembrare in
regola chi non lo è ancora.

## Il conto

Lo fa [`CreditiAggiornamento`](../src/app/Services/CreditiAggiornamento.php), e
lo usano in tre: la pagina, il riquadro della dashboard e il comando degli
avvisi. Ogni corso è un gradino in su il giorno della sua data e uno in giù il
giorno dopo l'ultimo in cui vale; fra un gradino e l'altro il saldo non cambia.

Dal conto escono:

- **il saldo di oggi**, e se è sotto quota da quando e quanti crediti mancano;
- **la prossima scopertura**: il primo giorno futuro in cui, senza altri corsi, il
  saldo scende sotto 40, e quanti crediti servono entro il giorno prima;
- **lo scadenziario**: ogni data futura in cui esce un corso, con il saldo che
  resta e quanti crediti nuovi servono **in tutto** per arrivarci coperti. Un
  corso fatto oggi vale cinque anni e copre tutte quelle date, quindi i numeri
  sono cumulativi.

## La pagina

Menu *Account → Aggiornamento CSP/CSE*, rotta `/aggiornamento`:

- lo stato di oggi, con la frase che dice cosa fare;
- la **linea del tempo**: il saldo giorno per giorno con la soglia dei 40
  (verde sopra, rosso sotto; da oggi in poi sbiadito, perché è la previsione
  senza altri corsi) e ogni corso come una barra lunga i cinque anni in cui vale
  (arancione se esce entro sei mesi, grigia se è già uscita). Parte da cinque
  anni fa; *Tutto lo storico* la allarga fino all'abilitazione;
- lo scadenziario e l'elenco dei corsi, con l'attestato da scaricare.

## Gli avvisi

| Dove | Quando |
|------|--------|
| Dashboard | Sotto quota, o una scopertura entro 180 giorni |
| Email e canali personali | A 180, 90, 30 giorni dalla scopertura e il giorno stesso |

Gli avvisi li manda `aggiornamento:avvisa`, **ogni giorno alle 8** dallo
scheduler. Ogni soglia parte una volta sola per quella data di scopertura
(`avvisi_aggiornamento`); se un corso nuovo sposta la scopertura più in là, gli
avvisi ripartono per la data nuova. Chi registra un corso con la scopertura fra
quaranta giorni riceve l'avviso dei novanta, non tre avvisi di fila.

Non passano dalla campanella: quella raccoglie i promemoria delle lavorazioni e
porta a un cantiere, e questo avviso un cantiere non ce l'ha.

```bash
docker compose exec app php artisan aggiornamento:avvisa --prova   # chi avviserebbe, senza mandare
```

## Dati e confini

| Tabella | Contenuto |
|---------|-----------|
| `corsi_aggiornamento` | abilitazione e corsi: `tipo`, `titolo`, `ente`, `data`, `crediti`, attestato |
| `avvisi_aggiornamento` | gli avvisi già mandati, uno per utente, data di scopertura e soglia |

- **Solo `user_id`, niente `organization_id`**: i titoli sono della persona. Se
  l'utente cambia organizzazione se li porta dietro senza che
  `SpostamentoUtente` debba saperlo.
- **Le rotte stanno sotto `profilo/aggiornamento`**, e il middleware `scrittura`
  le lascia passare anche a chi ha l'accesso in sola lettura: registrare i
  propri attestati non tocca i dati di nessuno.
- Un corso di un altro utente risponde **404**, non 403.
- **Gli attestati** stanno sul disco `public` in `attestati/` e si scaricano solo
  passando dal controller. Eliminare un corso li cancella; eliminare l'utente
  li cancella tutti (`User::booted()`), perché la foreign key si porta via le
  righe ma non i file.
- Niente export del cantiere né eliminazione del cantiere: non c'è un cantiere.

## Per accenderlo

Il modulo è nuovo e non è concesso a nessuno finché non lo si accende:

```bash
docker compose exec app php artisan org:moduli <slug> --attiva=aggiornamento
```

poi, dalla pagina *Utenti*, a ogni persona che coordina.
