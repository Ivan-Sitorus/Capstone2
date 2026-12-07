import axios, { type AxiosInstance } from 'axios';

declare global {
    interface Window {
        /** Klien HTTP bersama yang dipakai skrip non-modul (mis. NativePHP). */
        axios: AxiosInstance;
    }
}

window.axios = axios;
window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
