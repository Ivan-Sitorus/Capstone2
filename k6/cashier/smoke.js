/**
 * smoke.js — Smoke Test Modul Kasir
 *
 * Tujuan : Memastikan semua endpoint kasir dapat diakses tanpa error
 *          dengan beban minimal (1 VU, 1 menit).
 * Jalankan: k6 run k6/cashier/smoke.js
 */

import http from 'k6/http';
import { check, sleep } from 'k6';
import { ensureLoggedIn, h, BASE_URL } from './auth.js';

const K6_ORDER_PUBLIC_ID = __ENV.K6_ORDER_PUBLIC_ID || '';

export const options = {
    vus:      1,
    duration: '1m',
    thresholds: {
        http_req_failed:   ['rate<0.01'],
        http_req_duration: ['p(95)<3000'],
    },
};

export default function () {
    // Login sekali per VU — iterasi berikutnya langsung pakai session
    ensureLoggedIn();

    const endpoints = [
        { name: 'Dashboard',      url: `${BASE_URL}/kasir/dasbor` },
        { name: 'Pesanan Baru',   url: `${BASE_URL}/kasir/pesanan-baru` },
        { name: 'Pesanan Aktif',  url: `${BASE_URL}/kasir/pesanan-aktif` },
        { name: 'Riwayat',        url: `${BASE_URL}/kasir/riwayat-pesanan` },
        { name: 'Profil',         url: `${BASE_URL}/kasir/profil` },
    ];

    // Route detail memakai UUID public_id, bukan id numerik. Hanya diuji bila
    // ID pesanan yang valid disediakan lewat environment.
    if (K6_ORDER_PUBLIC_ID) {
        endpoints.push({
            name: 'Detail Pesanan',
            url: `${BASE_URL}/kasir/pesanan/${K6_ORDER_PUBLIC_ID}`,
        });
    }

    for (const ep of endpoints) {
        const res = http.get(ep.url, { headers: h(), redirects: 5 });

        check(res, {
            [`[Smoke] ${ep.name} — status 200`]:    (r) => r.status === 200,
            [`[Smoke] ${ep.name} — bukan 500`]:     (r) => r.status !== 500,
            [`[Smoke] ${ep.name} — response < 3s`]: (r) => r.timings.duration < 3000,
        });

        sleep(0.5);
    }

    sleep(1);
}
