# Email in ingresso (proposta in sospeso)

> **Stato: in sospeso.** Niente di quanto descritto qui è implementato. È
> l'analisi delle possibilità per collegare la posta a CantiereBoard, con una
> raccomandazione, scritta il 2026-11-26 e messa da parte. Due domande restano
> aperte prima di partire: quale client di posta si usa nello studio (Outlook,
> Gmail, Thunderbird, telefono) e se la PEC interessa.

## Il punto di partenza

L'**invio** c'è già: SMTP configurato nel `.env`, i Mailable in `app/Mail`
(verbali, promemoria, accessi), il canale email delle notifiche (vedi
[promemoria-e-notifiche.md](promemoria-e-notifiche.md) e le decisioni D34 e
seguenti in [decisioni.md](decisioni.md)).

Manca del tutto la **ricezione**. Ci sono però già i pezzi su cui appoggiarla:

- `Allegato`, polimorfo, che porta file su note, cose da fare, commenti, punti
  delle tavole e cantiere;
- `IndirizzoEmail` sulle anagrafiche (imprese, artigiani, tecnici), utile per
  riconoscere chi ha scritto;
- lo **scheduler** (`bcse_scheduler`), che gira sempre e può andare a prendere
  la posta da sé.

L'idea guida: la mail non va trattata come un client di posta dentro
CantiereBoard, ma come un **documento di cantiere da collegare** a note, cose
da fare e lavorazioni.

## Le possibilità tecniche

### 1. Caricamento a mano del file della mail (.eml / .msg)

Si trascina la mail dal client su una nota o su una cosa da fare. Thunderbird e
Apple Mail producono un `.eml` trascinando, Outlook un `.msg`, Gmail ha
«Scarica messaggio». CantiereBoard legge il file e ne salva mittente,
destinatari, data, oggetto, testo e allegati.

- **Pro:** nessun servizio esterno, nessuna credenziale, nessuna porta aperta.
  Pochi giorni di lavoro.
- **Contro:** è un gesto manuale, e dal telefono è scomodo.

### 2. Casella dedicata letta dallo scheduler via IMAP

Una casella come `cantieri@studio.it`, con un indirizzo per cantiere ricavato
dal "+": `cantieri+via-roma-12@studio.it`. Chi vuole archiviare una mail la
inoltra lì o la mette in copia nascosta. Ogni pochi minuti lo scheduler legge
la casella, assegna la mail al cantiere e la mette in uno **smistamento** dove
si decide a cosa collegarla.

- **Pro:** funziona da qualsiasi client e dal telefono. Basta una casella IMAP
  normale, anche una **PEC**. Non apre porte in ingresso, perché è il server ad
  andare a prendere la posta, e si sposa con lo scheduler che c'è già.
- **Contro:** bisogna decidere chi è autorizzato a scriverci (spam, estranei) e
  configurare una casella per ogni studio.

### 3. Servizio di ricezione con webhook (Postmark, Mailgun, Cloudflare Email Routing)

Come la 2, ma la posta la riceve il fornitore, che poi la passa
all'applicazione chiamando un indirizzo.

- **Contro:** dipende da un servizio esterno e richiede un endpoint pubblico
  raggiungibile. Rispetto alla 2 non porta niente che serva qui.

### 4. Collegamento alla casella personale (Gmail API / Microsoft Graph, OAuth)

Si cerca nella propria posta da dentro CantiereBoard e si collegano le
conversazioni.

- **Contro:** è di gran lunga la più costosa. Per leggere la posta, Google
  chiede all'app una verifica di sicurezza a pagamento. Servono token da
  gestire per ogni utente, e l'app vedrebbe *tutta* la posta, non solo quella
  di cantiere, con le conseguenze sulla privacy che ne seguono.
  **Sconsigliata.**

## Raccomandazione

### Il modello dati prima di tutto

Una mail diventa un oggetto a sé, `MessaggioEmail`, legato al cantiere, che
conserva:

- l'**originale `.eml` intatto**;
- mittente, destinatari, data, oggetto;
- il testo;
- gli allegati, come `Allegato`.

Si collega **a più cose insieme** con una tabella ponte polimorfa: nota, cosa
da fare, lavorazione, verbale. Una stessa mail spesso riguarda due o tre cose,
e copiarla in ciascuna sarebbe un errore.

Due azioni rapide:

- «crea una cosa da fare da questa mail», con l'oggetto come titolo e il testo
  come descrizione;
- «allega a…».

### Due fasi

1. **Caricamento a mano (possibilità 1).** Mette alla prova il modello dati sul
   campo e vale già da solo.
2. **Casella dedicata via IMAP (possibilità 2)**, con gli indirizzi "+" per
   cantiere e lo smistamento.

Un'idea da verificare per la seconda fase: una mail che risponde a un'altra già
archiviata potrebbe agganciarsi da sola alla stessa conversazione, perché porta
negli header il riferimento a quella a cui risponde (`Message-ID`,
`In-Reply-To`, `References`). Una cosa da fare raccoglierebbe così l'intero
scambio con l'impresa.

## Dettagli tecnici

- **Librerie PHP:**
  - `zbateson/mail-mime-parser` per leggere i `.eml`;
  - `hfig/mapi` per i `.msg` di Outlook;
  - `webklex/php-imap` per la casella. È PHP puro: l'estensione `imap` è
    uscita dal core con PHP 8.4, ed è meglio non dipenderne.
- **Sicurezza:**
  - l'HTML delle mail va ripulito o mostrato in un iframe isolato: è un rischio
    XSS concreto, e va tenuto d'accordo con la CSP;
  - i doppioni si scartano col `Message-ID`;
  - nella casella dedicata si accettano solo mittenti che sono utenti
    dell'organizzazione.
- **PEC:** per i cantieri conta parecchio. Una PEC arriva come busta, con dentro
  `postacert.eml` (il messaggio) e `daticert.xml` (i dati di certificazione).
  Va conservato l'originale intatto, perché ha valore probatorio, e si possono
  riconoscere le ricevute di accettazione e di consegna.
- **Le regole del progetto per ogni funzione nuova:** le mail vanno incluse
  nell'export ZIP del cantiere, nella sua cancellazione (file compresi) e in
  `SpostamentoUtente` (vedi [spostare-un-utente.md](spostare-un-utente.md)).
- **Multi-organizzazione:** la casella IMAP si configura per organizzazione,
  come il testo delle mail dei verbali (vedi
  [multi-tenancy.md](multi-tenancy.md)).
