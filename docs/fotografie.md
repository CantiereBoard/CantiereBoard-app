# Modulo fotografie

Le foto in un cantiere si fanno comunque, e finivano sparse: nelle note, nelle
cose da fare, nei verbali, nel telefono di chi le ha scattate. Il modulo
`fotografie` fa due cose:

- **sulle tavole** mette dei punti — «qui», sulla pianta — e a ogni punto
  attacca quante foto servono, ognuna con le sue **etichette**;
- nella linguetta **📷 Foto** del cantiere raccoglie in una **cronologia tutte
  le foto della commessa**, da dovunque vengano, ognuna con il collegamento a
  dove sta e, se viene da un punto, il pezzo di tavola che mostra dov'è.

È un modulo a sé e non una parte dei disegni: la cronologia ha senso anche su
un cantiere senza tavole. I punti invece senza il modulo `disegni` non si
mettono: stanno su una tavola.

## I punti sulle tavole

Nel visualizzatore, **📷 Punto foto** prende lo strumento: si tocca la tavola
dove serve e si apre il pannello del punto — cosa c'è lì, le foto, le
etichette. Le foto si possono anche lasciare per dopo: chi è in cantiere segna
i punti prima del giro e scatta passando. Un punto ancora senza foto è grigio,
uno con le foto è rosso e dice quante sono. Il pulsante con il numero dei punti
li nasconde, perché su una tavola fitta coprono.

| Tabella | Cosa tiene |
|---|---|
| `punti_foto` | cantiere, tavola, coordinate **del disegno** (`x`, `y`), titolo, chi l'ha messo, l'anteprima |
| `allegati` | le foto, con `allegabile_type = 'punto_foto'` |

Scelte che contano:

- **Le coordinate sono del disegno**, come i tratti degli appunti: il punto
  resta sul pilastro a qualunque ingrandimento. I segni a schermo però non
  crescono con la tavola — sono pulsanti, e un pulsante dev'essere grande
  quanto un dito.
- **Le foto sono allegati**, come quelle di note e cose da fare: stesso
  caricamento (le foto si tengono intere, sono una prova), stesso controllo di
  accesso per scaricarle, stessa pulizia dei file (`HaAllegati`). Una tabella a
  parte avrebbe voluto dire un secondo modo di fare tutto questo, e la
  cronologia avrebbe dovuto leggerle tutte e due.
- **L'anteprima la fotografa il browser quando il punto si posa**: un ritaglio
  4:3 della tavola attorno al punto, con il segno sopra, dalla vista che chi
  tocca ha davanti — quella con cui l'ha scelto, quindi quella che lo fa
  riconoscere. Non si ricava dalla miniatura del disegno, che è un'inquadratura
  qualsiasi e non sa dove stia il punto; e il server non sa disegnare un DXF.
- Posare un punto è **scrivere sul cantiere**: non con la sola lettura e non su
  una tavola temporanea. Toglierlo, o togliere una foto, è di chi l'ha messa,
  del proprietario del cantiere e di chi amministra.
- Il pannello vive **fuori dal visualizzatore**: a schermo intero non si
  vedrebbe, quindi aprendolo si esce dallo schermo intero.

## Le etichette

Parole libere, scritte sul posto: «getto», «impianti», «prima della chiusura».
Non sono un elenco dello studio come le etichette delle cose da fare — chi
fotografa in cantiere non deve chiedere a un amministratore di creare una
parola — e per non riempirsi di sinonimi, mentre si scrive compaiono quelle già
usate nel cantiere. Il server le mette in minuscolo e toglie i doppioni:
«Impianti» e «impianti » sono la stessa parola.

Si mettono a **tutte** le foto del cantiere, non solo a quelle dei punti: dalla
cronologia si etichettano anche quelle arrivate da una nota o da un verbale.
Stanno in una colonna JSON (`allegati.etichette`, `foto_verbale.etichette`):
sono poche per foto, se ne vanno con la foto, e si filtrano nella pagina.

## La cronologia

`GET /api/cantieri/{cantiere}/fotografie` restituisce tutte le foto del
cantiere, dalla più recente, con la provenienza:

| Da dove | Collegamento |
|---|---|
| un punto su una tavola | `?scheda=disegni&disegno=…&punto=…` — la tavola si apre, si centra sul punto evidenziato e ne apre il pannello |
| una nota | `?scheda=note&nota=…` — la nota si porta in vista e lampeggia |
| una cosa da fare o un suo commento | `?scheda=da-fare&voce=…` — idem, aprendo la sezione chiusa se sta fra le fatte |
| un verbale di cantiere o di sopralluogo | `?scheda=verbali&verbale=…` / `?scheda=sicurezza&verbale=…` |

**L'ordine è di scatto, non di caricamento**: una foto caricata la sera
racconta la mattina. `scattata_il` si legge dall'EXIF (`DateTimeOriginal`) al
caricamento; dove l'EXIF non c'è — uno screenshot, una foto passata da
WhatsApp — vale il momento del caricamento. Per le foto caricate prima del
modulo la legge `fotografie:date-di-scatto`, ogni ora: il primo giro dopo il
rilascio si porta in pari. Un orologio mai impostato (1970, 2000) non conta.

**Si vede solo quello che si vedrebbe già dov'è**: i verbali di sopralluogo a
chi ha la sicurezza, quelli di cantiere a chi ha i verbali, i punti a chi vede
le tavole. La cronologia è un altro modo di guardare le stesse foto, non una
porta per vederne di più.

**Si filtra nella pagina** — per etichetta (tutte quelle scelte), per
provenienza — e non sul server: le foto di un cantiere sono al massimo qualche
migliaio di righe corte, e un filtro che risponde subito si usa.

**Le immagini sono miniature, e arrivano quando servono.** Le foto sono intere,
qualche megabyte l'una: scaricarle tutte per farne dei francobolli vorrebbe
dire centinaia di megabyte a chi è in cantiere col telefono. La miniatura
(480 px sul lato lungo, raddrizzata secondo l'EXIF) la fa il server la prima
volta che qualcuno la chiede, e resta in `miniature-foto/{cantiere}/`; la
pagina la chiede solo quando entra in vista, poche per volta. Un HEIC che GD
non sa aprire mostra un segnaposto, e la foto intera si apre comunque.

La foto del cantiere (quella dell'elenco) non c'è: è una miniatura quadrata
fatta per riconoscere il cantiere, non una foto del suo stato.

## Quando il cantiere se ne va, e quando si esporta

- **Eliminazione del cantiere**: i punti passano dal modello, che toglie foto e
  anteprima; la cartella delle miniature se ne va intera.
- **Eliminazione di una tavola**: i suoi punti, con foto e anteprime.
- **Eliminazione di una foto**: anche la sua miniatura (`Allegato` e
  `FotoVerbale` lo fanno nel `deleting`).
- **Archivio ZIP**: `fotografie/<tavola>/punto N - <titolo>/` con le foto, le
  anteprime in `fotografie/anteprime/`, e nella scheda una tabella dei punti
  con anteprima, numero di foto ed etichette. Solo per chi ha sia `fotografie`
  sia `disegni`.
- **Spostamento di un utente**: niente da fare. I punti sono figli del cantiere
  e lo seguono; `user_id` dice solo chi l'ha messo.

## API

Tutte sotto `module:fotografie`; che il cantiere usi il modulo (e per i punti
anche i disegni) lo controlla `FotografieController`.

| Metodo | Rotta | Cosa fa |
|---|---|---|
| `GET` | `/api/cantieri/{cantiere}/fotografie` | La cronologia, con le etichette usate e i loro conteggi |
| `GET` | `/api/disegni/{disegno}/punti-foto` | I punti di una tavola, con le foto |
| `POST` | `/api/disegni/{disegno}/punti-foto` | Un punto nuovo: `x`, `y`, `titolo`, `anteprima`, `foto[]`, `etichette[]` |
| `POST` | `/api/punti-foto/{punto}` | Titolo, posizione, anteprima rifatta (POST perché può portare un file) |
| `DELETE` | `/api/punti-foto/{punto}` | Il punto con le sue foto |
| `GET` | `/api/punti-foto/{punto}/anteprima` | Il ritaglio della tavola |
| `POST` | `/api/punti-foto/{punto}/foto` | Altre foto, con le etichette della serie |
| `DELETE` | `/api/punti-foto/{punto}/foto/{allegato}` | Una foto |
| `PUT` | `/api/fotografie/{allegato\|verbale}/{id}/etichette` | Le etichette di una foto qualsiasi del cantiere |
| `GET` | `/api/fotografie/{allegato\|verbale}/{id}/miniatura` | La miniatura per la cronologia |
