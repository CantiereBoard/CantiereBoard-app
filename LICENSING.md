# Licenze di CantiereBoard

CantiereBoard adotta un modello **a doppia licenza**: lo stesso codice è disponibile
sotto AGPL-3.0 per tutti, e sotto licenza commerciale per chi ha bisogno di
condizioni diverse. È il modello usato, tra gli altri, da GitLab e Grafana.

> Questo documento spiega l'impianto scelto e non costituisce consulenza legale.
> Prima di firmare contratti o di aprire il repository al pubblico, fai validare
> LICENSE, CLA.md e questo file da un avvocato che si occupa di proprietà
> intellettuale.

## 1. Licenza open source: AGPL-3.0

Il codice in questo repository è rilasciato sotto **GNU Affero General Public
License v3.0** (file [LICENSE](LICENSE)). Chiunque può usarlo, studiarlo,
modificarlo e ridistribuirlo gratuitamente, a una condizione centrale:

> **Sezione 13 dell'AGPL** — se modifichi CantiereBoard e lo rendi accessibile ad
> altri attraverso una rete (cioè se lo offri come SaaS), devi mettere a
> disposizione degli utenti il codice sorgente completo della tua versione
> modificata, sotto la stessa licenza.

È questa clausola a proteggere il tuo SaaS. Un concorrente che voglia offrire
CantiereBoard come servizio ha solo due strade: pubblicare tutte le proprie modifiche
sotto AGPL (perdendo ogni vantaggio proprietario e restituendo il lavoro al
progetto), oppure comprare da te una licenza commerciale. Nessuna delle due gli
permette di fare quello che fai tu senza darti qualcosa in cambio.

L'AGPL **non limita** l'uso interno: un'azienda può installare CantiereBoard sui
propri server, modificarlo e usarlo per sé senza pubblicare nulla e senza
pagare. Questo è deliberato — è ciò che rende il progetto adottabile e ciò che
alimenta il bacino di potenziali clienti del SaaS.

## 2. Licenza commerciale

Il titolare del copyright (vedi [NOTICE](NOTICE)) può concedere CantiereBoard sotto
termini proprietari, negoziati caso per caso. Tipicamente serve a chi vuole:

- offrire CantiereBoard come servizio senza pubblicare le proprie modifiche;
- integrarlo in un prodotto proprietario chiuso;
- ottenere garanzie contrattuali, SLA o supporto che l'AGPL esclude
  esplicitamente.

Il SaaS gestito direttamente dal titolare ricade in questa categoria: **il
titolare del copyright non è vincolato dall'AGPL sul proprio codice**, quindi
può mantenere chiuse le componenti commerciali (fatturazione, provisioning dei
tenant, moduli a pagamento) senza contraddizioni.

Per richieste: vedi i contatti in [README.md](README.md).

## 3. Perché serve il CLA

La doppia licenza regge su un presupposto: **il titolare deve detenere i diritti
su tutto il codice**. Se un contributore esterno invia una patch e ne conserva
il copyright, quella patch è vincolata all'AGPL e non può essere inclusa in una
versione commerciale senza il suo permesso. Basta un contributore irreperibile
per bloccare la vendita di una licenza.

Per questo ogni contributo esterno richiede la firma del
[Contributor License Agreement](CLA.md), che assegna al titolare i diritti
necessari — lasciando al contributore la piena proprietà del proprio lavoro,
che resta libero di riutilizzare come vuole.

## 4. Architettura predisposta all'open core

Il codice è organizzato per rendere netta la separazione tra ciò che è pubblico
e ciò che potrà restare proprietario:

- **Registro dei moduli** — `src/config/modules.php` dichiara i moduli
  disponibili. Ogni modulo espone `edition: 'community'` o `'enterprise'`, e la
  licenza applicabile viene valutata a runtime.
- **Abilitazione a due livelli** — un modulo è utilizzabile solo se è attivo
  *sia* per l'organizzazione (il piano commerciale del cliente) *sia* per il
  singolo utente (il permesso concesso dall'amministratore). Il primo livello è
  il gancio naturale per la fatturazione SaaS.
- **Multi-tenancy** — ogni dato appartiene a un'organizzazione
  (`organizations`), isolata dalle altre. La stessa installazione può quindi
  servire più clienti.

Le componenti proprietarie future (billing, pannello di provisioning, moduli
enterprise) vanno tenute **in un repository separato**, installate come pacchetto
privato. Non vanno mescolate a questo repository: sarebbero automaticamente
soggette all'AGPL nel momento in cui vengono distribuite insieme.
