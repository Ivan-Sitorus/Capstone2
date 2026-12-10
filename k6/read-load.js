/**
 * P10-03 Scenario A — read-only load against the deployed Vercel site.
 *
 * Two public GET targets:
 *   - /kasir/login     (Inertia login page)
 *   - /mining/health   (data-mining health JSON)
 *
 * This script never authenticates and never writes. It is intentionally small:
 * the Vercel Hobby plan shares function/bandwidth quotas, so this is a smoke-
 * sized read sample (10 VUs / 60 s), not a capacity test.
 *
 * Run:
 *   k6 run -e BASE_URL=https://capstone2-p604-smoke.vercel.app \
 *     --out json=.omo/evidence/P10-03/scenario-a-raw.json \
 *     --summary-export=.omo/evidence/P10-03/scenario-a-summary.json \
 *     k6/read-load.js
 */

import http from 'k6/http';
import { check, sleep } from 'k6';
import { Trend } from 'k6/metrics';

const BASE_URL = (__ENV.BASE_URL || 'https://capstone2-p604-smoke.vercel.app').replace(/\/+$/, '');

const loginTrend = new Trend('read_login_duration', true);
const healthTrend = new Trend('read_health_duration', true);

export const options = {
    scenarios: {
        read: {
            executor: 'constant-vus',
            vus: 10,
            duration: '60s',
            gracefulStop: '10s',
        },
    },
    thresholds: {
        // Required by the task. Any 4xx/5xx (including a Hobby quota response)
        // fails this threshold.
        http_req_failed: ['rate<0.01'],
    },
    // k6's default summary omits p50/p99; make the summary show both.
    summaryTrendStats: ['avg', 'min', 'med', 'max', 'p(50)', 'p(90)', 'p(95)', 'p(99)'],
};

const TARGETS = [
    { name: 'login', path: '/kasir/login', accept: 'text/html,application/xhtml+xml' },
    { name: 'health', path: '/mining/health', accept: 'application/json' },
];

export default function () {
    const target = TARGETS[Math.floor(Math.random() * TARGETS.length)];
    const res = http.get(`${BASE_URL}${target.path}`, {
        headers: { Accept: target.accept },
        tags: { target: target.name },
        redirects: 5,
        timeout: '30s',
    });

    if (target.name === 'login') {
        loginTrend.add(res.timings.duration);
        check(res, {
            'login status 200': (r) => r.status === 200,
            'login page contains MinePOS': (r) => typeof r.body === 'string' && r.body.includes('MinePOS'),
        });
    } else {
        healthTrend.add(res.timings.duration);
        check(res, {
            'health status 200': (r) => r.status === 200,
            'health body status=ok': (r) => {
                try {
                    return JSON.parse(r.body).status === 'ok';
                } catch (_) {
                    return false;
                }
            },
        });
    }

    // Keep the sample small. 10 VUs * ~1 request/s is ~600 requests over 60 s.
    sleep(0.5);
}
