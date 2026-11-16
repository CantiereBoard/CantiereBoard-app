# Citazioni con @

In una nota, in una cosa da fare (titolo, descrizione, commenti) e nel
contenuto di un verbale si può citare chiunque stia nell'anagrafica del
cantiere scrivendo `@` e scegliendo dall'elenco. Rileggendo, la citazione è
evidenziata e un tocco apre la scheda con i recapiti, senza cambiare pagina.

## Chi si può citare

`GET cantieri/{cantiere}/citabili` ([`CitazioniController`](../src/app/Http/Controllers/CitazioniController.php)):

- imprese, artigiani e tecnici associati al cantiere;
- le figure (direttore dei lavori, CSP, CSE);
- i referenti delle anagrafiche — il capocantiere di un'impresa — che si citano
  per nome ma aprono la scheda della loro impresa, dove sono elencati con il
  telefono: è lì che i loro recapiti stanno, e una scheda per ciascuno sarebbe
  un secondo posto da tenere aggiornato;
- i contatti utili: quelli che puntano a un'anagrafica aprono quella, quelli con
  i dati propri una scheda loro (`GET contatti-cantiere/{contatto}/scheda`,
  nella stessa forma delle anagrafiche).

## Come sta scritta

`@[Mario Rossi](tecnico:12)` dentro il testo. Il nome viaggia insieme al
riferimento perché il testo resti leggibile dove la scheda non si apre e perché
una persona tolta dal cantiere non lasci un buco nella frase. Nel campo in cui si
scrive la citazione si vede così com'è: un campo di testo non sa mostrare
altro, e nasconderla vorrebbe dire non poterla correggere.

La forma sta in due posti che vanno cambiati insieme:
[`citazioni.js`](../src/resources/js/lib/citazioni.js) (`CITAZIONE`) e
[`Testo::CITAZIONE`](../src/app/Support/Testo.php).

- **A schermo** `spezzaConLink` riconosce le citazioni prima degli indirizzi, e
  sia `TestoConLink` sia `TestoFormattato` le mostrano con `Citazione.vue`.
  Il contenuto di un verbale si legge in un campo di testo anche a verbale
  chiuso: le persone citate si ripetono sotto, toccabili.
- **Sul server** — PDF del verbale, archivio esportato, estratti della ricerca —
  `Testo::citazioniInChiaro()` le riduce a «@Mario Rossi».

## La scrittura

La direttiva `v-citazioni="cantiereId"` si aggiunge a qualunque `<textarea>` o
`<input>`: una direttiva e non un componente, perché i campi sono tanti, ognuno
con il suo `v-model` e le sue scorciatoie. L'elenco compare sotto il campo (o
sopra, se sotto non c'è posto, come sul telefono con la tastiera aperta), si
filtra mentre si scrive senza badare ad accenti e maiuscole, e Invio o Tab
scelgono senza salvare il modulo. Una `@` attaccata a una parola
(«mario@studio.it») non apre niente.

## Spostando un utente

Le citazioni nei testi dei cantieri che partono puntano alle copie delle
anagrafiche: vedi `SpostamentoUtente::ripuntaCitazioni()`.
