# Pagamenti e passaggio di piano

*In sospeso: niente di quanto è descritto qui è ancora nel codice.* È il piano
di lavoro per far cambiare il piano di uno studio quando paga, senza che il
super amministratore lo cambi a mano dal pannello Organizzazioni.

La scelta del fornitore spetta a chi gestisce il servizio; le commissioni
citate sono indicative e vanno verificate sui siti dei fornitori prima di
decidere.

## Cosa c'è già

Il codice è pronto a ricevere i pagamenti, perché i limiti leggono solo la
colonna `piano` dell'organizzazione (vedi [multi-tenancy.md](multi-tenancy.md),
«Piani e iscrizione autonoma», e la decisione D71):

- `free` porta i limiti di [`config/piani.php`](../src/config/piani.php): un
  utente e due cantieri;
- `completo` non ne porta nessuno e comprende tutti i moduli. Piani a
  pagamento diversi (più utenti ma non infiniti, per esempio) si aggiungono
  con una riga nello stesso file;
- `attiva = false` sospende lo studio: nessuno entra, ma i dati restano.

Far funzionare i pagamenti vuol dire quindi soltanto **scrivere `piano` (e
all'occorrenza `attiva`) quando il fornitore dice che qualcosa è cambiato**.

## Lo schema

1. Nell'applicazione, un pulsante «Passa a Pro» per l'amministratore dello
   studio. Apre una pagina di pagamento **ospitata dal fornitore** (Stripe
   Checkout, il checkout di Paddle): i dati della carta non passano mai dal
   nostro server.
2. Il fornitore avvisa il server con una chiamata automatica (**webhook**) a
   ogni evento dell'abbonamento: pagamento riuscito, rinnovo, carta rifiutata,
   disdetta, fine dell'abbonamento.
3. Il server, ricevuto l'avviso, aggiorna lo studio:

   | Evento | Effetto |
   |--------|---------|
   | abbonamento attivato o rinnovato | `piano = 'completo'`, o il piano comprato |
   | pagamento non riuscito | nessun cambio subito: il fornitore ritenta per qualche giorno; si può avvisare l'amministratore |
   | abbonamento terminato (disdetta o tentativi esauriti) | `piano = 'free'` |

4. Una pagina «Abbonamento» dove l'amministratore cambia carta, scarica le
   ricevute e disdice. Entrambi i fornitori ne offrono una già fatta (il
   *Customer Portal* di Stripe, quella di Paddle): basta un link.

Per Laravel c'è un pacchetto ufficiale, **Cashier**, in due versioni (Stripe e
Paddle): tiene le tabelle degli abbonamenti, verifica la firma dei webhook e
li smista. Il soggetto che paga è l'**organizzazione**, non la persona: è a lei
che va il tratto `Billable`.

## Tornare al piano gratuito non distrugge niente

I limiti si controllano solo quando si **crea** un utente o un cantiere. Uno
studio che torna a `free` con cinque cantieri e tre utenti li tiene tutti e
continua a lavorarci; semplicemente non ne crea di nuovi finché non scende
sotto il limite o non torna a pagare. Questo caso è già coperto dal codice di
oggi e non richiede niente.

## Il fornitore e la fattura elettronica

Per un'attività italiana la scelta pesa soprattutto per la **fattura
elettronica**.

**Stripe.** Commissioni più basse. Ma il venditore resta chi gestisce il
servizio, e per ogni incasso va emessa una fattura elettronica attraverso lo
SdI. Serve quindi un collegamento con un servizio di fatturazione (Fatture in
Cloud, Aruba, …) attivato dallo stesso webhook del pagamento riuscito, e
l'IVA dei clienti esteri va gestita a parte.

**Paddle o Lemon Squeezy** (*merchant of record*). Fanno da rivenditore:
incassano, applicano l'IVA del paese del cliente e fatturano loro ai clienti.
Chi gestisce il servizio emette una sola fattura a loro per periodo.
Commissioni più alte, nell'ordine del 5% più 50 centesimi a transazione.

**Raccomandazione:** per partire da soli, **Paddle**, per non dover costruire
la fatturazione elettronica. Stripe conviene quando i volumi giustificano
quel collegamento.

## Cosa resta da costruire

- La scelta del fornitore e l'account.
- Cashier nella versione scelta, con l'organizzazione come soggetto che paga.
- La rotta del webhook, fuori dall'autenticazione e con la verifica della
  firma, che scrive `piano`.
- Il pulsante «Passa a Pro» e il link alla pagina dell'abbonamento, visibili
  solo all'amministratore dello studio e solo dove l'iscrizione è aperta.
- Una prova automatica che simuli gli avvisi del fornitore e controlli il
  piano risultante.
- Quando lo si fa: aggiornare D71 e questo documento, che smette di essere
  *in sospeso*.
