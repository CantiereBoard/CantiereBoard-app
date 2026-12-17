/**
 * Il lavoratore che legge i DXF.
 *
 * Non è un vezzo: la lettura di un DXF di progetto — decine di migliaia di
 * entità da trasformare in geometria — dura secondi, e sul filo principale
 * significa una pagina bloccata, senza nemmeno la barra di avanzamento che si
 * muove. Qui il file si legge in un altro filo e l'interfaccia resta viva.
 *
 * Il file è tutto qui: la libreria si registra da sé sui messaggi del
 * lavoratore. Vite lo compila a parte perché il visualizzatore lo istanzia con
 * `new Worker(new URL(...), { type: 'module' })`.
 */
import { DxfViewer } from 'dxf-viewer';
// Prima di tutto, le correzioni al lettore e alla scena della libreria: ognuna
// rimedia a una cosa che dxf-viewer non disegna come un CAD. Vedi i file.
import './polilineeSpesse';
import './blocchiLayerZero';
import './corniceTesti';
import './direttrici';
import './tipiDiLinea';

DxfViewer.SetupWorker();
