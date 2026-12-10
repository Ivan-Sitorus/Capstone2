/**
 * P10-03 Scenario B — authenticated order burst against a local server.
 *
 * WARNING / LABEL: this must be run against `php artisan serve` (the PHP
 * built-in server, one process). Requests are serialized by the server, so the
 * result is a single-process baseline, not a concurrency proof. It says how
 * fast one PHP process can accept orders through Laravel; it does not say how
 * many orders a multi-worker/queue deployment can handle. Client-observed
 * latency under 10 concurrent VUs includes the server's queue wait; a 1-VU
 * preflight on this workstation measured ~5 s of service time per request.
 *
 * Shape: 10 VUs, each VU logs in with its own session and creates 10 orders
 * (100 attempts total). Login handles the CSRF cookie + XSRF header. The POST
 * uses the cashier order endpoint /kasir/pesanan-baru and deliberately does not
 * follow the redirect, so the 302 can be distinguished from a 419/422/500.
 *
 * Run against a seeded local DB:
 *   k6 run -e BASE_URL=http://127.0.0.1:8011 \
 *     --out json=.omo/evidence/P10-03/scenario-b-raw.json \
 *     --summary-export=.omo/evidence/P10-03/scenario-b-summary.json \
 *     k6/order-burst.js
 */

import http from 'k6/http';
import { check, fail } from 'k6';
import { Counter, Rate, Trend } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'http://127.0.0.1:8011').replace(/\/+$/, '');
const EMAIL_OVERRIDE = __ENV.KASIR_EMAIL || '';
const PASSWORD = __ENV.KASIR_PASSWORD || 'password';
// The demo seed creates three cashier accounts. Spreading the 10 VUs over
// them keeps a failed-login retry from exhausting the per-email login limiter
// (successful logins clear it, but a failure should not cascade).
const CASHIER_EMAILS = [
    'kasir@minepos.com',
    'siti@minepos.com',
    'budi@minepos.com',
];

function emailForVu() {
    return EMAIL_OVERRIDE || CASHIER_EMAILS[(__VU - 1) % CASHIER_EMAILS.length];
}
const VUS = Number(__ENV.VUS || 10);
const ORDERS_PER_VU = Number(__ENV.ORDERS_PER_VU || 10);
const MENU_ID = Number(__ENV.MENU_ID || 5); // Teh Tawar: 1 teh celup per order.

const loginDuration = new Trend('login_duration', true);
const orderDuration = new Trend('order_duration', true);
const orderErrorRate = new Rate('order_error_rate');
const ordersCreated = new Counter('orders_created');
const sqliteBusyResponses = new Counter('sqlite_busy_responses');
const serverErrorResponses = new Counter('server_error_responses');

export const options = {
    scenarios: {
        order_burst: {
            executor: 'per-vu-iterations',
            vus: VUS,
            iterations: ORDERS_PER_VU,
            maxDuration: '20m',
            gracefulStop: '30s',
        },
    },
    thresholds: {
        // A 302 is success; 419/422/5xx are failures. The custom rate also
        // catches a 302 that redirects back to the login page.
        http_req_failed: ['rate<0.01'],
        order_error_rate: ['rate<0.01'],
    },
    summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(50)', 'p(90)', 'p(95)', 'p(99)'],
};

let xsrfToken = null;
let sessionCookie = null;
let xsrfCookie = null;
let loggedIn = false;

function urlDecode(value) {
    try {
        return decodeURIComponent(String(value).replace(/\+/g, ' '));
    } catch (_) {
        return String(value);
    }
}

function cookieFromResponse(res, name) {
    const cookies = res.cookies && res.cookies[name];
    return cookies && cookies.length > 0 ? urlDecode(cookies[0].value) : null;
}

function rawCookieFromResponse(res, name) {
    const cookies = res.cookies && res.cookies[name];
    return cookies && cookies.length > 0 ? String(cookies[0].value) : null;
}

function cookieFromJar(name) {
    const all = http.cookieJar().cookiesForURL(BASE_URL);
    const values = all && all[name];
    return values && values.length > 0 ? urlDecode(values[0]) : null;
}

function rawCookieFromJar(name) {
    const all = http.cookieJar().cookiesForURL(BASE_URL);
    const values = all && all[name];
    return values && values.length > 0 ? String(values[0]) : null;
}

/**
 * k6 2.4 clears the VU cookie jar at the start of every iteration. The session
 * must survive between the ten orders, so keep the raw cookies in module
 * variables and send them explicitly from the second iteration onward.
 */
function captureCookies(res) {
    sessionCookie = rawCookieFromResponse(res, 'minepos-session') || rawCookieFromJar('minepos-session') || sessionCookie;
    xsrfCookie = rawCookieFromResponse(res, 'XSRF-TOKEN') || rawCookieFromJar('XSRF-TOKEN') || xsrfCookie;

    const token = cookieFromResponse(res, 'XSRF-TOKEN');
    if (token) {
        xsrfToken = token;
    }
}

function explicitCookies() {
    const cookies = {};
    if (sessionCookie) {
        cookies['minepos-session'] = sessionCookie;
    }
    if (xsrfCookie) {
        cookies['XSRF-TOKEN'] = xsrfCookie;
    }
    return cookies;
}

function locationOf(res) {
    return (res.headers && (res.headers.Location || res.headers.location)) || '';
}

function login() {
    const email = emailForVu();
    const page = http.get(`${BASE_URL}/kasir/login`, {
        headers: { Accept: 'text/html,application/xhtml+xml' },
        tags: { target: 'login-page' },
        timeout: '60s',
    });

    if (page.status !== 200) {
        fail(`[login] GET /kasir/login returned ${page.status}`);
    }

    const initialToken = cookieFromResponse(page, 'XSRF-TOKEN') || cookieFromJar('XSRF-TOKEN');
    if (!initialToken) {
        fail('[login] XSRF-TOKEN cookie was not set by the login page');
    }

    const res = http.post(
        `${BASE_URL}/kasir/login`,
        JSON.stringify({ email: email, password: PASSWORD }),
        {
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': initialToken,
                Referer: `${BASE_URL}/kasir/login`,
            },
            redirects: 0,
            tags: { target: 'login' },
            timeout: '60s',
        },
    );

    loginDuration.add(res.timings.duration);

    const location = locationOf(res);
    const ok = check(res, {
        'login 302': (r) => r.status === 302,
        'login redirects to cashier page': () => location.includes('/kasir/pesanan-baru'),
        'login not 419/422/5xx': (r) => r.status !== 419 && r.status !== 422 && r.status < 500,
    });

    if (!ok) {
        fail(`[login] status=${res.status} location=${location}`);
    }

    captureCookies(res);

    // Laravel refreshes the XSRF cookie on the login response. Prefer it; fall
    // back to the cookie jar and finally to the pre-login token.
    xsrfToken = cookieFromResponse(res, 'XSRF-TOKEN') || cookieFromJar('XSRF-TOKEN') || initialToken;

    // Prove the session can actually reach the cashier page (not just that a
    // 302 was emitted).
    const orderPage = http.get(`${BASE_URL}/kasir/pesanan-baru`, {
        headers: { Accept: 'text/html,application/xhtml+xml' },
        cookies: explicitCookies(),
        tags: { target: 'order-page' },
        timeout: '60s',
    });

    const authenticated = check(orderPage, {
        'order page status 200': (r) => r.status === 200,
        'order page is CreateOrder': (r) => typeof r.body === 'string' && r.body.includes('CreateOrder'),
    });

    if (!authenticated) {
        fail(`[login] authenticated order page failed: status=${orderPage.status}`);
    }

    captureCookies(orderPage);
    loggedIn = true;
}

function createOrder(iteration) {
    const payload = JSON.stringify({
        items: [{ menu_id: MENU_ID, quantity: 1 }],
        payment_method: 'cash',
        customer_name: `k6 vu${__VU} order${iteration + 1}`,
    });

    const res = http.post(`${BASE_URL}/kasir/pesanan-baru`, payload, {
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrfToken,
            Referer: `${BASE_URL}/kasir/pesanan-baru`,
        },
        cookies: explicitCookies(),
        redirects: 0,
        tags: { target: 'order' },
        timeout: '120s',
    });

    orderDuration.add(res.timings.duration);

    const body = typeof res.body === 'string' ? res.body : '';
    const busy = /SQLITE_BUSY|database is locked/i.test(body);
    const serverError = res.status >= 500;
    const location = locationOf(res);

    if (busy) {
        sqliteBusyResponses.add(1);
    }
    if (serverError) {
        serverErrorResponses.add(1);
    }

    const ok = check(res, {
        'order 302': (r) => r.status === 302,
        'order redirects to cashier page': () => location.includes('/kasir/pesanan-baru'),
        'order has no SQLITE_BUSY': () => !busy,
        'order has no 5xx': (r) => r.status < 500,
    });

    orderErrorRate.add(!ok);
    if (ok) {
        ordersCreated.add(1);
        captureCookies(res);
    }
}

export default function () {
    if (!loggedIn) {
        login();
    }

    // __ITER is 0-based within this VU.
    createOrder(__ITER);
}
