import { defineStore } from 'pinia';
import api from '../lib/api';

// Chiave storica: cambiarla scollegherebbe tutte le sessioni già aperte.
const TOKEN_KEY = 'bcse_token';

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

        // Chiavi dei moduli attivi per l'utente.
        moduli: (state) => state.user?.moduli ?? [],
        // Metadati dei moduli attivi (nome, icona, rotta): li usa il menu.
        moduliDettaglio: (state) => state.user?.moduli_dettaglio ?? [],

        /**
         * Getter parametrico: `auth.hasModule('gantt')`.
         * Finché il profilo non è caricato risponde false, così una voce di
         * menu non compare per un istante prima di sparire.
         */
        hasModule: (state) => (chiave) => (state.user?.moduli ?? []).includes(chiave),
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
