import { defineStore } from 'pinia';
import api from '../lib/api';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        token: null,
    }),
    getters: {
        isAuthenticated: (state) => !!state.token,
        isAdmin: (state) => !!state.user?.is_admin,
    },
    actions: {
        restore() {
            const token = localStorage.getItem('bcse_token');
            if (token) {
                this.token = token;
            }
        },
        async login(email, password) {
            const { data } = await api.post('/login', { email, password });
            this.token = data.token;
            this.user = data.user;
            localStorage.setItem('bcse_token', data.token);
        },
        async fetchUser() {
            const { data } = await api.get('/me');
            this.user = data;
        },
        // Garantisce che i dati utente (incluso is_admin) siano caricati.
        async ensureUser() {
            if (this.token && !this.user) {
                try {
                    await this.fetchUser();
                } catch (e) {
                    // token non valido: ripulisci
                    this.token = null;
                    localStorage.removeItem('bcse_token');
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
            localStorage.removeItem('bcse_token');
        },
    },
});
