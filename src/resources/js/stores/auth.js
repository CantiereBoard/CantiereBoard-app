import { defineStore } from 'pinia';
import api from '../lib/api';

// Chiave storica: cambiarla scollegherebbe tutte le sessioni già aperte.
const TOKEN_KEY = 'bcse_token';

// La modalità editor dell'amministratore. Nel browser e non sul server: è una
// scelta di come lavorare su questo dispositivo, e la legge anche api.js per
// mandare l'intestazione X-Modalita a ogni richiesta.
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

        // L'interruttore fra amministratore ed editor: lo vede solo chi è
        // davvero admin o superadmin. Quando è acceso il server risponde come
        // a un editor, e il profilo dice già is_admin falso: il resto
        // dell'interfaccia si adegua da sé.
        puoCambiareModalita: (state) => !!state.user?.modalita_editor_disponibile,
        inModalitaEditor: (state) => !!state.user?.modalita_editor,
        ruoloRealeLabel: (state) => state.user?.ruolo_reale_label ?? '',
    },
    actions: {
        restore() {
            const token = localStorage.getItem(TOKEN_KEY);
            if (token) {
                this.token = token;
            }
        },
        async login(email, password) {
            const { data } = await api.post('/login', { email, password });
            this.token = data.token;
            this.user = data.user;
            localStorage.setItem(TOKEN_KEY, data.token);

            // Il login sta fuori dalle rotte autenticate e non conosce la
            // modalità: se era accesa, il profilo giusto è quello di /me.
            if (localStorage.getItem(MODALITA_KEY) === 'editor' && data.user?.modalita_editor_disponibile) {
                await this.fetchUser();
            }
        },
        /**
         * Passa fra amministratore ed editor e ricarica la pagina: ogni
         * elenco già in pagina è stato chiesto con l'altro ruolo, e rifarli
         * uno per uno vorrebbe dire toccare tutte le pagine.
         */
        cambiaModalita(editor) {
            try {
                if (editor) {
                    localStorage.setItem(MODALITA_KEY, 'editor');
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
