# Documentazione di CantiereBoard

**L'ERP per i tuoi cantieri.**

CantiereBoard è una piattaforma gestionale **modulare** e **multi-organizzazione**:
un solo portale, un solo accesso, e per ogni utente si decide quali moduli sono
attivi.

Questa cartella è la documentazione di progetto. Viene aggiornata insieme al
codice: se una pagina descrive qualcosa che il codice non fa più, è un bug della
documentazione da correggere nello stesso commit.

## Indice

| Documento | Contenuto |
|-----------|-----------|
| [architettura.md](architettura.md) | Come è fatto il sistema: stack, livelli, il confine fra base e moduli |
| [moduli.md](moduli.md) | Come funzionano i moduli e come se ne aggiunge uno |
| [accessi.md](accessi.md) | Inviti, recupero password, gestione delle organizzazioni |
| [ruoli-e-permessi.md](ruoli-e-permessi.md) | I quattro ruoli globali e come si compongono con la condivisione per entità |
| [multi-tenancy.md](multi-tenancy.md) | Le organizzazioni, l'isolamento dei dati, il provisioning |
| [pagamenti.md](pagamenti.md) | *In sospeso:* far cambiare il piano di uno studio quando paga. Lo schema, Stripe o Paddle, la fattura elettronica |
| [primi-passi-per-fornire-il-servizio.md](primi-passi-per-fornire-il-servizio.md) | Riepilogo per offrire il servizio: cosa è fatto (iscrizione, piano gratuito), i passi in ordine fino ai pagamenti, i punti aperti |
| [spostare-un-utente.md](spostare-un-utente.md) | Spostare un utente in un'altra organizzazione con i suoi cantieri, e cosa aggiornare quando si aggiunge una funzione |
| [promemoria-e-notifiche.md](promemoria-e-notifiche.md) | Promemoria, campanella, canali di notifica (ntfy, Telegram) e feed `.ics` |
| [disegni.md](disegni.md) | Il modulo disegni: da DWG a DXF, le planimetrie PDF, i livelli, i limiti del visualizzatore |
| [fotografie.md](fotografie.md) | Le foto sui punti delle tavole, le etichette e la cronologia di tutte le foto del cantiere |
| [verbali.md](verbali.md) | Le specie di verbale, i provvedimenti del CSE, le foto numerate, i punti dalle note, il testo della mail |
| [psc.md](psc.md) | Il modulo PSC e fascicolo: catalogo, libreria dello studio e piano del cantiere, schede II-2, revisioni congelate, PDF e Word |
| [segnalazioni.md](segnalazioni.md) | Le segnalazioni degli utenti e il Redmine che le gestisce: installazione, giro dei ticket, risposte per mail |
| [citazioni.md](citazioni.md) | Le citazioni con @ in note, cose da fare e verbali: chi si cita, come sta scritta, dove si legge |
| [cose-personali.md](cose-personali.md) | Le mie cose da fare: l'elenco personale fuori dai cantieri e gli elenchi di Nextcloud o di un altro server CalDAV, letti e spuntati sul server |
| [aggiornamento.md](aggiornamento.md) | I crediti di aggiornamento del CSP/CSE: la finestra di cinque anni, la linea del tempo, gli avvisi |
| [email-in-ingresso.md](email-in-ingresso.md) | *In sospeso:* le possibilità per ricevere la posta e collegarla a note e cose da fare, con la raccomandazione |
| [collaborazione-fra-organizzazioni.md](collaborazione-fra-organizzazioni.md) | Condividere un cantiere con un altro studio: l'ospite sulla stessa installazione è fatto, l'accesso federato fra installazioni diverse è *in sospeso* |
| [ospiti.md](ospiti.md) | L'ospite: un cantiere aperto, su invito, a una persona di un altro studio. Cosa può fare, come è fatto il varco nello scope, `amministraStudio`, le prove |
| [port-buntgant.md](port-buntgant.md) | Il port di BuntGant nel modulo pianificazione: mappatura, stato, cosa manca |
| [spazio.md](spazio.md) | Le foto ridotte al caricamento, i contatori dello spazio e le quote di studio e persone |
| [demo.md](demo.md) | La demo pubblica: cosa contiene, cosa blocca, il ripristino notturno, come installarla accanto alla produzione, statistiche e blocco degli abusi |
| [bunt.md](bunt.md) | Le due installazioni: bunt (l'istanza di oggi, che segue `main`) e app (nuova, che segue `stabile`). Cambio di dominio, disco suo per bunt, installazione di app, rilasci |
| [prove-automatiche.md](prove-automatiche.md) | Le prove automatiche: come si lanciano, il database a parte, la prova dell'isolamento fra studi e cosa fare quando fallisce |
| [traduzioni.md](traduzioni.md) | Le lingue dell'interfaccia: come si traduce, come si aggiunge una lingua, cosa è già tradotto |
| [operazioni.md](operazioni.md) | Comandi quotidiani: avvio, migrazioni, build, amministratori |
| [decisioni.md](decisioni.md) | Log delle decisioni architetturali e il perché di ognuna |
| [../LICENSING.md](../LICENSING.md) | Doppia licenza AGPL-3.0 + commerciale, e come è predisposto il SaaS |
| [../CONTRIBUTING.md](../CONTRIBUTING.md) | Ambiente di sviluppo, convenzioni, CLA |

## Il concetto in una pagina

Il sistema ha **due livelli**.

**La base** contiene ciò che non appartiene a nessun modulo: accesso, utenti,
organizzazioni e le **anagrafiche condivise** — cantieri, imprese, artigiani.
È sempre presente e non è disattivabile.

**I moduli** sono i modi diversi di guardare le stesse anagrafiche:

- *Sicurezza cantieri* guarda il cantiere dal lato documentale: cosa serve,
  cosa manca, cosa scade, i verbali di sopralluogo.
- *Pianificazione e Gantt* guarda lo stesso cantiere dal lato temporale: quali
  lavorazioni, in che ordine, assegnate a quale impresa o artigiano.

Un utente con entrambi i moduli registra **un solo** cantiere, con le sue
imprese e i suoi artigiani, e ci lavora da tutti e due i lati. È questa la
ragione per cui le anagrafiche stanno nella base e non dentro un modulo: se il
cantiere appartenesse a *sicurezza*, spegnere quel modulo lo farebbe sparire
anche a chi usa solo la pianificazione.

```
                        ┌──────────────────────────────┐
                        │      ANAGRAFICHE (base)      │
                        │  cantieri, imprese, artigiani │
                        └──────────────┬───────────────┘
                                       │
                    ┌──────────────────┴──────────────────┐
                    │                                     │
        ┌───────────▼───────────┐             ┌───────────▼───────────┐
        │  Modulo SICUREZZA     │             │  Modulo GANTT         │
        │  documenti, scadenze  │             │  lavorazioni, date    │
        │  checklist, verbali   │             │  dipendenze, .ics     │
        └───────────────────────┘             └───────────────────────┘
```
