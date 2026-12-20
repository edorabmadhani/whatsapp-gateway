// proxy.cjs — proxy depan DANWA (Node, tanpa dependensi).
//
// Satu port publik (PROXY_PORT, baku 8080) untuk dua proses:
//   /gerbang/socket.io*  -> gateway Node/Baileys (GATEWAY_PORT, baku 13715),
//                           prefix /gerbang DIBUANG karena gateway mendengarkan
//                           di path baku /socket.io. HTTP + WebSocket upgrade.
//   selain itu           -> panel Laravel `php -S` (PANEL_PORT, baku 8081).
//
// Tanpa pembuangan prefix, StartConnection dari browser tidak pernah sampai ke
// gateway dan QR tidak muncul, padahal POST /backend-generate-qr terlihat jalan.
//
// Header X-Forwarded-* diteruskan (Laravel memakai trustProxies('*')), supaya
// URL yang dibangun panel memakai skema/host publik, bukan http://127.0.0.1.
'use strict';

const http = require('http');
const net = require('net');

const LISTEN_HOST = process.env.PROXY_HOST || '0.0.0.0';
const LISTEN_PORT = parseInt(process.env.PROXY_PORT || '8080', 10);
const PANEL = { host: process.env.PANEL_HOST || '127.0.0.1', port: parseInt(process.env.PANEL_PORT || '8081', 10) };
const GATEWAY = { host: process.env.GATEWAY_HOST || '127.0.0.1', port: parseInt(process.env.PORT_NODE || process.env.GATEWAY_PORT || '13715', 10) };
const PREFIX = '/gerbang/socket.io';

function log(...args) {
  console.log(`[${new Date().toISOString()}] [proxy]`, ...args);
}

// Tentukan tujuan + path yang diteruskan.
function route(url) {
  if (url === PREFIX || url.startsWith(PREFIX + '/') || url.startsWith(PREFIX + '?')) {
    return { target: GATEWAY, path: url.slice('/gerbang'.length) };
  }
  return { target: PANEL, path: url };
}

function forwardedHeaders(req) {
  const h = { ...req.headers };
  const remote = req.socket.remoteAddress || '';
  h['x-forwarded-for'] = h['x-forwarded-for'] ? `${h['x-forwarded-for']}, ${remote}` : remote;
  if (!h['x-forwarded-proto']) h['x-forwarded-proto'] = req.socket.encrypted ? 'https' : 'http';
  if (!h['x-forwarded-host'] && h.host) h['x-forwarded-host'] = h.host;
  if (!h['x-forwarded-port']) {
    const hostPort = (h['x-forwarded-host'] || '').split(':')[1];
    h['x-forwarded-port'] = hostPort || (h['x-forwarded-proto'] === 'https' ? '443' : '80');
  }
  return h;
}

const server = http.createServer((req, res) => {
  const { target, path } = route(req.url);
  const upstream = http.request(
    { host: target.host, port: target.port, method: req.method, path, headers: forwardedHeaders(req) },
    (up) => {
      res.writeHead(up.statusCode || 502, up.headers);
      up.pipe(res);
    }
  );
  upstream.on('error', (err) => {
    log(`upstream ${target.host}:${target.port} gagal untuk ${req.method} ${req.url}: ${err.code || err.message}`);
    if (!res.headersSent) {
      res.writeHead(502, { 'content-type': 'text/plain; charset=utf-8' });
      res.end('502 Bad Gateway: layanan belakang belum siap\n');
    } else {
      res.destroy();
    }
  });
  req.on('aborted', () => upstream.destroy());
  req.pipe(upstream);
});

// WebSocket (socket.io) dan upgrade lain: terowongan TCP mentah.
server.on('upgrade', (req, socket, head) => {
  const { target, path } = route(req.url);
  const up = net.connect(target.port, target.host, () => {
    const headers = forwardedHeaders(req);
    let raw = `${req.method} ${path} HTTP/${req.httpVersion}\r\n`;
    for (const [k, v] of Object.entries(headers)) {
      for (const val of Array.isArray(v) ? v : [v]) raw += `${k}: ${val}\r\n`;
    }
    raw += '\r\n';
    up.write(raw);
    if (head && head.length) up.write(head);
    up.pipe(socket);
    socket.pipe(up);
  });
  const close = () => { up.destroy(); socket.destroy(); };
  up.on('error', (err) => { log(`upgrade ${target.host}:${target.port} gagal untuk ${req.url}: ${err.code || err.message}`); close(); });
  socket.on('error', close);
});

server.keepAliveTimeout = 65000;
server.headersTimeout = 66000;
server.listen(LISTEN_PORT, LISTEN_HOST, () => {
  log(`mendengarkan ${LISTEN_HOST}:${LISTEN_PORT} -> panel ${PANEL.host}:${PANEL.port}, ${PREFIX} -> gateway ${GATEWAY.host}:${GATEWAY.port}`);
});

for (const sig of ['SIGTERM', 'SIGINT']) {
  process.on(sig, () => { log(`${sig} diterima, berhenti`); server.close(() => process.exit(0)); setTimeout(() => process.exit(0), 3000).unref(); });
}
