import { defineStore } from 'pinia';
import api from '../lib/api';

// Chiave storica: cambiarla scollegherebbe tutte le sessioni già aperte.
const TOKEN_KEY = 'bcse_token';

// Il ruolo con cui l'amministratore sta lavorando ('admin' o 'editor'; niente
// per il suo ruolo vero). Nel browser e non sul server: è una scelta di come
// lavorare su questo dispositivo, e la legge anche api.js per mandare
// l'intestazione X-Modalita a ogni richiesta.
export const MODALITA_KEY = 'cb_modalita';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        token: null,
    }),
    getters: {
        isAuthenticated: (state) => !!state.token,
        isAdmin: (state) => !!state.user?.is_admin,
        isSuperadmin: (state) => !!state.user?.is_superadmin,
        // Utente di sola lettura: l'interfaccia nasconde i comandi di modifica.
        canWrite: (state) => state.user?.can_write !== false,
        role: (state) => state.user?.role ?? null,
        roleLabel: (state) => state.user?.role_label ?? '',
        organization: (state) => state.user?.organization ?? null,

        // Metadati dei moduli attivi (nome, icona, rotta): li usa il menu.
        moduliDettaglio: (state) => state.user?.moduli_dettaglio ?? [],

        /**
         * Getter parametrico: `auth.hasModule('gantt')`.
         * Finché il profilo non è caricato risponde false, così una voce di
         * menu non compare per un istante prima di sparire.
         */
        hasModule: (state) => (chiave) => (state.user?.moduli ?? []).includes(chiave),

        // L'interruttore dei ruoli: lo vede solo chi è davvero admin o
        // superadmin. In un ruolo più basso il server risponde come a quel
        // ruolo, e il profilo dice già is_admin e is_superadmin di
        // conseguenza: il resto dell'interfaccia si adegua da sé.
        modalita: (state) => state.user?.modalita ?? [],
        puoCambiareModalita: (state) => (state.user?.modalita ?? []).length > 1,
        modalitaAttiva: (state) => state.user?.modalita_attiva ?? null,
        // Lavora con un ruolo più basso del suo.
        inModalitaRidotta: (state) => !!state.user && state.user.modalita_attiva !== state.user.ruolo_reale,
        ruoloRealeLabel: (state) => state.user?.ruolo_reale_label ?? '',
    },
    actions: {
        restore() {
            const token = localStorage.getItem(TOKEN_KEY);
            if (token) {
                this.token = token;
            }
        },
        /**
         * Entra, o risponde `{ serveCodice: true }` se l'account ha la
         * verifica in due passaggi e il codice non c'era: la pagina lo chiede
         * e richiama con email, password e codice insieme.
         */
        async login(email, password, codice = null) {
            const { data } = await api.post('/login', { email, password, ...(codice ? { codice } : {}) });
            if (data.serve_codice) return { serveCodice: true };
            this.token = data.token;
            this.user = data.user;
            localStorage.setItem(TOKEN_KEY, data.token);

            // Il login sta fuori dalle rotte autenticate e non conosce la
            // modalità: se era accesa, il profilo giusto è quello di /me.
            if (localStorage.getItem(MODALITA_KEY) && (data.user?.modalita ?? []).length > 1) {
                await this.fetchUser();
            }

            return { serveCodice: false };
        },
        /**
         * Passa a un altro ruolo e ricarica la pagina: ogni elenco già in
         * pagina è stato chiesto con il ruolo di prima, e rifarli uno per uno
         * vorrebbe dire toccare tutte le pagine. Il ruolo vero non si salva:
         * è quello che vale senza intestazione.
         */
        cambiaModalita(ruolo) {
            try {
                if (ruolo && ruolo !== this.user?.ruolo_reale) {
                    localStorage.setItem(MODALITA_KEY, ruolo);
                } else {
                    localStorage.removeItem(MODALITA_KEY);
                }
            } catch (e) {
                return;
            }

            window.location.reload();
        },
        async fetchUser() {
            const { data } = await api.get('/me');
            this.user = data;
        },
        // Garantisce che il profilo (ruolo e moduli inclusi) sia caricato.
        async ensureUser() {
            if (this.token && !this.user) {
                try {
                    await this.fetchUser();
                } catch (e) {
                    // token non valido: ripulisci
                    this.token = null;
                    localStorage.removeItem(TOKEN_KEY);
                }
            }
        },
        async logout() {
            try {
                await api.post('/logout');
            } catch (e) {
                // ignora errori di rete in logout
            }
            this.token = null;
            this.user = null;
            localStorage.removeItem(TOKEN_KEY);
        },
    },
});
