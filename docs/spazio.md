# Spazio, quote e foto alleggerite

Ogni file caricato occupa spazio, e lo spazio ha un costo. Da qui tre cose:

1. **le foto troppo grandi le riduce il server** prima di salvarle;
2. **lo spazio si conta**, per ogni studio e per ogni persona;
3. **si può dare un limite**: allo studio lo dà il super amministratore, a ogni
   persona l'amministratore dello studio.

## Le foto alleggerite

Ogni foto caricata (allegati di note, cose da fare, commenti, punti sulle tavole,
linguetta Foto; foto dei verbali; documenti e attestati che sono immagini) passa
da `App\Services\AlleggerimentoFoto`. Se il lato lungo supera **2560 pixel** o il
file pesa più di **2 MB**, viene ricompressa in JPEG (qualità 85). Uno scatto da
telefono passa da 4-6 MB a meno di uno.

Cosa si tiene: **i dati EXIF** dell'originale, copiati così come sono (data di
scatto, posizione, orientamento) e il **profilo colore**. La foto non si gira nei
pixel: resta con lo stesso segno di orientamento, e chi la legge dopo (la copia
per il PDF del verbale, le miniature) la raddrizza come prima.

Cosa resta com'è: le foto già entro le misure, byte per byte; GIF e HEIC; tutto,
su un server senza GD; ogni foto per cui la copia ridotta verrebbe più pesante
(una schermata quasi bianca pesa meno in PNG).

Le misure si cambiano dal `.env` di `src/`:

| Variabile | Predefinito | |
|---|---|---|
| `FOTO_LATO_MASSIMO` | 2560 | pixel del lato lungo |
| `FOTO_PESO_MASSIMO_KB` | 2048 | oltre, si ricomprime anche se è piccola |
| `FOTO_QUALITA` | 85 | qualità JPEG |
| `QUOTA_NUOVE_ORGANIZZAZIONI_MB` | vuoto | quota di partenza di un'organizzazione creata dal pannello |

Le foto già caricate prima di questa modifica **non** vengono ridotte.

## Cosa si conta

`App\Services\SpazioOccupato` somma i file che le persone **caricano**: allegati,
documenti, disegni, foto dei verbali, attestati. Non conta quello che ne ricava
il sistema (il DXF letto da un DWG, la copia per la stampa, le miniature), né
logo e foto di copertina del cantiere.

Un file conta:

- **per lo studio** a cui appartiene quello che lo porta: il cantiere, l'impresa,
  l'artigiano. Gli attestati, per lo studio della persona;
- **per chi l'ha caricato**, finché resta in quello studio. Chi viene spostato in
  un altro studio non si porta dietro il conteggio di quello che ha lasciato; chi
  viene eliminato lascia i suoi file allo studio.

I documenti caricati prima di questa modifica non sanno chi li ha caricati:
contano per lo studio e non per nessuna persona.

Non ci sono contatori da tenere allineati: la somma si rifà ogni volta dalle
righe dei file. Un file conta finché c'è la sua riga, e smette di contare
quando la riga se ne va, da qualunque parte la si tolga (vedi D64).

## Le quote

| Quota | Chi la decide | Dove |
|---|---|---|
| dello studio (`organizations.quota_spazio`) | super amministratore | **Organizzazioni** → Modifica; per il proprio studio anche **Impostazioni → Spazio** |
| della persona (`users.quota_spazio`) | amministratore dello studio (mai su pari grado o superiori) | **Utenti** → Modifica |

In byte nel database, in MB o GB nell'interfaccia; vuoto vuol dire senza limite,
che è il punto di partenza di tutti. Il minimo è 1 MB.

Ogni caricamento controlla tutt'e due **prima di scrivere qualunque cosa**: se
lo spazio non basta, il server risponde 422 e dice di chi è il limite e quanto
manca. Una nota o una cosa da fare con le foto non viene salvata a metà. La
quota personale vale solo nel proprio studio: il super amministratore che carica
nel cantiere di un altro studio usa lo spazio di quello studio.

Si vede lo spazio:

- nel **menu a sinistra**, sotto Impostazioni: una barra con la percentuale
  dello studio, se lo studio ha un limite; senza limite, solo la voce
  «Spazio». La vede ogni membro, perché lo spazio finito ferma tutti; si
  rilegge cambiando pagina, al più una volta al minuto;
- in **cima a ogni pagina**, un avviso quando lo spazio supera il **90%**: dello
  studio o il proprio, il più pieno dei due. Giallo finché c'è ancora posto,
  rosso quando è finito, con il collegamento al riepilogo. Si può chiudere e
  resta chiuso fino alla prossima sessione del browser, ma ricompare se lo
  spazio da quasi finito diventa finito. Nella pagina Spazio non compare;
- nella pagina **Spazio** (`/spazio`, `GET /api/spazio`): quanto si può ancora
  caricare (il più stretto fra il limite personale e quello dello studio), e i
  propri file divisi per tipo e per cantiere. Chi amministra vede lo stesso per
  tutto lo studio, più quanto ha caricato ciascuno e quanto non è di nessuno.
  Chi non amministra non vede i cantieri degli altri, nemmeno per nome;
- in **Impostazioni → Spazio**: il proprio e quello dello studio;
- in **Utenti**: una colonna per persona e il totale dello studio;
- in **Organizzazioni**: una colonna per studio.

## Chi aggiunge un posto dove si caricano file

Deve fare tre cose: passare le foto da `AlleggerimentoFoto::alleggerisci()`;
chiamare `SpazioOccupato::assicuraPosto()` prima di salvare; segnare peso e
autore sulla riga e aggiungere la tabella a `SpazioOccupato::file()`, con il
suo tipo e il cantiere (per il riepilogo). Se non lo
fa, quei file si caricano senza limiti e non compaiono nei contatori.
