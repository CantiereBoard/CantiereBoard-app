# La mia giornata

Il modulo `giornata` è il foglio dell'agenda di un giorno, ora per ora. La
dashboard risponde a «cosa c'è da fare»; questa pagina risponde a «quando lo
faccio».

## Cosa c'è sul foglio

Tre strati, dal basso:

| Strato | Da dove viene | Si tocca? |
|---|---|---|
| Lavorazioni del giorno | i Gantt a date reali dei cantieri che si vedono, con le stesse regole del calendario della dashboard: pause escluse, **cantieri spenti esclusi** | no: bande a tutta altezza, in trasparenza |
| Eventi dei calendari personali | gli indirizzi iCal a cui l'utente si è iscritto | no, ma un clic li copia in agenda |
| Impegni | scritti dall'utente | sì: si trascinano, si allungano dal bordo basso, si aprono con un clic |

Gli impegni occupano la parte sinistra del foglio e lasciano scoperta la destra,
dove si legge il testo degli eventi che c'erano già.

Le ore del foglio le sceglie ognuno nelle **Impostazioni** (predefinite 8–19).
Un impegno fuori da quelle ore allarga il foglio; un evento dei calendari no —
finisce nell'elenco «fuori orario» sotto il foglio.

**Svuota il foglio** cancella tutti gli impegni di quel giorno, e niente altro:
telefonate, cose da fare, scadenze e calendari restano come sono.

## Le telefonate

Una telefonata non è un impegno: dura pochi minuti e spesso un'ora non ce l'ha
— «richiamare il geometra» si fa quando capita. Per questo ha una tabella sua
(`telefonate_giornata`) e un riquadro suo, di lato sopra le proposte:

- **chi chiamare** (obbligatorio), **numero**, **ora facoltativa**, note e la
  spunta di fatta. Il numero è un link `tel:`: dal telefono si chiama con un
  tocco.
- L'elenco mette prima quelle da fare con l'ora, in ordine, poi quelle «quando
  capita», poi le fatte. Una telefonata la cui ora è passata, o rimasta in un
  giorno passato, si segna in rosso.
- Quelle con l'ora lasciano sul foglio un **segno ☎** al bordo destro, all'ora
  giusta, senza occupare un tratto di giornata; un'ora fuori dal foglio lo
  allarga come farebbe un impegno.
- Una proposta trascinata sul riquadro apre il pannello di una telefonata già
  intestata (e legata al cantiere, se ne ha uno): il numero e l'ora li sa chi
  chiama.
- Come gli impegni si rimandano al giorno dopo, o a oggi da un giorno passato.

## Le proposte

Il pannello di lato non le calcola da sé: le prende da `GET /api/mia-dashboard`,
che già sceglie le cose da fare di competenza, non rinviate, dei cantieri accesi.
Due elenchi con le stesse regole scritte due volte prima o poi direbbero cose
diverse. La chiede con `?riquadri=da_fare,documenti,promemoria,lavorazioni,da_programmare,aggiornamento`,
così il calendario della settimana, che qui non serve, non si calcola; e non la
aspetta per disegnare il foglio: le proposte arrivano quando arrivano.

- **Cose da fare**: quelle di studio, alte, medie e basse.
- **Personali**, con il modulo `cose_personali`: le aperte fra le mie cose da
  fare e le attività degli elenchi di Nextcloud collegati, lette dalle rotte di
  quel modulo e non dalla dashboard (vedi [cose-personali.md](cose-personali.md)).
- **Scadenze**: documenti scaduti o in scadenza, promemoria (quelli di oggi
  vanno alla loro ora), lavorazioni in ritardo e da programmare, crediti di
  aggiornamento.
- **In cantiere**: le lavorazioni del giorno.
- **Calendari**: gli eventi del giorno.

Si trascinano sul foglio all'ora voluta, o con «+» vanno nel primo posto libero
da adesso in poi. Una voce già in agenda quel giorno si spegne con una ✓.

L'impegno tiene `origine` e `origine_id` come appunto di dov'è nato, senza
foreign key: chiudere la cosa da fare non tocca l'agenda di stamattina.

## I calendari personali

Si aggiungono dalle Impostazioni con l'indirizzo iCal **privato** del servizio
(Google: *Indirizzo segreto in formato iCal*; Outlook: *Pubblica un calendario →
ICS*; iCloud: calendario pubblico; Nextcloud: *Condividi link → Copia link di
sottoscrizione*). `webcal://` vale `https://`.

Nextcloud propone anche l'indirizzo CalDAV (`/remote.php/dav/calendars/…`),
che chiede utente e password: non si accetta, e l'errore spiega dove trovare il
link giusto. La pagina pubblica `/apps/calendar/p/TOKEN` e `public-calendars/TOKEN`
senza `?export` si convertono da sole nell'indirizzo del file .ics. Il Nextcloud
deve essere raggiungibile da Internet: uno in rete locale (IP privato) viene
rifiutato come ogni host interno.

- Li legge il server, non il browser: CORS non lo permetterebbe, e l'indirizzo
  sarebbe in chiaro nella pagina. L'indirizzo è **cifrato** nel database
  (cast `encrypted`) e al browser torna solo l'host.
- Ogni lettura passa da `IndirizzoEsterno` come i canali ntfy: solo host
  pubblici, IP fissati per la connessione, redirect seguiti a mano e
  ricontrollati. Al massimo 5 MB, 10 secondi, 10 calendari per persona.
- Ricorrenze, eccezioni e fusi orari li scioglie `sabre/vobject`.
- Gli eventi della settimana restano in cache 15 minuti per calendario; un
  errore 5 minuti, perché un calendario che non risponde non faccia aspettare
  ogni apertura della pagina. «Rileggi» svuota la cache.
- Gli eventi si chiedono a parte, con `GET profilo/giornata/eventi?data=`: a
  cache scaduta il server li scarica da fuori, e un calendario lento non deve
  tenere fermo il foglio. La pagina disegna impegni e telefonate subito e ci
  mette sotto gli eventi quando arrivano.
- L'ultimo errore resta scritto sul calendario e si vede nelle Impostazioni e
  sotto il foglio.

## Di chi è

Tutto è della persona: le tabelle `impegni_giornata` e `calendari_personali`
(e `telefonate_giornata`) hanno solo `user_id`, come i corsi di aggiornamento. Le rotte stanno sotto
`profilo/giornata`, e quindi le scrive anche chi ha la sola lettura.

- **Esportazione del cantiere**: niente, di proposito. L'agenda è personale e
  non fa parte del fascicolo che si consegna al committente.
- **Eliminazione del cantiere**: nessun file; impegni e telefonate legati al
  cantiere restano con `cantiere_id` a null.
- **Spostamento di un utente**: impegni, telefonate e calendari lo seguono;
  impegni e telefonate legati a un cantiere che resta perdono il legame
  (`SpostamentoUtente`).
