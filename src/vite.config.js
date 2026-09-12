import { cpSync, existsSync } from 'node:fs';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

/**
 * I caratteri standard del PDF, messi dove il browser possa chiederli.
 *
 * pdf.js legge le planimetrie PDF, e i quattordici caratteri che il formato dà
 * per scontati — Helvetica, Times, Courier — quasi nessun file se li porta
 * dietro: senza i loro dati il cartiglio e le quote restano vuoti. Sono file
 * statici, non codice da impacchettare, quindi si copiano invece di importarli.
 *
 * Finiscono in `public/build/`, che è già la cartella della build e già
 * ignorata da git: un `npm run build` li rimette, e nessuno se li ritrova nel
 * repository. L'indirizzo `/build/pdfjs/standard_fonts/` è quello che
 * `MotorePdf` passa a pdf.js, e vale sia in sviluppo sia in produzione perché a
 * servirlo è Laravel dalla sua cartella pubblica.
 */
function caratteriPdf() {
    const copia = () => {
        const da = 'node_modules/pdfjs-dist/standard_fonts';

        if (existsSync(da)) {
            cpSync(da, 'public/build/pdfjs/standard_fonts', { recursive: true });
        }
    };

    return {
        name: 'caratteri-standard-pdf',
        // A bundle chiuso e non all'inizio: la build svuota `public/build`
        // dopo `buildStart`, e una copia fatta prima verrebbe cancellata da
        // quella pulizia — cioè funzionerebbe alla prima e mai più.
        closeBundle: copia,
        configureServer: copia,
    };
}

export default defineConfig({
    plugins: [
        caratteriPdf(),
        laravel({
            input: ['resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
    ],
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        // HMR raggiungibile dal browser sull'host
        hmr: {
            host: 'localhost',
        },
        watch: {
            usePolling: true,
        },
    },
});
