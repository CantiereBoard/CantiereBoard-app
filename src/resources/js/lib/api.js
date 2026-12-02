import axios from 'axios';

const api = axios.create({
    baseURL: '/api',
    headers: {
        Accept: 'application/json',
    },
});

// Allega il token Bearer a ogni richiesta, se presente.
api.interceptors.request.use((config) => {
    const token = localStorage.getItem('bcse_token');
    if (token) {
        config.headers.Authorization = `Bearer ${token}`;
    }
    // L'amministratore che lavora da editor (vedi stores/auth.js). Il server
    // la ignora per chi non amministra: non serve sapere qui chi è collegato.
    const modalita = localStorage.getItem('cb_modalita');
    if (modalita) {
        config.headers['X-Modalita'] = modalita;
    }
    return config;
});

// Su 401 forza il ritorno al login.
api.interceptors.response.use(
    (response) => response,
    (error) => {
        if (error.response && error.response.status === 401) {
            localStorage.removeItem('bcse_token');
            if (window.location.pathname !== '/login') {
                window.location.href = '/login';
            }
        }
        return Promise.reject(error);
    }
);

export default api;
