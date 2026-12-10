import http from 'k6/http';
import { check, sleep } from 'k6';

export const options = {
  stages: [
    { duration: '5s', target: 10 },
    { duration: '10s', target: 20 },
    { duration: '5s', target: 0 },
  ],
  thresholds: {
    http_req_failed: ['rate<0.01'],
    http_req_duration: ['p(95)<800'],
  },
};

const BASE_URL = __ENV.BASE_URL || 'http://localhost/icthub';

export default function () {
  const resLogin = http.get(`${BASE_URL}/login`);
  check(resLogin, {
    'login page 200': (r) => r.status === 200,
  });

  const resCss = http.get(`${BASE_URL}/assets/css/app.css`);
  check(resCss, {
    'app.css 200': (r) => r.status === 200,
  });

  const resOffline = http.get(`${BASE_URL}/offline.html`);
  check(resOffline, {
    'offline.html 200': (r) => r.status === 200,
  });

  const resManifest = http.get(`${BASE_URL}/manifest.json`);
  check(resManifest, {
    'manifest.json 200': (r) => r.status === 200,
  });

  sleep(0.5);
}
