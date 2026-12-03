# Ospiti: un cantiere aperto a una persona di un altro studio

Un cantiere si può condividere con una persona di **un altro studio** sulla
stessa installazione. Quella persona è un **ospite**: lavora sul cantiere con
le capacità che le sono state date, e non vede niente altro dello studio che
ne è titolare.

È il primo passo della collaborazione fra studi descritta in
[collaborazione-fra-organizzazioni.md](collaborazione-fra-organizzazioni.md),
e la base su cui si costruirà l'accesso federato fra installazioni diverse.

## Come si usa

**Chi condivide** (il proprietario, chi amministra lo studio titolare, chi ha
la spunta «condividi») apre *Condividi cantiere* e, sotto i colleghi, trova
*Invita una persona di un altro studio*. Scrive l'email della persona e
sceglie se potrà modificare la pianificazione, la sicurezza, tutte e due o
nessuna delle due.

L'invito resta **in attesa** finché la persona non lo accetta, e si può
ritirare. Se l'email ha un account, la persona riceve un avviso sui suoi
canali (l'email c'è sempre).

**Chi riceve** trova l'invito in cima all'elenco dei suoi cantieri, con il nome
del cantiere, dello studio e di chi l'ha invitato. Se accetta, il cantiere entra
fra i suoi, segnato con il nome dello studio titolare. Nella pagina del cantiere
la testata dice «Cantiere di … · sei ospite».

L'ospite può sempre uscire da solo, dalla finestra della condivisione.

## Perché un invito e non una condivisione immediata

Fra colleghi si sceglie dall'elenco e la condivisione vale subito. Una persona
di un altro studio non sta in nessun elenco visibile, e non deve starci. Se una
condivisione per email valesse subito, la persona comparirebbe fra i membri con
il suo nome. Scrivere un indirizzo dopo l'altro diventerebbe allora un modo di
sapere chi usa il programma, e in quale studio.

Con l'invito chi condivide vede soltanto l'email che ha scritto, «in attesa»,
che l'account esista o no. La risposta del server è la stessa nei due casi.
Le uniche eccezioni non rivelano niente di nuovo:

- un collega del proprio studio: va condiviso dall'elenco, dove chi condivide lo
  vede già;
- una persona già dentro il cantiere: compare già fra i membri.

## Cosa può fare un ospite

| Può | Non può |
|-----|---------|
| Vedere il cantiere e tutto quello che contiene: note, cose da fare, verbali, Gantt, tavole, foto, documenti, PSC | Vedere gli altri cantieri dello studio titolare |
| Modificare pianificazione e sicurezza, se ha la capacità | Condividere il cantiere o invitare altri, qualunque spunta abbia |
| Scrivere note, cose da fare, verbali, caricare foto e documenti, come ogni membro | Diventare proprietario |
| Vedere le imprese, gli artigiani e i tecnici collegati al cantiere, e aprirne la scheda con i recapiti | Vedere il resto della rubrica dello studio, modificarne le schede, vederne le note interne |
| Uscire dal cantiere | Consultare la libreria di sicurezza dello studio titolare, prenderne voci o salvarci le sue |
| | Scegliere le figure del cantiere (direttore lavori, coordinatori, RUP) o collegare anagrafiche: si sceglierebbero dalla rubrica del suo studio, che lì non vale |

**L'amministratore di un altro studio, su un cantiere di cui è ospite, è un
ospite come gli altri.** Non cambia i permessi, non elimina, non vede quello che
il proprietario non gli ha aperto. È la regola più importante, e quella che il
codice di prima avrebbe sbagliato (vedi sotto, *amministraStudio*).

## Lo studio titolare

- **I dati restano suoi.** Quello che l'ospite scrive nel cantiere appartiene
  allo studio titolare. I file caricati contano nel suo spazio e i PDF escono
  con la sua intestazione.
- **Il registro attività è il suo.** Le operazioni dell'ospite nel cantiere
  finiscono nel registro dello studio titolare, che deve poter vedere chi ha
  toccato i suoi dati.
- **Uno studio sospeso** chiude i suoi cantieri anche agli ospiti.
- **Togliere un ospite** è come togliere un membro: *Revoca* nella finestra
  della condivisione.

## Export, eliminazione, spostamento

- **Export ZIP:** non cambia. Non contiene né i membri, ospiti compresi, né
  gli inviti in attesa: non sono contenuto del cantiere.
- **Eliminazione del cantiere:** gli inviti se ne vanno con il cantiere
  (`cascadeOnDelete`).
- **Spostamento di un utente** (vedi [spostare-un-utente.md](spostare-un-utente.md)):
  - sui cantieri che partono, gli ospiti di altri studi restano e si tolgono
    solo i colleghi che restano;
  - gli inviti in attesa fatti dai colleghi si ritirano, quelli fatti da chi
    parte partono con lui;
  - chi è ospite di un cantiere altrui resta ospite anche se cambia studio.

## L'informativa

L'informativa privacy dice che, per quello che l'ospite scrive in un cantiere
altrui, il titolare è lo studio del cantiere, e che fra i destinatari dei dati
ci sono le persone di altri studi invitate.

## Come è fatto

### Il varco nello scope

`OrganizationScope` tiene separati gli studi. I modelli che implementano
`ApertoAgliOspiti` lasciano passare anche le righe di un altro studio legate a
un cantiere a cui l'utente partecipa (`cantiere_user`). Ognuno dice da sé quali
righe con `righePerOspite()`:

- `Cantiere`: quelli a cui partecipa, se lo studio titolare è attivo;
- `Impresa`, `Artigiano`: quelle collegate a uno di quei cantieri;
- `Tecnico`: quelli collegati, e quelli che ne sono figure.

Gli altri modelli restano chiusi come prima. Le sottoquery stanno in
`App\Support\CantieriOspite`.

Passare lo scope vuol dire **poter essere caricati**, non poter essere visti o
modificati da chiunque. I controller continuano a chiedere `isVisibleTo` e le
capacità. Gli elenchi della rubrica restano dello studio:
`VisibileATuttaLOrganizzazione::scopeVisibiliA` filtra per studio.

### amministraStudio

`User::amministra()` dice se la persona è amministratore **del proprio
studio**. Finché lo scope teneva fuori ogni dato altrui bastava. Con l'ospite
non basta più: un amministratore di B, su un cantiere di A, risulterebbe
amministratore anche lì.

Dove si guarda un dato preciso si chiede quindi
`$utente->amministraStudio($dato->organization_id)`, o
`$entita->amministrataDa($utente)` sulle entità condivisibili. Chi aggiunge un
controllo nuovo su un dato usa quelli, e non `amministra()`.

`ospiteDi($organizzazione)` e `$entita->ospite($utente)` dicono se la persona
guarda da ospite.

### Gli inviti

La tabella `cantiere_inviti` contiene: cantiere, email in minuscolo, capacità e
chi ha invitato. Ce n'è al massimo uno per cantiere ed email. Le rotte sono in
`InvitoCantiereController`:

| Rotta | Chi |
|-------|-----|
| `GET/POST cantieri/{cantiere}/inviti`, `DELETE …/inviti/{invito}` | chi può condividere |
| `GET inviti` | chi li riceve: si cercano per la sua email |
| `POST inviti/{invito}/accetta`, `DELETE inviti/{invito}` | solo il destinatario; per gli altri 404 |

Un invito non porta mai la capacità «condividi».

### La risposta del cantiere

`GET cantieri/{id}` porta, oltre ai permessi di prima:

- `permessi.ospite`;
- `permessi.gestire`, cioè cambiare permessi e passare la proprietà;
- `permessi.condividere`;
- `studio`, il nome dello studio titolare per chi guarda da ospite;
- il nome dello studio su ogni membro che viene da fuori.

L'elenco dei cantieri porta `studio_ospite`. L'interfaccia usa questi campi e
non `auth.isAdmin`, che non sa di quale studio sia il cantiere.

## Le prove

`tests/Feature/OspitiTest.php`, insieme a quelle dell'isolamento (vedi
[prove-automatiche.md](prove-automatiche.md)). Le persone di B con cui gira la
prova dell'isolamento sono ospiti di un cantiere di A, quindi il varco non deve
far passare nient'altro di A. In più si controlla che:

- l'ospite apra ogni lettura del cantiere condiviso, prese dal router, con la
  proprietaria come termine di confronto;
- nessuna di quelle letture porti dati di A che stanno fuori dal cantiere;
- l'ospite ci lavori davvero (note, cose da fare, lavorazioni, foto, verbali,
  documenti);
- le cose dello studio titolare gli restino chiuse;
- l'invito non riveli se l'email ha un account, e lo veda e lo accetti solo
  chi lo riceve.

Al primo giro la prova ha trovato la libreria di sicurezza dello studio
titolare proposta all'ospite nel PSC.
