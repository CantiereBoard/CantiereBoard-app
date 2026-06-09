import { defineStore } from 'pinia';
import api from '../lib/api';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        token: null,
    }),
    getters: {
        isAuthenticated: (state) => !!state.token,
    },
    actions: {
        restore() {
            const token = localStorage.getItem('gsc_token');
            if (token) {
                this.token = token;
            }
        },
        async login(email, password) {
            const { data } = await api.post('/login', { email, password });
            this.token = data.token;
            this.user = data.user;
            localStorage.setItem('gsc_token', data.token);
        },
        async fetchUser() {
            const { data } = await api.get('/me');
            this.user = data;
        },
        async logout() {
            try {
                await api.post('/logout');
            } catch (e) {
                // ignora errori di rete in logout
            }
            this.token = null;
            this.user = null;
            localStorage.removeItem('gsc_token');
        },
    },
});
