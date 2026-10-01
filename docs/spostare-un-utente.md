# Spostare un utente in un'altra organizzazione

L'organizzazione di un utente **non si cambia dall'interfaccia**. Si usa un
comando da console, riservato a chi amministra l'installazione:

```bash
# 1. il piano: mostra cosa succederebbe e non scrive niente
docker compose exec app php artisan utente:sposta marco@studio.it --verso=studio-rossi

# 2. l'esecuzione, dopo aver letto il piano
docker compose exec app php artisan utente:sposta marco@studio.it --verso=studio-rossi --esegui
```

`--verso` è lo slug dell'organizzazione di destinazione, quello che compare
nella colonna *Identificativo* della pagina Organizzazioni.

## Perché un comando e non un campo nella scheda utente

Cambiare `organization_id` all'utente non basta: cantieri, anagrafiche e
configurazione **appartengono all'organizzazione**, non a chi li ha creati. Il
comando decide per ognuno se parte, se resta o se si sdoppia, e lo scrive prima
di farlo. È un'operazione rara, tocca due organizzazioni insieme e non si annulla
con un clic.

## Cosa succede

| Cosa | Regola |
|------|--------|
| Cantieri | Partono quelli di cui l'utente è proprietario. Quelli condivisi da altri restano, e lui li perde. |
| Condivisioni | Sui cantieri che partono si tolgono quelle con chi resta. |
| Imprese, artigiani, tecnici | Si portano quelli usati dai cantieri che partono, più la rubrica dell'utente. **Si spostano** se di là non servono più a nessuno, **si copiano** se li usa ancora un cantiere che resta o un collega. |
| Documenti, email e referenti di un'anagrafica copiata | Si copiano anche loro, file compreso. |
| Tecnici | Un collega che resta si copia come esterno. Il tecnico che è l'utente stesso lo segue. |
| Tipi di documento, mansioni, etichette | Si abbinano per nome a quelli della destinazione; quelli che mancano si creano. |
| Promemoria non ancora inviati scritti da colleghi | Passano all'utente. |
| Cose da fare aperte assegnate a chi resta | Tornano senza incaricato. |
| Moduli | L'utente tiene solo quelli del piano della destinazione. |
| Registro attività, notifiche già recapitate | Restano dove sono. |
| Contatti utili del cantiere | Seguono il cantiere. Quelli che puntano a un'impresa, un artigiano o un tecnico vengono ripuntati alla copia come le lavorazioni. |
| Corsi di aggiornamento e attestati | Seguono l'utente da soli: sono suoi e non dello studio, e la tabella ha solo `user_id`. Se la destinazione non ha il modulo `aggiornamento` restano lì, invisibili, finché non glielo concede. |

Tutto avviene in una transazione: un errore a metà non sposta niente e cancella
i file già copiati. Le regole per esteso, con il perché di ognuna, sono in
`src/app/Services/SpostamentoUtente.php`.

## Quando si aggiunge una funzione

Lo spostamento conosce **a memoria** le tabelle che collegano un cantiere alle
anagrafiche, agli utenti e alla configurazione dell'organizzazione. Una tabella
nuova che non conosce viene spostata a metà, o per niente, **senza nessun
errore**: lo si scopre quando l'utente spostato apre un cantiere e manca qualcosa.

Aggiornare `SpostamentoUtente` quando la funzione nuova aggiunge:

- una tabella con `organization_id` (configurazione di un'organizzazione, come i
  tipi di documento): va abbinata per nome o creata nella destinazione;
- una colonna che punta a un'impresa, un artigiano o un tecnico, anche
  polimorfa (`*_type` / `*_id`): va ripuntata alla copia — o, se sono righe
  che appartengono all'anagrafica come email e referenti, copiata con lei;
- una colonna che punta a un utente con un effetto — riceve avvisi, è
  incaricato di qualcosa: va decisa per chi resta indietro;
- file su disco legati a un'anagrafica e non a un cantiere: vanno copiati.

Le tabelle figlie di un cantiere (diagrammi, verbali, disegni, note…) seguono il
cantiere da sole e non chiedono niente, finché non puntano a una delle cose
sopra.

È lo stesso genere di promemoria che vale per l'esportazione e l'eliminazione del
cantiere (`EsportazioneCantiere`, `EliminazioneCantiere`): tre posti che nessuno
guarda mentre scrive una funzione, e che si scoprono rotti mesi dopo.
