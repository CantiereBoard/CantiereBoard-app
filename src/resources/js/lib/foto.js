import { ref, onBeforeUnmount } from 'vue';
import api from './api';

/**
 * Foto protette, caricate su richiesta.
 *
 * Le foto di cantiere non stanno a un indirizzo pubblico: si scaricano dall'API
 * con il token, il che vuol dire che un `<img src>` non basta — va presa come
 * blob e trasformata in un object URL.
 *
 * Su richiesta e non insieme all'elenco: sono scatti da telefono di qualche
 * megabyte l'uno, e chi è in cantiere con la rete che ha non deve pagarli tutti
 * per vederne uno.
 *
 * Gli object URL vanno **revocati a mano** — il browser non li libera da solo —
 * e questo è il motivo per cui la faccenda vive in un posto solo invece che
 * ripetuta in ogni componente che mostra una foto.
 */
export function usaFoto() {
    const urls = ref({});
    const inCorso = ref(null);
    const errore = ref('');

    function dimentica(chiave) {
        if (!urls.value[chiave]) return;

        URL.revokeObjectURL(urls.value[chiave]);

        const copia = { ...urls.value };
        delete copia[chiave];
        urls.value = copia;
    }

    /** Mostra la foto se è nascosta, la nasconde se è già a video. */
    async function commuta(chiave, indirizzo) {
        if (urls.value[chiave]) {
            dimentica(chiave);

            return;
        }

        inCorso.value = chiave;
        errore.value = '';

        try {
            const risposta = await api.get(indirizzo, { responseType: 'blob' });
            urls.value = { ...urls.value, [chiave]: URL.createObjectURL(risposta.data) };
        } catch (e) {
            errore.value = 'Non riesco a caricare la foto.';
        } finally {
            inCorso.value = null;
        }
    }

    onBeforeUnmount(() => {
        for (const url of Object.values(urls.value)) URL.revokeObjectURL(url);
    });

    return { urls, inCorso, errore, commuta, dimentica };
}

/**
 * Il browser sa distinguere fotocamera e galleria?
 *
 * Su un telefono la scelta è vera: `capture` apre la fotocamera, senza si apre
 * il rullino. Su un computer entrambe aprirebbero lo stesso selettore di file,
 * quindi mostrare due pulsanti prometterebbe qualcosa che non succede.
 */
export function daTelefono() {
    return typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches === true;
}

/**
 * Una copia leggera della foto, fatta nel browser prima di spedirla.
 *
 * Per le foto che del loro originale non hanno bisogno — quella del cantiere,
 * che il server riduce comunque a un quadrato di 400 pixel. Uno scatto da
 * telefono pesa fra i cinque e i venti megabyte: spedirlo intero dal cantiere,
 * con la rete che c'è, vuol dire aspettare per niente, e sopra il limite del
 * server non arriva nemmeno. Ridotto a `lato` pixel sul lato lungo pesa poche
 * centinaia di kilobyte.
 *
 * **Non per le foto che fanno da prova** (verbali, cose da fare): lì
 * l'originale si tiene intero di proposito.
 *
 * L'orientamento EXIF si applica disegnando (`imageOrientation: 'from-image'`),
 * e la copia nasce senza EXIF: il server non la gira una seconda volta.
 *
 * Se il browser non sa leggere il formato — un HEIC su Chrome — si spedisce
 * l'originale e decide il server: meglio una foto pesante che nessuna.
 *
 * @param {File} file
 * @returns {Promise<File>}
 */
export async function alleggerisci(file, lato = 1200, qualita = 0.85) {
    if (typeof createImageBitmap !== 'function') return file;

    let immagine;
    try {
        immagine = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        return file;
    }

    try {
        const scala = Math.min(1, lato / Math.max(immagine.width, immagine.height));
        const larghezza = Math.round(immagine.width * scala);
        const altezza = Math.round(immagine.height * scala);

        const tela = document.createElement('canvas');
        tela.width = larghezza;
        tela.height = altezza;
        const ctx = tela.getContext('2d');
        // Fondo bianco: la trasparenza di un PNG in un JPEG diventerebbe nera.
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, larghezza, altezza);
        ctx.drawImage(immagine, 0, 0, larghezza, altezza);

        const blob = await new Promise((risolvi) => tela.toBlob(risolvi, 'image/jpeg', qualita));

        // Se per qualche ragione la copia pesa più dell'originale — una foto
        // già piccola e ben compressa — si tiene quella.
        if (!blob || blob.size >= file.size) return file;

        const nome = file.name.replace(/\.[^.]+$/, '') + '.jpg';

        return new File([blob], nome, { type: 'image/jpeg' });
    } finally {
        immagine.close?.();
    }
}
