import http from 'k6/http';
import { check, sleep } from 'k6';

const BASE = __ENV.BASE;
const COOKIE = __ENV.COOKIE;

export const options = {
    stages: [
        { duration: '1m', target: 20 },
        { duration: '4m', target: 20 },
        { duration: '30s', target: 0 },
    ],
    thresholds: {
        'http_req_failed': ['rate<0.01'],
        'http_req_duration{kind:page}': ['p(95)<2000'],
        'http_req_duration{kind:report}': ['p(95)<5000'],
    },
};

const pages = ['', '/journals', '/accounts', '/bills', '/invoices', '/budgets', '/grants'];
const reports = [
    '/reports/trial-balance?as_of=2026-12-31',
    '/reports/profit-and-loss?from=2026-01-01&to=2026-12-31',
    '/reports/balance-sheet?as_of=2026-12-31',
    '/reports/general-ledger?from=2026-01-01&to=2026-12-31',
];

function get(path, kind) {
    const res = http.get(`${BASE}${path}`, {
        headers: { Cookie: COOKIE, 'X-Inertia': 'true' },
        tags: { kind },
    });
    check(res, { 'status is 200': (r) => r.status === 200 });
}

export default function () {
    get(pages[Math.floor(Math.random() * pages.length)], 'page');
    sleep(1 + Math.random() * 2);
    if (Math.random() < 0.3) {
        get(reports[Math.floor(Math.random() * reports.length)], 'report');
    }
    sleep(1 + Math.random() * 3);
}
