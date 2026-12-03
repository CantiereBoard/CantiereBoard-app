# Collaborazione fra organizzazioni e fra installazioni (proposta in sospeso)

> **Stato: in sospeso.** Niente di quanto descritto qui è implementato. È
> l'analisi, scritta il 2026-12-03, di due domande:
>
> 1. due studi che usano **la stessa installazione** possono lavorare insieme
>    sullo stesso cantiere?
> 2. due studi con **due installazioni separate**, ognuna sul proprio server,
>    possono farlo?
>
> La raccomandazione è in fondo. Le domande ancora aperte sono elencate prima
> della raccomandazione.

## Com'è oggi

Un cantiere si condivide **persona per persona, e solo con i colleghi dello
stesso studio**.
[`ManagesEntitySharing`](../src/app/Http/Controllers/Concerns/ManagesEntitySharing.php)
accetta come destinatario soltanto un utente della stessa organizzazione. Il
messaggio d'errore dice «Si condivide solo con i colleghi dello stesso studio».
Il controllo è voluto: prima bastava conoscere un id, che è sequenziale, per
mandare a uno sconosciuto di un altro studio nome e indirizzo del cantiere. Sotto
c'è comunque lo scope globale `OrganizationScope` (vedi
[multi-tenancy.md](multi-tenancy.md)), che nasconde a chiunque ogni riga di
un'altra organizzazione.

Fra due installazioni non esiste nessun canale: ognuna non sa che l'altra
esiste.

### Il ripiego che c'è già, e perché non va

Lo studio A può creare un account **dentro la propria organizzazione** alla
persona dello studio B, e condividerle il cantiere. Funziona subito, ma quella
persona diventa a tutti gli effetti un membro dello studio A:

- vede **tutta la rubrica dello studio A**: imprese, artigiani, tecnici e i loro
  documenti. La rubrica è dell'organizzazione e non del cantiere (vedi
  [ruoli-e-permessi.md](ruoli-e-permessi.md));
- se è editor, quella rubrica la può anche **modificare**;
- compare fra gli utenti dello studio A, nei suggerimenti delle citazioni, nei
  menu di condivisione.

Per un collaboratore esterno di passaggio è molto più di quanto serva.

## 1. Due organizzazioni sulla stessa installazione: l'ospite

Il pezzo che manca è un **ospite**: un utente dell'organizzazione B a cui
l'organizzazione A condivide un cantiere. Vede quel cantiere e lo modifica
secondo le capacità che gli sono state date, ma non vede niente altro dello
studio A.

### Cosa va toccato

- **La condivisione.** `ManagesEntitySharing` deve accettare un destinatario di
  un'altra organizzazione, ma non scegliendolo da un elenco: l'elenco degli
  utenti degli altri studi non lo deve vedere nessuno. Si condivide **scrivendo
  l'email esatta**, e la risposta non deve rivelare se quell'email esiste.
- **Lo scope.** `OrganizationScope` deve lasciar passare, per i soli cantieri,
  quelli che l'utente ha in `cantiere_user` anche se sono di un'altra
  organizzazione. È il punto delicato: è la barriera che oggi tiene separati i
  clienti, e l'eccezione va scritta stretta e coperta da test.
- **Le figlie del cantiere** (note, cose da fare, disegni, foto, verbali, Gantt,
  documenti del cantiere) passano già dal cantiere, quindi seguono da sole.
- **La rubrica.** Le imprese, gli artigiani e i tecnici collegati al cantiere
  sono dello studio A. L'ospite li deve vedere **in quanto collegati al
  cantiere** (nome, recapiti, documenti richiesti in cantiere), ma non deve
  vedere il resto della rubrica né modificarla.
- **Dashboard, ricerca globale, calendario, scadenze.** Ognuno fa le sue query,
  e ognuno va controllato: il cantiere ospite deve comparire, il resto dello
  studio A no.
- **Intestazione e quota.** I PDF del cantiere portano l'intestazione dello
  studio A, che ne è il titolare. I file caricati dall'ospite contano nello
  spazio dello studio A, perché stanno nel suo cantiere.
- **Registro attività.** Le operazioni dell'ospite vanno nel registro dello
  studio A, che è il titolare dei dati che vengono toccati.
- **Export ZIP, eliminazione del cantiere, spostamento di un utente.** Vanno
  aggiornati, come per ogni funzione nuova (vedi
  [spostare-un-utente.md](spostare-un-utente.md)). Per esempio, spostando
  l'ospite in un'altra organizzazione la condivisione deve restare.
- **Informativa.** Lo studio A diventa titolare anche dei dati che l'ospite
  inserisce nel suo cantiere: va detto.

**Stima:** lavoro medio-grande. Il grosso non è scrivere l'eccezione, è passare
in rassegna ogni query che oggi si appoggia allo scope senza pensarci.

## 2. Due installazioni separate

### 2a. Sola lettura: c'è già

Il **collegamento pubblico** del cantiere e il **feed `.ics`** del Gantt danno
all'altro studio un cantiere sempre aggiornato, senza account. Non si può
modificare niente, e si vede solo quello che lo studio A sceglie di pubblicare.

### 2b. Consegna una tantum: manca solo l'importazione

L'**esportazione ZIP** del cantiere c'è già. Con un'importazione sull'altra
installazione, un cantiere passerebbe da un server all'altro. È un
trasferimento e non una condivisione: dopo, le due copie vanno ognuna per conto
suo. Serve per passare la mano (fine incarico, cambio di studio), non per
lavorare insieme.

### 2c. Accesso federato: si lavora sull'installazione dell'altro

È la variante proposta il 2026-12-03, ed è **percorribile**. Il cantiere resta
in un posto solo, l'installazione A, e non viene né copiato né spostato. Le
persone dell'installazione B ci entrano **con il proprio account di B**: A si
fida di B per sapere chi sono.

È lo stesso meccanismo di «Accedi con Google», solo che il fornitore
dell'identità è l'installazione B.

#### Come funziona

1. **Il patto fra le due installazioni.** Una volta sola, l'amministratore di A
   registra B come installazione di fiducia: il suo indirizzo e la sua chiave
   pubblica, letta da un indirizzo noto di B (`/.well-known/…`). B fa lo stesso
   con A. Il patto si revoca da una parte o dall'altra in qualunque momento.
2. **La condivisione.** Il proprietario del cantiere su A lo condivide con
   `mario.rossi@studio-b.it` **su B**, cioè con un'identità remota (email più
   installazione) e le capacità di sempre. A avvisa B, con una chiamata firmata
   da server a server, che Mario ha un cantiere su A.
3. **La lista di Mario.** Su B, fra i suoi cantieri, Mario trova una sezione
   *Cantieri su altre installazioni*, con il nome del cantiere, lo studio A e un
   collegamento.
4. **L'ingresso.** Mario clicca. Il browser va su A, A lo rimanda a B a chiedere
   chi è, B (dove Mario è già dentro) risponde con un'attestazione firmata e di
   breve durata, e A verifica la firma con la chiave del patto. A quel punto A
   crea o aggiorna un **account ospite** legato a quell'identità remota (vedi il
   punto 1), con un accesso normale. È OpenID Connect, con B nel ruolo di
   fornitore dell'identità e A in quello di chi la riceve.
5. **Il lavoro.** Mario lavora **nell'interfaccia di A**, nella stessa scheda o
   in una nuova, con tutte le funzioni di A. Ogni modifica è scritta
   direttamente nel database di A. Di quel cantiere B non ha nessuna copia.

#### Perché questa forma e non le altre

- **Nessun allineamento fra versioni.** L'interfaccia che Mario usa è quella di
  A, insieme alle API di A. Le due installazioni possono stare su versioni
  diverse del programma: devono essere d'accordo solo sul piccolo protocollo
  di ingresso, che si tiene stabile e si numera.
- **Nessun conflitto.** C'è una copia sola, quindi non c'è niente da fondere.
- **La revoca è immediata.** Se B disattiva Mario, Mario non ottiene più
  attestazioni nuove. Se A toglie la condivisione o il patto, Mario non entra
  più. Gli accessi già aperti su A scadono come tutti gli altri, e A può
  chiedere a B un'attestazione nuova a ogni accesso.

#### Cosa costa

- **Prerequisito: l'ospite del punto 1.** Senza, l'utente federato
  diventerebbe un membro dello studio A e vedrebbe tutta la rubrica. Buona parte
  del lavoro, quindi, è quella del punto 1.
- **Il protocollo:** le due chiavi, gli indirizzi noti, l'attestazione firmata,
  l'avviso da server a server, la pagina dei patti per l'amministratore. In
  Laravel sono un pacchetto JWT e pochi controller. Servirsi di Passport come
  fornitore OpenID completo è possibile, ma porta più di quanto serva.
- **Le notifiche.** I promemoria del cantiere partono da A. A conosce l'email di
  Mario, quindi la posta funziona. Telegram, ntfy e le notifiche push di B no,
  perché i canali li ha configurati su B. Si possono configurare anche su A,
  oppure B può esporre un indirizzo per ricevere le notifiche da inoltrare.
- **Privacy.** A tratta nome ed email delle persone di B, e i due studi devono
  avere un accordo su questo. L'informativa di A deve dirlo.
- **Sicurezza.** Un'installazione di fiducia compromessa può attestare chi
  vuole, ma solo per i cantieri condivisi con le sue identità: il danno resta
  confinato lì, e il patto si revoca con un clic.

**Stima:** il punto 1, più un lavoro medio per il protocollo e le pagine dei
patti.

### 2d. Scartate

- **Sincronizzare due copie dello stesso cantiere.** Ogni installazione terrebbe
  la propria copia e le modifiche viaggerebbero fra le due. Bisognerebbe fondere
  le modifiche concorrenti su note, Gantt, appunti sulle tavole e verbali, e
  copiare i file in tutte e due le direzioni. Sono mesi di lavoro per un
  risultato fragile, che il 2c ottiene senza copie.
- **L'interfaccia di B che chiama le API di A.** Legherebbe le due installazioni
  alla stessa versione del programma, perché ogni cambiamento alle API di A
  romperebbe B. In più costringerebbe il browser su B a tenere credenziali di
  A. Con il 2c si va su A e basta.

## Domande aperte

- L'ospite può **modificare** le anagrafiche collegate al suo cantiere (per
  esempio il telefono di un'impresa), o solo vederle?
- Un ospite può condividere il cantiere a sua volta? La proposta è di no,
  qualunque capacità gli sia stata data.
- Su un'installazione con un solo studio (il self-hosted classico) l'ospite ha
  senso solo con la federazione: le installazioni di quel tipo vanno contate
  prima di investire nel 2c.

## Raccomandazione

0. **Prima ancora, le prove automatiche dell'isolamento.** L'ospite apre
   un'eccezione in `OrganizationScope`, cioè nella barriera che tiene separati
   gli studi, e tocca una sessantina di controller che oggi si appoggiano allo
   scope senza pensarci. Il repository non ha prove automatiche (al
   2026-12-03 non esiste `tests/`): senza, una query dimenticata che mostra a
   uno studio i dati di un altro non la vede nessuno, finché non la vede un
   cliente. Servono prima delle prove che per ogni rotta del cantiere e della
   rubrica controllino che un utente di un altro studio riceva 403 o 404, da
   tenere verdi prima e dopo ogni passo che segue.
1. **Poi l'ospite sulla stessa installazione** (punto 1). Risolve il caso SaaS
   da solo, ed è il prerequisito di tutto il resto.
2. **Poi, se c'è richiesta, l'accesso federato** (2c) sopra l'ospite.
3. **L'importazione ZIP** (2b) è indipendente, e utile per conto suo quando un
   cantiere cambia di mano.
4. **Mai la sincronizzazione** (2d).
