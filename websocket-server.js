import crypto from 'crypto';
import fs from 'fs';
import http from 'http';
import path from 'path';
import { WebSocketServer, WebSocket } from 'ws';

// Load WS_PUBLISH_SECRET or APP_KEY from .env when not explicitly provided via process.env
function loadEnvValues() {
    const envPath = path.resolve(process.cwd(), '.env');
    const values = {};
    if (!fs.existsSync(envPath)) return values;
    try {
        const lines = fs.readFileSync(envPath, 'utf8').split(/\r?\n/);
        for (const line of lines) {
            const trimmed = line.trim();
            if (!trimmed || trimmed.startsWith('#')) continue;
            const eq = trimmed.indexOf('=');
            if (eq === -1) continue;
            const key = trimmed.slice(0, eq).trim();
            let val = trimmed.slice(eq + 1).trim();
            if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
                val = val.slice(1, -1);
            }
            values[key] = val;
        }
    } catch (_) {}
    return values;
}

const envFile = loadEnvValues();
const PORT = Number(process.env.WS_PORT || 8080);
const HOST = process.env.WS_HOST || '127.0.0.1';
const MAX_BODY_BYTES = 64 * 1024; // 64KB max publish payload

function deriveSharedSecret() {
    const explicit = process.env.WS_PUBLISH_SECRET || envFile.WS_PUBLISH_SECRET || '';
    if (explicit) return explicit;
    const appKey = process.env.APP_KEY || envFile.APP_KEY || '';
    if (!appKey) {
        throw new Error('WS_PUBLISH_SECRET or APP_KEY must be configured to run websocket-server.js securely.');
    }
    return crypto.createHmac('sha256', appKey).update('ebarangay-ws-secret').digest('hex');
}

const SHARED_SECRET = deriveSharedSecret();

function timingSafeEqualStr(a, b) {
    if (typeof a !== 'string' || typeof b !== 'string') return false;
    const bufA = Buffer.from(a);
    const bufB = Buffer.from(b);
    if (bufA.length !== bufB.length) return false;
    return crypto.timingSafeEqual(bufA, bufB);
}

function isLoopbackAddress(addr) {
    return addr === '127.0.0.1' || addr === '::1' || addr === '::ffff:127.0.0.1';
}

function verifyClientToken(token) {
    if (typeof token !== 'string' || !token.includes('.')) return null;
    const [encoded, sig] = token.split('.');
    if (!encoded || !sig) return null;

    const expectedSig = crypto.createHmac('sha256', SHARED_SECRET).update(encoded).digest('hex');
    if (!timingSafeEqualStr(sig, expectedSig)) return null;

    try {
        const padded = encoded.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (encoded.length % 4)) % 4);
        const payload = JSON.parse(Buffer.from(padded, 'base64').toString('utf8'));
        if (!payload || typeof payload.uid !== 'number' || typeof payload.exp !== 'number') return null;
        if (payload.exp < Math.floor(Date.now() / 1000)) return null;
        const role = payload.role === 'admin' ? 'admin' : 'resident';
        return { uid: payload.uid, role };
    } catch (_) {
        return null;
    }
}

function shouldDeliverToClient(client, payload) {
    if (!client.auth) return false;

    // Admins receive all operational document request events
    if (client.auth.role === 'admin') {
        return true;
    }

    // Residents ONLY receive events explicitly targeted to their own user_id
    if (payload && payload.event === 'request.status_changed') {
        const targetUid = payload.data && payload.data.user_id !== undefined && payload.data.user_id !== null
            ? Number(payload.data.user_id)
            : null;
        return targetUid !== null && targetUid === client.auth.uid;
    }

    return false;
}

const server = http.createServer((req, res) => {
    const remoteIp = req.socket.remoteAddress || '';

    // Restrict HTTP control endpoints (/health, /publish) strictly to loopback
    if (!isLoopbackAddress(remoteIp)) {
        res.writeHead(403, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ error: 'Forbidden' }));
        return;
    }

    // Health check endpoint (loopback only)
    if (req.method === 'GET' && req.url === '/health') {
        res.writeHead(200, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ status: 'ok', clients: wss.clients.size, time: new Date().toISOString() }));
        return;
    }

    // Authenticated publish endpoint for PHP / Laravel backend
    if (req.method === 'POST' && req.url === '/publish') {
        const providedSecret = String(req.headers['x-ws-secret'] || '');
        if (!timingSafeEqualStr(providedSecret, SHARED_SECRET)) {
            res.writeHead(401, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ error: 'Unauthorized' }));
            return;
        }

        let body = '';
        let tooLarge = false;
        req.on('data', chunk => {
            body += chunk;
            if (Buffer.byteLength(body, 'utf8') > MAX_BODY_BYTES) {
                tooLarge = true;
                req.destroy();
            }
        });
        req.on('end', () => {
            if (tooLarge) {
                res.writeHead(413, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ error: 'Payload too large' }));
                return;
            }
            try {
                const payload = JSON.parse(body || '{}');
                const message = JSON.stringify(payload);
                let sentCount = 0;
                wss.clients.forEach(client => {
                    if (client.readyState === WebSocket.OPEN && shouldDeliverToClient(client, payload)) {
                        client.send(message);
                        sentCount++;
                    }
                });
                console.log(`[WebSocket] Broadcasted event "${payload.event || 'custom'}" to ${sentCount} authorized clients`);
                res.writeHead(200, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ success: true, deliveredTo: sentCount }));
            } catch (err) {
                res.writeHead(400, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify({ error: 'Invalid JSON payload' }));
            }
        });
        return;
    }

    res.writeHead(404);
    res.end();
});

const wss = new WebSocketServer({ server });

wss.on('connection', (ws, req) => {
    const url = new URL(req.url || '/', `http://${req.headers.host || '127.0.0.1'}`);
    const token = url.searchParams.get('token') || '';
    const auth = verifyClientToken(token);

    if (!auth) {
        ws.close(4001, 'Unauthorized');
        return;
    }

    ws.auth = auth;
    const ip = req.socket.remoteAddress;
    console.log(`[WebSocket] Authenticated ${auth.role}#${auth.uid} connected from ${ip} (Total clients: ${wss.clients.size})`);

    // Send welcome handshake
    ws.send(JSON.stringify({ event: 'connected', message: 'Connected to e-Barangay Real-time Service' }));

    ws.on('message', message => {
        try {
            const data = JSON.parse(message);
            if (data.type === 'ping') {
                ws.send(JSON.stringify({ type: 'pong' }));
            }
        } catch (_) {}
    });

    ws.on('close', () => {
        console.log(`[WebSocket] ${auth.role}#${auth.uid} disconnected (Remaining: ${wss.clients.size})`);
    });
});

server.listen(PORT, HOST, () => {
    console.log(`⚡ e-Barangay WebSocket Server running securely on ws://${HOST}:${PORT}`);
    console.log(`📡 Authenticated Broadcast API available at http://127.0.0.1:${PORT}/publish`);
});
