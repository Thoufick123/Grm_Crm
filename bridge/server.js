// Universal Timezone Enforcement for India Standard Time (IST, UTC+5:30)
process.env.TZ = 'Asia/Kolkata';

/**
 * GRM WHATSAPP CRM — MULTI-ACCOUNT WEBSOCKET (Socket.IO) & BAILEYS LIVE BRIDGE
 * Features:
 *  - Multi-WhatsApp Account Manager: Link multiple phone numbers via individual QR codes
 *  - Real-time Bidirectional WebSocket (Socket.IO) for Instant Chat & Zero-Latency Delivery
 *  - Voice Message & Media Player: Instant download & playback of WhatsApp Voice Notes (PTT)
 *  - Supports both Standard WhatsApp Numbers (@s.whatsapp.net) & WhatsApp Privacy LIDs (@lid)
 *  - Unified Inbound Channel Tagging (Identifies which WhatsApp account received the message)
 *  - Zero API Costs • Zero Monthly Fees
 */

const express = require('express');
const cors = require('cors');
const qrcode = require('qrcode');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

// Auto-load .env from root or bridge directory if present
[path.join(__dirname, '..', '.env'), path.join(__dirname, '.env')].forEach(envFile => {
    if (fs.existsSync(envFile)) {
        try {
            const raw = fs.readFileSync(envFile, 'utf8');
            raw.split(/\r?\n/).forEach(line => {
                const trimmed = line.trim();
                if (!trimmed || trimmed.startsWith('#')) return;
                const eq = trimmed.indexOf('=');
                if (eq !== -1) {
                    const k = trimmed.slice(0, eq).trim();
                    let v = trimmed.slice(eq + 1).trim().replace(/^["']|["']$/g, '');
                    if (!process.env[k]) process.env[k] = v;
                }
            });
        } catch (e) {}
    }
});
const normalizeEnvUrl = (raw, fallback = '') => {
    let val = String(raw || '').trim();
    if (!val) return fallback;
    if (val.includes(',')) {
        val = val.split(',').map(s => s.trim()).filter(Boolean)[0] || fallback;
    }
    if (val && !val.startsWith('http://') && !val.startsWith('https://')) {
        val = 'https://' + val;
    }
    return val.replace(/\/+$/, '');
};
const PHP_API_BASE = normalizeEnvUrl(process.env.PHP_API_BASE || process.env.CRM_URL || process.env.APP_URL, 'http://localhost:8000');
const http = require('http');
const pino = require('pino');
const { Server } = require('socket.io');
const { initVoiceSignaling, generateVoiceRoomToken, VOICE_ROOMS } = require('./voice-signaling');

const {
    default: makeWASocket,
    useMultiFileAuthState,
    makeCacheableSignalKeyStore,
    DisconnectReason,
    fetchLatestBaileysVersion,
    fetchLatestWaWebVersion,
    downloadMediaMessage,
    prepareWAMessageMedia,
    generateWAMessageFromContent,
    generateMessageIDV2,
    proto,
    Browsers
} = require('@whiskeysockets/baileys');

// In-memory SHA-256 cache for prepared WhatsApp CDN image handles (avoids re-uploading identical catalog photos)
const MEDIA_UPLOAD_CACHE = new Map();
const MEDIA_UPLOAD_CACHE_TTL_MS = 2 * 60 * 60 * 1000; // 2 hours
const MEDIA_UPLOAD_CACHE_MAX_ENTRIES = 150;

function getCachedImageMedia(accountId, sha256) {
    const key = `${accountId}:${sha256}`;
    const entry = MEDIA_UPLOAD_CACHE.get(key);
    if (!entry) return null;
    if (Date.now() - entry.ts > MEDIA_UPLOAD_CACHE_TTL_MS) {
        MEDIA_UPLOAD_CACHE.delete(key);
        return null;
    }
    // Refresh recency order
    MEDIA_UPLOAD_CACHE.delete(key);
    MEDIA_UPLOAD_CACHE.set(key, entry);
    return { ...entry.imageMessage };
}

function setCachedImageMedia(accountId, sha256, imageMessage) {
    const key = `${accountId}:${sha256}`;
    if (MEDIA_UPLOAD_CACHE.has(key)) MEDIA_UPLOAD_CACHE.delete(key);
    while (MEDIA_UPLOAD_CACHE.size >= MEDIA_UPLOAD_CACHE_MAX_ENTRIES) {
        const oldestKey = MEDIA_UPLOAD_CACHE.keys().next().value;
        if (!oldestKey) break;
        MEDIA_UPLOAD_CACHE.delete(oldestKey);
    }
    MEDIA_UPLOAD_CACHE.set(key, { ts: Date.now(), imageMessage: { ...imageMessage } });
}

async function prepareCachedImageMedia(activeAcc, itemBuf, itemMime) {
    const accountId = activeAcc.id || 'default';
    const sha256 = crypto.createHash('sha256').update(itemBuf).digest('hex');
    const cached = getCachedImageMedia(accountId, sha256);
    if (cached) {
        return { imageMessage: cached, cacheHit: true };
    }
    const prepared = await prepareWAMessageMedia(
        { image: itemBuf, mimetype: itemMime },
        { upload: activeAcc.sock.waUploadToServer }
    );
    if (!prepared || !prepared.imageMessage) {
        throw new Error('prepareWAMessageMedia returned no imageMessage');
    }
    setCachedImageMedia(accountId, sha256, prepared.imageMessage);
    return { imageMessage: { ...prepared.imageMessage }, cacheHit: false };
}

// Sliding-window concurrency worker pool (no batch barriers)
async function runWithConcurrency(items, concurrency, workerFn) {
    const results = new Array(items.length);
    let nextIndex = 0;
    const workerCount = Math.min(Math.max(1, concurrency), items.length);
    const workers = Array.from({ length: workerCount }, async () => {
        while (true) {
            const current = nextIndex++;
            if (current >= items.length) break;
            results[current] = await workerFn(items[current], current);
        }
    });
    await Promise.all(workers);
    return results;
}

// Patch Baileys image thumbnail generator to support Jimp v1.x class constructor
try {
    const messagesMedia = require('@whiskeysockets/baileys/lib/Utils/messages-media');
    const JimpModule = require('jimp');
    if (messagesMedia && JimpModule && JimpModule.Jimp) {
        messagesMedia.extractImageThumb = async (bufferOrFilePath, width = 32) => {
            if (bufferOrFilePath && typeof bufferOrFilePath.pipe === 'function') {
                const chunks = [];
                for await (const chunk of bufferOrFilePath) chunks.push(chunk);
                bufferOrFilePath = Buffer.concat(chunks);
            }
            const img = await JimpModule.Jimp.read(bufferOrFilePath);
            const dimensions = { width: img.width, height: img.height };
            const buffer = await img.resize({ w: width, mode: JimpModule.ResizeStrategy.BILINEAR }).getBuffer('image/jpeg', { quality: 50 });
            return { buffer, original: dimensions };
        };
        console.log('[Thumbnail Engine] Baileys Jimp v1 image thumbnailer successfully patched.');
    }
} catch (e) {
    console.warn('[Thumbnail Engine Warning]:', e.message);
}

const app = express();

// Strict CORS allowlist (allows localhost/127.0.0.1, configured CRM/APP URLs, Hostinger domains, and ALLOWED_ORIGINS)
const allowedOriginsList = (process.env.ALLOWED_ORIGINS || '')
    .split(',')
    .map(s => s.trim().replace(/\/+$/, ''))
    .filter(Boolean);
const configuredOrigins = [
    process.env.APP_URL,
    process.env.CRM_URL,
    process.env.PHP_API_BASE
].flatMap(v => String(v || '').split(',')).map(s => {
    try { return new URL(s.trim()).origin; } catch (e) { return ''; }
}).filter(Boolean);
function isAllowedBridgeOrigin(origin, callback) {
    if (!origin) return callback(null, true); // Server-to-server / curl / same-origin
    try {
        const clean = origin.replace(/\/+$/, '');
        const u = new URL(clean);
        const host = u.hostname.toLowerCase();
        if (
            host === 'localhost' ||
            host === '127.0.0.1' ||
            host === '::1' ||
            allowedOriginsList.includes(clean) ||
            configuredOrigins.includes(clean)
        ) {
            return callback(null, true);
        }
    } catch (e) {}
    return callback(null, false);
}

app.use(cors({ origin: isAllowedBridgeOrigin, credentials: true }));
app.use(express.json({ limit: '50mb' }));
app.use(express.urlencoded({ extended: true, limit: '50mb' }));
// Security Hardening: Block direct static serving of application root (.env, .php, .sql, .json)
app.use((req, res, next) => {
    const p = req.path.toLowerCase();
    if (p.endsWith('.env') || p.endsWith('.php') || p.endsWith('.sql') || p.endsWith('.json') || p.includes('/.') || p.includes('auth_sessions') || p.includes('node_modules')) {
        return res.status(403).json({ error: 'Access Denied: Static file access prohibited.' });
    }
    next();
});

// Serve only safe public assets needed by WebRTC and voice calling
app.use('/assets', express.static(path.resolve(__dirname, '../assets')));
app.get('/voice-call.html', (req, res) => {
    res.sendFile(path.resolve(__dirname, '../voice-call.html'));
});

const server = http.createServer(app);
// Keep HTTP keep-alive slightly above typical 60s reverse-proxy idle timeout on Hostinger
server.keepAliveTimeout = 65000;
server.headersTimeout = 66000;

const io = new Server(server, {
    cors: {
        origin: isAllowedBridgeOrigin,
        methods: ["GET", "POST"],
        credentials: true
    },
    transports: ['polling', 'websocket'],
    allowEIO3: true,
    pingTimeout: 25000,
    pingInterval: 10000
});

// --- Server-Sent Events (SSE) Client Registry & Broadcaster ---
const sseClients = new Set();

function broadcastSSE(event, data) {
    const payload = `event: ${event}\ndata: ${JSON.stringify(data || {})}\n\n`;
    for (const client of sseClients) {
        try {
            client.write(payload);
        } catch (err) {
            sseClients.delete(client);
        }
    }
}

// Hook into io.emit to mirror all bridge events to connected SSE listeners
const originalIoEmit = io.emit.bind(io);
io.emit = function (event, ...args) {
    originalIoEmit(event, ...args);
    try {
        broadcastSSE(event, args[0] !== undefined ? args[0] : {});
    } catch (e) {}
    return true;
};

// Authentication helpers: accept either server-to-server X-Bridge-Secret OR HMAC-signed per-user X-Bridge-Token
function getBridgeSecretValue() {
    return String(process.env.BRIDGE_RECEIPT_SECRET || process.env.BRIDGE_INTERNAL_SECRET || '');
}
function safeTimingEqual(a, b) {
    const ab = Buffer.from(String(a || ''), 'utf8');
    const bb = Buffer.from(String(b || ''), 'utf8');
    if (ab.length === 0 || ab.length !== bb.length) return false;
    return crypto.timingSafeEqual(ab, bb);
}
function verifyBridgeClientToken(rawToken) {
    const secret = getBridgeSecretValue();
    if (!secret || !rawToken) return false;
    try {
        const decoded = Buffer.from(String(rawToken), 'base64').toString('utf8');
        const parts = decoded.split('|');
        if (parts.length !== 3) return false;
        const [uid, tsStr, sig] = parts;
        const ts = parseInt(tsStr, 10);
        if (!uid || !ts || !sig) return false;
        const ageSec = Math.floor(Date.now() / 1000) - ts;
        if (ageSec < -300 || ageSec > 86400 * 7) return false; // 7-day token TTL with 5m skew allowance
        const expected = crypto.createHmac('sha256', secret).update(`${uid}|${tsStr}`).digest('hex');
        return safeTimingEqual(expected, sig);
    } catch (e) {
        return false;
    }
}
function isAuthorizedBridgeRequest(secretHeader, tokenHeader, tokenQuery) {
    const secret = getBridgeSecretValue();
    if (!secret) return false; // Fail closed when secret is not configured
    if (secretHeader && safeTimingEqual(secret, secretHeader)) return true;
    const tok = tokenHeader || tokenQuery || '';
    if (tok && verifyBridgeClientToken(tok)) return true;
    return false;
}
function requireBridgeAuth(req, res, next) {
    const p = (req.path || '').toLowerCase();
    if (p === '/' || p === '/api/health' || req.method === 'OPTIONS') return next();
    if (!p.startsWith('/api/') && p !== '/events') return next();
    const secretHeader = req.get('X-Bridge-Secret') || '';
    const tokenHeader = req.get('X-Bridge-Token') || '';
    const tokenQuery = (req.query && req.query.token) ? String(req.query.token) : '';
    if (isAuthorizedBridgeRequest(secretHeader, tokenHeader, tokenQuery)) {
        return next();
    }
    if (p === '/api/send' && typeof pushDiagEvent === 'function') {
        const mediaCount = Array.isArray(req.body?.mediaUrls) ? req.body.mediaUrls.length : (Array.isArray(req.body?.media_urls) ? req.body.media_urls.length : 0);
        if (mediaCount > 1 || req.body?.mediaUrls || req.body?.media_urls) {
            pushDiagEvent('bulkSend', {
                account_id: req.body?.accountId || null,
                status: 'REJECTED_HTTP_401',
                http_status: 401,
                requested: mediaCount,
                downloaded: 0,
                delivered: 0,
                failed: mediaCount,
                errors: ['UNAUTHORIZED: Valid bridge authentication required']
            });
        }
    }
    return res.status(401).json({ status: 'error', code: 'UNAUTHORIZED', message: 'Valid bridge authentication required.' });
}
app.use(requireBridgeAuth);

// Express SSE Endpoint (Accessible at /events and /api/events)
app.get(['/events', '/api/events'], (req, res) => {
    res.setHeader('Content-Type', 'text/event-stream; charset=UTF-8');
    res.setHeader('Cache-Control', 'no-cache, no-transform');
    res.setHeader('Connection', 'keep-alive');
    if (res.flushHeaders) res.flushHeaders();

    res.write('retry: 2000\n\n');
    res.write(': bridge_sse_connected\n\n');

    sseClients.add(res);

    const pingInterval = setInterval(() => {
        try {
            res.write(': ping\n\n');
        } catch (e) {
            clearInterval(pingInterval);
            sseClients.delete(res);
        }
    }, 15000);

    req.on('close', () => {
        clearInterval(pingInterval);
        sseClients.delete(res);
    });
});

// Prevent unhandled Baileys network drops from crashing bridge process
process.on('uncaughtException', (err) => {
    console.error('[Bridge FATAL - uncaughtException]:', err?.stack || err);
    // Allow logs to flush, then exit so PM2/Docker restarts cleanly instead of leaving a zombie process
    setTimeout(() => process.exit(1), 500);
});
process.on('unhandledRejection', (reason) => {
    console.error('[Bridge ERROR - unhandledRejection]:', reason?.stack || reason);
});

const PORT = process.env.PORT || 3000;
const SESSIONS_BASE_DIR = path.join(__dirname, 'auth_sessions');

// Ensure sessions directory exists
if (!fs.existsSync(SESSIONS_BASE_DIR)) {
    fs.mkdirSync(SESSIONS_BASE_DIR, { recursive: true });
}

// Migrate legacy single session if present
const legacyAuth = path.join(__dirname, 'auth_session');
const primaryAuth = path.join(SESSIONS_BASE_DIR, 'account_1');
if (fs.existsSync(legacyAuth) && !fs.existsSync(primaryAuth)) {
    try {
        fs.cpSync(legacyAuth, primaryAuth, { recursive: true });
    } catch (e) {
        console.warn('[Migration Notice]:', e.message);
    }
}

// Multi-Account Registry
const accounts = new Map(); // accountId -> AccountObject
const accountLocks = new Map(); // accountId -> { isConnecting: boolean, attempts: number }
const reconnectTimers = new Map(); // accountId -> NodeJS.Timeout

function clearReconnectTimer(accountId) {
    if (reconnectTimers.has(accountId)) {
        clearTimeout(reconnectTimers.get(accountId));
        reconnectTimers.delete(accountId);
    }
}
// Map phone/LID to destination JIDs
const jidMap = new Map();

// Bounded in-memory cache of real Baileys WAMessage payloads for retry/decryption handshakes
const WA_MESSAGE_CACHE = new Map();
const WA_MESSAGE_CACHE_MAX = 1500;
function cacheWaMessage(accountId, msgObj) {
    const id = msgObj?.key?.id;
    const message = msgObj?.message;
    if (!id || !message) return;
    const cacheKey = `${accountId}::${id}`;
    WA_MESSAGE_CACHE.set(cacheKey, message);
    if (WA_MESSAGE_CACHE.size > WA_MESSAGE_CACHE_MAX) {
        const oldestKey = WA_MESSAGE_CACHE.keys().next().value;
        if (oldestKey) WA_MESSAGE_CACHE.delete(oldestKey);
    }
}
const LID_TO_PHONE_MAP = new Map();
const PHONE_TO_LID_MAP = new Map();
const CONTACTS_CACHE = new Map(); // JID or LID -> { id, name, notify, verifiedName, phone }
const PROCESSED_MESSAGE_IDS = new Set();
const RECENT_OUTBOUND_UIDS = new Map(); // message_uid -> { promise, result, ts }
const OUTBOUND_DEDUP_TTL_MS = 5 * 60 * 1000;

async function runWithOutboundDedup(rawUid, fn) {
    const uid = rawUid ? String(rawUid).trim() : '';
    if (!uid) return fn();
    const now = Date.now();
    // Prune expired entries opportunistically
    if (RECENT_OUTBOUND_UIDS.size > 500) {
        for (const [k, v] of RECENT_OUTBOUND_UIDS.entries()) {
            if (now - v.ts > OUTBOUND_DEDUP_TTL_MS) RECENT_OUTBOUND_UIDS.delete(k);
        }
    }
    const existing = RECENT_OUTBOUND_UIDS.get(uid);
    if (existing && (now - existing.ts) < OUTBOUND_DEDUP_TTL_MS) {
        console.log(`🛡️ [Outbound Dedup] Skipping duplicate send for message_uid=${uid}`);
        if (existing.result) return existing.result;
        if (existing.promise) return existing.promise;
    }
    const entry = { promise: null, result: null, ts: now };
    entry.promise = (async () => {
        try {
            const res = await fn();
            entry.result = res;
            entry.ts = Date.now();
            return res;
        } catch (err) {
            RECENT_OUTBOUND_UIDS.delete(uid);
            throw err;
        }
    })();
    RECENT_OUTBOUND_UIDS.set(uid, entry);
    return entry.promise;
}
// Track unread incoming message keys for two-way read receipts (Scenario B: CRM -> WhatsApp)
const UNREAD_KEYS_BY_CHAT = new Map(); // phone/jid/customer_id -> [{ key, accountId, messageTimestamp }]
const CONTACTS_CACHE_MAX = 3000;
const UNREAD_KEYS_BY_CHAT_MAX = 800;
const UNREAD_KEYS_TTL_SEC = 72 * 3600; // 72h RAM expiry only (NEVER deletes MySQL/WhatsApp messages)
const JID_MAP_MAX = 4000;
const PROCESSED_MESSAGE_IDS_MAX = 5000;

function trimMapToMax(map, maxSize) {
    if (!(map instanceof Map) || map.size <= maxSize) return 0;
    const excess = map.size - maxSize;
    let removed = 0;
    for (const key of map.keys()) {
        map.delete(key);
        if (++removed >= excess) break;
    }
    return removed;
}

function trimMemoryCaches() {
    const stats = { contacts: 0, unreadChats: 0, unreadKeysExpired: 0, jidMap: 0, processedIds: 0, outboundUids: 0, pendingReceipts: 0 };
    try {
        stats.contacts = trimMapToMax(CONTACTS_CACHE, CONTACTS_CACHE_MAX);
        stats.jidMap = trimMapToMax(jidMap, JID_MAP_MAX);

        // Expire stale unread receipt keys in RAM (>72h) and cap tracked chats
        const nowSec = Math.floor(Date.now() / 1000);
        for (const [chatKey, arr] of UNREAD_KEYS_BY_CHAT.entries()) {
            if (!Array.isArray(arr) || arr.length === 0) {
                UNREAD_KEYS_BY_CHAT.delete(chatKey);
                stats.unreadChats++;
                continue;
            }
            const kept = arr.filter(item => {
                const ts = Number(item?.messageTimestamp || 0);
                const tsSec = ts > 1e11 ? Math.floor(ts / 1000) : ts;
                return !tsSec || (nowSec - tsSec) <= UNREAD_KEYS_TTL_SEC;
            });
            if (kept.length !== arr.length) {
                stats.unreadKeysExpired += (arr.length - kept.length);
                if (kept.length === 0) {
                    UNREAD_KEYS_BY_CHAT.delete(chatKey);
                    stats.unreadChats++;
                } else {
                    UNREAD_KEYS_BY_CHAT.set(chatKey, kept);
                }
            }
        }
        stats.unreadChats += trimMapToMax(UNREAD_KEYS_BY_CHAT, UNREAD_KEYS_BY_CHAT_MAX);

        if (PROCESSED_MESSAGE_IDS instanceof Set && PROCESSED_MESSAGE_IDS.size > PROCESSED_MESSAGE_IDS_MAX) {
            const excess = PROCESSED_MESSAGE_IDS.size - 2500;
            let removed = 0;
            for (const k of PROCESSED_MESSAGE_IDS) {
                PROCESSED_MESSAGE_IDS.delete(k);
                if (++removed >= excess) break;
            }
            stats.processedIds = removed;
        }

        const nowMs = Date.now();
        if (RECENT_OUTBOUND_UIDS instanceof Map) {
            for (const [k, v] of RECENT_OUTBOUND_UIDS.entries()) {
                if (nowMs - (v?.ts || 0) > OUTBOUND_DEDUP_TTL_MS) {
                    RECENT_OUTBOUND_UIDS.delete(k);
                    stats.outboundUids++;
                }
            }
            stats.outboundUids += trimMapToMax(RECENT_OUTBOUND_UIDS, 1000);
        }

        if (typeof PENDING_RECEIPTS !== 'undefined' && PENDING_RECEIPTS instanceof Map) {
            for (const [k, v] of PENDING_RECEIPTS.entries()) {
                if (nowMs - (v?.ts || 0) > PENDING_RECEIPTS_TTL_MS) {
                    PENDING_RECEIPTS.delete(k);
                    stats.pendingReceipts++;
                }
            }
        }
    } catch (e) {
        console.warn('[Memory Hygiene Notice]:', e.message);
    }
    return stats;
}
// Track live inbound Baileys WhatsApp calls for instant atomic pickup & ringing control
const ACTIVE_BAILEYS_CALLS = new Map(); // callId -> { callId, accountId, sock, callFrom, chatId, callerPn, customerName, callerPhone, cleanDigits, roomToken }

// Periodic cleanup for stale calls in memory (TTL 10 mins) to prevent memory leaks
setInterval(() => {
    const now = Date.now();
    for (const [cId, bCall] of ACTIVE_BAILEYS_CALLS.entries()) {
        const callTime = bCall.timestamp ? (bCall.timestamp > 1e11 ? bCall.timestamp : bCall.timestamp * 1000) : 0;
        if (callTime && (now - callTime) > 600000) {
            ACTIVE_BAILEYS_CALLS.delete(cId);
        }
    }
}, 300000);

// Scan and index all Baileys LID <-> Phone mappings
function indexAllLidMappings() {
    try {
        if (!fs.existsSync(SESSIONS_BASE_DIR)) return;
        const dirs = fs.readdirSync(SESSIONS_BASE_DIR, { withFileTypes: true })
            .filter(d => d.isDirectory())
            .map(d => d.name);

        for (const dir of dirs) {
            const sessionPath = path.join(SESSIONS_BASE_DIR, dir);
            if (!fs.existsSync(sessionPath)) continue;
            const files = fs.readdirSync(sessionPath);
            for (const file of files) {
                if (file.startsWith('lid-mapping-') && file.endsWith('.json')) {
                    try {
                        const fullPath = path.join(sessionPath, file);
                        const content = JSON.parse(fs.readFileSync(fullPath, 'utf8'));
                        if (typeof content === 'string') {
                            const valDigits = content.replace(/[^0-9]/g, '');
                            if (file.endsWith('_reverse.json')) {
                                const lidDigits = file.replace('lid-mapping-', '').replace('_reverse.json', '');
                                if (lidDigits && valDigits) {
                                    LID_TO_PHONE_MAP.set(lidDigits, valDigits);
                                    PHONE_TO_LID_MAP.set(valDigits, lidDigits);
                                }
                            } else {
                                const phoneDigits = file.replace('lid-mapping-', '').replace('.json', '');
                                if (phoneDigits && valDigits) {
                                    LID_TO_PHONE_MAP.set(valDigits, phoneDigits);
                                    PHONE_TO_LID_MAP.set(phoneDigits, valDigits);
                                }
                            }
                        }
                    } catch (e) { }
                }
            }
        }
        // Load shared root json mapping if present
        const sharedLidPath = path.resolve(__dirname, '..', 'lid_mappings.json');
        if (fs.existsSync(sharedLidPath)) {
            try {
                const shared = JSON.parse(fs.readFileSync(sharedLidPath, 'utf8'));
                for (const [k, v] of Object.entries(shared)) {
                    const kd = String(k).replace(/\D/g, '');
                    const vd = String(v).replace(/\D/g, '');
                    if (kd && vd) {
                        LID_TO_PHONE_MAP.set(kd, vd);
                        PHONE_TO_LID_MAP.set(vd, kd);
                    }
                }
            } catch (eShared) {}
        }
        console.log(`[LID Indexer] Loaded ${LID_TO_PHONE_MAP.size} bidirectional LID-to-Phone mappings into memory.`);
    } catch (e) {
        console.warn('[LID Indexer Warning]:', e.message);
    }
}
indexAllLidMappings();

const SHARED_LID_MAPPINGS_FILE = path.resolve(__dirname, '..', 'lid_mappings.json');

const _LID_DB_SYNCED_PAIRS = new Map();
const _LID_DB_MISS_CACHE = new Map();

function syncLidMappingToCrmDb(lidDigits, pnDigits, accountId = null) {
    const cleanLid = String(lidDigits || '').replace(/\D/g, '');
    const cleanPn = String(pnDigits || '').replace(/\D/g, '');
    if (cleanLid.length < 10 || cleanPn.length < 10 || cleanLid === cleanPn) return;
    const cacheKey = `${cleanLid}:${cleanPn}`;
    if (_LID_DB_SYNCED_PAIRS.has(cacheKey)) return;
    _LID_DB_SYNCED_PAIRS.set(cacheKey, Date.now());
    if (_LID_DB_SYNCED_PAIRS.size > 2000) {
        const firstKey = _LID_DB_SYNCED_PAIRS.keys().next().value;
        if (firstKey) _LID_DB_SYNCED_PAIRS.delete(firstKey);
    }
    _LID_DB_MISS_CACHE.delete(cleanLid);
    if (typeof callCrmApi === 'function') {
        callCrmApi('save_lid_mapping', {
            lid: cleanLid,
            phone: cleanPn,
            account_id: accountId || null
        }).catch(() => {});
    }
}

function saveLidMappingToDisk(lidDigits, pnDigits, accountId = null) {
    if (!lidDigits || !pnDigits) return;
    try {
        if (accountId) {
            const sDir = path.join(SESSIONS_BASE_DIR, accountId);
            if (fs.existsSync(sDir)) {
                fs.writeFileSync(path.join(sDir, `lid-mapping-${pnDigits}.json`), JSON.stringify(lidDigits));
                fs.writeFileSync(path.join(sDir, `lid-mapping-${lidDigits}_reverse.json`), JSON.stringify(pnDigits));
            }
        }
        let sharedMap = {};
        if (fs.existsSync(SHARED_LID_MAPPINGS_FILE)) {
            try { sharedMap = JSON.parse(fs.readFileSync(SHARED_LID_MAPPINGS_FILE, 'utf8')) || {}; } catch (e) {}
        }
        sharedMap[lidDigits] = pnDigits;
        sharedMap[pnDigits] = lidDigits;
        fs.writeFileSync(SHARED_LID_MAPPINGS_FILE, JSON.stringify(sharedMap, null, 2));
        syncLidMappingToCrmDb(lidDigits, pnDigits, accountId);
    } catch (e) {}
}

async function resolveLidToPhoneNumber(jidOrLid, currentSock = null, accountId = null) {
    if (!jidOrLid) return null;
    const target = jidOrLid.toString().trim();
    const cleanDigits = target.split('@')[0].replace(/\D/g, '');
    if (!cleanDigits) return null;

    // 1. Check in-memory map
    if (LID_TO_PHONE_MAP.has(cleanDigits)) {
        return LID_TO_PHONE_MAP.get(cleanDigits);
    }

    // 2. Check contacts cache
    const cachedContact = CONTACTS_CACHE.get(target) || CONTACTS_CACHE.get(cleanDigits);
    if (cachedContact?.phoneNumber) {
        const ph = cachedContact.phoneNumber.replace(/\D/g, '');
        if (ph && ph.length >= 10) {
            LID_TO_PHONE_MAP.set(cleanDigits, ph);
            PHONE_TO_LID_MAP.set(ph, cleanDigits);
            saveLidMappingToDisk(cleanDigits, ph, accountId);
            return ph;
        }
    }
    for (const [cId, cData] of CONTACTS_CACHE.entries()) {
        if (cData.lid === target || (cData.lid && cData.lid.includes(cleanDigits))) {
            if (cId.includes('@s.whatsapp.net')) {
                const ph = cId.split('@')[0].replace(/\D/g, '');
                if (ph && ph.length >= 10) {
                    LID_TO_PHONE_MAP.set(cleanDigits, ph);
                    PHONE_TO_LID_MAP.set(ph, cleanDigits);
                    saveLidMappingToDisk(cleanDigits, ph, accountId);
                    return ph;
                }
            }
        }
    }

    // 3. Query Baileys Signal Repository (Async USync)
    const activeSock = currentSock || (accountId && accounts.has(accountId) ? accounts.get(accountId)?.sock : null) || accounts.values().next().value?.sock;
    if (activeSock?.signalRepository?.lidMapping?.getPNForLID) {
        try {
            const formattedLid = target.includes('@lid') ? target : `${cleanDigits}@lid`;
            const resolvedPn = await activeSock.signalRepository.lidMapping.getPNForLID(formattedLid);
            if (resolvedPn) {
                const ph = resolvedPn.split('@')[0].replace(/\D/g, '');
                if (ph && ph.length >= 10) {
                    LID_TO_PHONE_MAP.set(cleanDigits, ph);
                    PHONE_TO_LID_MAP.set(ph, cleanDigits);
                    saveLidMappingToDisk(cleanDigits, ph, accountId);
                    console.log(`[Baileys Signal USync Hit] Resolved LID ${cleanDigits} -> PN ${ph}`);
                    return ph;
                }
            }
        } catch (eSignal) {}
    }

    // 4. Check shared JSON file on disk
    if (fs.existsSync(SHARED_LID_MAPPINGS_FILE)) {
        try {
            const sharedMap = JSON.parse(fs.readFileSync(SHARED_LID_MAPPINGS_FILE, 'utf8'));
            if (sharedMap && sharedMap[cleanDigits]) {
                const ph = String(sharedMap[cleanDigits]).replace(/\D/g, '');
                if (ph && ph.length >= 10) {
                    LID_TO_PHONE_MAP.set(cleanDigits, ph);
                    PHONE_TO_LID_MAP.set(ph, cleanDigits);
                    return ph;
                }
            }
        } catch (eDisk) {}
    }

    // 5. Fallback to shared MySQL lid_mappings table via CRM API (with 30s miss cache)
    const lastMiss = _LID_DB_MISS_CACHE.get(cleanDigits);
    if ((!lastMiss || (Date.now() - lastMiss) > 30000) && typeof callCrmApi === 'function') {
        try {
            const dbRes = await callCrmApi('resolve_lid_mapping', { lid: cleanDigits });
            if (dbRes && dbRes.status === 'success' && dbRes.phone) {
                const ph = String(dbRes.phone).replace(/\D/g, '');
                if (ph && ph.length >= 10) {
                    LID_TO_PHONE_MAP.set(cleanDigits, ph);
                    PHONE_TO_LID_MAP.set(ph, cleanDigits);
                    saveLidMappingToDisk(cleanDigits, ph, accountId);
                    return ph;
                }
            }
            _LID_DB_MISS_CACHE.set(cleanDigits, Date.now());
            if (_LID_DB_MISS_CACHE.size > 2000) {
                const fk = _LID_DB_MISS_CACHE.keys().next().value;
                if (fk) _LID_DB_MISS_CACHE.delete(fk);
            }
        } catch (eDbLid) {}
    }

    return null;
}

// Brand Configuration
let BRAND_NAME = 'GRM Garments'; // Overridden by whatsapp_account_config.json on load
let BRAND_TAGLINE = 'Premium Kids & Maternity Wear';

// Autonomous Server-Side Auto-Responder Configuration & Cache
const lastAutoReplyMap = new Map();
let autoReplyConfig = {
    enabled: false,
    cooldownMinutes: 0, // 0 = Instant reply on every message
    keywordMatching: true
};
let autoReplyRules = [];

// Dynamic Auto-Reply Engine: ONLY rules configured in Auto-Reply Module are matched & sent
function getInteractiveResponse(cleanMsg, custName, senderKey, senderNumber, senderJid, cleanNumber) {
    const brand = BRAND_NAME || 'GRM Garments Official';
    const name = custName ? custName.split(' ')[0] : 'there';
    const key = (cleanMsg || '').trim().toLowerCase();
    if (!key) return null;

    loadBrandConfig(); // Always ensure latest rules from whatsapp_account_config.json
    if (!Array.isArray(autoReplyRules) || autoReplyRules.length === 0) {
        return null;
    }

    for (const rule of autoReplyRules) {
        if (rule.enabled === false) continue;
        if (rule.autoSend === false) continue;

        const keywords = Array.isArray(rule.keywords)
            ? rule.keywords
            : (typeof rule.keywords === 'string' ? rule.keywords.split(',').map(k => k.trim()) : []);

        const allTriggers = [...keywords];
        if (rule.name && typeof rule.name === 'string') allTriggers.push(rule.name);

        let matched = false;
        let matchedKw = '';
        for (const kw of allTriggers) {
            const cleanKw = (kw || '').trim().toLowerCase();
            if (!cleanKw) continue;
            if (rule.matchType === 'exact') {
                if (key === cleanKw) { matched = true; matchedKw = cleanKw; break; }
            } else {
                if (key.includes(cleanKw) || cleanKw.includes(key)) { matched = true; matchedKw = cleanKw; break; }
            }
        }

        if (matched) {
            console.log(`[Auto-Reply Engine] 🎯 Matched Auto-Module Rule "${rule.name}" (kw: "${matchedKw}") for customer: "${cleanMsg}"`);
            let customText = (rule.replyText || '')
                .replace(/{customer_name}/g, name)
                .replace(/{brand_name}/g, brand)
                .replace(/{business_phone}/g, senderNumber || cleanNumber || '');

            if (customText.trim()) {
                return {
                    type: 'text',
                    ruleId: rule.id,
                    ruleName: rule.name,
                    text: customText
                };
            }
        }
    }

    // No hardcoded fallback templates! If no auto-module rule matches, return null
    return null;
}

async function getImageBuffer(url) {
    if (!url) return null;
    try {
        // 1. Data URL (Base64) - direct memory buffer decode (0 network latency)
        if (typeof url === 'string' && (url.startsWith('data:') || url.startsWith('/9j/') || url.startsWith('iVBORw0KGgo'))) {
            let base64Data = url;
            if (url.includes('base64,')) {
                base64Data = url.split('base64,')[1];
            } else if (url.startsWith('data:')) {
                base64Data = url.split(',')[1] || url;
            }
            return Buffer.from(base64Data.trim().replace(/\s+/g, ''), 'base64');
        }

        // 2. Direct local file resolution for any URL or path containing uploads/
        if (typeof url === 'string') {
            const lowerUrl = url.toLowerCase();
            const uploadIdx = lowerUrl.indexOf('uploads');
            if (uploadIdx !== -1) {
                const relPath = url.substring(uploadIdx).split('?')[0].replace(/\//g, path.sep);
                const candidates = [
                    path.resolve(__dirname, '..', relPath),
                    path.resolve(__dirname, relPath),
                    path.resolve(process.cwd(), relPath),
                    path.resolve(process.cwd(), '..', relPath),
                    path.resolve('D:\\CRM_APP\\Grm_Crm', relPath),
                    path.resolve('D:\\CRM_APP', relPath)
                ];
                for (const c of candidates) {
                    if (fs.existsSync(c) && fs.statSync(c).isFile()) {
                        return fs.readFileSync(c);
                    }
                }
            }
        }

        // 3. General local relative path or root path
        if (typeof url === 'string') {
            const cleanPath = url.replace(/^[\/\\]+/, '').replace(/\//g, path.sep);
            const candidates = [
                path.resolve(__dirname, '..', cleanPath),
                path.resolve(__dirname, cleanPath),
                path.resolve(process.cwd(), cleanPath),
                path.resolve('D:\\CRM_APP\\Grm_Crm', cleanPath),
                path.resolve('D:\\CRM_APP', cleanPath)
            ];
            for (const candidate of candidates) {
                if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) {
                    return fs.readFileSync(candidate);
                }
            }
        }

        // 4. Online Web URL (http / https)
        if (typeof url === 'string' && (url.startsWith('http://') || url.startsWith('https://'))) {
            if (typeof fetch === 'function') {
                const res = await fetch(url, {
                    signal: typeof AbortSignal !== 'undefined' && AbortSignal.timeout ? AbortSignal.timeout(12000) : undefined,
                    headers: {
                        'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                        'Accept': 'image/jpeg,image/png,*/*;q=0.8'
                    }
                });
                if (!res.ok) throw new Error(`HTTP ${res.status} downloading ${url.slice(0, 80)}`);
                const arrayBuf = await res.arrayBuffer();
                return Buffer.from(arrayBuf);
            }
        }

        // 5. Remote Hostinger Fallback for relative paths like uploads/media/...
        if (typeof url === 'string' && !url.startsWith('http://') && !url.startsWith('https://') && !url.startsWith('data:')) {
            const cleanRel = url.replace(/^[/\\]+/, '');
            const candidateUrls = [
                `${CRM_BASE_URL}/${cleanRel}`,
                `${PHP_API_BASE}/${cleanRel}`,
                `http://localhost:8000/${cleanRel}`,
                `http://localhost/${cleanRel}`
            ];
            for (const remoteUrl of candidateUrls) {
                if (typeof fetch === 'function') {
                    try {
                        const res = await fetch(remoteUrl, {
                            headers: {
                                'User-Agent': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                                'Accept': 'image/avif,image/webp,image/apng,image/svg+xml,image/*,*/*;q=0.8'
                            }
                        });
                        if (res.ok) {
                            const arrayBuf = await res.arrayBuffer();
                            return Buffer.from(arrayBuf);
                        }
                    } catch (e) {}
                }
            }
        }
    } catch (e) {
        console.warn(`[Image Buffer Fetch Failed for ${url?.slice?.(0, 80)}]:`, e.message);
    }
    return null;
}

async function getAudioBuffer(url) {
    if (!url) return null;
    try {
        if (typeof url === 'string' && (url.startsWith('data:audio/') || url.startsWith('data:video/'))) {
            const base64Data = url.split(',')[1] || url.replace(/^data:[^;]+;base64,/, '');
            return Buffer.from(base64Data, 'base64');
        }
        if (typeof url === 'string') {
            const rawUrl = url.split('?')[0];
            const cleanPath = rawUrl.replace(/^[/\\]+/, '').replace(/\//g, path.sep);
            const candidates = [
                path.resolve(__dirname, '..', cleanPath),
                path.resolve(__dirname, cleanPath),
                path.resolve('d:/crm-app/crm-app', cleanPath)
            ];
            for (const candidate of candidates) {
                if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) {
                    return fs.readFileSync(candidate);
                }
            }
        }
        if (typeof url === 'string' && (url.startsWith('http://') || url.startsWith('https://'))) {
            if (typeof fetch === 'function') {
                const res = await fetch(url);
                if (res.ok) {
                    const arrayBuf = await res.arrayBuffer();
                    return Buffer.from(arrayBuf);
                }
            }
        }
        // Remote Hostinger Fallback for relative paths like uploads/voice/...
        if (typeof url === 'string' && !url.startsWith('http://') && !url.startsWith('https://') && !url.startsWith('data:')) {
            const remoteUrl = `${CRM_BASE_URL}/${url.replace(/^[/\\]+/, '')}`;
            if (typeof fetch === 'function') {
                try {
                    const res = await fetch(remoteUrl);
                    if (res.ok) {
                        const arrayBuf = await res.arrayBuffer();
                        return Buffer.from(arrayBuf);
                    }
                } catch (e) {}
            }
        }
    } catch (e) {
        console.warn(`[Audio Buffer Fetch Failed for ${url?.slice?.(0, 80)}]:`, e.message);
    }
    return null;
}

// Detect FFmpeg for WhatsApp PTT voice note audio transcoding
let ffmpegBinPath = null;
const possibleFfmpegPaths = [
    path.resolve(__dirname, 'node_modules', '@ffmpeg-installer', 'win32-x64', 'ffmpeg.exe'),
    path.resolve(__dirname, 'node_modules', '@ffmpeg-installer', 'linux-x64', 'ffmpeg'),
    path.resolve(__dirname, 'node_modules', '@ffmpeg-installer', 'darwin-x64', 'ffmpeg'),
    path.resolve(__dirname, '..', 'bridge', 'node_modules', '@ffmpeg-installer', 'win32-x64', 'ffmpeg.exe'),
    path.resolve(__dirname, '..', 'bridge', 'node_modules', '@ffmpeg-installer', 'linux-x64', 'ffmpeg'),
    path.resolve(__dirname, '..', 'node_modules', '@ffmpeg-installer', 'win32-x64', 'ffmpeg.exe'),
    path.resolve(__dirname, '..', 'node_modules', '@ffmpeg-installer', 'linux-x64', 'ffmpeg'),
    path.resolve(process.cwd(), 'bridge', 'node_modules', '@ffmpeg-installer', 'win32-x64', 'ffmpeg.exe'),
    path.resolve(process.cwd(), 'bridge', 'node_modules', '@ffmpeg-installer', 'linux-x64', 'ffmpeg'),
    '/usr/bin/ffmpeg',
    '/usr/local/bin/ffmpeg'
];
for (const p of possibleFfmpegPaths) {
    if (fs.existsSync(p)) {
        ffmpegBinPath = p;
        console.log('[FFmpeg Audio Engine] Loaded binary from direct path:', ffmpegBinPath);
        break;
    }
}
if (!ffmpegBinPath) {
    try {
        const ffmpegInstaller = require(path.resolve(__dirname, 'node_modules', '@ffmpeg-installer', 'ffmpeg'));
        if (ffmpegInstaller && ffmpegInstaller.path && fs.existsSync(ffmpegInstaller.path)) {
            ffmpegBinPath = ffmpegInstaller.path;
            console.log('[FFmpeg Audio Engine] Loaded binary from @ffmpeg-installer/ffmpeg:', ffmpegBinPath);
        }
    } catch (e) {
        try {
            const ffmpegInstaller = require('@ffmpeg-installer/ffmpeg');
            if (ffmpegInstaller && ffmpegInstaller.path && fs.existsSync(ffmpegInstaller.path)) {
                ffmpegBinPath = ffmpegInstaller.path;
                console.log('[FFmpeg Audio Engine] Loaded binary from global @ffmpeg-installer/ffmpeg:', ffmpegBinPath);
            }
        } catch (e2) {
            try {
                const { execSync } = require('child_process');
                const out = execSync(process.platform === 'win32' ? 'where ffmpeg' : 'which ffmpeg', { encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] }).trim();
                const firstPath = out.split(/[\r\n]+/)[0]?.trim();
                if (firstPath && fs.existsSync(firstPath)) {
                    ffmpegBinPath = firstPath;
                    console.log('[FFmpeg Audio Engine] Loaded binary from system PATH:', ffmpegBinPath);
                }
            } catch (e3) {
                console.warn('[FFmpeg Audio Engine] Could not load FFmpeg binary:', e2.message);
            }
        }
    }
}

/**
 * Transcodes any audio (MP3, WebM, WAV, AAC) into WhatsApp-native Opus OGG format.
 * WhatsApp PTT voice notes STRICTLY require libopus inside an OGG container at 48000Hz mono.
 */
async function convertToWhatsAppOpus(inputBuffer, inputExt = 'mp3') {
    if (!inputBuffer || !inputBuffer.length) return null;

    // Detect actual container magic bytes
    let actualExt = inputExt || 'mp3';
    if (inputBuffer.length >= 4) {
        if (inputBuffer[0] === 0x1A && inputBuffer[1] === 0x45 && inputBuffer[2] === 0xDF && inputBuffer[3] === 0xA3) {
            actualExt = 'webm';
        } else if (inputBuffer[0] === 0x4F && inputBuffer[1] === 0x67 && inputBuffer[2] === 0x67 && inputBuffer[3] === 0x53) {
            actualExt = 'ogg';
        } else if (inputBuffer[0] === 0x52 && inputBuffer[1] === 0x49 && inputBuffer[2] === 0x46 && inputBuffer[3] === 0x46) {
            actualExt = 'wav';
        } else if ((inputBuffer[0] === 0x49 && inputBuffer[1] === 0x44 && inputBuffer[2] === 0x33) || (inputBuffer[0] === 0xFF && (inputBuffer[1] & 0xE0) === 0xE0)) {
            actualExt = 'mp3';
        }
    }

    if (!ffmpegBinPath) {
        console.warn('[Audio Transcode] FFmpeg binary not available, falling back to raw buffer');
        return inputBuffer;
    }

    const tempDir = path.resolve(__dirname, '..', 'uploads', 'voice', 'temp');
    if (!fs.existsSync(tempDir)) fs.mkdirSync(tempDir, { recursive: true });

    const rand = Math.random().toString(36).substring(2, 7);
    const tempIn = path.join(tempDir, `ptt_in_${Date.now()}_${rand}.${actualExt}`);
    const tempOut = path.join(tempDir, `ptt_out_${Date.now()}_${rand}.ogg`);

    try {
        fs.writeFileSync(tempIn, inputBuffer);
        const { execSync } = require('child_process');
        // Transcode to strict WhatsApp PTT standard: 16000Hz, mono, libopus in clean ogg container (strips browser metadata)
        const cmd = `"${ffmpegBinPath}" -y -fflags +genpts+igndts -avoid_negative_ts make_zero -i "${tempIn}" -map_metadata -1 -vn -c:a libopus -b:a 24k -ar 16000 -ac 1 -vbr on -compression_level 10 -application voip -f ogg "${tempOut}"`;
        execSync(cmd, { stdio: 'ignore', timeout: 10000 });
        if (fs.existsSync(tempOut) && fs.statSync(tempOut).size > 0) {
            const converted = fs.readFileSync(tempOut);
            const isValidOggOpus = (converted.length > 28 &&
                converted[0] === 0x4F && converted[1] === 0x67 && converted[2] === 0x67 && converted[3] === 0x53 &&
                converted.indexOf(Buffer.from('OpusHead')) !== -1);
            if (isValidOggOpus) {
                console.log(`[Audio Transcode] Successfully transcoded ${inputBuffer.length} bytes (${actualExt}) -> ${converted.length} bytes (WhatsApp Opus OGG)`);
                return converted;
            }
        }
    } catch (err) {
        console.warn('[Audio Transcode Warning]:', err.message);
    } finally {
        try { if (fs.existsSync(tempIn)) fs.unlinkSync(tempIn); } catch (e) {}
        try { if (fs.existsSync(tempOut)) fs.unlinkSync(tempOut); } catch (e) {}
    }
    return null;
}

const configFilePath = path.join(__dirname, '..', 'whatsapp_account_config.json');
function loadBrandConfig() {
    try {
        if (fs.existsSync(configFilePath)) {
            const rawCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
            if (rawCfg.brand_name) BRAND_NAME = rawCfg.brand_name;
            if (rawCfg.brand_tagline) BRAND_TAGLINE = rawCfg.brand_tagline;
            if (typeof rawCfg.autoReplyEnabled === 'boolean') autoReplyConfig.enabled = rawCfg.autoReplyEnabled;
            if (Array.isArray(rawCfg.autoReplyRules)) autoReplyRules = rawCfg.autoReplyRules;
        }
    } catch (e) { }
}
loadBrandConfig();

const DEFAULT_ACCOUNT_DEFINITIONS = [
    { id: 'account_1', label: 'Primary WhatsApp' },
    { id: 'account_2', label: 'WhatsApp Business (account_2)' }
];

// Persistent Slot-to-Phone Pinning (prevents account_1 <-> account_2 swaps across restarts)
const SLOT_PINS_FILE = path.join(SESSIONS_BASE_DIR, '.slot_pins.json');
const SLOT_PHONE_PINS = new Map(); // slotId -> phone10
const ENV_PINNED_PHONES = new Map(); // optional PINNED_ACCOUNT_PHONES="account_1=+91...,account_2=+91..."

function extractPhone10(val) {
    if (!val) return '';
    const digits = String(val).split(':')[0].split('@')[0].replace(/[^0-9]/g, '');
    return digits.length >= 10 ? digits.slice(-10) : '';
}

function parseEnvPinnedPhones() {
    ENV_PINNED_PHONES.clear();
    const raw = String(process.env.PINNED_ACCOUNT_PHONES || '').trim();
    if (!raw) return;
    for (const pair of raw.split(',')) {
        const idx = pair.indexOf('=');
        if (idx <= 0) continue;
        const slot = pair.slice(0, idx).trim();
        const phone10 = extractPhone10(pair.slice(idx + 1).trim());
        if (slot && phone10.length === 10) {
            ENV_PINNED_PHONES.set(slot, phone10);
        }
    }
}

function loadSlotPinsFromDisk() {
    parseEnvPinnedPhones();
    SLOT_PHONE_PINS.clear();
    try {
        if (fs.existsSync(SLOT_PINS_FILE)) {
            const parsed = JSON.parse(fs.readFileSync(SLOT_PINS_FILE, 'utf8'));
            if (parsed && typeof parsed === 'object') {
                for (const [slot, val] of Object.entries(parsed)) {
                    const phone10 = extractPhone10(val);
                    if (slot && phone10.length === 10) {
                        SLOT_PHONE_PINS.set(slot, phone10);
                    }
                }
            }
        }
    } catch (e) {
        console.warn('[Slot Guard] Could not load .slot_pins.json:', e.message);
    }
    // Environment overrides take highest precedence
    for (const [slot, phone10] of ENV_PINNED_PHONES.entries()) {
        SLOT_PHONE_PINS.set(slot, phone10);
    }
}

function saveSlotPinsToDisk() {
    try {
        if (!fs.existsSync(SESSIONS_BASE_DIR)) {
            fs.mkdirSync(SESSIONS_BASE_DIR, { recursive: true });
        }
        const obj = {};
        for (const [slot, phone10] of SLOT_PHONE_PINS.entries()) {
            if (slot && phone10 && phone10.length === 10) obj[slot] = phone10;
        }
        const tmp = `${SLOT_PINS_FILE}.tmp`;
        fs.writeFileSync(tmp, JSON.stringify(obj, null, 2), 'utf8');
        fs.renameSync(tmp, SLOT_PINS_FILE);
    } catch (e) {
        console.warn('[Slot Guard] Could not persist .slot_pins.json:', e.message);
    }
}

function checkSlotPhonePin(accountId, rawPhone) {
    const actual10 = extractPhone10(rawPhone);
    if (actual10.length !== 10) return { ok: true, phone10: '' };

    // 1. Check explicit env pin for this slot first
    if (ENV_PINNED_PHONES.has(accountId)) {
        const envExpected = ENV_PINNED_PHONES.get(accountId);
        if (envExpected !== actual10) {
            return { ok: false, code: 'PINNED_PHONE_MISMATCH', slot: accountId, expected_phone_10: envExpected, actual_phone_10: actual10 };
        }
    }

    // 2. Check if another slot owns this exact phone number (swap / duplicate guard)
    for (const [otherSlot, pinned10] of ENV_PINNED_PHONES.entries()) {
        if (otherSlot !== accountId && pinned10 === actual10) {
            return { ok: false, code: 'SLOT_PHONE_SWAP', slot: accountId, owner_slot: otherSlot, expected_phone_10: ENV_PINNED_PHONES.get(accountId) || SLOT_PHONE_PINS.get(accountId) || null, actual_phone_10: actual10 };
        }
    }
    for (const [otherSlot, pinned10] of SLOT_PHONE_PINS.entries()) {
        if (otherSlot !== accountId && pinned10 === actual10) {
            return { ok: false, code: 'SLOT_PHONE_SWAP', slot: accountId, owner_slot: otherSlot, expected_phone_10: SLOT_PHONE_PINS.get(accountId) || null, actual_phone_10: actual10 };
        }
    }

    // 3. Check persisted pin for this slot (blocks silent replacement without disconnect/reset)
    if (SLOT_PHONE_PINS.has(accountId)) {
        const expected10 = SLOT_PHONE_PINS.get(accountId);
        if (expected10 && expected10 !== actual10) {
            return { ok: false, code: 'SLOT_PHONE_CHANGED', slot: accountId, expected_phone_10: expected10, actual_phone_10: actual10 };
        }
    }

    return { ok: true, phone10: actual10 };
}

function recordSlotPhonePin(accountId, rawPhone) {
    const phone10 = extractPhone10(rawPhone);
    if (!accountId || phone10.length !== 10) return;
    if (SLOT_PHONE_PINS.get(accountId) === phone10) return;
    SLOT_PHONE_PINS.set(accountId, phone10);
    saveSlotPinsToDisk();
}

function clearSlotPhonePin(accountId) {
    if (!accountId || ENV_PINNED_PHONES.has(accountId)) return;
    if (SLOT_PHONE_PINS.delete(accountId)) {
        saveSlotPinsToDisk();
    }
}

loadSlotPinsFromDisk();

// Helper to get all accounts summary (sorted numerically so account_1 is always primary)
function getAccountsSummary() {
    const list = [];
    const seen = new Set();
    for (const [id, acc] of accounts.entries()) {
        seen.add(id);
        list.push({
            id: acc.id,
            label: acc.label,
            status: acc.status,
            connected_number: acc.connectedNumber,
            connected_name: acc.connectedName,
            pinned_phone_10: SLOT_PHONE_PINS.get(id) || null,
            slot_mismatch: acc.slotMismatch || null,
            qr_image: acc.qrImage,
            last_active: acc.lastActive
        });
    }
    // Include default slots if not yet actively started
    for (const def of DEFAULT_ACCOUNT_DEFINITIONS) {
        if (!seen.has(def.id)) {
            list.push({
                id: def.id,
                label: def.label,
                status: 'DISCONNECTED',
                connected_number: null,
                connected_name: null,
                pinned_phone_10: SLOT_PHONE_PINS.get(def.id) || null,
                slot_mismatch: null,
                qr_image: null,
                last_active: null
            });
        }
    }
    list.sort((a, b) => String(a.id).localeCompare(String(b.id), undefined, { numeric: true }));
    return list;
}

// Broadcast Status update to all connected Socket.IO clients
function broadcastAccountsUpdate() {
    const summary = getAccountsSummary();
    const primary = summary.find(a => a.id === 'account_1') || summary[0] || { status: 'DISCONNECTED', connected_number: null, qr_image: null };
    io.emit('bridge:accounts', {
        status: 'success',
        accounts: summary,
        primary_account: primary,
        timestamp: new Date().toISOString()
    });

    io.emit('bridge:status', {
        status: 'success',
        connection: primary.status,
        qr_image: primary.qr_image,
        connected_number: primary.connected_number,
        connected_name: primary.connected_name,
        accounts_count: summary.length,
        timestamp: new Date().toISOString()
    });
}



const IS_REMOTE_ENV = Boolean(process.env.REMOTE_BRIDGE || process.env.RENDER || process.env.HOSTINGER || __dirname.includes('hostingersite'));
function resolveCrmBaseUrl() {
    const fallback = IS_REMOTE_ENV ? '' : 'http://localhost:8000';
    return normalizeEnvUrl(process.env.CRM_URL || process.env.PHP_API_BASE || process.env.APP_URL, fallback);
}
const CRM_BASE_URL = resolveCrmBaseUrl();

let BRIDGE_CONFIG_STATUS = { valid: true, error: null, code: null, checkedAt: null };

function logBridgeEvent(level, event, details = {}) {
    const safeDetails = {};
    for (const [k, v] of Object.entries(details || {})) {
        if (/secret|token|key|password|creds|auth/i.test(k)) {
            safeDetails[k] = '[REDACTED]';
        } else {
            safeDetails[k] = v;
        }
    }
    const entry = {
        timestamp: new Date().toISOString(),
        level: level || 'INFO',
        event,
        instance_id: typeof BRIDGE_INSTANCE_ID !== 'undefined' ? BRIDGE_INSTANCE_ID : 'boot',
        ...safeDetails
    };
    const line = `[${entry.timestamp}] [${entry.level}] [${entry.event}] ${JSON.stringify(entry)}`;
    if (level === 'ERROR') console.error(line);
    else if (level === 'WARN') console.warn(line);
    else console.log(line);
}

async function validateBridgeEnvironment() {
    const hasPhpBase = Boolean(CRM_BASE_URL);
    const hasSecret = Boolean(BRIDGE_RECEIPT_SECRET);
    if (IS_REMOTE_ENV && (!hasPhpBase || !hasSecret)) {
        const missing = [];
        if (!hasPhpBase) missing.push('PHP_API_BASE');
        if (!hasSecret) missing.push('BRIDGE_RECEIPT_SECRET');
        BRIDGE_CONFIG_STATUS = {
            valid: false,
            code: 'CONFIGURATION_ERROR',
            error: `Missing required production environment variable(s): ${missing.join(', ')}`,
            checkedAt: new Date().toISOString()
        };
        logBridgeEvent('ERROR', 'ENV_VALIDATION_FAILED', { code: 'CONFIGURATION_ERROR', missing });
        return BRIDGE_CONFIG_STATUS;
    }

    if (hasPhpBase) {
        try {
            const res = await callCrmApi('verify_bridge_auth', null);
            if (!res) {
                BRIDGE_CONFIG_STATUS = { valid: false, code: 'SESSION_STORAGE_UNAVAILABLE', error: 'PHP CRM API unreachable during startup check', checkedAt: new Date().toISOString() };
                logBridgeEvent('WARN', 'PHP_API_UNREACHABLE', { code: 'SESSION_STORAGE_UNAVAILABLE' });
                return BRIDGE_CONFIG_STATUS;
            }
            if (res.httpStatus === 401 || res.code === 'UNAUTHORIZED') {
                BRIDGE_CONFIG_STATUS = { valid: false, code: 'CONFIGURATION_ERROR', error: 'BRIDGE_RECEIPT_SECRET mismatch between Node.js and PHP', checkedAt: new Date().toISOString() };
                logBridgeEvent('ERROR', 'BRIDGE_SECRET_MISMATCH', { code: 'CONFIGURATION_ERROR' });
                return BRIDGE_CONFIG_STATUS;
            }
            if (res.status === 'success' && res.db_ok === false) {
                BRIDGE_CONFIG_STATUS = { valid: false, code: 'SESSION_STORAGE_UNAVAILABLE', error: 'MySQL database unavailable on PHP backend', checkedAt: new Date().toISOString() };
                logBridgeEvent('WARN', 'DB_UNAVAILABLE', { code: 'SESSION_STORAGE_UNAVAILABLE' });
                return BRIDGE_CONFIG_STATUS;
            }
        } catch (e) {
            BRIDGE_CONFIG_STATUS = { valid: false, code: 'SESSION_STORAGE_UNAVAILABLE', error: e.message, checkedAt: new Date().toISOString() };
            return BRIDGE_CONFIG_STATUS;
        }
    }
    BRIDGE_CONFIG_STATUS = { valid: true, code: 'OK', error: null, checkedAt: new Date().toISOString() };
    logBridgeEvent('INFO', 'ENV_VALIDATION_OK', { result: 'authenticated' });
    return BRIDGE_CONFIG_STATUS;
}

// Dynamic Public Base URL Resolver (.env single source of truth)
function getPublicBaseUrl() {
    return normalizeEnvUrl(process.env.PUBLIC_URL || process.env.PHP_API_BASE || process.env.APP_URL, 'http://localhost:8000');
}

// Synchronize account status directly to local whatsapp_account_config.json with strict slot isolation
function syncLocalConfigFile(accountId, status, phoneNumber, qrCode, label) {
    try {
        const localCfgPath = path.join(__dirname, '..', 'whatsapp_account_config.json');
        if (fs.existsSync(localCfgPath)) {
            const cfg = JSON.parse(fs.readFileSync(localCfgPath, 'utf8'));
            if (!Array.isArray(cfg.connected_lines)) cfg.connected_lines = [];
            let line = cfg.connected_lines.find(l => l.id === accountId);
            if (!line) {
                line = { id: accountId, label: label || (accountId === 'account_1' ? 'Primary WhatsApp' : `WhatsApp Business (${accountId})`) };
                cfg.connected_lines.push(line);
            }
            line.status = status;
            if (phoneNumber) {
                line.phone_number = phoneNumber;
            } else if (status === 'DISCONNECTED') {
                line.phone_number = 'Awaiting Link';
            }
            if (qrCode) {
                line.qr_code = qrCode;
            } else if (status === 'CONNECTED' || status === 'DISCONNECTED') {
                delete line.qr_code;
            }
            if (label) line.label = label;

            // Only update root configuration if primary line (account_1)
            if (accountId === 'account_1') {
                cfg.status = status;
                if (phoneNumber && status === 'CONNECTED') cfg.phone_number = phoneNumber;
                if (status === 'DISCONNECTED') cfg.phone_number = 'Awaiting Link';
                cfg.provider = 'QR_CODE_BRIDGE';
            }
            cfg.last_sync = new Date().toISOString().replace('T', ' ').substring(0, 19);
            fs.writeFileSync(localCfgPath, JSON.stringify(cfg, null, 4), 'utf8');
            console.log(`💾 [Local Config Sync] Updated ${accountId} -> ${status} (${phoneNumber || 'No phone'})`);
        }
    } catch (e) {
        console.warn('⚠️ [Local Config Sync Notice]:', e.message);
    }
}

// Fast CRM API Dispatcher with instant local & remote sync priority
const BRIDGE_RECEIPT_SECRET = process.env.BRIDGE_RECEIPT_SECRET || process.env.BRIDGE_INTERNAL_SECRET || '';
if (!BRIDGE_RECEIPT_SECRET) {
    console.warn('[RECEIPT CONFIG WARNING] BRIDGE_RECEIPT_SECRET is not set! Outbound blue-tick/read-receipt updates to api.php will fail with HTTP 401.');
}
const WA_STATUS_RANK = { SENDING: 0, SENT: 1, DELIVERED: 2, READ: 3, PLAYED: 4 };
const PENDING_RECEIPTS = new Map(); // key: `${accountId}::${whatsappMsgId}` -> { accountId, msgId, remoteJid, status, statusCode, ts }
const PENDING_RECEIPTS_MAX = 500;
const PENDING_RECEIPTS_TTL_MS = 10 * 60 * 1000;

function isNonDirectReceiptJid(jid) {
    if (!jid) return false;
    const lower = String(jid).toLowerCase();
    return lower.includes('@g.us') || lower === 'status@broadcast' || lower.includes('@broadcast') || lower.includes('@newsletter');
}

function storePendingReceipt(entry) {
    if (!entry || !entry.accountId || !entry.msgId || !entry.status) return;
    const key = `${entry.accountId}::${entry.msgId}`;
    const existing = PENDING_RECEIPTS.get(key);
    const nextRank = WA_STATUS_RANK[entry.status] ?? -1;
    const curRank = existing ? (WA_STATUS_RANK[existing.status] ?? -1) : -1;
    const mergedRetry = existing ? Math.max(existing.retryCount || 0, entry.retryCount || 0) : (entry.retryCount || 0);
    if (existing && nextRank < curRank) return;
    PENDING_RECEIPTS.set(key, { ...entry, retryCount: mergedRetry, ts: Date.now() });
    if (PENDING_RECEIPTS.size > PENDING_RECEIPTS_MAX) {
        const now = Date.now();
        for (const [k, v] of PENDING_RECEIPTS.entries()) {
            if (now - v.ts > PENDING_RECEIPTS_TTL_MS || PENDING_RECEIPTS.size > PENDING_RECEIPTS_MAX) {
                PENDING_RECEIPTS.delete(k);
            }
        }
    }
}

// In-memory diagnostic ring buffer (zero secrets) exposed behind auth at GET /api/debug/events
const BRIDGE_EVENT_DIAG = {
    inbound: [],
    receipts: [],
    crmApi: [],
    readSync: [],
    bulkSend: [],
    slotGuard: [],
    sendTrace: []
};
function pushDiagEvent(bucket, entry, maxLen = 30) {
    try {
        const arr = BRIDGE_EVENT_DIAG[bucket];
        if (!Array.isArray(arr)) return;
        arr.push({ ts: new Date().toISOString(), ...entry });
        if (arr.length > maxLen) arr.splice(0, arr.length - maxLen);
    } catch (e) {}
}

// Max-2 concurrency limiter for receipt persistence (prevents hitting Hostinger MySQL connection caps during bulk-album READ bursts)
let _receiptActiveCount = 0;
const _receiptWaitQueue = [];
function runWithReceiptLimit(fn) {
    return new Promise((resolve, reject) => {
        const run = () => {
            _receiptActiveCount++;
            Promise.resolve()
                .then(fn)
                .then(resolve, reject)
                .finally(() => {
                    _receiptActiveCount--;
                    if (_receiptWaitQueue.length > 0 && _receiptActiveCount < 2) {
                        const next = _receiptWaitQueue.shift();
                        next();
                    }
                });
        };
        if (_receiptActiveCount < 2) {
            run();
        } else {
            // Keep wait queue bounded so extreme bursts don't bloat memory
            if (_receiptWaitQueue.length >= 200) {
                _receiptWaitQueue.shift();
            }
            _receiptWaitQueue.push(run);
        }
    });
}

// 10-second dedupe cache so Baileys messages.update/message-receipt.update and CB:receipt
// do not fire duplicate update_message_status HTTP calls for the exact same receipt.
const RECENT_RECEIPT_DEDUPE_CACHE = new Map();
const RECENT_RECEIPT_DEDUPE_TTL_MS = 10000;
const RECENT_RECEIPT_DEDUPE_MAX = 1000;

async function processOutboundReceiptEvent({ accountId, msgId, remoteJid = null, status, statusCode = null, retryCount = 0 }) {
    const cleanAccId = String(accountId || '').trim();
    const cleanMsgId = String(msgId || '').trim();
    const cleanStatus = String(status || '').trim().toUpperCase();
    if (!cleanAccId || !cleanMsgId || !(cleanStatus in WA_STATUS_RANK) || cleanStatus === 'SENDING') return;
    if (isNonDirectReceiptJid(remoteJid)) return;

    if (retryCount === 0) {
        const nowMs = Date.now();
        const dedupeKey = `${cleanAccId}::${cleanMsgId}::${cleanStatus}`;
        const prevTs = RECENT_RECEIPT_DEDUPE_CACHE.get(dedupeKey);
        if (prevTs && (nowMs - prevTs) < RECENT_RECEIPT_DEDUPE_TTL_MS) {
            return;
        }
        RECENT_RECEIPT_DEDUPE_CACHE.set(dedupeKey, nowMs);
        if (RECENT_RECEIPT_DEDUPE_CACHE.size > RECENT_RECEIPT_DEDUPE_MAX) {
            for (const [k, ts] of RECENT_RECEIPT_DEDUPE_CACHE.entries()) {
                if ((nowMs - ts) >= RECENT_RECEIPT_DEDUPE_TTL_MS || RECENT_RECEIPT_DEDUPE_CACHE.size > RECENT_RECEIPT_DEDUPE_MAX) {
                    RECENT_RECEIPT_DEDUPE_CACHE.delete(k);
                } else {
                    break;
                }
            }
        }
    }

    const payload = {
        message_uid: cleanMsgId,
        whatsapp_msg_id: cleanMsgId,
        account_id: cleanAccId,
        remote_jid: remoteJid || null,
        status: cleanStatus
    };

    let persistedStatus = cleanStatus;
    let shouldStorePending = false;
    let attemptResult = null;
    for (let attempt = 1; attempt <= 2; attempt++) {
        try {
            attemptResult = await runWithReceiptLimit(() => callCrmApi('update_message_status', payload));
            if (attemptResult && attemptResult.status === 'success') {
                if (attemptResult.result === 'unmatched') {
                    shouldStorePending = true;
                } else if (attemptResult.message_status) {
                    persistedStatus = String(attemptResult.message_status).toUpperCase();
                }
                break;
            }
            if (attemptResult && attemptResult.code === 'UNAUTHORIZED') {
                console.error(`[RECEIPT AUTH REJECTED] account=${cleanAccId} msgId=${cleanMsgId} secretConfigured=${Boolean(BRIDGE_RECEIPT_SECRET)} crmBase=${CRM_BASE_URL} — emitting live Socket.IO receipt anyway while DB auth needs fixing.`);
                shouldStorePending = true;
                break;
            }
        } catch (err) {
            if (attempt === 2) {
                shouldStorePending = true;
                console.error(`[RECEIPT PERSIST ERROR] account=${cleanAccId} msgId=${cleanMsgId}:`, err.message);
            }
        }
    }

    const scheduledRetryTimers = global._receiptRetryTimers || (global._receiptRetryTimers = new Set());
    if (shouldStorePending) {
        storePendingReceipt({ accountId: cleanAccId, msgId: cleanMsgId, remoteJid, status: cleanStatus, statusCode, retryCount });
        // Strict bounded retry: max 2 retries (at 3s and 8s), deduped per account::msgId — prevents exponential retry storms!
        if (retryCount < 2 && (!statusCode || statusCode >= 3)) {
            const retryKey = `${cleanAccId}::${cleanMsgId}`;
            if (!scheduledRetryTimers.has(retryKey)) {
                scheduledRetryTimers.add(retryKey);
                const delayMs = retryCount === 0 ? 3000 : 8000;
                setTimeout(() => {
                    scheduledRetryTimers.delete(retryKey);
                    flushPendingReceipt(cleanAccId, cleanMsgId).catch(() => {});
                }, delayMs);
            }
        }
    }

    pushDiagEvent('receipts', {
        account_id: cleanAccId,
        msg_id: cleanMsgId,
        remote_jid: remoteJid || null,
        status: cleanStatus,
        persisted_status: persistedStatus,
        status_code: statusCode,
        retry_count: retryCount,
        api_status: attemptResult?.status || null,
        api_result: attemptResult?.result || attemptResult?.code || null,
        pending_retry: shouldStorePending && retryCount < 2
    });

    const emitPayload = {
        message_uid: (attemptResult && attemptResult.message_uid) || cleanMsgId,
        whatsapp_msg_id: (attemptResult && attemptResult.whatsapp_msg_id) || cleanMsgId,
        remote_jid: remoteJid || null,
        account_id: cleanAccId,
        status: persistedStatus
    };
    io.emit('message_status_update', emitPayload);
    io.emit('message:status', {
        ...emitPayload,
        status: persistedStatus.toLowerCase(),
        status_code: statusCode
    });
}

async function flushPendingReceipt(accountId, whatsappMsgId) {
    const cleanAccId = String(accountId || '').trim();
    const cleanMsgId = String(whatsappMsgId || '').trim();
    if (!cleanAccId || !cleanMsgId) return;
    const key = `${cleanAccId}::${cleanMsgId}`;
    const pending = PENDING_RECEIPTS.get(key);
    if (!pending) return;
    if (Date.now() - pending.ts > PENDING_RECEIPTS_TTL_MS) {
        PENDING_RECEIPTS.delete(key);
        return;
    }
    PENDING_RECEIPTS.delete(key);
    await processOutboundReceiptEvent({ ...pending, retryCount: (pending.retryCount || 0) + 1 });
}

let _lastWorkingCrmBase = null;
let _lastApiError = null;
async function callCrmApi(action, postData) {
    const isRemoteEnv = Boolean(process.env.REMOTE_BRIDGE || process.env.RENDER || process.env.HOSTINGER || __dirname.includes('hostingersite'));
    let localHtdocsUrl = null;
    try {
        const normDir = path.resolve(__dirname, '..').replace(/\\/g, '/');
        if (/htdocs\//i.test(normDir)) {
            const rel = normDir.split(/htdocs\//i)[1];
            if (rel) {
                localHtdocsUrl = 'http://localhost/' + encodeURI(rel);
            }
        }
    } catch (e) {}

    const rawCandidates = isRemoteEnv ? [
        normalizeEnvUrl(process.env.CRM_URL),
        normalizeEnvUrl(process.env.PHP_API_BASE),
        normalizeEnvUrl(process.env.APP_URL),
        CRM_BASE_URL
    ].filter(Boolean) : [
        normalizeEnvUrl(process.env.PHP_API_BASE),
        localHtdocsUrl,
        localHtdocsUrl ? localHtdocsUrl.replace('://localhost/', '://127.0.0.1/') : null,
        normalizeEnvUrl(process.env.APP_URL),
        !localHtdocsUrl ? 'http://localhost' : null,
        !localHtdocsUrl ? 'http://127.0.0.1' : null,
        !localHtdocsUrl ? 'http://localhost:8080' : null,
        !localHtdocsUrl ? 'http://127.0.0.1:8080' : null
    ].filter(Boolean);

    // Deduplicate and try the last known working URL first to avoid 16-32s dead-port timeout loops
    const candidateUrls = [];
    if (_lastWorkingCrmBase) candidateUrls.push(_lastWorkingCrmBase);
    for (const u of rawCandidates) {
        if (!candidateUrls.includes(u)) candidateUrls.push(u);
    }

    let firstSuccess = null;
    for (let i = 0; i < candidateUrls.length; i++) {
        const base = candidateUrls[i];
        try {
            const isGet = !postData || Object.keys(postData).length === 0;
            const headers = {
                'Content-Type': 'application/json',
                'Accept-Encoding': 'gzip, br, deflate'
            };
            if (BRIDGE_RECEIPT_SECRET) {
                headers['X-Bridge-Secret'] = BRIDGE_RECEIPT_SECRET;
            }
            // Heavy session/backup/media transfers (2.38MB+ JSON on live Hostinger) need a longer timeout
            const isHeavyAction = (action === 'get_auth_session' || action === 'save_auth_session' || action === 'receive_message');
            const timeoutMs = isHeavyAction ? 25000 : ((base === _lastWorkingCrmBase || i === 0) ? 8000 : 4000);
            const resp = await fetch(`${base}/api.php?action=${action}`, {
                method: isGet ? 'GET' : 'POST',
                headers,
                body: isGet ? undefined : JSON.stringify(postData),
                signal: AbortSignal.timeout(timeoutMs)
            });
            if (resp.status === 401) {
                _lastWorkingCrmBase = base;
                _lastApiError = { action, status: 401, message: 'UNAUTHORIZED', at: new Date().toISOString() };
                return { status: 'error', code: 'UNAUTHORIZED', httpStatus: 401 };
            }
            if (resp.ok) {
                _lastWorkingCrmBase = base;
                const data = await resp.json().catch(() => null);
                if (data) _lastApiError = null;
                if (data && !firstSuccess) {
                    firstSuccess = data;
                }
                // Stop immediately after first healthy backend responds (prevents spraying 404s to bare http://localhost/api.php)
                return data;
            }
            _lastApiError = { action, status: resp.status, message: `HTTP ${resp.status}`, base, at: new Date().toISOString() };
        } catch (e) {
            _lastApiError = { action, status: 0, message: e?.message || String(e), base, at: new Date().toISOString() };
            if (base === _lastWorkingCrmBase) {
                _lastWorkingCrmBase = null;
            }
        }
    }
    return firstSuccess;
}

// Binary multipart media uploader (eliminates +33% base64 JSON overhead; returns null on failure so caller falls back to base64)
async function uploadBridgeMediaBuffer(buf, mime, ext, prefix = 'media') {
    if (!Buffer.isBuffer(buf) || buf.length === 0) return null;
    const isRemoteEnv = Boolean(process.env.REMOTE_BRIDGE || process.env.RENDER || process.env.HOSTINGER || __dirname.includes('hostingersite'));
    const rawCandidates = isRemoteEnv ? [
        normalizeEnvUrl(process.env.CRM_URL),
        normalizeEnvUrl(process.env.PHP_API_BASE),
        normalizeEnvUrl(process.env.APP_URL),
        CRM_BASE_URL
    ].filter(Boolean) : [
        normalizeEnvUrl(process.env.PHP_API_BASE),
        CRM_BASE_URL
    ].filter(Boolean);
    const candidateUrls = [];
    if (_lastWorkingCrmBase) candidateUrls.push(_lastWorkingCrmBase);
    for (const u of rawCandidates) {
        if (!candidateUrls.includes(u)) candidateUrls.push(u);
    }
    if (candidateUrls.length === 0) return null;

    const boundary = '----GrmBridgeBoundary' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8);
    const cleanMime = String(mime || 'application/octet-stream').split(';')[0].trim().toLowerCase();
    const cleanExt = String(ext || 'bin').replace(/[^a-z0-9]/gi, '') || 'bin';
    const fileName = `${prefix}_${Date.now()}.${cleanExt}`;

    const head = Buffer.from(
        `--${boundary}\r\n` +
        `Content-Disposition: form-data; name="mime"\r\n\r\n${cleanMime}\r\n` +
        `--${boundary}\r\n` +
        `Content-Disposition: form-data; name="media"; filename="${fileName}"\r\n` +
        `Content-Type: ${cleanMime}\r\n\r\n`,
        'utf8'
    );
    const tail = Buffer.from(`\r\n--${boundary}--\r\n`, 'utf8');
    const multipartBody = Buffer.concat([head, buf, tail]);

    for (let i = 0; i < candidateUrls.length; i++) {
        const base = candidateUrls[i];
        try {
            const headers = {
                'Content-Type': `multipart/form-data; boundary=${boundary}`,
                'Content-Length': String(multipartBody.length)
            };
            if (BRIDGE_RECEIPT_SECRET) headers['X-Bridge-Secret'] = BRIDGE_RECEIPT_SECRET;
            const resp = await fetch(`${base}/api.php?action=upload_bridge_media`, {
                method: 'POST',
                headers,
                body: multipartBody,
                signal: AbortSignal.timeout(20000)
            });
            if (resp.ok) {
                const json = await resp.json().catch(() => null);
                const relUrl = json?.url || json?.media_url;
                if (json && json.status === 'success' && relUrl) {
                    _lastWorkingCrmBase = base;
                    return relUrl;
                }
            }
            console.warn(`[Bridge Media Upload] ${base} returned HTTP ${resp.status}; falling back to base64 if needed.`);
        } catch (err) {
            console.warn(`[Bridge Media Upload Error] ${base}:`, err.message);
        }
    }
    return null;
}

// Forward inbound WhatsApp call to CRM PHP API
async function forwardCallToCRM(data) {
    try {
        await callCrmApi('simulate_incoming_call', data);
    } catch (e) {
        console.error('Error forwarding incoming call to CRM:', e.message);
    }
}

// Forward inbound call termination / hangup to CRM PHP API
async function forwardCallEndToCRM(callId) {
    try {
        await callCrmApi('dismiss_call', { call_id: callId });
    } catch (e) {
        console.error('Error forwarding call termination to CRM:', e.message);
    }
}

// Initialize WebRTC Voice Signaling & Audio Recording Ingestion Engine
initVoiceSignaling({ app, io, callCrmApi });

// Forward inbound WhatsApp message to CRM PHP API for persistent file storage


// Ensure Hostinger CRM reflects all active connected WhatsApp accounts
async function syncAccountStatusToCrm() {
    try {
        for (const [accId, accObj] of accounts.entries()) {
            if (accObj.status === 'CONNECTED' && accObj.connectedNumber && !accObj.slotMismatch) {
                await callCrmApi('sync_account_status', {
                    account_slot: accId,
                    status: 'CONNECTED',
                    phone_number: accObj.connectedNumber,
                    qr_code: null,
                    connected_name: accObj.connectedName,
                    label: accObj.label
                }).catch(() => {});
            }
        }
    } catch (e) {
        console.warn('Could not sync account status to CRM:', e.message);
    }
}
setTimeout(syncAccountStatusToCrm, 3000);
setInterval(syncAccountStatusToCrm, 5 * 60 * 1000);

// Active Live Connection Keeper + Auto-Reconnect Watchdog:
// Ensures devices NEVER stay disconnected unless Admin/Staff explicitly clicked Disconnect in CRM or unlinked on phone
setInterval(async () => {
    for (const [accId, accObj] of accounts.entries()) {
        if (accObj.status === 'CONNECTED' && accObj.connectedNumber && !accObj.slotMismatch) {
            const res = await callCrmApi('sync_account_status', {
                account_slot: accId,
                status: 'CONNECTED',
                phone_number: accObj.connectedNumber,
                qr_code: null,
                connected_name: accObj.connectedName,
                label: accObj.label
            }).catch(e => ({ err: e.message }));
            if (process.env.DEBUG) console.log(`[Status Keeper] ${accId} (${accObj.connectedNumber}) -> synced:`, res?.message || res?.status);
        } else if (!accObj.intentionalLogout && accObj.status !== 'LOGGED_OUT' && accObj.status !== 'SCAN_QR' && accObj.status !== 'CONNECTION_CONFLICT' && accObj.status !== 'SLOT_MISMATCH' && !accObj.isStarting && !reconnectTimers.has(accId)) {
            if (hasRegisteredSession(accId)) {
                console.log(`[Session Watchdog] ${accId} is ${accObj.status} with saved credentials; auto-reconnecting...`);
                initAccountSession(accId, accObj.label || 'WhatsApp Account');
            }
        }
    }
}, 60 * 1000);

// Poll CRM PHP API for queued QR refresh commands (fallback when browser cannot reach Bridge HTTP directly)
setInterval(async () => {
    try {
        const res = await callCrmApi('get_bridge_commands', null);
        if (res && res.status === 'success' && Array.isArray(res.commands) && res.commands.length > 0) {
            for (const cmd of res.commands) {
                if (cmd && cmd.action === 'refresh_qr' && cmd.account_slot) {
                    console.log(`[Bridge Command Relay] Executing queued refresh_qr for ${cmd.account_slot}`);
                    triggerAccountRefreshQr(cmd.account_slot, cmd.force_reset !== false);
                }
            }
        }
    } catch (e) {}
}, 5000);

// Track public origin from incoming requests or env for Hostinger Passenger external keep-alive
let PUBLIC_BRIDGE_ORIGIN = (process.env.BRIDGE_URL || process.env.PUBLIC_BRIDGE_URL || '').replace(/\/+$/, '');
app.use((req, res, next) => {
    if (!PUBLIC_BRIDGE_ORIGIN && req.headers && req.headers.host && !req.headers.host.startsWith('127.0.0.1') && !req.headers.host.startsWith('localhost')) {
        const proto = (req.headers['x-forwarded-proto'] || req.protocol || 'https').split(',')[0].trim();
        PUBLIC_BRIDGE_ORIGIN = `${proto}://${req.headers.host}`;
    }
    next();
});

// Keep-Alive Ping: Pings public Hostinger URL (when known) + loopback every 90s to prevent Passenger/CloudLinux 5-minute idle spin-down
setInterval(() => {
    try {
        const port = process.env.PORT || 3000;
        http.get(`http://127.0.0.1:${port}/api/health`, () => {}).on('error', () => {});
        if (PUBLIC_BRIDGE_ORIGIN && /^https?:\/\//i.test(PUBLIC_BRIDGE_ORIGIN)) {
            const mod = PUBLIC_BRIDGE_ORIGIN.startsWith('https://') ? require('https') : http;
            mod.get(`${PUBLIC_BRIDGE_ORIGIN}/api/health`, () => {}).on('error', () => {});
        }
    } catch (e) {}
}, 90 * 1000);

console.log(`🚀 [Hostinger Mode]: WhatsApp Bridge connected to CRM at ${CRM_BASE_URL}`);

async function forwardToCRM(data, attempt = 1) {
    try {
        const json = await callCrmApi('receive_message', data);
        pushDiagEvent('crmApi', {
            action: 'receive_message',
            msg_id: data.id || data.message_uid || null,
            account_id: data.account_id || null,
            attempt,
            ok: Boolean(json && (json.status === 'success' || json.status === 'OK')),
            result: json?.status || null,
            code: json?.code || null,
            message: json?.message || (_lastApiError ? _lastApiError.message : null)
        });
        if (json && (json.status === 'success' || json.status === 'OK')) {
            console.log(`💾 [Message Saved] Inbound message ${data.id || data.message_uid} saved to CRM database successfully (attempt ${attempt})`);
            return true;
        }
        console.error(`❌ [Message Save FAILED] Inbound ${data.id || data.message_uid} (attempt ${attempt}):`, json || _lastApiError || 'null response');
        if (attempt < 3) {
            const delayMs = attempt === 1 ? 2000 : 5000;
            setTimeout(() => { forwardToCRM(data, attempt + 1).catch(() => {}); }, delayMs);
        } else {
            const failedId = data.id || data.message_uid;
            if (failedId) PROCESSED_MESSAGE_IDS.delete(failedId);
        }
        return false;
    } catch (e) {
        console.error(`❌ [forwardToCRM Error] (attempt ${attempt}):`, e.message);
        pushDiagEvent('crmApi', { action: 'receive_message', msg_id: data.id || data.message_uid || null, attempt, ok: false, error: e.message });
        if (attempt < 3) {
            const delayMs = attempt === 1 ? 2000 : 5000;
            setTimeout(() => { forwardToCRM(data, attempt + 1).catch(() => {}); }, delayMs);
        } else {
            const failedId = data.id || data.message_uid;
            if (failedId) PROCESSED_MESSAGE_IDS.delete(failedId);
        }
        return false;
    }
}

/**
 * Unwraps nested WhatsApp protobuf message containers (ephemeral, viewOnce,
 * associatedChildMessage for albums, documentWithCaption, edited, etc.).
 */
function unwrapWhatsAppMessageContent(message) {
    let rawMsg = message || {};
    let unwrapCycles = 12;
    while (unwrapCycles-- > 0) {
        if (rawMsg.ephemeralMessage?.message) {
            rawMsg = rawMsg.ephemeralMessage.message;
        } else if (rawMsg.viewOnceMessage?.message) {
            rawMsg = rawMsg.viewOnceMessage.message;
        } else if (rawMsg.viewOnceMessageV2?.message) {
            rawMsg = rawMsg.viewOnceMessageV2.message;
        } else if (rawMsg.viewOnceMessageV2Extension?.message) {
            rawMsg = rawMsg.viewOnceMessageV2Extension.message;
        } else if (rawMsg.documentWithCaptionMessage?.message) {
            rawMsg = rawMsg.documentWithCaptionMessage.message;
        } else if (rawMsg.deviceSentMessage?.message) {
            rawMsg = rawMsg.deviceSentMessage.message;
        } else if (rawMsg.associatedChildMessage?.message) {
            rawMsg = rawMsg.associatedChildMessage.message;
        } else if (rawMsg.groupStatusMessage?.message) {
            rawMsg = rawMsg.groupStatusMessage.message;
        } else if (rawMsg.groupStatusMessageV2?.message) {
            rawMsg = rawMsg.groupStatusMessageV2.message;
        } else if (rawMsg.editedMessage?.message?.protocolMessage?.editedMessage) {
            rawMsg = rawMsg.editedMessage.message.protocolMessage.editedMessage;
        } else {
            break;
        }
    }
    return rawMsg;
}

/**
 * Extracts parent album message ID when WhatsApp associates multiple photos into an album.
 */
function extractAlbumParentId(outerMessage, innerMessage) {
    const assoc = outerMessage?.messageContextInfo?.messageAssociation ||
                  innerMessage?.messageContextInfo?.messageAssociation ||
                  outerMessage?.associatedChildMessage?.message?.messageContextInfo?.messageAssociation ||
                  null;
    return assoc?.parentMessageKey?.id || null;
}

// Safe limits & allowlist for inbound + admin-phone-direct videos and documents
const MAX_VIDEO_DOWNLOAD_BYTES = 12 * 1024 * 1024;
const MAX_DOC_DOWNLOAD_BYTES = 10 * 1024 * 1024;
const SAFE_DOC_MIME_TO_EXT = {
    'application/pdf': 'pdf',
    'application/msword': 'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document': 'docx',
    'application/vnd.ms-excel': 'xls',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'xlsx',
    'application/vnd.ms-powerpoint': 'ppt',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation': 'pptx',
    'text/plain': 'txt',
    'text/csv': 'csv',
    'application/zip': 'zip',
    'application/x-zip-compressed': 'zip'
};

function getMediaFileLength(mediaObj) {
    const raw = mediaObj?.fileLength;
    if (raw == null) return 0;
    if (typeof raw === 'number') return Number.isFinite(raw) ? raw : 0;
    if (typeof raw === 'string') return parseInt(raw, 10) || 0;
    if (typeof raw.toNumber === 'function') return raw.toNumber() || 0;
    if (typeof raw.low === 'number') return (raw.high ? raw.high * 4294967296 : 0) + (raw.low >>> 0);
    return 0;
}

async function downloadWaMediaSafe(msg, rawMsg, sock, label) {
    try {
        return await downloadMediaMessage(
            { key: msg.key, message: rawMsg },
            'buffer',
            {},
            { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
        );
    } catch (e1) {
        try {
            return await downloadMediaMessage(
                msg,
                'buffer',
                {},
                { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
            );
        } catch (e2) {
            console.warn(`[${label} Download Failed]:`, e2.message || e1.message);
            return null;
        }
    }
}

// Inbound album grouper (merges WhatsApp albumMessage child photos into 1 CRM album event/DB row)
const INBOUND_ALBUM_BUFFERS = new Map(); // `${accountId}::${parentId}` -> { expected, items, timer, flush }
const INBOUND_ALBUM_MAX = 100;
const INBOUND_ALBUM_FLUSH_MS = 4000;

function registerInboundAlbumHeader(accountId, parentId, expectedCount) {
    if (!accountId || !parentId) return;
    const key = `${accountId}::${parentId}`;
    if (INBOUND_ALBUM_BUFFERS.size >= INBOUND_ALBUM_MAX) {
        const oldestKey = INBOUND_ALBUM_BUFFERS.keys().next().value;
        if (oldestKey) {
            const old = INBOUND_ALBUM_BUFFERS.get(oldestKey);
            if (old?.timer) clearTimeout(old.timer);
            INBOUND_ALBUM_BUFFERS.delete(oldestKey);
            if (old && typeof old.flush === 'function') old.flush();
        }
    }
    const existing = INBOUND_ALBUM_BUFFERS.get(key) || { expected: 0, items: [], timer: null, flush: null };
    existing.expected = Math.max(existing.expected || 0, Number(expectedCount) || 0);
    INBOUND_ALBUM_BUFFERS.set(key, existing);
}

function enqueueInboundAlbumItem(accountId, parentId, payload, emitFn) {
    const key = `${accountId}::${parentId}`;
    let entry = INBOUND_ALBUM_BUFFERS.get(key);
    if (!entry) {
        entry = { expected: 0, items: [], timer: null, flush: null };
        INBOUND_ALBUM_BUFFERS.set(key, entry);
    }
    const flushNow = () => {
        if (!INBOUND_ALBUM_BUFFERS.has(key)) return;
        const current = INBOUND_ALBUM_BUFFERS.get(key);
        INBOUND_ALBUM_BUFFERS.delete(key);
        if (current?.timer) clearTimeout(current.timer);
        if (!current || current.items.length === 0) return;
        if (current.items.length === 1) {
            emitFn(current.items[0]);
            return;
        }
        const first = current.items[0];
        const urls = current.items.map(it => it.media_url).filter(Boolean);
        const captionItem = current.items.find(it => it.message_text && !/^\[Photo Attachment\]$/i.test(String(it.message_text).trim()));
        const albumText = captionItem ? captionItem.message_text : `[Photo Album (${urls.length} photos)]`;
        emitFn({
            ...first,
            media_url: JSON.stringify(urls),
            media_urls: urls,
            message_text: albumText,
            text: albumText,
            type: 'image'
        });
    };
    entry.flush = flushNow;
    if (!entry.items.some(it => it.message_uid === payload.message_uid)) {
        entry.items.push(payload);
    }
    if (entry.timer) clearTimeout(entry.timer);
    if (entry.expected > 0 && entry.items.length >= entry.expected) {
        flushNow();
        return;
    }
    entry.timer = setTimeout(flushNow, INBOUND_ALBUM_FLUSH_MS);
}

/**
 * Normalizes single or multi-photo media inputs into an ordered array of non-empty URLs/data-URIs.
 */
function normalizeMediaList(mediaUrl, mediaUrls) {
    const list = [];
    const pushItem = (item) => {
        if (!item) return;
        if (Array.isArray(item)) {
            item.forEach(pushItem);
            return;
        }
        if (typeof item === 'string') {
            const trimmed = item.trim();
            if (!trimmed) return;
            if (trimmed.startsWith('[')) {
                try {
                    const parsed = JSON.parse(trimmed);
                    if (Array.isArray(parsed)) {
                        parsed.forEach(pushItem);
                        return;
                    }
                } catch (e) {}
            }
            list.push(trimmed);
        }
    };
    pushItem(mediaUrls);
    if (list.length === 0) pushItem(mediaUrl);
    return list;
}

// Helper to determine destination JID (Resolves WhatsApp Privacy LIDs to Standard Phone JIDs for flawless delivery)
function resolveDestinationJid(phoneOrJid) {
    if (!phoneOrJid) return null;
    let target = phoneOrJid.toString().trim();

    // Remove multi-device index if present (e.g. :0, :1, :2)
    if (target.includes(':')) {
        const parts = target.split(':');
        const afterColon = parts[1] || '';
        if (afterColon.includes('@')) {
            target = parts[0] + '@' + afterColon.split('@')[1];
        } else {
            target = parts[0];
        }
    }

    // 1. Check if target has @lid or is a 14+ digit privacy LID
    let cleanDigits = target.replace(/[^0-9]/g, '');

    // Strip trailing device index 0 artifact (e.g. 9181240385850 -> 918124038585 or 81240385850 -> 8124038585)
    if (cleanDigits.length === 13 && cleanDigits.startsWith('91') && cleanDigits.endsWith('0')) {
        cleanDigits = cleanDigits.slice(0, 12);
    } else if (cleanDigits.length === 11 && cleanDigits.endsWith('0') && !cleanDigits.startsWith('0')) {
        cleanDigits = cleanDigits.slice(0, 10);
    }

    if (target.includes('@lid') || cleanDigits.length >= 14) {
        const lidDigits = target.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
        return `${lidDigits}@lid`;
    }

    // 2. Standard WhatsApp format
    if (target.includes('@s.whatsapp.net')) {
        let userPart = target.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
        if (userPart.length === 13 && userPart.startsWith('91') && userPart.endsWith('0')) {
            userPart = userPart.slice(0, 12);
        } else if (userPart.length === 11 && userPart.endsWith('0') && !userPart.startsWith('0')) {
            userPart = userPart.slice(0, 10);
        }
        if (userPart.length === 10) userPart = '91' + userPart;
        return `${userPart}@s.whatsapp.net`;
    }

    // 3. Check memory cache
    if (jidMap.has(target)) {
        return jidMap.get(target);
    }

    let clean = cleanDigits;
    if (clean.length === 10) {
        clean = '91' + clean;
    }

    return `${clean}@s.whatsapp.net`;
}

// Resolve preferred send JID: preserve @lid (or map phone -> @lid when session/mapping exists) so Android :0 AND Web :24/:25 both receive
function resolvePreferredSendJid(phone, jid, accountId = 'account_1') {
    const rawJid = (jid && typeof jid === 'string') ? jid.trim() : '';
    if (rawJid.includes('@lid')) {
        const lidDigits = rawJid.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
        if (lidDigits.length >= 10) return `${lidDigits}@lid`;
    }
    const cleanP = String(phone || rawJid || '').split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
    const fullDigits = cleanP.length === 10 ? ('91' + cleanP) : cleanP;
    const digits10 = cleanP.length >= 10 ? cleanP.slice(-10) : '';
    const mappedLid = PHONE_TO_LID_MAP.get(fullDigits) || PHONE_TO_LID_MAP.get(cleanP) || (digits10 ? PHONE_TO_LID_MAP.get(digits10) : null) || (digits10 ? PHONE_TO_LID_MAP.get('91' + digits10) : null);
    if (mappedLid) {
        return `${String(mappedLid).replace(/[^0-9]/g, '')}@lid`;
    }
    if (fullDigits && accountId) {
        try {
            const lidMapFile = path.join(SESSIONS_BASE_DIR, accountId, `lid-mapping-${fullDigits}.json`);
            if (fs.existsSync(lidMapFile)) {
                const rawLid = JSON.parse(fs.readFileSync(lidMapFile, 'utf8'));
                const lidDigits = rawLid ? String(rawLid).replace(/[^0-9]/g, '') : '';
                if (lidDigits.length >= 10) {
                    PHONE_TO_LID_MAP.set(fullDigits, lidDigits);
                    LID_TO_PHONE_MAP.set(lidDigits, fullDigits);
                    return `${lidDigits}@lid`;
                }
            }
        } catch (e) {}
    }
    if (rawJid && rawJid.includes('@s.whatsapp.net')) return resolveDestinationJid(rawJid);
    return fullDigits ? `${fullDigits}@s.whatsapp.net` : resolveDestinationJid(phone || rawJid);
}

// Refresh stale device-list cache AND heal primary (:0) Signal session when a retry/desync is detected
const _DEVICE_SYNC_TIMESTAMPS = new Map();
const _PRIMARY_DEVICE_LAST_ACK = new Map(); // `${accountId}::${user}` -> ts of last :0 DELIVERED/READ
const _SIGNAL_REFRESH_NEEDED = new Set(); // `${accountId}::${user}`
async function ensureRecipientDevicesFresh(sock, jid, accountId) {
    if (!sock || typeof sock.getUSyncDevices !== 'function' || !jid || isNonDirectReceiptJid(jid)) return;
    try {
        const user = String(jid).split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
        if (!user) return;
        const cacheKey = `${accountId}::${jid}`;
        const userKey = `${accountId}::${user}`;
        const lastSync = _DEVICE_SYNC_TIMESTAMPS.get(cacheKey) || 0;

        // If :0 Android previously failed to ACK (only :24 Web ACKed), force-refresh Signal session once per 5m
        if (_SIGNAL_REFRESH_NEEDED.has(userKey) && typeof sock.assertSessions === 'function') {
            _SIGNAL_REFRESH_NEEDED.delete(userKey);
            const server = String(jid).includes('@lid') ? 'lid' : 's.whatsapp.net';
            const primaryJid = `${user}@${server}`;
            try {
                await Promise.race([
                    sock.assertSessions([primaryJid], true),
                    new Promise(resolve => setTimeout(resolve, 4000))
                ]);
                console.log(`[Signal Heal] Refreshed primary :0 session for ${primaryJid} on ${accountId}`);
            } catch (eSig) {
                console.warn(`[Signal Heal Notice] ${primaryJid}:`, eSig.message);
            }
        }

        if (Date.now() - lastSync < 5 * 60 * 1000) return;

        const devFile = path.join(SESSIONS_BASE_DIR, accountId || 'account_1', `device-list-${user}.json`);
        let needsRefresh = !fs.existsSync(devFile);
        if (!needsRefresh) {
            try {
                const list = JSON.parse(fs.readFileSync(devFile, 'utf8'));
                if (!Array.isArray(list) || !list.map(String).includes('0')) {
                    needsRefresh = true;
                    try { fs.unlinkSync(devFile); } catch (eUnl) {}
                }
            } catch (eRead) {
                needsRefresh = true;
            }
        }
        if (needsRefresh) {
            _DEVICE_SYNC_TIMESTAMPS.set(cacheKey, Date.now());
            if (_DEVICE_SYNC_TIMESTAMPS.size > 2000) {
                const oldest = _DEVICE_SYNC_TIMESTAMPS.keys().next().value;
                if (oldest) _DEVICE_SYNC_TIMESTAMPS.delete(oldest);
            }
            const devices = await Promise.race([
                sock.getUSyncDevices([jid], false, false),
                new Promise(resolve => setTimeout(() => resolve(null), 4000))
            ]);
            if (Array.isArray(devices)) {
                console.log(`[Device Sync] Refreshed ${devices.length} device(s) for ${jid} on ${accountId}: [${devices.map(d => d?.device ?? d).join(', ')}]`);
            }
        }
    } catch (e) {
        console.warn(`[Device Sync Notice] ${jid}:`, e.message);
    }
}

const BRIDGE_INSTANCE_ID = `${require('os').hostname()}_${process.pid}_${require('crypto').randomBytes(4).toString('hex')}`;
let isShuttingDown = false;

async function acquireAccountLock(accountId, ttlSeconds = 90) {
    try {
        const res = await callCrmApi('acquire_account_lock', {
            account_slot: accountId,
            owner_id: BRIDGE_INSTANCE_ID,
            ttl_seconds: ttlSeconds
        });
        if (!res) {
            return { acquired: false, holder: 'CRM_API_UNREACHABLE', dbUnavailable: true };
        }
        if (res.httpStatus === 401 || res.code === 'UNAUTHORIZED') {
            console.error(`[Distributed Lock - ${accountId}] 401 UNAUTHORIZED from api.php. Verify BRIDGE_RECEIPT_SECRET matches on PHP and Node.js!`);
            return { acquired: false, holder: 'UNAUTHORIZED_SECRET_MISMATCH', dbUnavailable: true };
        }
        if (res.status === 'success') {
            return { acquired: Boolean(res.acquired), holder: res.holder || null, dbUnavailable: false };
        }
        return { acquired: false, holder: res.code || 'LOCK_ERROR', dbUnavailable: true };
    } catch (e) {
        return { acquired: false, holder: e.message, dbUnavailable: true };
    }
}

const sessionBackupTimers = new Map();
function scheduleDebouncedSessionBackup(accountId, sessionDir, delayMs = 15000) {
    if (isShuttingDown) return;
    if (sessionBackupTimers.has(accountId)) {
        clearTimeout(sessionBackupTimers.get(accountId));
    }
    const t = setTimeout(() => {
        sessionBackupTimers.delete(accountId);
        backupAllSessionFiles(accountId, sessionDir);
    }, delayMs);
    sessionBackupTimers.set(accountId, t);
}

async function renewAccountLock(accountId, ttlSeconds = 90) {
    try {
        const res = await callCrmApi('renew_account_lock', {
            account_slot: accountId,
            owner_id: BRIDGE_INSTANCE_ID,
            ttl_seconds: ttlSeconds
        });
        if (res && res.status === 'success' && res.renewed === false && res.holder && res.holder !== BRIDGE_INSTANCE_ID) {
            const accObj = accounts.get(accountId);
            if (accObj && accObj.status === 'CONNECTED') {
                logBridgeEvent('WARN', 'DISTRIBUTED_LOCK_LOST', { account_id: accountId, holder: res.holder, error_code: 'CONNECTION_CONFLICT' });
                accObj.status = 'CONNECTION_CONFLICT';
                if (accObj.sock) {
                    try { accObj.sock.ev.removeAllListeners(); accObj.sock.end(undefined); } catch (e) {}
                    accObj.sock = null;
                }
                broadcastAccountsUpdate();
            }
        }
    } catch (e) {}
}

async function releaseAccountLock(accountId) {
    try {
        await callCrmApi('release_account_lock', {
            account_slot: accountId,
            owner_id: BRIDGE_INSTANCE_ID
        });
    } catch (e) {}
}

// Renew distributed account locks every 30s for all active/connecting accounts
setInterval(() => {
    if (isShuttingDown) return;
    for (const [accId, accObj] of accounts.entries()) {
        if (accObj && (accObj.status === 'CONNECTED' || accObj.status === 'CONNECTING' || accObj.status === 'RECONNECTING')) {
            renewAccountLock(accId, 90);
        }
    }
}, 30 * 1000);

// Initialize a specific WhatsApp Account session
async function initAccountSession(accountId, label = 'WhatsApp Account', options = {}) {
    if (isShuttingDown) return accounts.get(accountId);
    clearReconnectTimer(accountId);
    const lock = accountLocks.get(accountId) || { isConnecting: false, attempts: 0 };
    if (lock.isConnecting) {
        console.log(`[QR Bridge - ${accountId}] Session initialization already in progress, skipping concurrent call.`);
        return accounts.get(accountId);
    }
    lock.isConnecting = true;
    accountLocks.set(accountId, lock);

    // Distributed account-level lock: only block when another LIVE bridge holds the lock in MySQL (never block QR generation or when API/secret is unavailable)
    if (!options.forceQr) {
        const distLock = await acquireAccountLock(accountId, 90);
        if (!distLock.acquired && !distLock.dbUnavailable) {
            logBridgeEvent('WARN', 'LOCK_HELD_BY_OTHER', { account_id: accountId, holder: distLock.holder || 'unknown', error_code: 'CONNECTION_CONFLICT' });
            const existingAccObj = accounts.get(accountId);
            if (existingAccObj) {
                existingAccObj.status = 'CONNECTION_CONFLICT';
                broadcastAccountsUpdate();
            }
            lock.isConnecting = false;
            accountLocks.set(accountId, lock);
            const retryTimer = setTimeout(() => {
                reconnectTimers.delete(accountId);
                initAccountSession(accountId, label, options);
            }, 12000);
            reconnectTimers.set(accountId, retryTimer);
            return accounts.get(accountId);
        }
        if (!distLock.acquired && distLock.dbUnavailable) {
            logBridgeEvent('WARN', 'LOCK_API_UNAVAILABLE_RETRY', { account_id: accountId, reason: distLock.holder || 'API unreachable', error_code: 'SESSION_STORAGE_UNAVAILABLE' });
            const existingAccObj = accounts.get(accountId);
            if (existingAccObj) {
                existingAccObj.status = 'SESSION_STORAGE_UNAVAILABLE';
                broadcastAccountsUpdate();
            }
            lock.isConnecting = false;
            accountLocks.set(accountId, lock);
            const retryTimer = setTimeout(() => {
                reconnectTimers.delete(accountId);
                initAccountSession(accountId, label, options);
            }, 6000);
            reconnectTimers.set(accountId, retryTimer);
            return accounts.get(accountId);
        }
    }

    const sessionDir = path.join(SESSIONS_BASE_DIR, accountId);
    if (!fs.existsSync(sessionDir)) {
        fs.mkdirSync(sessionDir, { recursive: true });
    }

    const existingAcc = accounts.get(accountId);
    if (existingAcc && existingAcc.sock) {
        console.log(`[QR Bridge - ${accountId}] Terminating previous socket before opening new session`);
        try {
            existingAcc.sock.ev.removeAllListeners();
            existingAcc.sock.end();
        } catch (e) {}
        existingAcc.sock = null;
    }

    const accountObj = {
        id: accountId,
        label: existingAcc?.label || label,
        status: existingAcc?.status === 'CONNECTED' ? 'CONNECTED' : (existingAcc?.connectedNumber ? 'RECONNECTING' : 'CONNECTING'),
        sock: null,
        qrImage: null,
        connectedNumber: existingAcc?.connectedNumber || null,
        connectedName: existingAcc?.connectedName || null,
        isStarting: true,
        intentionalLogout: false,
        bootedAt: existingAcc?.bootedAt || Date.now(),
        _postRestore401Retried: Boolean(existingAcc?._postRestore401Retried),
        lastActive: new Date().toISOString()
    };

    accounts.set(accountId, accountObj);
    if (!accountObj.connectedNumber) {
        broadcastAccountsUpdate();
    }

    try {
        const { state, saveCreds } = await useMultiFileAuthState(sessionDir);
        if (state.creds?.me?.id) {
            if (!state.creds.registered) {
                state.creds.registered = true;
                try { await saveCreds(); } catch (e) {}
            }
            const rawNum = state.creds.me.id.split(':')[0].split('@')[0];
            const clean10 = rawNum.replace(/[^0-9]/g, '').slice(-10);

            // PERMANENT PRE-CONNECT GUARD: Block both duplicates AND cross-slot phone swaps!
            if (clean10.length === 10) {
                const pinCheck = checkSlotPhonePin(accountId, clean10);
                if (!pinCheck.ok) {
                    console.error(`[Slot Guard - ${accountId}] BLOCKED pre-connect for +${rawNum}: ${pinCheck.code}`, pinCheck);
                    pushDiagEvent('slotGuard', { stage: 'pre_connect', ...pinCheck });
                    logBridgeEvent('ERROR', 'SLOT_PHONE_MISMATCH_BLOCKED', { account_id: accountId, stage: 'pre_connect', ...pinCheck });
                    clearReconnectTimer(accountId);
                    accountObj.intentionalLogout = true;
                    accountObj.slotMismatch = pinCheck;
                    accountObj.status = 'SLOT_MISMATCH';
                    accountObj.connectedNumber = rawNum.startsWith('+') ? rawNum : ('+' + rawNum);
                    accountObj.connectedName = state.creds.me.name || null;
                    accountObj.isStarting = false;
                    lock.isConnecting = false;
                    accountLocks.set(accountId, lock);
                    releaseAccountLock(accountId).catch(() => {});
                    broadcastAccountsUpdate();
                    return accountObj;
                }
                for (const [otherId, otherObj] of accounts.entries()) {
                    if (otherId !== accountId && !otherObj.intentionalLogout && otherObj.connectedNumber) {
                        const other10 = String(otherObj.connectedNumber).replace(/[^0-9]/g, '').slice(-10);
                        if (other10 === clean10 && (otherObj.status === 'CONNECTED' || otherObj.status === 'CONNECTING' || otherObj.status === 'RECONNECTING' || Boolean(otherObj.sock))) {
                            console.warn(`[QR Bridge - ${accountId}] BLOCKED duplicate session for +${rawNum} (already owned by ${otherId}). Disabling auto-reconnect on ${accountId}.`);
                            clearReconnectTimer(accountId);
                            accountObj.intentionalLogout = true;
                            accountObj.status = 'DISCONNECTED';
                            accountObj.connectedNumber = null;
                            accountObj.connectedName = null;
                            accountObj.isStarting = false;
                            lock.isConnecting = false;
                            accountLocks.set(accountId, lock);
                            releaseAccountLock(accountId).catch(() => {});
                            broadcastAccountsUpdate();
                            return accountObj;
                        }
                    }
                }
            }

            accountObj.connectedNumber = rawNum.startsWith('+') ? rawNum : ('+' + rawNum);
            accountObj.connectedName = state.creds.me.name || `${label} (${accountObj.connectedNumber})`;
        }

        let version = [2, 3000, 1056643362];
        try {
            const v = await fetchLatestWaWebVersion();
            if (v && v.version) version = v.version;
        } catch (e) {
            try {
                const v2 = await fetchLatestBaileysVersion();
                if (v2 && v2.version) version = v2.version;
            } catch (e2) {}
        }

        const silentLogger = pino({ level: 'silent' });

        const sock = makeWASocket({
            version,
            logger: silentLogger,
            printQRInTerminal: false,
            auth: {
                creds: state.creds,
                keys: makeCacheableSignalKeyStore(state.keys, silentLogger)
            },
            browser: Browsers.windows('Chrome'),
            syncFullHistory: false, // Prevents loading heavy history that crashes or times out after 2 min
            keepAliveIntervalMs: 15000, // Send keep-alive every 15s to prevent Hostinger NAT/proxy idle drops
            connectTimeoutMs: 60000,
            defaultQueryTimeoutMs: 60000,
            generateHighQualityLinkPreview: false,
            retryRequestDelayMs: 500,
            markOnlineOnConnect: true,
            getMessage: async (key) => {
                if (!key?.id) return undefined;
                return WA_MESSAGE_CACHE.get(`${accountId}::${key.id}`) || undefined;
            }
        });

        accountObj.sock = sock;

        sock.ev.on('creds.update', async () => {
            try {
                await saveCreds();
                if (!accountObj.slotMismatch) {
                    scheduleDebouncedSessionBackup(accountId, sessionDir, 5000);
                }
            } catch (e) {
                console.warn(`[Creds Save Notice for ${accountId}]:`, e.message);
            }
        });

        sock.ev.on('connection.update', async (update) => {
            const { connection, lastDisconnect, qr } = update;

            if (qr) {
                if (accountObj.status === 'CONNECTED' || Boolean(state.creds?.me?.id)) {
                    console.log(`[QR Bridge - ${accountId}] Ignoring spurious QR code since session is already authenticated for ${state.creds?.me?.id || accountObj.connectedNumber}.`);
                    return;
                }
                console.log(`[QR Bridge - ${accountId}] New QR Code generated for ${label}.`);
                try {
                    accountObj.qrImage = await qrcode.toDataURL(qr);
                    accountObj.status = 'SCAN_QR';
                    accountObj.isStarting = false;
                    broadcastAccountsUpdate();
                    // Sync QR code to Hostinger CRM API
                    callCrmApi('sync_account_status', {
                        account_slot: accountId,
                        status: 'SCAN_QR',
                        qr_code: accountObj.qrImage,
                        force: true,
                        label: label
                    }).catch(() => {});
                } catch (err) {
                    console.error('QR Generate Error:', err);
                }
            }

            if (connection === 'close') {
                const statusCode = lastDisconnect?.error?.output?.statusCode;
                const isLoggedOut = (statusCode === DisconnectReason.loggedOut || statusCode === 401);
                const isReplaced = (statusCode === DisconnectReason.connectionReplaced || statusCode === 440);
                console.log(`[QR Bridge - ${accountId}] Connection closed (status: ${statusCode}). Logged out: ${isLoggedOut}`);

                if (accountObj.intentionalLogout) {
                    console.log(`[QR Bridge - ${accountId}] Connection closed due to intentional CRM disconnect. Skipping reconnect.`);
                    return;
                }

                if (isLoggedOut) {
                    clearReconnectTimer(accountId);
                    accountLocks.set(accountId, { isConnecting: false, attempts: 0 });
                    const withinDeployWindow = (Date.now() - (accountObj.bootedAt || 0)) < 60000;
                    if (withinDeployWindow && !accountObj._postRestore401Retried) {
                        accountObj._postRestore401Retried = true;
                        logBridgeEvent('WARN', 'WA_401_POST_DEPLOY_RETRY', { account_id: accountId, error_code: statusCode || 401 });
                        try {
                            sock.ev.removeAllListeners();
                            sock.end();
                        } catch (e) {}
                        accountObj.sock = null;
                        accountObj.status = 'RECONNECTING';
                        accountObj.isStarting = false;
                        broadcastAccountsUpdate();
                        const retry401Timer = setTimeout(async () => {
                            reconnectTimers.delete(accountId);
                            await restoreSessionFromDb(accountId, sessionDir);
                            initAccountSession(accountId, label, { ...options, forceQr: false });
                        }, 5000);
                        reconnectTimers.set(accountId, retry401Timer);
                        return;
                    }

                    logBridgeEvent('WARN', 'WA_LOGGED_OUT_401', { account_id: accountId, error_code: statusCode || 401 });

                    try {
                        sock.ev.removeAllListeners();
                        sock.end();
                    } catch (e) {}
                    accountObj.sock = null;

                    const clearedDb = await clearSessionFromDb(accountId, `baileys_${statusCode || 401}_logged_out`);
                    if (!clearedDb) {
                        // Lock was held by a newer instance; do NOT wipe credentials or demote DB
                        accountObj.status = 'CONNECTION_CONFLICT';
                        accountObj.isStarting = false;
                        broadcastAccountsUpdate();
                        return;
                    }

                    accountObj.status = 'LOGGED_OUT';
                    accountObj.slotMismatch = null;
                    accountObj.qrImage = null;
                    accountObj.connectedNumber = null;
                    accountObj.connectedName = null;
                    accountObj.isStarting = false;
                    clearSlotPhonePin(accountId);

                    try {
                        if (fs.existsSync(sessionDir)) {
                            fs.rmSync(sessionDir, { recursive: true, force: true });
                        }
                        if (accountId === 'account_1') {
                            const legacyDir = path.join(__dirname, 'auth_session');
                            if (fs.existsSync(legacyDir)) {
                                fs.rmSync(legacyDir, { recursive: true, force: true });
                            }
                        }
                    } catch (e) {
                        console.warn(`[Session Clean Error for ${accountId}]:`, e.message);
                    }

                    syncLocalConfigFile(accountId, 'DISCONNECTED', null, null, label);
                    broadcastAccountsUpdate();

                    callCrmApi('sync_account_status', {
                        account_slot: accountId,
                        status: 'LOGGED_OUT',
                        phone_number: null,
                        qr_code: null,
                        disconnect_reason: `Logged out from WhatsApp mobile device (code ${statusCode})`,
                        reconnect_attempts: 0,
                        force: true,
                        force_disconnect: true,
                        label: label
                    }).catch(() => {});

                    return; // Crucial: ZERO auto-reconnection on genuine mobile logout
                }

                // If credentials don't exist on disk, try restoring from MySQL first; otherwise allow transient QR handshake retries
                const credsFile = path.join(sessionDir, 'creds.json');
                if (!fs.existsSync(credsFile)) {
                    const restored = await restoreSessionFromDb(accountId, sessionDir);
                    if (restored && restored.restored && fs.existsSync(credsFile)) {
                        console.log(`[QR Bridge - ${accountId}] Restored session from MySQL on close; scheduling reconnect...`);
                        accountLocks.set(accountId, { isConnecting: false, attempts: 0 });
                        accountObj.status = 'RECONNECTING';
                        accountObj.isStarting = false;
                        broadcastAccountsUpdate();
                        clearReconnectTimer(accountId);
                        const timer = setTimeout(() => {
                            reconnectTimers.delete(accountId);
                            initAccountSession(accountId, label);
                        }, 3000);
                        reconnectTimers.set(accountId, timer);
                        return;
                    }
                    if (restored && restored.dbUnavailable) {
                        const dbLock = accountLocks.get(accountId) || { isConnecting: false, attempts: 0 };
                        dbLock.attempts = (dbLock.attempts || 0) + 1;
                        dbLock.isConnecting = false;
                        accountLocks.set(accountId, dbLock);
                        const backoffMs = Math.min(30000, 5000 * Math.pow(1.5, Math.min(dbLock.attempts, 5)));
                        accountObj.status = restored.errorCode || 'SESSION_STORAGE_UNAVAILABLE';
                        accountObj.isStarting = false;
                        broadcastAccountsUpdate();
                        logBridgeEvent('WARN', 'SESSION_RESTORE_RETRY_SCHEDULED', { account_id: accountId, error_code: accountObj.status, retry_in_sec: Math.round(backoffMs / 1000) });
                        clearReconnectTimer(accountId);
                        const timer = setTimeout(() => {
                            reconnectTimers.delete(accountId);
                            initAccountSession(accountId, label);
                        }, backoffMs);
                        reconnectTimers.set(accountId, timer);
                        return;
                    }
                    const qrLock = accountLocks.get(accountId) || { isConnecting: false, attempts: 0 };
                    const isTransient = (statusCode === 428 || statusCode === 515 || statusCode === 408 || !statusCode);
                    if (isTransient && (qrLock.attempts || 0) < 2) {
                        qrLock.attempts = (qrLock.attempts || 0) + 1;
                        qrLock.isConnecting = false;
                        accountLocks.set(accountId, qrLock);
                        accountObj.status = 'CONNECTING';
                        accountObj.isStarting = true;
                        broadcastAccountsUpdate();
                        clearReconnectTimer(accountId);
                        console.log(`[QR Bridge - ${accountId}] Transient QR handshake close (${statusCode || 'network'}), retrying #${qrLock.attempts} in 1200ms...`);
                        const timer = setTimeout(() => {
                            reconnectTimers.delete(accountId);
                            initAccountSession(accountId, label);
                        }, 1200);
                        reconnectTimers.set(accountId, timer);
                        return;
                    }
                    console.log(`[QR Bridge - ${accountId}] No session credentials on disk. Setting to DISCONNECTED.`);
                    clearReconnectTimer(accountId);
                    accountLocks.set(accountId, { isConnecting: false, attempts: 0 });
                    accountObj.status = 'DISCONNECTED';
                    accountObj.qrImage = null;
                    accountObj.connectedNumber = null;
                    accountObj.isStarting = false;
                    broadcastAccountsUpdate();
                    return;
                }

                // Temporary disconnect (network drop, 515 restartRequired, 408 timeout, 428 connection lost)
                const currentLock = accountLocks.get(accountId) || { isConnecting: false, attempts: 0 };
                currentLock.attempts = (currentLock.attempts || 0) + 1;
                currentLock.isConnecting = false;
                accountLocks.set(accountId, currentLock);

                accountObj.status = isReplaced ? 'CONNECTION_CONFLICT' : 'RECONNECTING';
                accountObj.qrImage = null;
                accountObj.isStarting = false;
                // Preserve accountObj.connectedNumber so CRM doesn't reset to "Device not linked"
                broadcastAccountsUpdate();

                const reasonStr = (statusCode === 515)
                    ? 'Baileys protocol restart (515)'
                    : (isReplaced ? 'Connection replaced / conflict (440)' : `Temporary network drop (${statusCode || 'network'})`);

                logBridgeEvent(isReplaced ? 'WARN' : 'INFO', 'WA_CONNECTION_CLOSED', {
                    account_id: accountId,
                    error_code: statusCode || 'network',
                    status: accountObj.status,
                    attempt: currentLock.attempts
                });

                callCrmApi('sync_account_status', {
                    account_slot: accountId,
                    status: accountObj.status,
                    disconnect_reason: reasonStr,
                    reconnect_attempts: currentLock.attempts,
                    label: label
                }).catch(() => {});

                clearReconnectTimer(accountId);

                let reconnectDelay = 5000;
                if (statusCode === 515) {
                    reconnectDelay = 2000;
                } else if (isReplaced) {
                    reconnectDelay = 30000;
                } else {
                    reconnectDelay = Math.min(60000, 5000 * Math.pow(1.5, Math.min(currentLock.attempts, 6))) + Math.floor(Math.random() * 1000);
                }

                console.log(`[QR Bridge - ${accountId}] Scheduling reconnection attempt #${currentLock.attempts} in ${reconnectDelay}ms (${reasonStr})`);
                const timer = setTimeout(() => {
                    reconnectTimers.delete(accountId);
                    // Always respect the distributed account lock (idempotent for same owner_id) to prevent 440 conflict loops
                    initAccountSession(accountId, label, {});
                }, reconnectDelay);
                reconnectTimers.set(accountId, timer);
            } else if (connection === 'open') {
                accountLocks.set(accountId, { isConnecting: false, attempts: 0 });
                clearReconnectTimer(accountId);

                accountObj.status = 'CONNECTED';
                accountObj.intentionalLogout = false;
                accountObj.qrImage = null;
                accountObj.isStarting = false;
                accountObj.lastActive = new Date().toISOString();

                const rawId = sock.user?.id || '';
                const cleanNum = rawId.split(':')[0].split('@')[0];
                const cleanNum10 = cleanNum.replace(/[^0-9]/g, '').slice(-10);

                // Prevent duplicate sessions AND cross-slot phone swaps on open
                if (cleanNum10.length === 10) {
                    const pinCheck = checkSlotPhonePin(accountId, cleanNum10);
                    if (!pinCheck.ok) {
                        console.error(`[Slot Guard - ${accountId}] BLOCKED session open for ${cleanNum}: ${pinCheck.code}`, pinCheck);
                        pushDiagEvent('slotGuard', { stage: 'on_open', ...pinCheck });
                        logBridgeEvent('ERROR', 'SLOT_PHONE_MISMATCH_BLOCKED', { account_id: accountId, stage: 'on_open', ...pinCheck });
                        clearReconnectTimer(accountId);
                        accountObj.intentionalLogout = true;
                        accountObj.slotMismatch = pinCheck;
                        accountObj.status = 'SLOT_MISMATCH';
                        accountObj.connectedNumber = cleanNum.startsWith('+') ? cleanNum : ('+' + cleanNum);
                        accountObj.connectedName = sock.user?.name || null;
                        accountObj.isStarting = false;
                        accountObj.sock = null;
                        try { sock.ev.removeAllListeners(); sock.end(undefined); } catch (e) {}
                        releaseAccountLock(accountId).catch(() => {});
                        broadcastAccountsUpdate();
                        return;
                    }
                    for (const [otherId, otherObj] of accounts.entries()) {
                        if (otherId !== accountId && otherObj.status === 'CONNECTED' && otherObj.connectedNumber) {
                            const other10 = String(otherObj.connectedNumber).replace(/[^0-9]/g, '').slice(-10);
                            if (other10 === cleanNum10) {
                                console.warn(`[QR Bridge - ${accountId}] Duplicate session detected for ${cleanNum} (already active on ${otherId}). Closing socket and disabling auto-reconnect.`);
                                clearReconnectTimer(accountId);
                                accountObj.intentionalLogout = true;
                                accountObj.status = 'DISCONNECTED';
                                accountObj.connectedNumber = null;
                                accountObj.connectedName = null;
                                accountObj.isStarting = false;
                                accountObj.sock = null;
                                try { sock.ev.removeAllListeners(); sock.end(undefined); } catch (e) {}
                                releaseAccountLock(accountId).catch(() => {});
                                broadcastAccountsUpdate();
                                return;
                            }
                        }
                    }
                    accountObj.slotMismatch = null;
                    recordSlotPhonePin(accountId, cleanNum10);
                }

                accountObj.connectedNumber = cleanNum.startsWith('+') ? cleanNum : ('+' + cleanNum);
                accountObj.connectedName = sock.user?.name || `${label} (${accountObj.connectedNumber})`;

                console.log(`[QR Bridge - ${accountId}] Connected Successfully: ${accountObj.connectedNumber} (${accountObj.connectedName})`);
                broadcastAccountsUpdate();

                // Persist full session keys & credentials to MySQL database (Survives Reboots & Git Deploys)
                backupAllSessionFiles(accountId, sessionDir);

                // Persist CONNECTED status directly to local config file and CRM database
                syncLocalConfigFile(accountId, 'CONNECTED', accountObj.connectedNumber, null, label);
                callCrmApi('sync_account_status', {
                    account_slot: accountId,
                    status: 'CONNECTED',
                    phone_number: accountObj.connectedNumber,
                    qr_code: null,
                    connected_name: accountObj.connectedName,
                    disconnect_reason: null,
                    reconnect_attempts: 0,
                    force: true,
                    label: label
                }).catch(() => {});
            }
        });

        // Listen for Real Inbound Customer WhatsApp Calls on this Account
        sock.ev.on('call', async (callEvents) => {
            for (const call of callEvents) {
                console.log(`📞 [QR Bridge - ${accountId}] Baileys Inbound WhatsApp Call (${call.status}):`, call);
                const callId = call.id || ('CALL-' + Date.now());

                if (call.status === 'offer' || (call.status === 'ringing' && !ACTIVE_BAILEYS_CALLS.has(callId))) {
                    // Extract true caller phone number: Handle Privacy LID (@lid) & standard @s.whatsapp.net
                    let rawPhoneDigits = '';
                    let isLid = false;
                    let lidNumber = '';

                    // 1. Prioritize explicit callerPn from Baileys if present
                    if (call.callerPn && typeof call.callerPn === 'string') {
                        rawPhoneDigits = call.callerPn.replace(/[^0-9]/g, '');
                    }

                    // 2. Extract from call.chatId or call.from
                    const candidateJids = [call.chatId, call.from].filter(Boolean);
                    for (const cand of candidateJids) {
                        if (typeof cand === 'string' && cand.includes('@lid')) {
                            isLid = true;
                            lidNumber = cand.split('@')[0].replace(/[^0-9]/g, '');
                            if (!rawPhoneDigits && LID_TO_PHONE_MAP.has(lidNumber)) {
                                rawPhoneDigits = LID_TO_PHONE_MAP.get(lidNumber);
                            }
                        } else if (typeof cand === 'string' && !rawPhoneDigits && !cand.includes('@lid')) {
                            rawPhoneDigits = cand.split('@')[0].replace(/[^0-9]/g, '');
                        }
                    }

                    // 3. If callerPn was provided alongside LID, update bidirectional LID cache
                    if (isLid && lidNumber && rawPhoneDigits && rawPhoneDigits !== lidNumber) {
                        LID_TO_PHONE_MAP.set(lidNumber, rawPhoneDigits);
                        PHONE_TO_LID_MAP.set(rawPhoneDigits, lidNumber);
                    }

                    // 4. Format normalized phone number
                    let callerPhone = 'Unknown Caller';
                    if (rawPhoneDigits) {
                        if (rawPhoneDigits.startsWith('91') && rawPhoneDigits.length === 12) {
                            callerPhone = '+91 ' + rawPhoneDigits.slice(2, 7) + ' ' + rawPhoneDigits.slice(7);
                        } else if (rawPhoneDigits.length === 10) {
                            callerPhone = '+91 ' + rawPhoneDigits.slice(0, 5) + ' ' + rawPhoneDigits.slice(5);
                        } else {
                            callerPhone = '+' + rawPhoneDigits;
                        }
                    }

                    // 5. Attempt to resolve real customer name from WhatsApp contacts or pushName
                    let customerName = 'WhatsApp Caller';
                    try {
                        const contact = (sock.contacts && (
                            sock.contacts[`${rawPhoneDigits}@s.whatsapp.net`] ||
                            sock.contacts[call.from] ||
                            sock.contacts[call.chatId]
                        )) || null;
                        if (contact && (contact.name || contact.notify || contact.verifiedName)) {
                            customerName = contact.name || contact.notify || contact.verifiedName;
                        } else if (call.notify || call.pushName) {
                            customerName = call.notify || call.pushName;
                        }
                    } catch (e) {}

                    const cleanDigits = rawPhoneDigits || (lidNumber ? lidNumber.slice(-10) : '0000000000');
                    const customerId = 'cust_' + cleanDigits.slice(-10);
                    const maskedPhone = (cleanDigits.length >= 10)
                        ? '+91 ' + cleanDigits.slice(-10, -8) + '*** ***' + cleanDigits.slice(-2)
                        : callerPhone;

                    const nowEpoch = Date.now();
                    const cleanCallId = String(callId).replace(/[^a-zA-Z0-9]/g, '');
                    const roomToken = 'vrm_' + cleanCallId;

                    const callData = {
                        call_id: callId,
                        id: callId,
                        account_id: accountId,
                        customer_id: customerId,
                        customer_name: customerName,
                        customer_phone: callerPhone,
                        raw_caller_digits: cleanDigits,
                        masked_phone: maskedPhone,
                        virtual_number: accountObj.connectedNumber || '',
                        status: 'RINGING',
                        voice_room_token: roomToken,
                        is_video: Boolean(call.isVideo),
                        started_at: new Date(nowEpoch).toISOString(),
                        timestamp: nowEpoch,
                        timeout_seconds: 30,
                        eligible_staff_ids: ['all', 'admin', 'staff_01', 'staff_02', 'staff_03', 'staff_05']
                    };

                    // Register active Baileys inbound call for atomic pickup & ringing control
                    ACTIVE_BAILEYS_CALLS.set(callId, {
                        callId,
                        accountId,
                        sock,
                        callFrom: call.from,
                        chatId: call.chatId,
                        candidateJids,
                        callerPn: call.callerPn,
                        customerName,
                        callerPhone,
                        cleanDigits,
                        roomToken,
                        timestamp: nowEpoch
                    });

                    // Pre-register WebRTC room in memory
                    VOICE_ROOMS.set(roomToken, {
                        roomToken: roomToken,
                        callId: callId,
                        status: 'WAITING',
                        customerSocketId: null,
                        staffSocketId: null,
                        customerInfo: { name: customerName, phone: callerPhone },
                        staffInfo: {},
                        startedAt: new Date(nowEpoch).toISOString(),
                        connectedAt: null,
                        chunksCount: 0
                    });

                    console.log(`🔔 [Inbound Call Broadcast] Alerting staff for caller: ${customerName} (${callerPhone}) on Account ${accountId} [Room: ${roomToken}]`);
                    // Broadcast via Socket.IO across all connected CRM clients immediately
                    io.emit('call:incoming', callData);

                    // Forward to CRM PHP API & MySQL Persistence asynchronously in background
                    forwardCallToCRM(callData).catch(err => {
                        console.warn('⚠️ [Call CRM Forward Note]:', err.message);
                    });
                } else if (call.status === 'terminate' || call.status === 'reject' || call.status === 'timeout') {
                    console.log(`📴 [Call Ended/Terminated] Call ${callId} ended on WhatsApp (${call.status})`);
                    const existingCall = ACTIVE_BAILEYS_CALLS.get(callId);
                    const cleanCallId = String(callId).replace(/[^a-zA-Z0-9]/g, '');
                    const roomToken = existingCall?.roomToken || ('vrm_' + cleanCallId);
                    const room = VOICE_ROOMS.get(roomToken);

                    ACTIVE_BAILEYS_CALLS.delete(callId);

                    // If staff already claimed this call, it was handled natively on WhatsApp — do not mark as MISSED!
                    if (existingCall?.claimedBy) {
                        console.log(`ℹ️ [Call Signaling] Native WhatsApp call completed for claimed call ${callId}; Emitting COMPLETED to CRM.`);
                        io.emit('call:ended', {
                            call_id: callId,
                            id: callId,
                            status: 'COMPLETED',
                            reason: call.status
                        });
                        return;
                    }

                    // If staff was waiting in WebRTC room
                    if (room && (room.status === 'READY' || room.status === 'WAITING' || room.staffSocketId)) {
                        console.log(`ℹ️ [Call Signaling] WhatsApp call ended for room ${roomToken}`);
                        return;
                    }

                    io.emit('call:ended', {
                        call_id: callId,
                        id: callId,
                        status: 'MISSED',
                        reason: call.status
                    });
                    forwardCallEndToCRM(callId).catch(() => {});
                }
            }
        });

        // Maintain synced contact and chat names from mobile phone
        sock.ev.on('contacts.upsert', (contacts) => {
            for (const c of contacts) {
                if (!c.id) continue;
                const existing = CONTACTS_CACHE.get(c.id) || {};
                CONTACTS_CACHE.set(c.id, { ...existing, ...c });
                if (c.lid && c.id.includes('@s.whatsapp.net')) {
                    const ph = c.id.split('@')[0].replace(/[^0-9]/g, '');
                    const lid = c.lid.split('@')[0].replace(/[^0-9]/g, '');
                    if (ph && lid) {
                        LID_TO_PHONE_MAP.set(lid, ph);
                        PHONE_TO_LID_MAP.set(ph, lid);
                    }
                }
            }
        });
        sock.ev.on('contacts.update', (updates) => {
            for (const u of updates) {
                if (!u.id) continue;
                const existing = CONTACTS_CACHE.get(u.id) || {};
                CONTACTS_CACHE.set(u.id, { ...existing, ...u });
            }
        });
        sock.ev.on('chats.upsert', (chats) => {
            for (const ch of chats) {
                if (!ch.id) continue;
                const existing = CONTACTS_CACHE.get(ch.id) || {};
                if (ch.name) existing.name = ch.name;
                CONTACTS_CACHE.set(ch.id, existing);
            }
        });

        // =========================================================================
        // SCENARIO A: TWO-WAY READ SYNC — WHATSAPP PHONE TO CRM
        // Captures chats read/opened on WhatsApp Business mobile phone!
        // =========================================================================
        sock.ev.on('chats.update', async (chatUpdates) => {
            try {
                if (!Array.isArray(chatUpdates)) return;
                for (const cu of chatUpdates) {
                    const isMarkedRead = (cu.unreadCount === 0 || cu.unreadCount === false || (typeof cu.unreadCount === 'number' && cu.unreadCount <= 0));
                    if (isMarkedRead && cu.id) {
                        const jid = cu.id;
                        if (jid.includes('@g.us') || jid === 'status@broadcast') continue;

                        let cleanDigits = jid.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
                        if (jid.includes('@lid') && LID_TO_PHONE_MAP.has(cleanDigits)) {
                            cleanDigits = LID_TO_PHONE_MAP.get(cleanDigits);
                        }
                        const phone10 = cleanDigits.slice(-10);
                        if (phone10.length === 10) {
                            const customerId = 'cust_' + phone10;
                            console.log(`📱 [Two-Way Read Sync] Chat ${jid} marked as read on WhatsApp Business Phone! Syncing to CRM...`);

                            // Clear unread message keys in memory
                            UNREAD_KEYS_BY_CHAT.delete(phone10);
                            UNREAD_KEYS_BY_CHAT.delete(customerId);
                            UNREAD_KEYS_BY_CHAT.delete(jid);
                            UNREAD_KEYS_BY_CHAT.delete(`91${phone10}@s.whatsapp.net`);

                            // Broadcast instantly to all CRM browser tabs (Mobile & Desktop) via Socket.IO
                            io.emit('chat:read_status', {
                                customer_id: customerId,
                                user_id: 'admin',
                                phone: phone10,
                                unread_count: 0,
                                source: 'WHATSAPP_PHONE_READ',
                                timestamp: Date.now()
                            });

                            // Forward to CRM PHP API to update database
                            if (typeof callCrmApi === 'function') {
                                callCrmApi('mark_customer_read', {
                                    customer_id: customerId,
                                    user_id: 'admin',
                                    phone: phone10,
                                    source: 'whatsapp_phone'
                                }).catch(() => {});
                            }
                        }
                    }
                }
            } catch (errCu) {
                console.error('[Two-Way Read Sync - chats.update Error]:', errCu.message);
            }
        });

        // Helper: safely detect a positive timestamp from number, numeric string, or protobuf Long ({ low, high })
        const hasPositiveTs = (val) => {
            if (!val) return false;
            if (typeof val === 'number') return val > 0;
            if (typeof val === 'string') return Number(val) > 0;
            if (typeof val === 'object') {
                if (typeof val.toNumber === 'function') return val.toNumber() > 0;
                const low = Number(val.low || 0);
                const high = Number(val.high || 0);
                return low !== 0 || high !== 0;
            }
            return Boolean(val);
        };

        // Also detect message delivery/read/played receipts from WhatsApp
        sock.ev.on('message-receipt.update', async (receiptUpdates) => {
            try {
                if (!Array.isArray(receiptUpdates)) return;
                for (const ru of receiptUpdates) {
                    const jid = ru.key?.remoteJid;
                    if (!jid || isNonDirectReceiptJid(jid)) continue;

                    // Outbound message receipt (customer received/read/played our sent message)
                    if (ru.key?.fromMe) {
                        const rc = ru.receipt || {};
                        let receiptStatus = null;
                        let statusCode = null;
                        if (hasPositiveTs(rc.playedTimestamp) || hasPositiveTs(rc.playedAt)) {
                            receiptStatus = 'PLAYED';
                            statusCode = 5;
                        } else if (hasPositiveTs(rc.readTimestamp) || hasPositiveTs(rc.readAt)) {
                            receiptStatus = 'READ';
                            statusCode = 4;
                        } else if (hasPositiveTs(rc.receiptTimestamp) || hasPositiveTs(rc.deliveredAt)) {
                            receiptStatus = 'DELIVERED';
                            statusCode = 3;
                        }
                        if (ru.key?.id && receiptStatus) {
                            console.log(`[Receipt message-receipt.update] account=${accountId} msgId=${ru.key.id} status=${receiptStatus}`);
                            await processOutboundReceiptEvent({
                                accountId,
                                msgId: ru.key.id,
                                remoteJid: jid,
                                status: receiptStatus,
                                statusCode
                            });
                        }
                        // NEVER clear incoming CRM unread counts on outbound customer read receipts
                        continue;
                    }

                    // Inbound read sync (business phone read a customer's incoming message)
                    if (ru.receipt && (ru.receipt.readTimestamp || ru.receipt.readAt)) {
                        let cleanDigits = jid.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
                        if (jid.includes('@lid') && LID_TO_PHONE_MAP.has(cleanDigits)) {
                            cleanDigits = LID_TO_PHONE_MAP.get(cleanDigits);
                        }
                        const phone10 = cleanDigits.slice(-10);
                        if (phone10.length === 10) {
                            const customerId = 'cust_' + phone10;
                            UNREAD_KEYS_BY_CHAT.delete(phone10);
                            UNREAD_KEYS_BY_CHAT.delete(customerId);
                            UNREAD_KEYS_BY_CHAT.delete(jid);
                            UNREAD_KEYS_BY_CHAT.delete(`91${phone10}@s.whatsapp.net`);

                            io.emit('chat:read_status', {
                                customer_id: customerId,
                                user_id: 'admin',
                                phone: phone10,
                                unread_count: 0,
                                source: 'WHATSAPP_PHONE_READ',
                                timestamp: Date.now()
                            });

                            if (typeof callCrmApi === 'function') {
                                callCrmApi('mark_customer_read', {
                                    customer_id: customerId,
                                    user_id: 'admin',
                                    phone: phone10,
                                    source: 'whatsapp_phone'
                                }).catch(() => {});
                            }
                        }
                    }
                }
            } catch (errRu) {}
        });

        // Capture Baileys real-time LID-to-PN updates
        sock.ev.on('lid-mapping.update', (mapping) => {
            if (!mapping) return;
            const mappings = Array.isArray(mapping) ? mapping : [mapping];
            for (const m of mappings) {
                if (!m.lid || !m.pn) continue;
                const cleanLid = m.lid.split('@')[0].replace(/[^0-9]/g, '');
                const cleanPn = m.pn.split('@')[0].replace(/[^0-9]/g, '');
                if (cleanLid && cleanPn) {
                    LID_TO_PHONE_MAP.set(cleanLid, cleanPn);
                    PHONE_TO_LID_MAP.set(cleanPn, cleanLid);
                    saveLidMappingToDisk(cleanLid, cleanPn, accountId);
                    console.log(`[LID Sync Event] Mapped LID ${cleanLid} <-> PN ${cleanPn}`);
                }
            }
        });

        // Listen for WhatsApp Message Status / Read Receipts (Sent, Delivered, Read/Blue Ticks)
        sock.ev.on('messages.update', async (updates) => {
            if (!Array.isArray(updates)) return;
            for (const update of updates) {
                if (!update?.key?.fromMe) continue;
                const msgId = update?.key?.id;
                const remoteJid = update?.key?.remoteJid || null;
                const rawSt = update?.update?.status;
                if (!msgId || rawSt === undefined || rawSt === null) continue;
                if (isNonDirectReceiptJid(remoteJid)) continue;

                let statusUpper = null;
                let statusCode = null;
                if (rawSt === 2 || rawSt === 'SERVER_ACK' || rawSt === 'SENT') { statusUpper = 'SENT'; statusCode = 2; }
                else if (rawSt === 3 || rawSt === 'DELIVERY_ACK' || rawSt === 'DELIVERED') { statusUpper = 'DELIVERED'; statusCode = 3; }
                else if (rawSt === 4 || rawSt === 'READ') { statusUpper = 'READ'; statusCode = 4; }
                else if (rawSt === 5 || rawSt === 'PLAYED') { statusUpper = 'PLAYED'; statusCode = 5; }
                else continue;

                await processOutboundReceiptEvent({
                    accountId,
                    msgId,
                    remoteJid,
                    status: statusUpper,
                    statusCode
                });
                if (statusUpper === 'DELIVERED' || statusUpper === 'READ' || statusUpper === 'PLAYED') {
                    console.log(`[Receipt messages.update] account=${accountId} msgId=${msgId} status=${statusUpper} (${statusCode})`);
                    // Track :0 vs companion (:24/:25) receipts so stale :0 Signal sessions auto-refresh on next send
                    if (remoteJid) {
                        const rUser = String(remoteJid).split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
                        const isCompanion = String(remoteJid).includes(':');
                        if (rUser) {
                            const uKey = `${accountId}::${rUser}`;
                            if (!isCompanion) {
                                _PRIMARY_DEVICE_LAST_ACK.set(uKey, Date.now());
                                _SIGNAL_REFRESH_NEEDED.delete(uKey);
                            } else {
                                const lastPrimary = _PRIMARY_DEVICE_LAST_ACK.get(uKey) || 0;
                                if (Date.now() - lastPrimary > 60000) {
                                    _SIGNAL_REFRESH_NEEDED.add(uKey);
                                }
                            }
                        }
                    }
                }
            }
        });

        // Raw CB:receipt fallback: catches delivery/read receipts for @lid / multi-device messages
        // that Baileys' high-level messages.update / message-receipt.update may not emit
        if (sock.ws && typeof sock.ws.on === 'function') {
            sock.ws.on('CB:receipt', async (node) => {
                try {
                    const attrs = node?.attrs || {};
                    const fromJid = attrs.from || '';
                    if (!fromJid || isNonDirectReceiptJid(fromJid)) return;
                    const rType = String(attrs.type || '').toLowerCase();
                    if (rType !== '' && rType !== 'read' && rType !== 'played') return;

                    let receiptStatus = 'DELIVERED';
                    let statusCode = 3;
                    if (rType === 'read') { receiptStatus = 'READ'; statusCode = 4; }
                    else if (rType === 'played') { receiptStatus = 'PLAYED'; statusCode = 5; }

                    const receiptIds = [];
                    if (attrs.id) receiptIds.push(String(attrs.id));
                    if (Array.isArray(node?.content)) {
                        for (const child of node.content) {
                            if (child?.tag === 'list' && Array.isArray(child.content)) {
                                for (const item of child.content) {
                                    if (item?.attrs?.id) receiptIds.push(String(item.attrs.id));
                                }
                            }
                        }
                    }
                    if (receiptIds.length === 0) return;

                    for (const rId of receiptIds) {
                        const cached = WA_MESSAGE_CACHE.get(`${accountId}::${rId}`);
                        if (cached && cached.key && cached.key.fromMe === false) continue;
                        if (rType === '' && !(cached && cached.key && cached.key.fromMe === true)) continue;
                        await processOutboundReceiptEvent({
                            accountId,
                            msgId: rId,
                            remoteJid: fromJid,
                            status: receiptStatus,
                            statusCode
                        });
                    }
                } catch (eCb) {}
            });
        }

        // Listen for Real Inbound Customer Messages on this Account
        // Process both 'notify' AND recent 'append' events (Baileys v7 emits 'append' after reconnects / MD sync)
        sock.ev.on('messages.upsert', async (m) => {
            if (!Array.isArray(m?.messages)) return;
            for (const rawM of m.messages) {
                cacheWaMessage(accountId, rawM);
            }
            const isLiveNotify = (m.type === 'notify');
            const isRecentAppend = (m.type === 'append');
            if (isLiveNotify || isRecentAppend) {
                const nowEpochSec = Math.floor(Date.now() / 1000);
                for (const msg of m.messages) {
                    if (!msg?.key) continue;
                    // For 'append', only ingest messages from the last 10 minutes (skip old history sync)
                    if (isRecentAppend) {
                        const rawTs = msg.messageTimestamp;
                        const msgEpochSec = typeof rawTs === 'object' && rawTs !== null
                            ? (typeof rawTs.toNumber === 'function' ? rawTs.toNumber() : Number(rawTs.low || 0))
                            : Number(rawTs || 0);
                        if (!msgEpochSec || (nowEpochSec - msgEpochSec) > 600) continue;
                    }
                    try {
                    if (!msg.key.fromMe) {
                        const msgId = msg.key?.id;
                        if (msgId) {
                            if (PROCESSED_MESSAGE_IDS.has(msgId)) continue;
                            PROCESSED_MESSAGE_IDS.add(msgId);
                            if (PROCESSED_MESSAGE_IDS.size > 5000) {
                                const firstVal = PROCESSED_MESSAGE_IDS.values().next().value;
                                PROCESSED_MESSAGE_IDS.delete(firstVal);
                            }
                        }

                        const senderJid = msg.key.remoteJid;
                        if (!senderJid) continue;
                        if (senderJid.includes('@g.us') || senderJid === 'status@broadcast') continue;

                        const protoMsg = msg.message?.protocolMessage;
                        if (protoMsg && (protoMsg.type === 0 || protoMsg.type === 'REVOKE') && protoMsg.key?.id) {
                            const revokedId = protoMsg.key.id;
                            io.emit('message:deleted', { whatsapp_msg_id: revokedId, remote_jid: senderJid });
                            callCrmApi('webhook_message_revoke', { whatsapp_msg_id: revokedId, remote_jid: senderJid, account_id: accountId }).catch(() => {});
                            continue;
                        }

                        let cleanNumber = senderJid.split('@')[0].split(':')[0];
                        let originalLid = (senderJid.includes('@lid') || cleanNumber.length >= 14) ? cleanNumber : null;
                        let realPhone = null;

                        // Deeply resolve WhatsApp Privacy LID to genuine phone number
                        if (originalLid) {
                            // Check Baileys v7 DM & group PN fields (remoteJidAlt / senderPn / participantPn / non-@lid participant)
                            let directPn = null;
                            const pnCandidates = [
                                msg.key?.remoteJidAlt,
                                msg.remoteJidAlt,
                                msg.key?.senderPn,
                                msg.senderPn,
                                msg.key?.participantPn,
                                msg.participantPn,
                                msg.key?.participant,
                                msg.participant
                            ];
                            for (const cand of pnCandidates) {
                                if (typeof cand === 'string' && cand.trim() !== '' && !cand.includes('@lid')) {
                                    const candDigits = cand.split('@')[0].split(':')[0].replace(/\D/g, '');
                                    if (candDigits.length >= 10 && candDigits.length <= 13 && /^(?:91)?[6-9]\d{9}$/.test(candDigits)) {
                                        directPn = cand;
                                        break;
                                    } else if (!directPn && candDigits.length >= 10 && candDigits.length <= 15 && candDigits !== originalLid && !cand.includes('@g.us')) {
                                        directPn = cand;
                                    }
                                }
                            }

                            if (directPn) {
                                const pnDigits = directPn.split('@')[0].split(':')[0].replace(/\D/g, '');
                                if (pnDigits && pnDigits.length >= 10 && pnDigits !== originalLid) {
                                    cleanNumber = pnDigits;
                                    LID_TO_PHONE_MAP.set(originalLid, pnDigits);
                                    PHONE_TO_LID_MAP.set(pnDigits, originalLid);
                                    saveLidMappingToDisk(originalLid, pnDigits, accountId);
                                    console.log(`[Inbound Direct PN Hit] Mapped ${originalLid} -> ${cleanNumber}`);
                                }
                            }

                            if (cleanNumber === originalLid) {
                                const resolvedPn = await resolveLidToPhoneNumber(senderJid, sock, accountId);
                                if (resolvedPn && resolvedPn !== originalLid) {
                                    cleanNumber = resolvedPn;
                                    console.log(`[Inbound LID Resolved] Mapped ${originalLid} -> ${cleanNumber}`);
                                }
                            }
                        }

                        const isUnresolvedLid = Boolean(originalLid && cleanNumber === originalLid);
                        let digitsOnly = cleanNumber.replace(/[^0-9]/g, '');
                        // Only strip trailing device index when this is NOT an unresolved Privacy LID
                        if (!isUnresolvedLid) {
                            if (digitsOnly.length === 13 && digitsOnly.startsWith('91') && digitsOnly.endsWith('0')) {
                                digitsOnly = digitsOnly.slice(0, 12);
                            } else if (digitsOnly.length === 11 && digitsOnly.endsWith('0') && !digitsOnly.startsWith('0')) {
                                digitsOnly = digitsOnly.slice(0, 10);
                            }
                        }

                        // Strict validation: Indian mobile numbers strictly start with [6-9]
                        if (isUnresolvedLid) {
                            // Unresolved Privacy LID (including 12-13 digit LIDs): NEVER format as a fake phone number!
                            realPhone = null;
                        } else if (digitsOnly.length === 10 && /^[6-9]/.test(digitsOnly)) {
                            realPhone = '+91 ' + digitsOnly.slice(0, 5) + ' ' + digitsOnly.slice(5);
                        } else if (digitsOnly.length === 12 && /^91[6-9]/.test(digitsOnly)) {
                            realPhone = '+91 ' + digitsOnly.slice(2, 7) + ' ' + digitsOnly.slice(7);
                        } else if (digitsOnly.length >= 12 && senderJid.includes('@lid')) {
                            realPhone = null;
                        } else {
                            realPhone = '+' + cleanNumber;
                        }

                        const senderNumber = realPhone || (originalLid ? null : ('+' + cleanNumber));

                        let resolvedSenderName = msg.pushName;
                        if (resolvedSenderName && /whatsapp business|primary line|primary whatsapp|line \d|account_\d/i.test(resolvedSenderName)) {
                            resolvedSenderName = null;
                        }
                        if (!resolvedSenderName) {
                            const cachedC = CONTACTS_CACHE.get(senderJid) || CONTACTS_CACHE.get(cleanNumber) || (LID_TO_PHONE_MAP.has(cleanNumber) ? CONTACTS_CACHE.get(LID_TO_PHONE_MAP.get(cleanNumber)) : null);
                            if (cachedC) {
                                const candName = cachedC.name || cachedC.notify || cachedC.verifiedName;
                                if (candName && !/whatsapp business|primary line|primary whatsapp|line \d|account_\d/i.test(candName)) {
                                    resolvedSenderName = candName;
                                }
                            }
                        }
                        const senderName = resolvedSenderName || (senderNumber ? ('Customer ' + senderNumber.slice(-4)) : 'WhatsApp Customer');

                        // Store in JID Cache (Always map to standard @s.whatsapp.net for guaranteed outbound delivery)
                        if (LID_TO_PHONE_MAP.has(cleanNumber)) {
                            const standardJid = `${LID_TO_PHONE_MAP.get(cleanNumber)}@s.whatsapp.net`;
                            jidMap.set(senderNumber, standardJid);
                            jidMap.set(cleanNumber, standardJid);
                            jidMap.set(senderJid, standardJid);
                        } else {
                            jidMap.set(senderNumber, senderJid);
                            jidMap.set(cleanNumber, senderJid);
                        }

                        // Store unread message key WITH accountId for Two-Way Read Sync (Scenario B: CRM -> WhatsApp)
                        const clean10 = (digitsOnly || '').slice(-10);
                        const msgKeyEntry = {
                            key: {
                                remoteJid: msg.key.remoteJid,
                                id: msg.key.id,
                                participant: msg.key.participant || undefined,
                                fromMe: false
                            },
                            accountId: accountId,
                            messageTimestamp: Number(msg.messageTimestamp) || Math.floor(Date.now() / 1000)
                        };
                        const trackUnreadKey = (mapKey) => {
                            if (!mapKey) return;
                            if (!UNREAD_KEYS_BY_CHAT.has(mapKey)) {
                                if (UNREAD_KEYS_BY_CHAT.size >= UNREAD_KEYS_BY_CHAT_MAX + 100) {
                                    trimMapToMax(UNREAD_KEYS_BY_CHAT, UNREAD_KEYS_BY_CHAT_MAX);
                                }
                                UNREAD_KEYS_BY_CHAT.set(mapKey, []);
                            }
                            const arr = UNREAD_KEYS_BY_CHAT.get(mapKey);
                            if (!arr.some(k => k.key.id === msg.key.id)) {
                                arr.push(msgKeyEntry);
                                if (arr.length > 50) arr.shift();
                            }
                        };
                        trackUnreadKey(senderJid);
                        trackUnreadKey(`${accountId}::${senderJid}`);
                        if (clean10) {
                            trackUnreadKey(clean10);
                            trackUnreadKey(`${accountId}::${clean10}`);
                            trackUnreadKey('cust_' + clean10);
                            trackUnreadKey('91' + clean10 + '@s.whatsapp.net');
                        }

                        // Unwrap nested WhatsApp message formats (Ephemeral, ViewOnce, AssociatedChild, Edited, Linked Device, etc.)
                        const rawMsg = unwrapWhatsAppMessageContent(msg.message);
                        const albumParentId = extractAlbumParentId(msg.message, rawMsg);

                        // Extract Quoted / Reply-to-Message contextInfo (e.g. customer replying to an earlier product image)
                        const msgContextInfo =
                            rawMsg?.extendedTextMessage?.contextInfo ||
                            rawMsg?.imageMessage?.contextInfo ||
                            rawMsg?.videoMessage?.contextInfo ||
                            rawMsg?.documentMessage?.contextInfo ||
                            rawMsg?.audioMessage?.contextInfo ||
                            rawMsg?.stickerMessage?.contextInfo ||
                            msg?.message?.extendedTextMessage?.contextInfo ||
                            null;

                        let quotedMessageId = msgContextInfo?.stanzaId || null;
                        let quotedMessageData = null;
                        if (quotedMessageId || msgContextInfo?.quotedMessage) {
                            const qm = unwrapWhatsAppMessageContent(msgContextInfo?.quotedMessage || {});
                            let qType = 'text';
                            let qText = '';
                            if (qm?.imageMessage) {
                                qType = 'image';
                                qText = qm.imageMessage.caption || '[Photo]';
                            } else if (qm?.videoMessage) {
                                qType = 'video';
                                qText = qm.videoMessage.caption || '[Video]';
                            } else if (qm?.audioMessage) {
                                qType = 'audio';
                                qText = '[Voice Note]';
                            } else if (qm?.documentMessage) {
                                qType = 'document';
                                qText = qm.documentMessage.fileName || qm.documentMessage.caption || '[Document]';
                            } else if (qm?.stickerMessage) {
                                qType = 'image';
                                qText = '[Sticker]';
                            } else {
                                qType = 'text';
                                qText = qm?.conversation || qm?.extendedTextMessage?.text || '';
                            }
                            quotedMessageData = {
                                stanzaId: quotedMessageId,
                                type: qType,
                                text: qText,
                                participant: msgContextInfo?.participant || null
                            };
                        }

                        // Register WhatsApp album container header so child photos merge into 1 album event/DB row
                        if (rawMsg.albumMessage && !rawMsg.imageMessage && !rawMsg.videoMessage && !rawMsg.documentMessage) {
                            const expectedCnt = Number(rawMsg.albumMessage.expectedImageCount || 0);
                            registerInboundAlbumHeader(accountId, msgId, expectedCnt);
                            console.log(`🖼️ [Inbound Album Header] Expecting ${expectedCnt} photo(s) from ${senderName} (Parent ID: ${msgId})`);
                            continue;
                        }

                        let messageText = '';
                        let msgType = 'text';
                        let mediaUrl = null;
                        let duration = 0;

                        // 1. Check for Voice Message / Audio (Wrapped Resilient Download + Remote Hostinger Base64 Sync)
                        if (rawMsg.audioMessage) {
                            msgType = 'audio';
                            const isPtt = rawMsg.audioMessage.ptt;
                            duration = rawMsg.audioMessage.seconds || 0;
                            messageText = isPtt ? '🎙️ Voice Message' : '🎵 Audio Message';

                            try {
                                const audioBuffer = await downloadMediaMessage(
                                    { key: msg.key, message: rawMsg },
                                    'buffer',
                                    {},
                                    { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                );
                                if (audioBuffer) {
                                    // Upload binary multipart first (avoids +33% base64 JSON bloat); fall back to base64 only if upload fails
                                    const uploadedAudioUrl = await uploadBridgeMediaBuffer(audioBuffer, 'audio/ogg', 'ogg', 'voice');
                                    mediaUrl = uploadedAudioUrl || ('data:audio/ogg; codecs=opus;base64,' + audioBuffer.toString('base64'));
                                    console.log(`[Audio ${uploadedAudioUrl ? 'Uploaded Binary' : 'Base64 Fallback'}] (${audioBuffer.length} bytes) from ${senderName}`);

                                    // Also cache locally on bridge filesystem
                                    try {
                                        const uploadsDir = path.resolve(__dirname, '..', 'uploads', 'voice');
                                        if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });
                                        const fileName = `voice_${Date.now()}_${Math.floor(Math.random() * 1000)}.ogg`;
                                        const filePath = path.join(uploadsDir, fileName);
                                        fs.writeFileSync(filePath, audioBuffer);

                                        // Also transcode universal MP3 copy for web browsers lacking Ogg support (Safari/iOS)
                                        if (ffmpegBinPath) {
                                            try {
                                                const mp3FileName = fileName.replace('.ogg', '.mp3');
                                                const mp3Path = path.join(uploadsDir, mp3FileName);
                                                const { execSync } = require('child_process');
                                                execSync(`"${ffmpegBinPath}" -y -i "${filePath}" -c:a libmp3lame -q:a 4 "${mp3Path}"`, { stdio: 'ignore', timeout: 6000 });
                                            } catch (eMp3) {
                                                console.warn('[Audio MP3 Transcode Warning]:', eMp3.message);
                                            }
                                        }
                                    } catch (e) {
                                        console.warn('[Audio Local Cache Write Warning]:', e.message);
                                    }
                                }
                            } catch (err) {
                                console.error('[Audio Download Error]:', err.message);
                            }
                        }
                        // 2. Check for Photo / Image Attachment (Resilient Wrapped Download + Remote Hostinger Base64 Sync)
                        else if (rawMsg.imageMessage || rawMsg.stickerMessage || (rawMsg.documentMessage && rawMsg.documentMessage.mimetype && rawMsg.documentMessage.mimetype.startsWith('image/'))) {
                            msgType = 'image';
                            const rawImgMsg = rawMsg.imageMessage || rawMsg.documentMessage || rawMsg.stickerMessage || {};
                            const imgCaption = rawImgMsg.caption || '';
                            messageText = imgCaption ? ('[Photo] ' + imgCaption) : '[Photo Attachment]';
                            try {
                                let imgBuffer = null;
                                const mediaPayload = { key: msg.key, message: rawMsg };
                                try {
                                    imgBuffer = await downloadMediaMessage(
                                        mediaPayload,
                                        'buffer',
                                        {},
                                        { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                    );
                                } catch (e1) {
                                    try {
                                        imgBuffer = await downloadMediaMessage(
                                            msg,
                                            'buffer',
                                            {},
                                            { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                        );
                                    } catch (e2) {
                                        console.warn('[Image Retry Download Warning]:', e2.message);
                                    }
                                }

                                // Fallback to embedded jpegThumbnail if network download from CDN failed
                                if (!imgBuffer && rawImgMsg.jpegThumbnail) {
                                    imgBuffer = Buffer.from(rawImgMsg.jpegThumbnail);
                                }

                                if (imgBuffer && imgBuffer.length > 0) {
                                    let ext = 'jpg';
                                    let mime = 'image/jpeg';
                                    if (rawMsg.stickerMessage || rawImgMsg.mimetype === 'image/webp') {
                                        ext = 'webp';
                                        mime = 'image/webp';
                                    } else if (rawImgMsg.mimetype === 'image/png') {
                                        ext = 'png';
                                        mime = 'image/png';
                                    }

                                    // Upload binary multipart first (avoids +33% base64 JSON bloat); fall back to base64 only if upload fails
                                    const uploadedImgUrl = await uploadBridgeMediaBuffer(imgBuffer, mime, ext, 'img');
                                    mediaUrl = uploadedImgUrl || (`data:${mime};base64,` + imgBuffer.toString('base64'));
                                    console.log(`[Image ${uploadedImgUrl ? 'Uploaded Binary' : 'Base64 Fallback'}] (${imgBuffer.length} bytes, ${ext}) from ${senderName}`);
                                    
                                    // Also cache locally on bridge filesystem
                                    try {
                                        const uploadsDir = path.resolve(__dirname, '..', 'uploads', 'media');
                                        if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });
                                        const fileName = `img_${Date.now()}_${Math.floor(Math.random() * 10000)}.${ext}`;
                                        fs.writeFileSync(path.join(uploadsDir, fileName), imgBuffer);
                                    } catch (e) {
                                        console.warn('[Image Local Cache Write Warning]:', e.message);
                                    }
                                }
                            } catch (err) {
                                console.error('[Image Download Error]:', err.message);
                            }
                        }
                        // 3. Check for Video Attachment (size-capped at 12 MB to protect Node/PHP memory)
                        else if (rawMsg.videoMessage) {
                            msgType = 'video';
                            const vidCaption = rawMsg.videoMessage.caption || '';
                            const vidBytes = getMediaFileLength(rawMsg.videoMessage);
                            if (vidBytes > MAX_VIDEO_DOWNLOAD_BYTES) {
                                const mb = (vidBytes / (1024 * 1024)).toFixed(1);
                                messageText = vidCaption ? `[Video (${mb} MB — view on phone)] ${vidCaption}` : `[Video Attachment (${mb} MB — view on WhatsApp phone)]`;
                            } else {
                                messageText = vidCaption ? ('[Video] ' + vidCaption) : '[Video Attachment]';
                                const vidBuf = await downloadWaMediaSafe(msg, rawMsg, sock, 'Inbound Video');
                                if (vidBuf && vidBuf.length > 0 && vidBuf.length <= MAX_VIDEO_DOWNLOAD_BYTES) {
                                    const rawMime = String(rawMsg.videoMessage.mimetype || 'video/mp4').split(';')[0].trim().toLowerCase();
                                    const vidMime = rawMime.startsWith('video/') ? rawMime : 'video/mp4';
                                    const vidExt = vidMime.includes('webm') ? 'webm' : (vidMime.includes('quicktime') ? 'mov' : 'mp4');
                                    const uploadedVidUrl = await uploadBridgeMediaBuffer(vidBuf, vidMime, vidExt, 'vid');
                                    mediaUrl = uploadedVidUrl || (`data:${vidMime};base64,` + vidBuf.toString('base64'));
                                    try {
                                        const uploadsDir = path.resolve(__dirname, '..', 'uploads', 'media');
                                        if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });
                                        fs.writeFileSync(path.join(uploadsDir, `vid_${Date.now()}_${Math.floor(Math.random() * 10000)}.${vidExt}`), vidBuf);
                                    } catch (eVidDisk) {
                                        console.warn('[Video Local Cache Write Warning]:', eVidDisk.message);
                                    }
                                } else if (vidBuf && vidBuf.length > MAX_VIDEO_DOWNLOAD_BYTES) {
                                    const mb = (vidBuf.length / (1024 * 1024)).toFixed(1);
                                    messageText = `[Video Attachment (${mb} MB — view on WhatsApp phone)]`;
                                }
                            }
                        }
                        // 4. Check for Document (allowlisted safe types, size-capped at 10 MB)
                        else if (rawMsg.documentMessage) {
                            msgType = 'document';
                            const docName = String(rawMsg.documentMessage.fileName || 'file').replace(/[\r\n]/g, ' ').trim();
                            const docMime = String(rawMsg.documentMessage.mimetype || '').split(';')[0].trim().toLowerCase();
                            const docExt = SAFE_DOC_MIME_TO_EXT[docMime] || null;
                            const docBytes = getMediaFileLength(rawMsg.documentMessage);
                            if (!docExt) {
                                messageText = `[Document: ${docName} (unsupported type — view on WhatsApp phone)]`;
                            } else if (docBytes > MAX_DOC_DOWNLOAD_BYTES) {
                                const mb = (docBytes / (1024 * 1024)).toFixed(1);
                                messageText = `[Document: ${docName} (${mb} MB — view on WhatsApp phone)]`;
                            } else {
                                messageText = `[Document: ${docName}]`;
                                const docBuf = await downloadWaMediaSafe(msg, rawMsg, sock, 'Inbound Document');
                                if (docBuf && docBuf.length > 0 && docBuf.length <= MAX_DOC_DOWNLOAD_BYTES) {
                                    const uploadedDocUrl = await uploadBridgeMediaBuffer(docBuf, docMime, docExt, 'doc');
                                    mediaUrl = uploadedDocUrl || (`data:${docMime};base64,` + docBuf.toString('base64'));
                                    try {
                                        const docsDir = path.resolve(__dirname, '..', 'uploads', 'docs');
                                        if (!fs.existsSync(docsDir)) fs.mkdirSync(docsDir, { recursive: true });
                                        fs.writeFileSync(path.join(docsDir, `doc_${Date.now()}_${Math.floor(Math.random() * 10000)}.${docExt}`), docBuf);
                                    } catch (eDocDisk) {
                                        console.warn('[Document Local Cache Write Warning]:', eDocDisk.message);
                                    }
                                }
                            }
                        }
                        // 5. Check for Location
                        else if (rawMsg.locationMessage) {
                            msgType = 'location';
                            messageText = `📍 Location shared (${rawMsg.locationMessage.degreesLatitude}, ${rawMsg.locationMessage.degreesLongitude})`;
                        }
                        // 6. Check for Interactive Buttons / Lists
                        else if (rawMsg.buttonsResponseMessage) {
                            messageText = rawMsg.buttonsResponseMessage.selectedDisplayText || rawMsg.buttonsResponseMessage.selectedButtonId || '[Button Clicked]';
                        }
                        else if (rawMsg.templateButtonReplyMessage) {
                            messageText = rawMsg.templateButtonReplyMessage.selectedDisplayText || rawMsg.templateButtonReplyMessage.selectedId || '[Template Reply]';
                        }
                        else if (rawMsg.listResponseMessage) {
                            messageText = rawMsg.listResponseMessage.title || rawMsg.listResponseMessage.singleSelectReply?.selectedRowId || '[List Selected]';
                        }
                        // 7. Regular text messages (Plain, formatted, interactive body, etc.)
                        else if (typeof rawMsg.conversation === 'string' && rawMsg.conversation.trim()) {
                            messageText = rawMsg.conversation;
                        } else if (typeof rawMsg.extendedTextMessage?.text === 'string' && rawMsg.extendedTextMessage.text.trim()) {
                            messageText = rawMsg.extendedTextMessage.text;
                        } else if (rawMsg.interactiveMessage?.body?.text) {
                            messageText = rawMsg.interactiveMessage.body.text;
                        } else if (rawMsg.interactiveResponseMessage?.body?.text) {
                            messageText = rawMsg.interactiveResponseMessage.body.text;
                        } else if (typeof rawMsg.text === 'string' && rawMsg.text.trim()) {
                            messageText = rawMsg.text;
                        } else {
                            // Inspect keys in rawMsg to find any text or caption field
                            for (const k of Object.keys(rawMsg)) {
                                if (rawMsg[k] && typeof rawMsg[k].text === 'string' && rawMsg[k].text.trim()) {
                                    messageText = rawMsg[k].text;
                                    break;
                                }
                                if (rawMsg[k] && typeof rawMsg[k].caption === 'string' && rawMsg[k].caption.trim()) {
                                    messageText = rawMsg[k].caption;
                                    break;
                                }
                            }
                            if (!messageText) {
                                messageText = 'Hi';
                            }
                        }

                        console.log(`[Inbound on ${accountObj.connectedNumber || accountId}] From ${senderName} (${senderJid}): "${messageText}" [${msgType}]`);

                        // WhatsApp Direct Bulk Price Request Approval / Rejection Interceptor
                        const cleanUpperMsg = (messageText || '').trim().toUpperCase();

                        // 1. Guard against garment sizes, measurements, product quantities (e.g. "2xl", "2XL", "2 pieces", "1 pc", "20", "2 meters")
                        const isGarmentSpecOrQty = /^\d+\s*(?:XL|XXL|XXXL|XS|S|M|L|PCS?|PIECES?|METERS?|MTRS?|M|KG|COMBO|SET|DRESS|SAREE|COLOR|COLOUR|INCH)\b/i.test(cleanUpperMsg) ||
                                                   /^\d+[A-Z]/i.test(cleanUpperMsg);

                        // 2. Resolve sender identity & command intent:
                        const senderDigits10 = String(cleanNumber || senderNumber || senderJid || '').replace(/\D/g, '').slice(-10);
                        const connectedDigits10 = String(accountObj.connectedNumber || '').replace(/\D/g, '').slice(-10);
                        
                        // Authorized Admin phones (Jerry +91 99435 57998, Super Admin lines, Business lines)
                        const authorizedAdminSet = new Set(['9943557998', '8248452433', '8925972476']);
                        if (connectedDigits10 && connectedDigits10.length === 10) authorizedAdminSet.add(connectedDigits10);
                        if (typeof configFilePath !== 'undefined' && fs.existsSync(configFilePath)) {
                            try {
                                const rawCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                                const p = (rawCfg.phone_number || '').replace(/\D/g, '').slice(-10);
                                if (p.length === 10 && p !== 'Awaiting Link') authorizedAdminSet.add(p);
                                if (rawCfg.admin_phone) {
                                    const ap = String(rawCfg.admin_phone).replace(/\D/g, '').slice(-10);
                                    if (ap.length === 10) authorizedAdminSet.add(ap);
                                }
                                if (Array.isArray(rawCfg.connected_lines)) {
                                    for (const cl of rawCfg.connected_lines) {
                                        if (cl.phone_number) {
                                            const clp = String(cl.phone_number).replace(/\D/g, '').slice(-10);
                                            if (clp.length === 10) authorizedAdminSet.add(clp);
                                        }
                                    }
                                }
                            } catch (eCfg) {}
                        }
                        const isSenderAdmin = authorizedAdminSet.has(senderDigits10) || msg.key?.fromMe === true;

                        // Check for explicit Request Code (e.g. BPR-0001, BPR-0002)
                        const codeMatch = messageText.match(/BPR-\d+/i);
                        const reqCode = codeMatch ? codeMatch[0].toUpperCase() : null;
                        const hasExplicitBprCode = Boolean(reqCode);

                        // 3. Strict Command Matching (Never loosely check startsWith('2')!)
                        const isApproveKeyword = (
                            cleanUpperMsg === '1' ||
                            cleanUpperMsg === 'APPROVE' ||
                            /^APPROVE(?:\s+BPR-\d+|\s+\d+)?$/i.test(cleanUpperMsg) ||
                            /^APPROVE:\s*(?:BPR-\d+|\d+)?$/i.test(cleanUpperMsg) ||
                            /^ACCEPT(?:\s+BPR-\d+|\s+\d+)?$/i.test(cleanUpperMsg)
                        );
                        const isRejectKeyword = (
                            cleanUpperMsg === '2' ||
                            /^2\s+[A-Za-z0-9]/.test(cleanUpperMsg) ||
                            cleanUpperMsg === 'REJECT' ||
                            /^REJECT(?:\s+BPR-\d+)?(?:\s+.*)?$/i.test(cleanUpperMsg) ||
                            /^REJECT:\s*(?:BPR-\d+)?(?:\s+.*)?$/i.test(cleanUpperMsg) ||
                            /^DECLINE(?:\s+BPR-\d+)?(?:\s+.*)?$/i.test(cleanUpperMsg)
                        );

                        // If the message contains an explicit request code (e.g. "APPROVE BPR-0001" or "REJECT BPR-0001 ..."),
                        // it is automatically recognized as an Admin decision command (link tap or exact reply).
                        // If it's a short reply ("1", "2"), the sender must be an authorized admin.
                        const isApproveCmd = !isGarmentSpecOrQty && isApproveKeyword && (hasExplicitBprCode || isSenderAdmin);
                        const isRejectCmd = !isGarmentSpecOrQty && isRejectKeyword && (hasExplicitBprCode || isSenderAdmin);

                        if (isApproveCmd || isRejectCmd) {
                            const replyTargetJid = msg.key?.remoteJid || resolveDestinationJid(senderNumber || senderJid) || senderJid;

                            if (isApproveCmd) {
                                try {
                                    console.log(`[Bulk Interceptor] Processing WhatsApp APPROVE for ${reqCode || 'latest'} from ${replyTargetJid}`);
                                    let d = await callCrmApi('approve_bulk_price_request', {
                                        request_code: reqCode,
                                        approved_by: 'Super Admin (via WhatsApp)',
                                        source: 'whatsapp_cmd'
                                    });

                                    // If request details are missing, fetch from CRM database
                                    if (!d || !d.request || !d.request.product_name) {
                                        try {
                                            const getRes = await callCrmApi(`get_bulk_price_requests&code=${encodeURIComponent(reqCode || '')}`, {});
                                            if (getRes && getRes.requests && getRes.requests.length > 0) {
                                                d = d || {};
                                                d.request = getRes.requests[0];
                                            }
                                        } catch (e) {}
                                    }

                                    const r = (d && d.request) ? d.request : {};
                                    const reqPriceFormatted = parseFloat(r.requested_price || 0).toFixed(2);
                                    const totalAmtFormatted = parseFloat(r.total_requested_amount || 0).toFixed(2);
                                    const sizeStr = r.size ? ` (${r.size})` : ' (Free Size)';
                                    const prodName = r.product_name || 'Garment Product';
                                    const qty = r.quantity || 1;

                                    let confirmText = `✅ *BULK PRICE REQUEST APPROVED!*\n\n` +
                                        `Request Code: *${r.request_code || reqCode || 'BPR'}*\n`;

                                    if (parseFloat(reqPriceFormatted) > 0 || r.product_name) {
                                        confirmText += `Product: *${prodName}${sizeStr} × ${qty} pcs*\n` +
                                                       `Approved Price: *₹${reqPriceFormatted}/pc* (Total: *₹${totalAmtFormatted}*)\n\n`;
                                    }

                                    confirmText += `Status: Special price activated. Staff can now take the order.`;

                                    // Send to WhatsApp chat only if not already dispatched by API (prevents duplicate messages)
                                    const alreadyDispatched = d && d.wa_dispatch && d.wa_dispatch.dispatched_by_api === true;
                                    if (!alreadyDispatched) {
                                        // Send to Admin in same chat immediately
                                        if (replyTargetJid) {
                                            try {
                                                await sock.sendMessage(replyTargetJid, { text: confirmText });
                                                console.log(`[Bulk Interceptor] Sent APPROVE confirmation with amount details to Admin ${replyTargetJid}`);
                                            } catch (errAdminSend) {
                                                console.warn(`[Bulk Interceptor] Failed to send APPROVE confirmation to Admin ${replyTargetJid}:`, errAdminSend.message);
                                            }
                                        }

                                        // Send to Staff WhatsApp inbox only if staff is a different person from sender (prevents duplicate messages)
                                        const staffPhone = r.staff_phone || (d && d.wa_dispatch && d.wa_dispatch.staff_phone);
                                        if (staffPhone) {
                                            const cleanStaffDigits = String(staffPhone).replace(/[^0-9]/g, '');
                                            const cleanStaff10 = cleanStaffDigits.slice(-10);
                                            const cleanSender10 = String(senderNumber || replyTargetJid || '').replace(/[^0-9]/g, '').slice(-10);
                                            const cleanStaffPhone = cleanStaffDigits.length === 10 ? ('91' + cleanStaffDigits) : cleanStaffDigits;
                                            const staffJid = resolveDestinationJid(cleanStaffPhone);
                                            const canonicalReplyJid = resolveDestinationJid(replyTargetJid) || replyTargetJid;

                                            const isSameRecipient = (cleanStaff10 && cleanSender10 && cleanStaff10 === cleanSender10) ||
                                                                    (staffJid && (staffJid === replyTargetJid || staffJid === canonicalReplyJid));

                                            if (staffJid && !isSameRecipient) {
                                                try {
                                                    await sock.sendMessage(staffJid, { text: confirmText });
                                                    console.log(`[Bulk Interceptor] Staff notification delivered to ${staffJid}`);
                                                } catch (errStaff) {
                                                    console.warn(`[Bulk Interceptor] Could not deliver to staff ${staffJid}:`, errStaff.message);
                                                }
                                            } else {
                                                console.log(`[Bulk Interceptor] Skipping duplicate dispatch to staff ${staffPhone}: sender and staff are the same recipient.`);
                                            }
                                        }
                                    }
                                    r.status = 'APPROVED';
                                    r.approved_by = r.approved_by || (senderName ? `${senderName} (via WhatsApp)` : 'Super Admin (via WhatsApp)');
                                    io.emit('bulk_request:updated', { status: 'APPROVED', request: r });
                                } catch (e) {
                                    console.error('[Bulk Approve via WhatsApp Error]:', e.message);
                                }
                                continue;
                            } else if (isRejectCmd) {
                                try {
                                    let reason = messageText.replace(/^2\s*/i, '').replace(/^REJECT:?\s*(BPR-\d+)?\s*/i, '').trim();
                                    if (!reason) reason = 'Price too low for this bulk order quantity amount too low';
                                    console.log(`[Bulk Interceptor] Processing WhatsApp REJECT for ${reqCode || 'latest'} (Reason: ${reason}) from ${replyTargetJid}`);
                                    let d = await callCrmApi('reject_bulk_price_request', {
                                        request_code: reqCode,
                                        rejection_reason: reason,
                                        rejected_by: 'Super Admin (via WhatsApp)',
                                        source: 'whatsapp_cmd'
                                    });

                                    // If request details are missing, fetch from CRM database
                                    if (!d || !d.request || !d.request.product_name) {
                                        try {
                                            const getRes = await callCrmApi(`get_bulk_price_requests&code=${encodeURIComponent(reqCode || '')}`, {});
                                            if (getRes && getRes.requests && getRes.requests.length > 0) {
                                                d = d || {};
                                                d.request = getRes.requests[0];
                                            }
                                        } catch (e) {}
                                    }

                                    const r = (d && d.request) ? d.request : {};
                                    const cleanReason = (reason || r.rejection_reason || 'Price too low for this bulk order quantity amount too low').trim();
                                    const sizeStr = r.size ? ` (${r.size})` : ' (Free Size)';
                                    const prodName = r.product_name || 'Garment Product';
                                    const qty = r.quantity || 1;
                                    const reqPriceFormatted = parseFloat(r.requested_price || 0).toFixed(2);
                                    const totalAmtFormatted = parseFloat(r.total_requested_amount || 0).toFixed(2);

                                    let rejectText = `❌ *BULK PRICE REQUEST REJECTED*\n\n` +
                                        `Request Code: *${r.request_code || reqCode || 'BPR'}*\n`;

                                    if (parseFloat(reqPriceFormatted) > 0 || r.product_name) {
                                        rejectText += `Product: *${prodName}${sizeStr} × ${qty} pcs*\n` +
                                                      `Requested Price: *₹${reqPriceFormatted}/pc* (Total: *₹${totalAmtFormatted}*)\n`;
                                    }

                                    rejectText += `Reason: *${cleanReason}*\n\n` +
                                                  `Staff has been informed of rejection.`;

                                    // Send to WhatsApp chat only if not already dispatched by API (prevents duplicate messages)
                                    const alreadyDispatched = d && d.wa_dispatch && d.wa_dispatch.dispatched_by_api === true;
                                    if (!alreadyDispatched) {
                                        // Send to Admin in same chat immediately
                                        if (replyTargetJid) {
                                            try {
                                                await sock.sendMessage(replyTargetJid, { text: rejectText });
                                                console.log(`[Bulk Interceptor] Sent REJECT confirmation with amount details to Admin ${replyTargetJid}`);
                                            } catch (errAdminSend) {
                                                console.warn(`[Bulk Interceptor] Failed to send REJECT confirmation to Admin ${replyTargetJid}:`, errAdminSend.message);
                                            }
                                        }

                                        // Send to Staff's WhatsApp inbox only if staff is a different person from sender (prevents duplicate messages)
                                        const staffPhone = r.staff_phone || (d && d.wa_dispatch && d.wa_dispatch.staff_phone);
                                        if (staffPhone) {
                                            const cleanStaffDigits = String(staffPhone).replace(/[^0-9]/g, '');
                                            const cleanStaff10 = cleanStaffDigits.slice(-10);
                                            const cleanSender10 = String(senderNumber || replyTargetJid || '').replace(/[^0-9]/g, '').slice(-10);
                                            const cleanStaffPhone = cleanStaffDigits.length === 10 ? ('91' + cleanStaffDigits) : cleanStaffDigits;
                                            const staffJid = resolveDestinationJid(cleanStaffPhone);
                                            const canonicalReplyJid = resolveDestinationJid(replyTargetJid) || replyTargetJid;

                                            const isSameRecipient = (cleanStaff10 && cleanSender10 && cleanStaff10 === cleanSender10) ||
                                                                    (staffJid && (staffJid === replyTargetJid || staffJid === canonicalReplyJid));

                                            if (staffJid && !isSameRecipient) {
                                                try {
                                                    await sock.sendMessage(staffJid, { text: rejectText });
                                                    console.log(`[Bulk Interceptor] Staff rejection notification delivered to ${staffJid}`);
                                                } catch (errStaff) {
                                                    console.warn(`[Bulk Interceptor] Could not deliver rejection to staff ${staffJid}:`, errStaff.message);
                                                }
                                            } else {
                                                console.log(`[Bulk Interceptor] Skipping duplicate dispatch to staff ${staffPhone}: sender and staff are the same recipient.`);
                                            }
                                        }
                                    }
                                    r.status = 'REJECTED';
                                    r.rejection_reason = cleanReason;
                                    r.approved_by = r.approved_by || (senderName ? `${senderName} (via WhatsApp)` : 'Super Admin (via WhatsApp)');
                                    io.emit('bulk_request:updated', { status: 'REJECTED', request: r, reason: cleanReason });
                                } catch (e) {
                                    console.error('[Bulk Reject via WhatsApp Error]:', e.message);
                                }
                                continue;
                            }
                        }
                        const uniqueSuffix = '_' + Math.random().toString(36).slice(2, 7);
                        const payload = {
                            id: msgId || ('msg_' + Date.now() + uniqueSuffix),
                            message_uid: msgId || ('msg_' + Date.now() + uniqueSuffix),
                            customer_id: isUnresolvedLid
                                ? ('cust_' + originalLid)
                                : ('cust_' + (digitsOnly ? digitsOnly.slice(-10) : '0000000000')),
                            sender_name: senderName,
                            sender_phone: senderNumber,
                            sender_jid: senderJid,
                            message_text: messageText,
                            type: msgType,
                            media_url: mediaUrl,
                            album_parent_id: albumParentId || null,
                            quoted_message_id: quotedMessageId || null,
                            quoted_message_data: quotedMessageData || null,
                            duration: duration,
                            account_id: accountId,
                            received_on_number: accountObj.connectedNumber || 'Primary',
                            priority: 'HIGH',
                            // Do NOT hardcode 'UNASSIGNED' — bridge doesn't know CRM staff ownership; DB/UI must preserve existing owner
                            assigned_to: null,
                            source: 'REAL_WHATSAPP_LIVE',
                            timestamp: Date.now(),
                            timestamp_epoch: Math.floor(Date.now() / 1000),
                            received_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                            lid: originalLid
                        };

                        const emitAndForwardInbound = (finalPayload) => {
                            console.log(`📥 [WhatsApp Inbound Received] (${m.type}) From: "${finalPayload.sender_name}" (${finalPayload.sender_phone}) | UID: ${finalPayload.message_uid} | Type: ${finalPayload.type} | Text: "${(finalPayload.message_text || '').slice(0, 50)}"`);
                            pushDiagEvent('inbound', {
                                upsert_type: m.type,
                                account_id: finalPayload.account_id,
                                msg_id: finalPayload.message_uid,
                                sender_jid: finalPayload.sender_jid,
                                sender_phone: finalPayload.sender_phone,
                                type: finalPayload.type,
                                active_clients: io.sockets.sockets ? io.sockets.sockets.size : 0
                            });
                            // 1. Emit live to CRM UI over WebSocket (Instant!)
                            io.emit('whatsapp:inbound', finalPayload);
                            const activeClientCount = io.sockets.sockets ? io.sockets.sockets.size : 0;
                            console.log(`📢 [Socket Event Emitted] 'whatsapp:inbound' broadcasted to ${activeClientCount} active client(s) for message UID: ${finalPayload.message_uid}`);
                            // 2. Forward to CRM PHP API for persistent storage
                            forwardToCRM(finalPayload);
                        };

                        if (msgType === 'image' && albumParentId && mediaUrl) {
                            enqueueInboundAlbumItem(accountId, albumParentId, payload, emitAndForwardInbound);
                        } else {
                            emitAndForwardInbound(payload);
                        }

                        // 3. Server-Side Autonomous Intelligent Auto-Responder Engine
                        if (autoReplyConfig.enabled) {
                            const senderKey = cleanNumber || senderNumber || senderJid;
                            const lastMenuEpoch = lastAutoReplyMap.get(cleanNumber) || lastAutoReplyMap.get(senderNumber) || 0;
                            const configuredMinutes = typeof autoReplyConfig.cooldownMinutes !== 'undefined' ? Number(autoReplyConfig.cooldownMinutes) : 0;
                            const cooldownMs = configuredMinutes * 60 * 1000;
                            const isMenuCooldownPassed = (Date.now() - lastMenuEpoch) >= (cooldownMs || 3000); // minimal 3s debounce

                            let replyObj = null;
                            const cleanMsg = (messageText || '').trim().toLowerCase();

                            // 1. Check for interactive category/product responses (Level 2 & Level 3 photo card)
                            if (autoReplyConfig.keywordMatching) {
                                replyObj = getInteractiveResponse(cleanMsg, senderName, senderKey, senderNumber, senderJid, cleanNumber);
                            }

                            // Only auto-module rules are sent; no hardcoded greeting or catalog fallback

                            if (replyObj) {
                                setTimeout(async () => {
                                    try {
                                        // Use direct WhatsApp message sender remoteJid for 100% accurate chat thread delivery
                                        const directRemote = msg.key?.remoteJid;
                                        const targetJid = directRemote || resolveDestinationJid(senderNumber || senderJid);
                                        let sentRes = null;
                                        let botText = '';
                                        let botType = 'text';
                                        let botMediaUrl = null;

                                        // Ensure socket is active before transmitting over WhatsApp
                                        const isSockActive = sock && typeof sock.sendMessage === 'function' && accountObj.status === 'CONNECTED';

                                        if (replyObj.type === 'image' && replyObj.image) {
                                            botType = 'image';
                                            botMediaUrl = replyObj.image;
                                            botText = replyObj.caption;
                                            console.log(`[Auto-Reply Engine] 📸 Sending Product Photo to ${senderName} (${targetJid}): "${replyObj.caption.slice(0, 40)}..."`);

                                            if (isSockActive) {
                                                const imgBuf = await getImageBuffer(replyObj.image);
                                                if (imgBuf) {
                                                    try {
                                                        sentRes = await sock.sendMessage(targetJid, {
                                                            image: imgBuf,
                                                            caption: replyObj.caption
                                                        }, { quoted: msg });
                                                    } catch (imgErr) {
                                                        console.warn('[Image Send Failed, Falling back to Text]:', imgErr.message);
                                                    }
                                                }

                                                if (!sentRes) {
                                                    sentRes = await sock.sendMessage(targetJid, {
                                                        text: `${replyObj.caption}\n\n🖼️ *Product Image:* ${replyObj.image}`
                                                    }, { quoted: msg });
                                                }
                                            }
                                        } else {
                                            botText = replyObj.text || replyObj;
                                            console.log(`[Auto-Reply Engine] 🤖 Dispatching response to ${senderName} (${targetJid}): "${cleanMsg}"`);
                                            if (isSockActive) {
                                                sentRes = await sock.sendMessage(targetJid, { text: botText }, { quoted: msg });
                                            }
                                        }

                                        if (sentRes && sentRes.key?.id) {
                                            console.log(`[Auto-Reply Engine] ✅ Delivered to ${targetJid} (ID: ${sentRes.key.id})`);
                                        } else {
                                            console.warn(`[Auto-Reply Engine] ⚠️ WhatsApp socket for line ${accountId} is awaiting QR scan or reconnecting. Message queued for delivery.`);
                                        }

                                        const botPayload = {
                                            id: sentRes?.key?.id || ('bot_' + Date.now()),
                                            sender_name: 'Bot (Auto-Reply)',
                                            sender_phone: senderNumber,
                                            sender_jid: targetJid,
                                            message_text: botText,
                                            type: botType,
                                            media_url: botMediaUrl,
                                            account_id: accountId,
                                            source: 'AUTOREPLY_BOT',
                                            rule_name: replyObj.ruleName || 'Auto-Reply',
                                            rule_id: replyObj.ruleId || null,
                                            direction: 'outbound',
                                            is_outbound: true,
                                            status: sentRes?.key?.id ? 'DELIVERED' : 'PENDING_SCAN',
                                            timestamp_epoch: Math.floor(Date.now() / 1000),
                                            received_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
                                        };
                                        io.emit('whatsapp:inbound', botPayload);
                                        forwardToCRM(botPayload);
                                    } catch (err) {
                                        console.error('[Auto-Reply Send Error]:', err.message);
                                    }
                                }, 500);
                            }
                        }
                    } else {
                        // =========================================================================
                        // TASK 2: ADMIN DIRECT REPLY ON WHATSAPP MOBILE PHONE APP
                        // Captures outbound messages sent directly from the linked phone!
                        // =========================================================================
                        try {
                            const msgId = msg.key?.id;
                            if (msgId) {
                                if (PROCESSED_MESSAGE_IDS.has(msgId)) continue;
                                PROCESSED_MESSAGE_IDS.add(msgId);
                                if (PROCESSED_MESSAGE_IDS.size > 5000) {
                                    const firstVal = PROCESSED_MESSAGE_IDS.values().next().value;
                                    PROCESSED_MESSAGE_IDS.delete(firstVal);
                                }
                            }

                            const recipientJid = msg.key?.remoteJid;
                            if (!recipientJid || recipientJid.includes('@g.us') || recipientJid === 'status@broadcast') continue;

                            let cleanRecipient = recipientJid.split('@')[0].split(':')[0];
                            const digitsOnly = cleanRecipient.replace(/[^0-9]/g, '');

                            // Resolve Privacy LID to actual telephone number (check Baileys v7 DM PN fields first)
                            let mappedDigits = digitsOnly;
                            const isLid = recipientJid.includes('@lid') || digitsOnly.length >= 14;
                            let lidResolved = !isLid;
                            if (isLid) {
                                const altPnRaw = msg.key?.remoteJidAlt || msg.remoteJidAlt || msg.key?.senderPn || msg.senderPn || '';
                                let resolvedPn = null;
                                if (altPnRaw && String(altPnRaw).includes('@s.whatsapp.net')) {
                                    let altDigits = String(altPnRaw).split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
                                    if (altDigits.length === 13 && altDigits.startsWith('91') && altDigits.endsWith('0')) altDigits = altDigits.slice(0, 12);
                                    else if (altDigits.length === 11 && altDigits.endsWith('0') && !altDigits.startsWith('0')) altDigits = altDigits.slice(0, 10);
                                    if (altDigits.length >= 10 && altDigits.length <= 13) {
                                        resolvedPn = altDigits;
                                        LID_TO_PHONE_MAP.set(digitsOnly, altDigits);
                                        PHONE_TO_LID_MAP.set(altDigits, digitsOnly);
                                    }
                                }
                                if (!resolvedPn) {
                                    resolvedPn = await resolveLidToPhoneNumber(recipientJid, sock, accountId);
                                }
                                if (resolvedPn) {
                                    mappedDigits = resolvedPn;
                                    lidResolved = true;
                                    console.log(`[Admin Phone Reply LID Resolved] Mapped ${recipientJid} -> ${mappedDigits}`);
                                }
                            }

                            let realRecipientPhone = null;
                            if (lidResolved) {
                                if (mappedDigits.length === 10) {
                                    realRecipientPhone = '+91 ' + mappedDigits.slice(0, 5) + ' ' + mappedDigits.slice(5);
                                } else if (mappedDigits.length === 12 && mappedDigits.startsWith('91')) {
                                    realRecipientPhone = '+91 ' + mappedDigits.slice(2, 7) + ' ' + mappedDigits.slice(7);
                                } else if (mappedDigits.length >= 10 && mappedDigits.length <= 13) {
                                    realRecipientPhone = '+' + mappedDigits;
                                }
                            }

                            // Resolve Contact Display Name (e.g. "வனஜா") from Baileys contacts & chats cache
                            let recipientContactName = null;
                            const cachedContact = CONTACTS_CACHE.get(recipientJid) || 
                                                  CONTACTS_CACHE.get(cleanRecipient) || 
                                                  CONTACTS_CACHE.get(digitsOnly) ||
                                                  CONTACTS_CACHE.get(mappedDigits) ||
                                                  (mappedDigits !== digitsOnly ? CONTACTS_CACHE.get(mappedDigits + '@s.whatsapp.net') : null);

                            if (cachedContact) {
                                recipientContactName = cachedContact.name || cachedContact.notify || cachedContact.verifiedName || null;
                            }

                            if (!recipientContactName) {
                                for (const [cId, cData] of CONTACTS_CACHE.entries()) {
                                    const cLidDigits = cData.lid ? String(cData.lid).split('@')[0].split(':')[0].replace(/[^0-9]/g, '') : '';
                                    if (cData.lid === recipientJid || (cLidDigits && digitsOnly && cLidDigits === digitsOnly)) {
                                        const rawName = cData.name || cData.notify || cData.verifiedName;
                                        if (rawName && !/WhatsApp Mobile|Super Admin/i.test(rawName)) {
                                            recipientContactName = rawName;
                                        }
                                        if (cId.includes('@s.whatsapp.net') && digitsOnly.length >= 14) {
                                            let ph = cId.split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
                                            if (ph.length === 13 && ph.startsWith('91') && ph.endsWith('0')) ph = ph.slice(0, 12);
                                            else if (ph.length === 11 && ph.endsWith('0') && !ph.startsWith('0')) ph = ph.slice(0, 10);
                                            if (ph) {
                                                LID_TO_PHONE_MAP.set(digitsOnly, ph);
                                                PHONE_TO_LID_MAP.set(ph, digitsOnly);
                                                if (ph.length === 10) {
                                                    realRecipientPhone = '+91 ' + ph.slice(0, 5) + ' ' + ph.slice(5);
                                                } else if (ph.length === 12 && ph.startsWith('91')) {
                                                    realRecipientPhone = '+91 ' + ph.slice(2, 7) + ' ' + ph.slice(7);
                                                }
                                            }
                                        }
                                        break;
                                    }
                                }
                            }

                            // Unwrap message content (including associatedChildMessage for albums)
                            const rawMsg = unwrapWhatsAppMessageContent(msg.message);
                            const outAlbumParentId = extractAlbumParentId(msg.message, rawMsg);

                            if (rawMsg.albumMessage && !rawMsg.imageMessage && !rawMsg.videoMessage && !rawMsg.documentMessage) {
                                console.log(`🖼️ [Admin Phone Outbound Album Header] Expecting ${rawMsg.albumMessage.expectedImageCount || 0} photo(s)`);
                                continue;
                            }

                            let outText = '';
                            let outType = 'text';
                            let outMediaUrl = null;

                            if (rawMsg.imageMessage) {
                                outType = 'image';
                                outText = rawMsg.imageMessage.caption ? ('[Photo] ' + rawMsg.imageMessage.caption) : '[Photo Attachment]';
                                let imgBuffer = null;
                                try {
                                    imgBuffer = await downloadMediaMessage(
                                        msg,
                                        'buffer',
                                        {},
                                        { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                    );
                                } catch (e1) {
                                    try {
                                        imgBuffer = await downloadMediaMessage(
                                            { key: msg.key, message: rawMsg },
                                            'buffer',
                                            {},
                                            { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                        );
                                    } catch (e2) {}
                                }

                                // Guaranteed fallback to embedded protobuf jpegThumbnail buffer
                                if (!imgBuffer && rawMsg.imageMessage.jpegThumbnail) {
                                    imgBuffer = Buffer.from(rawMsg.imageMessage.jpegThumbnail);
                                    console.log(`[Admin Phone Outbound Image] Used embedded jpegThumbnail (${imgBuffer.length} bytes)`);
                                }

                                if (imgBuffer && imgBuffer.length > 0) {
                                    const uploadedOutImg = await uploadBridgeMediaBuffer(imgBuffer, 'image/jpeg', 'jpg', 'img_out');
                                    outMediaUrl = uploadedOutImg || ('data:image/jpeg;base64,' + imgBuffer.toString('base64'));
                                    try {
                                        const uploadsDir = path.resolve(__dirname, '..', 'uploads', 'media');
                                        if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });
                                        const fileName = `img_out_${Date.now()}_${Math.floor(Math.random() * 1000)}.jpg`;
                                        const filePath = path.join(uploadsDir, fileName);
                                        fs.writeFileSync(filePath, imgBuffer);
                                        console.log(`[Admin Phone Outbound Image Saved Locally]: ${fileName} (${imgBuffer.length} bytes)`);
                                    } catch (eDisk) {
                                        console.warn('[Admin Phone Outbound Image Cache Warning]:', eDisk.message);
                                    }
                                }
                            } else if (rawMsg.stickerMessage) {
                                outType = 'image';
                                outText = '[Sticker]';
                                let stBuf = await downloadWaMediaSafe(msg, rawMsg, sock, 'Admin Outbound Sticker');
                                if (!stBuf && rawMsg.stickerMessage.jpegThumbnail) {
                                    stBuf = Buffer.from(rawMsg.stickerMessage.jpegThumbnail);
                                }
                                if (stBuf && stBuf.length > 0) {
                                    const uploadedSt = await uploadBridgeMediaBuffer(stBuf, 'image/webp', 'webp', 'sticker');
                                    outMediaUrl = uploadedSt || ('data:image/webp;base64,' + stBuf.toString('base64'));
                                }
                            } else if (rawMsg.videoMessage) {
                                outType = 'video';
                                const vCap = rawMsg.videoMessage.caption || '';
                                const vBytes = getMediaFileLength(rawMsg.videoMessage);
                                if (vBytes > MAX_VIDEO_DOWNLOAD_BYTES) {
                                    const mb = (vBytes / (1024 * 1024)).toFixed(1);
                                    outText = vCap ? `[Video (${mb} MB — sent on phone)] ${vCap}` : `[Video Attachment (${mb} MB — sent on phone)]`;
                                } else {
                                    outText = vCap ? ('[Video] ' + vCap) : '[Video Attachment]';
                                    const vBuf = await downloadWaMediaSafe(msg, rawMsg, sock, 'Admin Outbound Video');
                                    if (vBuf && vBuf.length > 0 && vBuf.length <= MAX_VIDEO_DOWNLOAD_BYTES) {
                                        const rawMime = String(rawMsg.videoMessage.mimetype || 'video/mp4').split(';')[0].trim().toLowerCase();
                                        const vMime = rawMime.startsWith('video/') ? rawMime : 'video/mp4';
                                        const vExt = vMime.includes('webm') ? 'webm' : (vMime.includes('quicktime') ? 'mov' : 'mp4');
                                        const uploadedV = await uploadBridgeMediaBuffer(vBuf, vMime, vExt, 'vid_out');
                                        outMediaUrl = uploadedV || (`data:${vMime};base64,` + vBuf.toString('base64'));
                                    }
                                }
                            } else if (rawMsg.documentMessage) {
                                outType = 'document';
                                const dName = String(rawMsg.documentMessage.fileName || 'file').replace(/[\r\n]/g, ' ').trim();
                                const dMime = String(rawMsg.documentMessage.mimetype || '').split(';')[0].trim().toLowerCase();
                                const dExt = SAFE_DOC_MIME_TO_EXT[dMime] || null;
                                const dBytes = getMediaFileLength(rawMsg.documentMessage);
                                if (!dExt) {
                                    outText = `[Document: ${dName} (unsupported type — sent on phone)]`;
                                } else if (dBytes > MAX_DOC_DOWNLOAD_BYTES) {
                                    const mb = (dBytes / (1024 * 1024)).toFixed(1);
                                    outText = `[Document: ${dName} (${mb} MB — sent on phone)]`;
                                } else {
                                    outText = `[Document: ${dName}]`;
                                    const dBuf = await downloadWaMediaSafe(msg, rawMsg, sock, 'Admin Outbound Document');
                                    if (dBuf && dBuf.length > 0 && dBuf.length <= MAX_DOC_DOWNLOAD_BYTES) {
                                        const uploadedD = await uploadBridgeMediaBuffer(dBuf, dMime, dExt, 'doc_out');
                                        outMediaUrl = uploadedD || (`data:${dMime};base64,` + dBuf.toString('base64'));
                                    }
                                }
                            } else if (rawMsg.locationMessage) {
                                outType = 'location';
                                const lat = rawMsg.locationMessage.degreesLatitude;
                                const lng = rawMsg.locationMessage.degreesLongitude;
                                outText = `📍 Location shared (${lat}, ${lng}) https://maps.google.com/?q=${lat},${lng}`;
                            } else if (rawMsg.audioMessage) {
                                outType = 'audio';
                                outText = rawMsg.audioMessage.ptt ? '🎙️ Voice Message' : '🎵 Audio Message';
                                try {
                                    let audioBuffer = null;
                                    try {
                                        audioBuffer = await downloadMediaMessage(
                                            msg,
                                            'buffer',
                                            {},
                                            { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                        );
                                    } catch (e1) {
                                        try {
                                            audioBuffer = await downloadMediaMessage(
                                                { key: msg.key, message: rawMsg },
                                                'buffer',
                                                {},
                                                { logger: pino({ level: 'silent' }), reuploadRequest: sock.updateMediaMessage }
                                            );
                                        } catch (e2) {}
                                    }
                                    if (audioBuffer) {
                                        const uploadedOutAudio = await uploadBridgeMediaBuffer(audioBuffer, 'audio/ogg', 'ogg', 'voice_out');
                                        outMediaUrl = uploadedOutAudio || ('data:audio/ogg; codecs=opus;base64,' + audioBuffer.toString('base64'));
                                        try {
                                            const uploadsDir = path.resolve(__dirname, '..', 'uploads', 'voice');
                                            if (!fs.existsSync(uploadsDir)) fs.mkdirSync(uploadsDir, { recursive: true });
                                            const fileName = `voice_out_${Date.now()}_${Math.floor(Math.random() * 1000)}.ogg`;
                                            const filePath = path.join(uploadsDir, fileName);
                                            fs.writeFileSync(filePath, audioBuffer);
                                            if (ffmpegBinPath) {
                                                try {
                                                    const mp3FileName = fileName.replace('.ogg', '.mp3');
                                                    const mp3Path = path.join(uploadsDir, mp3FileName);
                                                    const { execSync } = require('child_process');
                                                    execSync(`"${ffmpegBinPath}" -y -i "${filePath}" -c:a libmp3lame -q:a 4 "${mp3Path}"`, { stdio: 'ignore', timeout: 6000 });
                                                } catch (eMp3) {
                                                    console.warn('[Admin Phone Audio MP3 Warning]:', eMp3.message);
                                                }
                                            }
                                        } catch (e) {
                                            console.warn('[Admin Phone Audio Cache Warning]:', e.message);
                                        }
                                    }
                                } catch (e) {
                                    console.warn('[Admin Phone Audio Download Warning]:', e.message);
                                }
                            } else if (rawMsg.conversation) {
                                outText = rawMsg.conversation;
                            } else if (rawMsg.extendedTextMessage?.text) {
                                outText = rawMsg.extendedTextMessage.text;
                            }

                            if (!outText && !outMediaUrl) continue;

                            console.log(`[Admin Mobile Direct Reply on ${accountId}] To ${realRecipientPhone} (${recipientContactName || 'Customer'}): "${outText}" [${outType}]`);

                            const outboundPayload = {
                                id: msgId || ('msg_out_' + Date.now()),
                                message_uid: msgId || ('msg_out_' + Date.now()),
                                sender: 'staff',
                                sender_name: 'Super Admin (WhatsApp Mobile)',
                                sender_phone: realRecipientPhone,
                                sender_jid: recipientJid,
                                customer_name: recipientContactName,
                                recipient_name: recipientContactName,
                                message_text: outText,
                                text: outText,
                                type: outType,
                                media_url: outMediaUrl,
                                mediaUrl: outMediaUrl,
                                album_parent_id: outAlbumParentId || null,
                                account_id: accountId,
                                received_on_number: accountObj.connectedNumber || 'Primary',
                                direction: 'outbound',
                                is_outbound: true,
                                is_bot: false,
                                source: 'WHATSAPP_PHONE_DIRECT',
                                status: 'SENT',
                                timestamp_epoch: Math.floor(Date.now() / 1000),
                                received_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                                lid: isLid ? digitsOnly : null
                            };

                            // Emit live to CRM UI over WebSocket (Instant!)
                            io.emit('whatsapp:outbound', outboundPayload);

                            // Forward to CRM PHP API for database & queue persistence
                            callCrmApi('record_outbound_message', {
                                phone: realRecipientPhone,
                                text: outText,
                                jid: recipientJid,
                                remote_jid: recipientJid,
                                lid: isLid ? digitsOnly : null,
                                accountId: accountId,
                                media_url: outMediaUrl,
                                mediaUrl: outMediaUrl,
                                type: outType,
                                message_uid: msgId,
                                whatsapp_msg_id: msgId,
                                sender_name: 'Super Admin (WhatsApp Mobile)',
                                customer_name: recipientContactName,
                                recipient_name: recipientContactName,
                                source: 'WHATSAPP_PHONE_DIRECT'
                            }).then((recRes) => {
                                pushDiagEvent('crmApi', {
                                    action: 'record_outbound_message_phone',
                                    msg_id: msgId,
                                    account_id: accountId,
                                    ok: Boolean(recRes && recRes.status === 'success' && recRes.id),
                                    saved_id: recRes?.id || null,
                                    wa_id: recRes?.whatsapp_msg_id || null,
                                    customer_id: recRes?.customer_id || null
                                });
                                if (msgId && recRes && recRes.id) {
                                    flushPendingReceipt(accountId, msgId).catch(() => {});
                                }
                            }).catch((eRec) => {
                                pushDiagEvent('crmApi', { action: 'record_outbound_message_phone', msg_id: msgId, ok: false, error: eRec?.message });
                            });
                        } catch (errFromMe) {
                            console.warn('[Admin Phone Reply Capture Notice]:', errFromMe.message);
                        }
                    }
                    } catch (msgErr) {
                        console.error(`[messages.upsert Error - ${accountId}]:`, msgErr?.stack || msgErr);
                        pushDiagEvent('inbound', { upsert_type: m.type, account_id: accountId, error: msgErr?.message || String(msgErr) });
                    }
                }
            }
        });

    } catch (err) {
        console.error(`[Account ${accountId} Init Error]:`, err.message);
        accountObj.status = 'DISCONNECTED';
        accountObj.isStarting = false;
        broadcastAccountsUpdate();
    }

    return accountObj;
}

// Helper: Detect MIME type from image buffer magic bytes
function detectImageMime(imgBuf) {
    if (!imgBuf || imgBuf.length < 4) return 'image/jpeg';
    if (imgBuf[0] === 0x89 && imgBuf[1] === 0x50 && imgBuf[2] === 0x4E && imgBuf[3] === 0x47) return 'image/png';
    if (imgBuf[0] === 0x52 && imgBuf[1] === 0x49 && imgBuf[2] === 0x46 && imgBuf[3] === 0x46) return 'image/webp';
    if (imgBuf[0] === 0x47 && imgBuf[1] === 0x49 && imgBuf[2] === 0x46) return 'image/gif';
    return 'image/jpeg';
}

// Helper: Generate WhatsApp jpegThumbnail, width, and height via jimp@1.6.1 (with sharp fallback for real WebP/AVIF -> JPEG)
let _cachedJimpMod = null;
let _cachedSharpMod = null;
async function buildImageThumbAndDims(imgBuf, imgMime = 'image/jpeg') {
    if (!Buffer.isBuffer(imgBuf) || imgBuf.length === 0) return null;
    try {
        if (!_cachedJimpMod) {
            _cachedJimpMod = await import('jimp');
        }
        const JimpCls = _cachedJimpMod?.Jimp || _cachedJimpMod?.default?.Jimp || _cachedJimpMod?.default;
        if (!JimpCls || typeof JimpCls.read !== 'function') throw new Error('Jimp unavailable');
        const img = await JimpCls.read(imgBuf);
        const width = Number(img?.bitmap?.width || img?.width || 0) || undefined;
        const height = Number(img?.bitmap?.height || img?.height || 0) || undefined;
        const thumbImg = img.clone().resize({ w: 48 });
        const thumbBuf = await thumbImg.getBuffer('image/jpeg');
        const needsJpegConvert = (imgMime !== 'image/jpeg' && imgMime !== 'image/png');
        let convertedBuf = null;
        let convertedMime = null;
        if (needsJpegConvert) {
            const fullJpg = await img.getBuffer('image/jpeg');
            convertedBuf = Buffer.isBuffer(fullJpg) ? fullJpg : Buffer.from(fullJpg);
            convertedMime = 'image/jpeg';
        }
        return {
            jpegThumbnail: Buffer.isBuffer(thumbBuf) ? thumbBuf : Buffer.from(thumbBuf),
            width,
            height,
            convertedBuf,
            convertedMime
        };
    } catch (e) {
        // Fallback to sharp when jimp cannot decode WebP/AVIF/modern formats
        try {
            if (!_cachedSharpMod) {
                _cachedSharpMod = await import('sharp');
            }
            const sharpFn = _cachedSharpMod?.default || _cachedSharpMod;
            if (typeof sharpFn === 'function') {
                const meta = await sharpFn(imgBuf).metadata();
                const thumbBuf = await sharpFn(imgBuf).resize({ width: 48 }).jpeg({ quality: 75 }).toBuffer();
                const needsJpegConvert = (imgMime !== 'image/jpeg' && imgMime !== 'image/png');
                const convertedBuf = needsJpegConvert ? await sharpFn(imgBuf).jpeg({ quality: 88 }).toBuffer() : null;
                return {
                    jpegThumbnail: thumbBuf,
                    width: meta?.width || undefined,
                    height: meta?.height || undefined,
                    convertedBuf,
                    convertedMime: convertedBuf ? 'image/jpeg' : null
                };
            }
        } catch (eSharp) {
            console.warn('[Image Thumb/Sharp Notice]:', eSharp.message);
        }
        console.warn('[Image Thumb Notice]:', e.message);
        return null;
    }
}

// Core Function to Send WhatsApp Message (Supports Text, Audio, Single Image & Multi-Photo Albums)
async function sendWhatsAppMessage(target, text, accountId = null, mediaUrl = null, mediaUrls = null, meta = {}) {
    let activeAcc = null;
    const requestedAccId = accountId ? String(accountId).trim() : '';

    if (requestedAccId) {
        if (accounts.has(requestedAccId) && accounts.get(requestedAccId).status === 'CONNECTED' && accounts.get(requestedAccId).sock) {
            activeAcc = accounts.get(requestedAccId);
        } else {
            throw new Error(`Selected WhatsApp account (${requestedAccId}) is not connected. Please connect it or switch to an active line.`);
        }
    } else {
        // Only when no specific accountId was requested, pick the first available connected account
        for (const acc of accounts.values()) {
            if (acc.status === 'CONNECTED' && acc.sock) {
                activeAcc = acc;
                break;
            }
        }
    }

    if (!activeAcc || !activeAcc.sock || activeAcc.status !== 'CONNECTED') {
        throw new Error('No WhatsApp account is currently connected. Please scan QR code in WhatsApp Settings.');
    }

    let jid = resolveDestinationJid(target);
    if (!jid) {
        throw new Error('Invalid phone number or JID.');
    }
    if (!jid.includes('@lid')) {
        const preferredLid = resolvePreferredSendJid(target, jid, activeAcc.id);
        if (preferredLid && preferredLid.includes('@lid')) {
            jid = preferredLid;
        }
    }

    const normalizeJidUser = (val) => String(val || '').split('@')[0].split(':')[0].replace(/\D/g, '');
    const ownDigits = normalizeJidUser(activeAcc.sock?.user?.id || activeAcc.connectedNumber);
    const destDigits = normalizeJidUser(jid);
    if (ownDigits && destDigits && ownDigits === destDigits) {
        throw new Error('Recipient JID cannot be the connected WhatsApp account itself.');
    }

    // Send exact message from CRM without duplicate brand wrapping or bottom tagline
    let finalText = typeof text === 'string' ? text.trim() : String(text || '');
    const isGenericPhotoText = !finalText || finalText === '[Photo Attachment]' || finalText === '[Photo]' || /^\[Photo Album/i.test(finalText);
    const mediaList = normalizeMediaList(mediaUrl, mediaUrls);
    const primaryMedia = mediaList[0] || (typeof mediaUrl === 'string' ? mediaUrl : null);

    // Fast async bulk path: return 200 OK in <20ms so CRM UI unblocks instantly while download + WebP->JPEG + #1..#N run in background
    if (mediaList.length > 1 && meta?.asyncBulk !== false) {
        const albumStartMs = Date.now();
        const bulkAcc = activeAcc;
        const bulkMeta = {
            message_uid: meta?.message_uid || null,
            temp_client_id: meta?.temp_client_id || null
        };
        setImmediate(async () => {
            const diagEntry = {
                account_id: bulkAcc.id,
                target_jid: jid,
                requested: mediaList.length,
                downloaded: 0,
                delivered: 0,
                failed: 0,
                errors: []
            };
            const emitBulkFail = (statusCode, reason) => {
                diagEntry.ms = Date.now() - albumStartMs;
                pushDiagEvent('bulkSend', { ...diagEntry, status: statusCode });
                io.emit('bulk_send:result', {
                    status: statusCode,
                    account_id: bulkAcc.id,
                    message_uid: bulkMeta.message_uid,
                    temp_client_id: bulkMeta.temp_client_id,
                    parent_wa_msg_id: null,
                    remote_jid: jid,
                    requested: diagEntry.requested,
                    downloaded: diagEntry.downloaded,
                    delivered: 0,
                    failed: diagEntry.requested,
                    errors: diagEntry.errors.slice(0, 5),
                    ms: diagEntry.ms
                });
                const failPayload = {
                    message_uid: bulkMeta.message_uid,
                    temp_client_id: bulkMeta.temp_client_id,
                    account_id: bulkAcc.id,
                    remote_jid: jid,
                    status: 'FAILED',
                    error: reason
                };
                io.emit('message_status_update', failPayload);
                io.emit('message:status', { ...failPayload, status: 'failed' });
                if (bulkMeta.message_uid || bulkMeta.temp_client_id) {
                    callCrmApi('update_message_status', {
                        message_uid: bulkMeta.message_uid || '',
                        temp_client_id: bulkMeta.temp_client_id || '',
                        account_id: bulkAcc.id,
                        remote_jid: jid,
                        status: 'FAILED'
                    }).catch(() => {});
                }
            };

            try {
                await ensureRecipientDevicesFresh(bulkAcc.sock, jid, bulkAcc.id);
                const loadedResults = await runWithConcurrency(mediaList, 4, async (mItem, idx) => {
                    try {
                        const buf = await getImageBuffer(mItem);
                        if (buf && buf.length > 0) return { buf, mime: detectImageMime(buf), idx };
                        diagEntry.errors.push(`#${idx + 1}: empty buffer`);
                        return null;
                    } catch (dlErr) {
                        diagEntry.errors.push(`#${idx + 1}: ${dlErr.message}`);
                        return null;
                    }
                });
                const bufferedImages = loadedResults.filter(Boolean);
                diagEntry.downloaded = bufferedImages.length;
                if (bufferedImages.length === 0) {
                    emitBulkFail('DOWNLOAD_FAILED', `Failed to download all ${mediaList.length} photos`);
                    return;
                }

                const sendOnePhoto = async (item, isFirst) => {
                    const thumbMeta = await buildImageThumbAndDims(item.buf, item.mime);
                    const finalBuf = thumbMeta?.convertedBuf || item.buf;
                    const finalMime = thumbMeta?.convertedMime || item.mime;
                    const sendOptions = {
                        image: finalBuf,
                        mimetype: finalMime,
                        ...(thumbMeta ? { jpegThumbnail: thumbMeta.jpegThumbnail, width: thumbMeta.width, height: thumbMeta.height } : {})
                    };
                    if (isFirst && !isGenericPhotoText) sendOptions.caption = finalText;
                    const retryDelays = [500, 1500];
                    for (let att = 1; att <= 3; att++) {
                        try {
                            const msgSent = await bulkAcc.sock.sendMessage(jid, sendOptions);
                            if (msgSent) {
                                cacheWaMessage(bulkAcc.id, msgSent);
                                const im = msgSent?.message?.imageMessage || null;
                                pushDiagEvent('sendTrace', {
                                    kind: 'bulk_image',
                                    idx: item.idx + 1,
                                    account_id: bulkAcc.id,
                                    jid,
                                    msg_id: msgSent?.key?.id || null,
                                    remote_jid: msgSent?.key?.remoteJid || null,
                                    width: im?.width || sendOptions.width || null,
                                    height: im?.height || sendOptions.height || null,
                                    thumb_len: im?.jpegThumbnail?.length || sendOptions.jpegThumbnail?.length || 0,
                                    file_len: Number(im?.fileLength || 0) || finalBuf.length,
                                    has_url: Boolean(im?.url),
                                    has_direct_path: Boolean(im?.directPath),
                                    mimetype: im?.mimetype || sendOptions.mimetype
                                });
                                return msgSent;
                            }
                        } catch (sendErr) {
                            if (att === 3) diagEntry.errors.push(`send#${item.idx + 1}: ${sendErr.message}`);
                            else await new Promise(r => setTimeout(r, retryDelays[att - 1]));
                        }
                    }
                    return null;
                };

                const registerChildPhotoId = async (parentWaId, childWaId, photoIndex, accId) => {
                    if (!childWaId) return false;
                    PROCESSED_MESSAGE_IDS.add(childWaId);
                    const body = {
                        parent_wa_msg_id: parentWaId || null,
                        message_uid: bulkMeta.message_uid,
                        temp_client_id: bulkMeta.temp_client_id,
                        child_wa_msg_id: childWaId,
                        account_id: accId,
                        photo_index: photoIndex,
                        status: 'SENT'
                    };
                    for (let att = 1; att <= 2; att++) {
                        try {
                            const r = await callCrmApi('register_bulk_child_id', body);
                            if (r && r.status === 'success' && r.result === 'registered') {
                                flushPendingReceipt(accId, childWaId).catch(() => {});
                                return true;
                            }
                            if (att === 1 && r && r.result === 'parent_not_found') {
                                await new Promise(res => setTimeout(res, 2000));
                                continue;
                            }
                            break;
                        } catch (e) {
                            if (att === 1) await new Promise(res => setTimeout(res, 1500));
                        }
                    }
                    return false;
                };

                const firstSent = await sendOnePhoto(bufferedImages[0], true);
                if (!firstSent) {
                    emitBulkFail('FIRST_SEND_FAILED', `WhatsApp failed to deliver Photo #1 to ${jid}`);
                    return;
                }
                const parentWaId = firstSent?.key?.id || null;
                const parentKey = firstSent?.key ? {
                    id: firstSent.key.id || null,
                    remoteJid: firstSent.key.remoteJid || jid,
                    fromMe: typeof firstSent.key.fromMe === 'boolean' ? firstSent.key.fromMe : true,
                    ...(firstSent.key.participant ? { participant: firstSent.key.participant } : {})
                } : null;
                if (parentWaId) {
                    PROCESSED_MESSAGE_IDS.add(parentWaId);
                    const sentPayload = {
                        message_uid: bulkMeta.message_uid || parentWaId,
                        temp_client_id: bulkMeta.temp_client_id,
                        whatsapp_msg_id: parentWaId,
                        remote_jid: parentKey?.remoteJid || jid,
                        account_id: bulkAcc.id,
                        status: 'SENT'
                    };
                    io.emit('message_status_update', sentPayload);
                    io.emit('message:status', { ...sentPayload, status: 'sent' });
                    persistOutboundWaIdWithRetry({
                        temp_client_id: bulkMeta.temp_client_id,
                        message_uid: bulkMeta.message_uid,
                        whatsapp_msg_id: parentWaId,
                        whatsapp_key: parentKey,
                        remote_jid: parentKey?.remoteJid || jid,
                        account_id: bulkAcc.id
                    }, bulkAcc.id, parentWaId).catch(() => {});
                }

                diagEntry.delivered = 1;
                diagEntry.failed = Math.max(0, diagEntry.requested - diagEntry.downloaded);
                diagEntry.registered_children = 0;

                const photoSpacingMs = mediaList.length >= 10 ? 450 : 300;
                const remaining = bufferedImages.slice(1);
                const regTasks = [];
                for (let i = 0; i < remaining.length; i++) {
                    if (!bulkAcc || !bulkAcc.sock || bulkAcc.status !== 'CONNECTED') {
                        diagEntry.failed += (remaining.length - i);
                        diagEntry.errors.push(`socket disconnected at photo #${i + 2}`);
                        break;
                    }
                    await new Promise(r => setTimeout(r, photoSpacingMs));
                    const okMsg = await sendOnePhoto(remaining[i], false);
                    if (okMsg) {
                        diagEntry.delivered++;
                        const childWaId = okMsg?.key?.id || null;
                        if (childWaId) {
                            regTasks.push(
                                registerChildPhotoId(parentWaId, childWaId, remaining[i].idx + 1, bulkAcc.id)
                                    .then((ok) => { if (ok) diagEntry.registered_children++; })
                            );
                        }
                    } else {
                        diagEntry.failed++;
                    }
                }
                if (regTasks.length > 0) await Promise.allSettled(regTasks);
                diagEntry.ms = Date.now() - albumStartMs;
                if (diagEntry.errors.length > 10) diagEntry.errors = diagEntry.errors.slice(0, 10);
                const finalBulkStatus = diagEntry.failed === 0 ? 'ALL_DELIVERED' : 'PARTIAL_FAILURE';
                console.log(`[Outbound Async Album Finished] ${diagEntry.delivered}/${diagEntry.requested} delivered (failed: ${diagEntry.failed}, children: ${diagEntry.registered_children}) in ${diagEntry.ms}ms -> ${jid}`);
                pushDiagEvent('bulkSend', { ...diagEntry, status: finalBulkStatus });
                io.emit('bulk_send:result', {
                    status: finalBulkStatus,
                    account_id: bulkAcc.id,
                    message_uid: bulkMeta.message_uid,
                    temp_client_id: bulkMeta.temp_client_id,
                    parent_wa_msg_id: parentWaId,
                    remote_jid: jid,
                    requested: diagEntry.requested,
                    downloaded: diagEntry.downloaded,
                    delivered: diagEntry.delivered,
                    failed: diagEntry.failed,
                    registered_children: diagEntry.registered_children,
                    errors: diagEntry.errors.slice(0, 5),
                    ms: diagEntry.ms
                });
            } catch (asyncErr) {
                diagEntry.errors.push(asyncErr.message);
                emitBulkFail('ERROR', asyncErr.message);
            }
        });

        return {
            status: 'success',
            queued: true,
            message_status: 'SENDING',
            message_id: null,
            whatsapp_msg_id: null,
            whatsapp_key: null,
            remote_jid: jid,
            account_id: activeAcc.id,
            sender_phone: activeAcc.connectedNumber,
            jid,
            recipient: target,
            media_url: JSON.stringify(mediaList),
            media_urls: mediaList,
            timestamp: new Date().toISOString()
        };
    }

    await ensureRecipientDevicesFresh(activeAcc.sock, jid, activeAcc.id);

    let sent = null;
    const isAudioMsg = (mediaList.length === 1 && typeof primaryMedia === 'string' && (primaryMedia.includes('audio') || primaryMedia.includes('.mp3') || primaryMedia.includes('.ogg') || primaryMedia.includes('.webm') || primaryMedia.includes('.wav') || primaryMedia.includes('/voice/') || primaryMedia.startsWith('data:audio')));
    if (primaryMedia && isAudioMsg) {
        console.log(`[Outbound Voice Send via ${activeAcc.connectedNumber || activeAcc.id}] Dispatching voice note PTT to ${jid}`);
        const rawAudioBuf = await getAudioBuffer(primaryMedia);
        if (rawAudioBuf) {
            try {
                let actualExt = 'webm';
                if (rawAudioBuf.length >= 4) {
                    if (rawAudioBuf[0] === 0x1A && rawAudioBuf[1] === 0x45 && rawAudioBuf[2] === 0xDF && rawAudioBuf[3] === 0xA3) {
                        actualExt = 'webm';
                    } else if (rawAudioBuf[0] === 0x4F && rawAudioBuf[1] === 0x67 && rawAudioBuf[2] === 0x67 && rawAudioBuf[3] === 0x53) {
                        actualExt = 'ogg';
                    } else if (rawAudioBuf[0] === 0x52 && rawAudioBuf[1] === 0x49 && rawAudioBuf[2] === 0x46 && rawAudioBuf[3] === 0x46) {
                        actualExt = 'wav';
                    } else if ((rawAudioBuf[0] === 0x49 && rawAudioBuf[1] === 0x44 && rawAudioBuf[2] === 0x33) || (rawAudioBuf[0] === 0xFF && (rawAudioBuf[1] & 0xE0) === 0xE0)) {
                        actualExt = 'mp3';
                    }
                }
                const opusAudioBuf = await convertToWhatsAppOpus(rawAudioBuf, actualExt);
                const isOpusOgg = (opusAudioBuf && opusAudioBuf.length > 28 &&
                    opusAudioBuf[0] === 0x4F && opusAudioBuf[1] === 0x67 && opusAudioBuf[2] === 0x67 && opusAudioBuf[3] === 0x53 &&
                    opusAudioBuf.indexOf(Buffer.from('OpusHead')) !== -1);

                if (isOpusOgg) {
                    // Extract RFC 7845 Ogg Opus duration from last OggS page granule position (always 48kHz clock)
                    let pttSeconds = 1;
                    try {
                        const lastOggIdx = opusAudioBuf.lastIndexOf(Buffer.from('OggS'));
                        if (lastOggIdx >= 0 && lastOggIdx + 14 <= opusAudioBuf.length) {
                            const lo = opusAudioBuf.readUInt32LE(lastOggIdx + 6);
                            const hi = opusAudioBuf.readInt32LE(lastOggIdx + 10);
                            if (hi >= 0) {
                                const granule = (hi * 4294967296) + lo;
                                const calcSec = Math.round(granule / 48000);
                                if (calcSec >= 1 && calcSec <= 3600) pttSeconds = calcSec;
                            }
                        }
                    } catch (eDur) {}
                    const pttWaveform = new Uint8Array(64);
                    for (let wi = 0; wi < 64; wi++) {
                        pttWaveform[wi] = 20 + Math.round(45 * Math.abs(Math.sin((wi + 1) * 0.45)));
                    }
                    sent = await activeAcc.sock.sendMessage(jid, {
                        audio: opusAudioBuf,
                        mimetype: 'audio/ogg; codecs=opus',
                        ptt: true,
                        seconds: pttSeconds,
                        waveform: pttWaveform
                    });
                    console.log(`[Outbound Voice Delivered] Voice note delivered as WhatsApp PTT to ${jid} (${pttSeconds}s, ${opusAudioBuf.length}B, ID: ${sent?.key?.id})`);
                } else {
                    console.warn('[PTT Not Viable, Sending Playable Standard Audio]: Format is', actualExt);
                    let safeMime = 'audio/mpeg';
                    if (actualExt === 'ogg') safeMime = 'audio/ogg';
                    else if (actualExt === 'wav') safeMime = 'audio/wav';
                    else if (actualExt === 'mp4' || actualExt === 'm4a') safeMime = 'audio/mp4';

                    sent = await activeAcc.sock.sendMessage(jid, {
                        audio: rawAudioBuf,
                        mimetype: safeMime,
                        ptt: false
                    });
                    console.log(`[Outbound Audio Delivered] Audio delivered to ${jid} (ID: ${sent?.key?.id})`);
                }
            } catch (aErr) {
                console.warn('[Voice Send Failed]:', aErr.message);
                throw aErr;
            }
        } else {
            throw new Error(`Could not buffer outbound voice audio from: ${String(primaryMedia).slice(0, 100)}`);
        }
    } else if (mediaList.length > 1) {
        const albumStartMs = Date.now();
        console.log(`[Outbound Album Send via ${activeAcc.connectedNumber || activeAcc.id}] Preparing ${mediaList.length} photos for ${jid}`);

        const diagEntry = {
            account_id: activeAcc.id,
            target_jid: jid,
            requested: mediaList.length,
            downloaded: 0,
            delivered: 0,
            failed: 0,
            errors: []
        };

        // Step 1: Load image buffers concurrently (up to 4 at a time)
        const loadedResults = await runWithConcurrency(mediaList, 4, async (mItem, idx) => {
            try {
                const buf = await getImageBuffer(mItem);
                if (buf && buf.length > 0) {
                    return { buf, mime: detectImageMime(buf), idx };
                }
                diagEntry.errors.push(`#${idx + 1}: empty buffer for ${String(mItem).slice(0, 60)}`);
                return null;
            } catch (dlErr) {
                diagEntry.errors.push(`#${idx + 1}: ${dlErr.message}`);
                return null;
            }
        });
        const bufferedImages = loadedResults.filter(Boolean);
        diagEntry.downloaded = bufferedImages.length;

        if (bufferedImages.length === 0) {
            pushDiagEvent('bulkSend', { ...diagEntry, status: 'DOWNLOAD_FAILED' });
            io.emit('bulk_send:result', {
                status: 'DOWNLOAD_FAILED',
                account_id: activeAcc.id,
                message_uid: meta?.message_uid || null,
                temp_client_id: meta?.temp_client_id || null,
                parent_wa_msg_id: null,
                remote_jid: jid,
                requested: diagEntry.requested,
                downloaded: 0,
                delivered: 0,
                failed: diagEntry.requested,
                errors: diagEntry.errors.slice(0, 5),
                ms: Date.now() - albumStartMs
            });
            throw new Error(`Failed to download/decode all ${mediaList.length} bulk photo(s). Please verify image URLs are reachable.`);
        }

        const downloadFailedCount = Math.max(0, diagEntry.requested - diagEntry.downloaded);

        // Helper: send a single photo with 2 retries (500ms, 1500ms) on transient errors + real jimp thumbnail/dims + WebP->JPEG conversion
        const sendOnePhoto = async (item, isFirst) => {
            const thumbMeta = await buildImageThumbAndDims(item.buf, item.mime);
            const finalBuf = thumbMeta?.convertedBuf || item.buf;
            const finalMime = thumbMeta?.convertedMime || item.mime;
            const sendOptions = {
                image: finalBuf,
                mimetype: finalMime,
                ...(thumbMeta ? { jpegThumbnail: thumbMeta.jpegThumbnail, width: thumbMeta.width, height: thumbMeta.height } : {})
            };
            if (isFirst && !isGenericPhotoText) sendOptions.caption = finalText;
            const retryDelays = [500, 1500];
            for (let att = 1; att <= 3; att++) {
                try {
                    const msgSent = await activeAcc.sock.sendMessage(jid, sendOptions);
                    if (msgSent) {
                        cacheWaMessage(activeAcc.id, msgSent);
                        const im = msgSent?.message?.imageMessage || null;
                        pushDiagEvent('sendTrace', {
                            kind: 'bulk_image',
                            idx: item.idx + 1,
                            account_id: activeAcc.id,
                            jid,
                            msg_id: msgSent?.key?.id || null,
                            remote_jid: msgSent?.key?.remoteJid || null,
                            width: im?.width || sendOptions.width || null,
                            height: im?.height || sendOptions.height || null,
                            thumb_len: im?.jpegThumbnail?.length || sendOptions.jpegThumbnail?.length || 0,
                            file_len: Number(im?.fileLength || 0) || item.buf?.length || 0,
                            has_url: Boolean(im?.url),
                            has_direct_path: Boolean(im?.directPath),
                            mimetype: im?.mimetype || sendOptions.mimetype
                        });
                        return msgSent;
                    }
                } catch (sendErr) {
                    if (att === 3) {
                        diagEntry.errors.push(`send#${item.idx + 1}: ${sendErr.message}`);
                    } else {
                        await new Promise(r => setTimeout(r, retryDelays[att - 1]));
                    }
                }
            }
            return null;
        };

        // Helper: persist child photo WhatsApp ID (#2..N) so READ receipts match instead of returning unmatched
        const registerChildPhotoId = async (parentWaId, childWaId, photoIndex, accId) => {
            if (!childWaId) return false;
            PROCESSED_MESSAGE_IDS.add(childWaId);
            const body = {
                parent_wa_msg_id: parentWaId || null,
                message_uid: meta?.message_uid || null,
                temp_client_id: meta?.temp_client_id || null,
                child_wa_msg_id: childWaId,
                account_id: accId,
                photo_index: photoIndex,
                status: 'SENT'
            };
            for (let att = 1; att <= 2; att++) {
                try {
                    const r = await callCrmApi('register_bulk_child_id', body);
                    if (r && r.status === 'success' && r.result === 'registered') {
                        flushPendingReceipt(accId, childWaId).catch(() => {});
                        return true;
                    }
                    if (att === 1 && r && r.result === 'parent_not_found') {
                        await new Promise(res => setTimeout(res, 2000));
                        continue;
                    }
                    break;
                } catch (e) {
                    if (att === 1) await new Promise(res => setTimeout(res, 1500));
                }
            }
            return false;
        };

        // Step 2: Send Photo #1 immediately so /api/send returns 200 OK fast (NEVER hits Hostinger 30-60s HTTP timeout!)
        const firstSent = await sendOnePhoto(bufferedImages[0], true);
        if (!firstSent) {
            diagEntry.failed = diagEntry.requested;
            pushDiagEvent('bulkSend', { ...diagEntry, status: 'FIRST_SEND_FAILED' });
            io.emit('bulk_send:result', {
                status: 'FIRST_SEND_FAILED',
                account_id: activeAcc.id,
                message_uid: meta?.message_uid || null,
                temp_client_id: meta?.temp_client_id || null,
                parent_wa_msg_id: null,
                remote_jid: jid,
                requested: diagEntry.requested,
                downloaded: diagEntry.downloaded,
                delivered: 0,
                failed: diagEntry.requested,
                errors: diagEntry.errors.slice(0, 5),
                ms: Date.now() - albumStartMs
            });
            throw new Error(`WhatsApp failed to deliver the first photo to ${jid}.`);
        }
        diagEntry.delivered = 1;
        diagEntry.failed = downloadFailedCount;
        diagEntry.registered_children = 0;
        sent = firstSent;
        const parentWaId = firstSent?.key?.id || null;

        // Step 3: Dispatch remaining photos #2..N sequentially in exact order (300ms for <10, 450ms for 10+)
        const photoSpacingMs = mediaList.length >= 10 ? 450 : 300;
        const remaining = bufferedImages.slice(1);
        const bulkMeta = {
            message_uid: meta?.message_uid || null,
            temp_client_id: meta?.temp_client_id || null
        };
        if (remaining.length > 0) {
            const bulkAcc = activeAcc;
            setImmediate(async () => {
                const regTasks = [];
                for (let i = 0; i < remaining.length; i++) {
                    if (!bulkAcc || !bulkAcc.sock || bulkAcc.status !== 'CONNECTED') {
                        diagEntry.failed += (remaining.length - i);
                        diagEntry.errors.push(`socket disconnected at photo #${i + 2}`);
                        break;
                    }
                    await new Promise(r => setTimeout(r, photoSpacingMs));
                    const okMsg = await sendOnePhoto(remaining[i], false);
                    if (okMsg) {
                        diagEntry.delivered++;
                        const childWaId = okMsg?.key?.id || null;
                        if (childWaId) {
                            regTasks.push(
                                registerChildPhotoId(parentWaId, childWaId, remaining[i].idx + 1, bulkAcc.id)
                                    .then((ok) => { if (ok) diagEntry.registered_children++; })
                            );
                        }
                    } else {
                        diagEntry.failed++;
                    }
                }
                if (regTasks.length > 0) {
                    await Promise.allSettled(regTasks);
                }
                diagEntry.ms = Date.now() - albumStartMs;
                if (diagEntry.errors.length > 10) diagEntry.errors = diagEntry.errors.slice(0, 10);
                const finalBulkStatus = diagEntry.failed === 0 ? 'ALL_DELIVERED' : 'PARTIAL_FAILURE';
                console.log(`[Outbound Album Finished] ${diagEntry.delivered}/${diagEntry.requested} delivered (failed: ${diagEntry.failed}, downloaded: ${diagEntry.downloaded}, children_registered: ${diagEntry.registered_children}) in ${diagEntry.ms}ms -> ${jid}`);
                pushDiagEvent('bulkSend', { ...diagEntry, status: finalBulkStatus });
                io.emit('bulk_send:result', {
                    status: finalBulkStatus,
                    account_id: bulkAcc.id,
                    message_uid: bulkMeta.message_uid,
                    temp_client_id: bulkMeta.temp_client_id,
                    parent_wa_msg_id: parentWaId,
                    remote_jid: jid,
                    requested: diagEntry.requested,
                    downloaded: diagEntry.downloaded,
                    delivered: diagEntry.delivered,
                    failed: diagEntry.failed,
                    registered_children: diagEntry.registered_children,
                    errors: diagEntry.errors.slice(0, 5),
                    ms: diagEntry.ms
                });
            });
        } else {
            diagEntry.ms = Date.now() - albumStartMs;
            const finalBulkStatus = diagEntry.failed === 0 ? 'ALL_DELIVERED' : 'PARTIAL_FAILURE';
            pushDiagEvent('bulkSend', { ...diagEntry, status: finalBulkStatus });
            io.emit('bulk_send:result', {
                status: finalBulkStatus,
                account_id: activeAcc.id,
                message_uid: bulkMeta.message_uid,
                temp_client_id: bulkMeta.temp_client_id,
                parent_wa_msg_id: parentWaId,
                remote_jid: jid,
                requested: diagEntry.requested,
                downloaded: diagEntry.downloaded,
                delivered: diagEntry.delivered,
                failed: diagEntry.failed,
                registered_children: 0,
                errors: diagEntry.errors.slice(0, 5),
                ms: diagEntry.ms
            });
        }
    } else if (primaryMedia) {
        const isVideoMedia = typeof primaryMedia === 'string' && (
            /^data:video\//i.test(primaryMedia) ||
            /\.(mp4|webm|mov|m4v)(\?|$)/i.test(primaryMedia)
        );
        if (isVideoMedia) {
            console.log(`[Outbound Video Send via ${activeAcc.connectedNumber || activeAcc.id}] Dispatching video to ${jid}`);
            let vidBuf = null;
            let vidMime = 'video/mp4';
            const dm = String(primaryMedia).match(/^data:(video\/[^;,]+)/i);
            if (dm) {
                vidMime = dm[1].split(';')[0];
                const b64Part = primaryMedia.split(',')[1] || '';
                vidBuf = Buffer.from(b64Part, 'base64');
            } else {
                vidBuf = await getImageBuffer(primaryMedia);
                if (/\.webm(\?|$)/i.test(primaryMedia)) vidMime = 'video/webm';
                else if (/\.mov(\?|$)/i.test(primaryMedia)) vidMime = 'video/quicktime';
            }
            if (vidBuf && vidBuf.length > 0) {
                try {
                    const vidOpts = { video: vidBuf, mimetype: vidMime };
                    if (!isGenericPhotoText && !/^\[Video/i.test(finalText)) {
                        vidOpts.caption = finalText;
                    }
                    sent = await activeAcc.sock.sendMessage(jid, vidOpts);
                    console.log(`[Outbound Video Delivered] Video delivered to ${jid} (ID: ${sent?.key?.id})`);
                } catch (vErr) {
                    console.warn('[Video Send Failed, Falling back to Text]:', vErr.message);
                }
            }
        } else {
            console.log(`[Outbound Media Send via ${activeAcc.connectedNumber || activeAcc.id}] Dispatching image to ${jid} with caption: "${finalText.slice(0, 50)}..."`);
            const imgBuf = await getImageBuffer(primaryMedia);
            if (imgBuf) {
                const imgMime = detectImageMime(imgBuf);
                const thumbMeta = await buildImageThumbAndDims(imgBuf, imgMime);
                const finalBuf = thumbMeta?.convertedBuf || imgBuf;
                const finalMime = thumbMeta?.convertedMime || imgMime;
                const sendOptions = {
                    image: finalBuf,
                    mimetype: finalMime,
                    ...(thumbMeta ? { jpegThumbnail: thumbMeta.jpegThumbnail, width: thumbMeta.width, height: thumbMeta.height } : {})
                };
                if (!isGenericPhotoText) sendOptions.caption = finalText;
                sent = await activeAcc.sock.sendMessage(jid, sendOptions);
                const imSingle = sent?.message?.imageMessage || null;
                pushDiagEvent('sendTrace', {
                    kind: 'single_image',
                    account_id: activeAcc.id,
                    jid,
                    msg_id: sent?.key?.id || null,
                    remote_jid: sent?.key?.remoteJid || null,
                    width: imSingle?.width || sendOptions.width || null,
                    height: imSingle?.height || sendOptions.height || null,
                    thumb_len: imSingle?.jpegThumbnail?.length || sendOptions.jpegThumbnail?.length || 0,
                    file_len: Number(imSingle?.fileLength || 0) || imgBuf.length,
                    has_url: Boolean(imSingle?.url),
                    has_direct_path: Boolean(imSingle?.directPath),
                    mimetype: imSingle?.mimetype || sendOptions.mimetype
                });
                console.log(`[Outbound Media Delivered] Image delivered to ${jid} (ID: ${sent?.key?.id})`);
            } else {
                throw new Error(`Could not buffer outbound image from: ${String(primaryMedia).slice(0, 100)}`);
            }
        }
    }

    if (!sent) {
        console.log(`[Outbound Send via ${activeAcc.connectedNumber || activeAcc.id}] Dispatching to ${jid}: "${finalText}"`);
        sent = await activeAcc.sock.sendMessage(jid, { text: finalText });
        pushDiagEvent('sendTrace', {
            kind: 'text',
            account_id: activeAcc.id,
            jid,
            msg_id: sent?.key?.id || null,
            remote_jid: sent?.key?.remoteJid || null
        });
    }
    if (sent) {
        cacheWaMessage(activeAcc.id, sent);
    }

    const waKey = sent?.key ? {
        id: sent.key.id || null,
        remoteJid: sent.key.remoteJid || jid,
        fromMe: typeof sent.key.fromMe === 'boolean' ? sent.key.fromMe : true,
        ...(sent.key.participant ? { participant: sent.key.participant } : {})
    } : null;

    return {
        status: 'success',
        message_id: waKey?.id || null,
        whatsapp_msg_id: waKey?.id || null,
        whatsapp_key: waKey,
        remote_jid: waKey?.remoteJid || jid,
        account_id: activeAcc.id,
        sender_phone: activeAcc.connectedNumber,
        jid: jid,
        recipient: target,
        media_url: mediaList.length > 1 ? JSON.stringify(mediaList) : (primaryMedia || null),
        media_urls: mediaList.length > 1 ? mediaList : undefined,
        timestamp: new Date().toISOString()
    };
}
// =========================================================================
// WHATSAPP BAILEYS PERSISTENT DATABASE SESSION STORE (Survives Reboots & Git Deploys)
// =========================================================================
async function backupSessionFilesToDb(accountId, fileMap) {
    if (!fileMap || Object.keys(fileMap).length === 0) return;
    try {
        const res = await callCrmApi('save_auth_session', {
            account_slot: accountId,
            owner_id: BRIDGE_INSTANCE_ID,
            files: fileMap
        });
        if (res && res.httpStatus === 401) {
            BRIDGE_CONFIG_STATUS = { valid: false, code: 'CONFIGURATION_ERROR', error: '401 on save_auth_session', checkedAt: new Date().toISOString() };
            logBridgeEvent('ERROR', 'SESSION_BACKUP_UNAUTHORIZED', { account_id: accountId, error_code: 'CONFIGURATION_ERROR' });
        } else if (res && res.code === 'LOCK_LOST') {
            logBridgeEvent('WARN', 'SESSION_BACKUP_REJECTED_LOCK_LOST', { account_id: accountId, holder: res.holder || 'unknown' });
        }
    } catch (e) {
        logBridgeEvent('WARN', 'SESSION_BACKUP_NOTICE', { account_id: accountId, error: e.message });
    }
}

async function backupAllSessionFiles(accountId, sessionDir) {
    if (!fs.existsSync(sessionDir)) return;
    try {
        const files = fs.readdirSync(sessionDir);
        const fileMap = {};
        for (const file of files) {
            if (file.endsWith('.json') && !file.startsWith('lid-mapping-')) {
                const fullPath = path.join(sessionDir, file);
                try {
                    fileMap[file] = fs.readFileSync(fullPath, 'utf8');
                } catch (e) {}
            }
        }
        if (Object.keys(fileMap).length > 0) {
            await backupSessionFilesToDb(accountId, fileMap);
            console.log(`💾 [Session Persist] Backed up ${Object.keys(fileMap).length} auth key/creds files for ${accountId} to MySQL database.`);
        }
    } catch (e) {
        console.warn(`[Full Session Backup Error for ${accountId}]:`, e.message);
    }
}

async function restoreSessionFromDb(accountId, targetDir) {
    try {
        const res = await callCrmApi('get_auth_session', { account_slot: accountId });
        if (!res) {
            return { ok: false, restored: false, dbUnavailable: true, errorCode: 'SESSION_STORAGE_UNAVAILABLE' };
        }
        if (res.httpStatus === 401 || res.code === 'UNAUTHORIZED') {
            BRIDGE_CONFIG_STATUS = { valid: false, code: 'CONFIGURATION_ERROR', error: '401 on get_auth_session', checkedAt: new Date().toISOString() };
            logBridgeEvent('ERROR', 'SESSION_RESTORE_UNAUTHORIZED', { account_id: accountId, error_code: 'CONFIGURATION_ERROR' });
            return { ok: false, restored: false, dbUnavailable: true, errorCode: 'CONFIGURATION_ERROR' };
        }
        if (res.status !== 'success') {
            return { ok: false, restored: false, dbUnavailable: true, errorCode: res.code || 'SESSION_STORAGE_UNAVAILABLE' };
        }
        if (res.files && typeof res.files === 'object') {
            const fileKeys = Object.keys(res.files);
            if (fileKeys.length > 0 && res.files['creds.json']) {
                // Validate creds.json before writing to disk so corrupted data never breaks Baileys
                try {
                    const parsedCreds = JSON.parse(res.files['creds.json']);
                    if (!parsedCreds || (!parsedCreds.me?.id && !parsedCreds.registered && !parsedCreds.noiseKey)) {
                        logBridgeEvent('WARN', 'SESSION_RESTORE_INVALID_CREDS', { account_id: accountId, error_code: 'CORRUPTED_CREDS' });
                        return { ok: true, restored: false, dbUnavailable: false };
                    }
                } catch (parseErr) {
                    logBridgeEvent('WARN', 'SESSION_RESTORE_CORRUPT_JSON', { account_id: accountId, error_code: 'CORRUPTED_CREDS' });
                    return { ok: true, restored: false, dbUnavailable: false };
                }
                if (!fs.existsSync(targetDir)) {
                    fs.mkdirSync(targetDir, { recursive: true });
                }
                for (const fileName of fileKeys) {
                    const filePath = path.join(targetDir, fileName);
                    fs.writeFileSync(filePath, res.files[fileName], 'utf8');
                }
                logBridgeEvent('INFO', 'SESSION_RESTORE_SUCCESS', { account_id: accountId, file_count: fileKeys.length, session_version: res.session_version || 1 });
                return { ok: true, restored: true, dbUnavailable: false, sessionVersion: res.session_version || 1 };
            }
        }
        return { ok: true, restored: false, dbUnavailable: false };
    } catch (e) {
        logBridgeEvent('WARN', 'SESSION_RESTORE_ERROR', { account_id: accountId, error: e.message });
        return { ok: false, restored: false, dbUnavailable: true, errorCode: 'SESSION_STORAGE_UNAVAILABLE' };
    }
}

async function clearSessionFromDb(accountId, reason = 'explicit') {
    try {
        const res = await callCrmApi('clear_auth_session', {
            account_slot: accountId,
            owner_id: BRIDGE_INSTANCE_ID,
            reason
        });
        if (res && res.code === 'LOCK_LOST') {
            logBridgeEvent('WARN', 'SESSION_CLEAR_BLOCKED_LOCK_LOST', { account_id: accountId, reason });
            return false;
        }
        logBridgeEvent('INFO', 'SESSION_DB_CLEARED', { account_id: accountId, reason });
        return true;
    } catch (e) {
        logBridgeEvent('WARN', 'SESSION_CLEAR_NOTICE', { account_id: accountId, error: e.message });
        return false;
    }
}

function hasRegisteredSession(accountId) {
    const sessionDir = path.join(SESSIONS_BASE_DIR, accountId);
    const credsFile = path.join(sessionDir, 'creds.json');
    if (!fs.existsSync(credsFile)) return false;
    try {
        const raw = fs.readFileSync(credsFile, 'utf8');
        const parsed = JSON.parse(raw);
        return Boolean(parsed && (parsed.registered || parsed.me?.id));
    } catch (e) {
        return false;
    }
}

// Initialize all saved sessions
async function syncAutoReplyFromCrm() {
    try {
        const res = await callCrmApi('get_autoreply', null);
        if (res && res.status === 'success') {
            autoReplyConfig.enabled = Boolean(res.enabled);
            if (typeof res.cooldownMinutes === 'number') autoReplyConfig.cooldownMinutes = res.cooldownMinutes;
            if (typeof res.keywordMatching === 'boolean') autoReplyConfig.keywordMatching = res.keywordMatching;
            if (Array.isArray(res.rules)) autoReplyRules = res.rules;
            console.log(`[Auto-Reply Sync] Synced from CRM: enabled=${autoReplyConfig.enabled}, rules=${autoReplyRules.length}`);
        }
    } catch (e) {}
}

async function initializeAllSessions(retryAttempt = 0) {
    if (isShuttingDown) return;
    if (retryAttempt === 0) {
        await validateBridgeEnvironment();
    }
    syncAutoReplyFromCrm();
    try {
        loadSlotPinsFromDisk();
        // Discover all configured account slots (supports 10+ WhatsApp accounts)
        let slotsToCheck = [...DEFAULT_ACCOUNT_DEFINITIONS];
        try {
            const accRes = await callCrmApi('get_whatsapp_accounts', null);
            if (accRes && accRes.status === 'success' && Array.isArray(accRes.accounts)) {
                let pinSeeded = false;
                for (const a of accRes.accounts) {
                    const slotId = a.account_slot || a.id;
                    if (slotId && !slotsToCheck.some(s => s.id === slotId)) {
                        slotsToCheck.push({ id: slotId, label: a.display_name || a.label || slotId });
                    }
                    // Seed unpinned slots from authoritative MySQL mapping on first boot
                    const dbPhone10 = (String(a.status || '').toUpperCase() === 'CONNECTED') ? extractPhone10(a.phone_number) : '';
                    if (slotId && dbPhone10.length === 10) {
                        const existingPin = SLOT_PHONE_PINS.get(slotId);
                        if (!existingPin && !ENV_PINNED_PHONES.has(slotId)) {
                            let ownerOfDbPhone = null;
                            for (const [s, p] of SLOT_PHONE_PINS.entries()) {
                                if (s !== slotId && p === dbPhone10) { ownerOfDbPhone = s; break; }
                            }
                            if (!ownerOfDbPhone) {
                                SLOT_PHONE_PINS.set(slotId, dbPhone10);
                                pinSeeded = true;
                            } else {
                                pushDiagEvent('slotGuard', { stage: 'boot_db_seed', code: 'SLOT_DB_CONFLICT', slot: slotId, owner_slot: ownerOfDbPhone, actual_phone_10: dbPhone10 });
                            }
                        } else if (existingPin && existingPin !== dbPhone10) {
                            console.warn(`[Slot Guard - ${slotId}] DB phone (${dbPhone10}) differs from pinned phone (${existingPin}); keeping pinned mapping.`);
                            pushDiagEvent('slotGuard', { stage: 'boot_db_check', code: 'SLOT_PIN_CONFLICT_DB', slot: slotId, expected_phone_10: existingPin, actual_phone_10: dbPhone10 });
                        }
                    }
                }
                if (pinSeeded) saveSlotPinsToDisk();
            }
        } catch (eAcc) {}

        let hadRestoreFailure = false;
        // Pre-seed accounts into memory and restore missing credentials from MySQL
        for (const def of slotsToCheck) {
            if (!accounts.has(def.id)) {
                accounts.set(def.id, {
                    id: def.id,
                    label: def.label,
                    status: 'DISCONNECTED',
                    sock: null,
                    qrImage: null,
                    connectedNumber: null,
                    connectedName: null,
                    isStarting: false,
                    intentionalLogout: false,
                    lastActive: null
                });
            }

            const sessionDir = path.join(SESSIONS_BASE_DIR, def.id);
            const credsFile = path.join(sessionDir, 'creds.json');
            if (!fs.existsSync(credsFile)) {
                console.log(`[Bridge Boot] Checking MySQL database for persistent session: ${def.id}...`);
                const rRes = await restoreSessionFromDb(def.id, sessionDir);
                if (!rRes.ok) {
                    hadRestoreFailure = true;
                }
            }
        }

        if (hadRestoreFailure && retryAttempt < 6) {
            const delayMs = Math.min(30000, 5000 * Math.pow(1.5, retryAttempt));
            console.warn(`[Bridge Boot] DB/API unavailable during session restore (attempt #${retryAttempt + 1}). Retrying in ${Math.round(delayMs / 1000)}s without generating QR...`);
            setTimeout(() => initializeAllSessions(retryAttempt + 1), delayMs);
        }

        const dirs = fs.readdirSync(SESSIONS_BASE_DIR, { withFileTypes: true })
            .filter(d => d.isDirectory())
            .map(d => d.name);

        // Sort so primary slot (account_1) always claims ownership first if duplicate creds exist on disk
        const registeredDirs = dirs
            .filter(dir => hasRegisteredSession(dir))
            .sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));

        console.log(`[Bridge Boot] Registered sessions detected on disk:`, registeredDirs.length > 0 ? registeredDirs.join(', ') : 'None (Awaiting Link)');

        if (registeredDirs.length === 0) {
            // Keep slots DISCONNECTED until user generates QR explicitly
            broadcastAccountsUpdate();
        } else {
            const claimedNumbers10 = new Map();
            registeredDirs.forEach((dir, idx) => {
                const def = DEFAULT_ACCOUNT_DEFINITIONS.find(d => d.id === dir);
                const label = def ? def.label : (idx === 0 ? 'Primary WhatsApp' : `WhatsApp Business #${idx + 1}`);
                let phone10 = '';
                try {
                    const creds = JSON.parse(fs.readFileSync(path.join(SESSIONS_BASE_DIR, dir, 'creds.json'), 'utf8'));
                    const rawId = creds?.me?.id || '';
                    if (rawId) phone10 = rawId.split(':')[0].split('@')[0].replace(/[^0-9]/g, '').slice(-10);
                } catch (e) {}
                if (phone10.length === 10) {
                    const pinCheck = checkSlotPhonePin(dir, phone10);
                    if (!pinCheck.ok) {
                        console.error(`[Slot Guard - Boot] BLOCKED ${dir} (phone ending ${phone10.slice(-4)}): ${pinCheck.code}`, pinCheck);
                        pushDiagEvent('slotGuard', { stage: 'boot_disk_check', ...pinCheck });
                        logBridgeEvent('ERROR', 'SLOT_PHONE_MISMATCH_BLOCKED', { account_id: dir, stage: 'boot_disk_check', ...pinCheck });
                        const misObj = accounts.get(dir);
                        if (misObj) {
                            misObj.intentionalLogout = true;
                            misObj.slotMismatch = pinCheck;
                            misObj.status = 'SLOT_MISMATCH';
                            misObj.connectedNumber = `+${phone10}`;
                            misObj.connectedName = null;
                        }
                        return;
                    }
                }
                if (phone10.length === 10 && claimedNumbers10.has(phone10)) {
                    const ownerSlot = claimedNumbers10.get(phone10);
                    console.warn(`[Bridge Boot] Skipping duplicate slot ${dir} (shares phone ending ${phone10.slice(-4)} with ${ownerSlot}).`);
                    const dupObj = accounts.get(dir);
                    if (dupObj) {
                        dupObj.intentionalLogout = true;
                        dupObj.status = 'DISCONNECTED';
                        dupObj.connectedNumber = null;
                        dupObj.connectedName = null;
                    }
                    return;
                }
                if (phone10.length === 10) claimedNumbers10.set(phone10, dir);
                initAccountSession(dir, label);
            });
        }
    } catch (e) {
        console.warn('[Bridge Boot Notice]:', e.message);
        broadcastAccountsUpdate();
    }
}

// -------------------------------------------------------------
// CENTRALIZED CALL CLAIM PROCEDURE: NATIVE WHATSAPP VOICE & IN-CRM CALL ASSISTANT
// -------------------------------------------------------------
async function executeCallClaimProcedure(data) {
    const callId = data?.call_id || data?.id;
    const staffName = data?.assigned_staff_name || 'Support Executive';
    const staffId = data?.assigned_staff_id || 'staff_01';

    // 1. Locate active Baileys inbound call
    let baileysCall = callId ? ACTIVE_BAILEYS_CALLS.get(callId) : null;
    if (!baileysCall && data?.customer_phone) {
        const searchDigits = String(data.customer_phone).replace(/\D/g, '').slice(-10);
        for (const [cId, bCall] of ACTIVE_BAILEYS_CALLS.entries()) {
            if (bCall.cleanDigits && bCall.cleanDigits.endsWith(searchDigits)) {
                baileysCall = bCall;
                break;
            }
        }
    }
    if (!baileysCall && ACTIVE_BAILEYS_CALLS.size > 0) {
        // Fallback: pick the most recent inbound call in memory (< 45s)
        const calls = Array.from(ACTIVE_BAILEYS_CALLS.values()).sort((a, b) => b.timestamp - a.timestamp);
        if (calls.length > 0 && (Date.now() - calls[0].timestamp) < 45000) {
            baileysCall = calls[0];
            console.log(`📞 [Baileys] Auto-matched incoming call ${baileysCall.callId} from recent memory`);
        }
    }

    // 2. NATIVE WHATSAPP CALL PRESERVATION:
    // DO NOT rejectCall() — this ensures the call does NOT get cut with "No answer".
    // The incoming call will ring and be answered natively on the business phone/device!
    if (baileysCall) {
        baileysCall.claimedBy = { staffId, staffName, claimedAt: Date.now() };
        console.log(`✅ [Baileys] Call ${callId} claimed by ${staffName} (${staffId}) - Voice ringing kept active on WhatsApp line (NO rejection).`);
    }

    // 3. ZERO UNWANTED LINKS:
    // DO NOT send external trycloudflare/voice-call.html messages to customer's WhatsApp chat.
    // The CRM UI operates as the Live In-Call Assistant & CRM Logger for the staff member.
}

// -------------------------------------------------------------
// SOCKET.IO REALTIME WEBSOCKET HANDLERS
// -------------------------------------------------------------
// Enforce authentication on Socket.IO handshake
io.use((socket, next) => {
    const hs = socket.handshake || {};
    const headers = hs.headers || {};
    const authObj = hs.auth || {};
    const queryObj = hs.query || {};
    const secretHeader = headers['x-bridge-secret'] || '';
    const tokenVal = authObj.token || headers['x-bridge-token'] || queryObj.token || '';
    if (isAuthorizedBridgeRequest(secretHeader, tokenVal, '')) {
        return next();
    }
    return next(new Error('UNAUTHORIZED'));
});

io.on('connection', (socket) => {
    const origin = socket.handshake.headers.origin || socket.handshake.headers.referer || 'direct';
    const address = socket.handshake.address || socket.conn.remoteAddress || 'unknown';
    console.log(`⚡ [Socket Connected] Socket ID: ${socket.id} | Address: ${address} | Origin: ${origin}`);

    socket.on('disconnect', (reason) => {
        console.log(`🔌 [Socket Disconnected] Socket ID: ${socket.id} | Reason: ${reason}`);
    });

    socket.on('client:connected', (data) => {
        console.log(`👤 [Client Identified] Socket ID: ${socket.id} registered for User: ${data?.userId || 'unknown'}`);
    });

    socket.on('client:reconnected', (data) => {
        console.log(`🔄 [Socket Reconnected] Client restored connection! Socket ID: ${socket.id} | User: ${data?.userId || 'unknown'} | Attempt: ${data?.attempt || 1} | Time: ${new Date().toISOString()}`);
    });

    socket.on('whatsapp:client_ack', (ack) => {
        console.log(`✅ [Client ACK Received] Message UID: ${ack?.message_uid || ack?.id} confirmed received by Socket ID: ${socket.id} (User: ${ack?.userId || 'unknown'})`);
    });

    // Immediately send current multi-account status
    socket.emit('bridge:accounts', {
        status: 'success',
        accounts: getAccountsSummary(),
        timestamp: new Date().toISOString()
    });

    // Handle outbound message sending from CRM client over WebSocket
    socket.on('whatsapp:send', async (data, callback) => {
        try {
            const { phone, text, jid, accountId, messageUid, message_uid, temp_client_id, mediaUrl, media_url, mediaUrls, media_urls, mediaData, media_data, mediaDataList, image, imageUrl } = data;
            const target = resolvePreferredSendJid(phone, jid, accountId || 'account_1');
            const sendMediaList = normalizeMediaList(mediaData || media_data || mediaUrl || media_url || image || imageUrl, mediaDataList || mediaUrls || media_urls);
            const persistMediaList = normalizeMediaList(mediaUrl || media_url || mediaData || media_data || image || imageUrl, mediaUrls || media_urls || mediaDataList);
            const imageTarget = sendMediaList.length > 1 ? JSON.stringify(sendMediaList) : (sendMediaList[0] || null);
            const persistTarget = persistMediaList.length > 1 ? JSON.stringify(persistMediaList) : (persistMediaList[0] || imageTarget);
            const result = await runWithOutboundDedup(message_uid || messageUid, () =>
                sendWhatsAppMessage(target, text, accountId, imageTarget, sendMediaList, {
                    message_uid: message_uid || messageUid || null,
                    temp_client_id: temp_client_id || null
                })
            );
            const actualAccId = result?.account_id || accountId || 'account_1';
            const actualWaMsgId = result?.whatsapp_msg_id || result?.message_id || null;
            const outboundMsgUid = String(message_uid || messageUid || result?.id || ('msg_out_' + Date.now()));

            if (typeof callback === 'function') {
                callback({
                    status: 'success',
                    result,
                    account_id: actualAccId,
                    message_uid: outboundMsgUid,
                    whatsapp_msg_id: actualWaMsgId,
                    whatsapp_key: result?.whatsapp_key || null,
                    remote_jid: result?.remote_jid || result?.jid || null
                });
            }

            // Record outbound message in CRM PHP backend so it persists in MySQL across refreshes
            callCrmApi('record_outbound_message', {
                phone: phone || '',
                text: text || '',
                jid: result?.remote_jid || result?.jid || jid || null,
                remote_jid: result?.remote_jid || result?.jid || jid || null,
                whatsapp_msg_id: actualWaMsgId,
                whatsapp_key: result?.whatsapp_key || null,
                accountId: actualAccId,
                media_url: persistTarget,
                media_urls: persistMediaList.length > 1 ? persistMediaList : undefined,
                customer_id: data.customerId || null,
                message_uid: outboundMsgUid,
                temp_client_id: data.temp_client_id || outboundMsgUid,
                status: 'SENT'
            }).then(() => {
                if (actualWaMsgId) flushPendingReceipt(actualAccId, actualWaMsgId).catch(() => {});
            }).catch(() => {});

            const outboundPayload = {
                id: outboundMsgUid,
                message_uid: outboundMsgUid,
                temp_client_id: data.temp_client_id || outboundMsgUid,
                whatsapp_msg_id: actualWaMsgId,
                remote_jid: result?.remote_jid || result?.jid || jid || null,
                customer_id: data.customerId || null,
                sender: 'staff',
                sender_name: 'Super Admin',
                sender_phone: phone,
                sender_jid: result?.jid || jid || null,
                message_text: text || (persistTarget ? '[Photo Attachment]' : ''),
                text: text || (persistTarget ? '[Photo Attachment]' : ''),
                type: persistTarget ? 'image' : 'text',
                media_url: persistTarget,
                media_urls: persistMediaList.length > 1 ? persistMediaList : undefined,
                account_id: actualAccId,
                direction: 'outbound',
                is_outbound: true,
                source: 'CRM_OUTBOUND',
                timestamp_epoch: Math.floor(Date.now() / 1000),
                received_at: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                time: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
                status: 'SENT'
            };

            // Real-time broadcast to all connected staff tabs & browsers
            io.emit('whatsapp:outbound', outboundPayload);

            io.emit('whatsapp:sent_ack', {
                recipient: phone,
                jid: result?.jid || jid,
                account_id: result?.account_id || accountId,
                text: text,
                media_url: persistTarget,
                media_urls: persistMediaList.length > 1 ? persistMediaList : undefined,
                status: 'SENT',
                timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })
            });

        } catch (err) {
            console.error('[Socket Send Error]:', err.message);
            if (typeof callback === 'function') {
                callback({ status: 'error', message: err.message });
            }
        }
    });

    // Realtime User-Specific Chat Read Notification (Zero Page Refresh Badge Clear + Scenario B: WhatsApp Read Sync)
    socket.on('chat:mark_read', async (data) => {
        const { customer_id, user_id, phone, account_id, sender_jid } = data || {};
        if (customer_id && user_id) {
            console.log(`[Socket.IO Read Event] User "${user_id}" marked customer "${customer_id}" as READ (account=${account_id || 'auto'}).`);
            io.emit('chat:read_status', {
                customer_id,
                user_id,
                phone: phone || null,
                unread_count: 0,
                timestamp: Date.now()
            });

            // Forward to CRM PHP API to update chat_read_status in MySQL database
            if (typeof callCrmApi === 'function') {
                callCrmApi('mark_customer_read', { customer_id, user_id, phone: phone || null }).catch(() => {});
            }

            // =========================================================================
            // SCENARIO B: TRANSMIT READ RECEIPTS TO WHATSAPP BUSINESS VIA BAILEYS
            // Sends on the EXACT WhatsApp account that received each unread message!
            // =========================================================================
            try {
                const cleanDigits = String(phone || customer_id || '').replace(/\D/g, '').slice(-10);
                const requestedAccId = account_id ? String(account_id).trim() : '';
                const candidateKeys = [
                    requestedAccId && sender_jid ? `${requestedAccId}::${sender_jid}` : null,
                    requestedAccId && cleanDigits ? `${requestedAccId}::${cleanDigits}` : null,
                    sender_jid || null,
                    cleanDigits || null,
                    customer_id || null,
                    cleanDigits ? `cust_${cleanDigits}` : null,
                    cleanDigits ? `91${cleanDigits}@s.whatsapp.net` : null
                ].filter(Boolean);

                const collected = [];
                const seenIds = new Set();
                for (const ck of candidateKeys) {
                    const arr = UNREAD_KEYS_BY_CHAT.get(ck);
                    if (!Array.isArray(arr)) continue;
                    for (const item of arr) {
                        if (item?.key?.id && !seenIds.has(item.key.id)) {
                            seenIds.add(item.key.id);
                            collected.push(item);
                        }
                    }
                }

                // Group unread message keys by the exact receiving accountId
                const keysByAcc = new Map();
                for (const item of collected) {
                    const accKey = item.accountId || requestedAccId || 'account_1';
                    if (!keysByAcc.has(accKey)) keysByAcc.set(accKey, []);
                    keysByAcc.get(accKey).push(item);
                }

                for (const [accKey, items] of keysByAcc.entries()) {
                    const accObj = accounts.get(accKey);
                    const targetSock = (accObj && accObj.status === 'CONNECTED' && accObj.sock) ? accObj.sock : null;
                    if (!targetSock) {
                        pushDiagEvent('readSync', { customer_id, account_id: accKey, ok: false, reason: 'ACCOUNT_NOT_CONNECTED', count: items.length });
                        continue;
                    }
                    const keysToRead = items.map(item => item.key);
                    try {
                        await targetSock.readMessages(keysToRead);
                        console.log(`[Two-Way Read Sync] Sent read receipts (blue ticks) via ${accKey} for ${keysToRead.length} msg(s)`);
                        pushDiagEvent('readSync', { customer_id, account_id: accKey, ok: true, count: keysToRead.length });
                    } catch (err) {
                        console.warn(`[Baileys readMessages warning on ${accKey}]:`, err.message);
                        pushDiagEvent('readSync', { customer_id, account_id: accKey, ok: false, error: err.message, count: keysToRead.length });
                    }

                    const destJid = items[items.length - 1]?.key?.remoteJid || resolveDestinationJid(sender_jid || phone || customer_id) || (cleanDigits ? `91${cleanDigits}@s.whatsapp.net` : null);
                    if (destJid) {
                        await targetSock.chatModify({
                            markRead: true,
                            lastMessages: [items[items.length - 1]]
                        }, destJid).catch(err => {
                            console.warn(`[Baileys chatModify warning on ${accKey}]:`, err.message);
                        });
                    }
                }

                // Clear unread message keys in memory for this customer
                for (const ck of candidateKeys) {
                    UNREAD_KEYS_BY_CHAT.delete(ck);
                }
            } catch (errSync) {
                console.error('[Two-Way Read Sync Error]:', errSync.message);
                pushDiagEvent('readSync', { customer_id, ok: false, error: errSync.message });
            }
        }
    });

    // Realtime Multi-Staff Call Claim Broadcast — ATOMIC PICKUP & WHATSAPP RINGING TERMINATION
    socket.on('call:claim_broadcast', async (data) => {
        console.log('🔒 [Socket.IO Call Claimed Broadcast from Client]:', data);
        io.emit('call:claimed', data);
        await executeCallClaimProcedure(data);
    });

    // Dismiss Incoming Call Broadcast (Cuts ringing on WhatsApp if staff dismisses)
    socket.on('call:dismiss_broadcast', async (data) => {
        const callId = data?.call_id || data?.id;
        const baileysCall = callId ? ACTIVE_BAILEYS_CALLS.get(callId) : null;
        if (baileysCall && baileysCall.sock && typeof baileysCall.sock.rejectCall === 'function') {
            try {
                await baileysCall.sock.rejectCall(baileysCall.callId, baileysCall.callFrom);
                console.log(`🛑 [Baileys] Dismissed call ${callId} on WhatsApp`);
            } catch (e) {}
        }
    });

    // Resend Voice Call Link to Customer via WhatsApp
    socket.on('call:resend_voice_link', async (data) => {
        const { call_id, customer_phone, voice_room_token, staff_name } = data || {};
        let targetSock = null;
        let targetJid = null;

        const bCall = call_id ? ACTIVE_BAILEYS_CALLS.get(call_id) : null;
        if (bCall && bCall.sock) {
            targetSock = bCall.sock;
            targetJid = bCall.chatId || bCall.callFrom;
        } else {
            const primary = Array.from(accounts.values()).find(a => a.sock && a.status === 'CONNECTED');
            if (primary) {
                targetSock = primary.sock;
                const digits = String(customer_phone || '').replace(/\D/g, '');
                if (digits) {
                    targetJid = digits.length === 10 ? `91${digits}@s.whatsapp.net` : `${digits}@s.whatsapp.net`;
                }
            }
        }

        if (targetSock && targetJid) {
            const publicHost = getPublicBaseUrl();
            const roomToken = voice_room_token || bCall?.roomToken || ('vrm_' + Date.now());
            const link = `${publicHost}/voice-call.html?token=${roomToken}&autocall=1`;
            const staff = staff_name || 'Support Staff';

            const text = `📞 *VOICE CALL INVITATION*\n\n` +
                `Hello! Executive *${staff}* is waiting on the line to talk to you right now.\n\n` +
                `👉 *TAP HERE TO JOIN CALL:*\n` +
                `${link}\n\n` +
                `_No app download required. Connects directly in your phone browser._`;

            try {
                await targetSock.sendMessage(targetJid, { text });
                socket.emit('call:resend_success', { message: 'Link sent to customer WhatsApp!' });
            } catch (e) {
                socket.emit('call:resend_error', { message: e.message });
            }
        }
    });

    socket.on('call:end_broadcast', (data) => {
        console.log('📴 [Socket.IO Call Ended Broadcast from Client]:', data);
        io.emit('call:ended', data);
    });

    // Handle request to add / refresh account QR
    socket.on('accounts:add', (data) => {
        const nextId = 'account_' + (accounts.size + 1);
        const label = data?.label || `WhatsApp Business #${accounts.size + 1}`;
        initAccountSession(nextId, label);
    });

    // Handle account disconnect request from CRM over WebSocket
    socket.on('accounts:disconnect', async (data, ack) => {
        const targetId = data?.accountId || 'account_1';
        const resObj = await disconnectAccountSession(targetId);
        if (typeof ack === 'function') ack(resObj);
    });

    // Handle Auto-Reply toggle from CRM client over WebSocket
    socket.on('autoreply:toggle', (data, ack) => {
        const newState = (data && data.enabled !== undefined) ? Boolean(data.enabled) : !autoReplyConfig.enabled;
        autoReplyConfig.enabled = newState;
        if (fs.existsSync(configFilePath)) {
            try {
                const currentCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                currentCfg.autoReplyEnabled = autoReplyConfig.enabled;
                fs.writeFileSync(configFilePath, JSON.stringify(currentCfg, null, 2), 'utf8');
            } catch (e) { }
        }
        io.emit('autoreply:updated', { enabled: autoReplyConfig.enabled });
        console.log(`[Auto-Reply Engine] 🔄 Auto-Reply socket toggle: ${autoReplyConfig.enabled ? 'ON' : 'OFF'}`);
        if (typeof ack === 'function') ack({ status: 'success', enabled: autoReplyConfig.enabled });
    });

    // Handle real-time Q&A Rules Save from CRM client over WebSocket
    socket.on('autoreply:save_rules', (data, ack) => {
        try {
            const rules = data?.rules;
            if (Array.isArray(rules)) {
                autoReplyRules = rules;
                if (fs.existsSync(configFilePath)) {
                    try {
                        const currentCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                        currentCfg.autoReplyRules = rules;
                        fs.writeFileSync(configFilePath, JSON.stringify(currentCfg, null, 2), 'utf8');
                    } catch (e) {
                        console.warn('[Socket Rules Save Warning]:', e.message);
                    }
                }
                io.emit('autoreply:rules_updated', { rules: autoReplyRules });
                console.log(`[Auto-Reply Engine] 💾 Saved ${autoReplyRules.length} rules via Socket.IO from CRM Client.`);
                if (typeof ack === 'function') ack({ status: 'success', count: autoReplyRules.length });
            }
        } catch (err) {
            if (typeof ack === 'function') ack({ status: 'error', message: err.message });
        }
    });

    socket.on('disconnect', () => { });
});

// -------------------------------------------------------------
// REST API ENDPOINTS
// -------------------------------------------------------------

app.get('/api/autoreply/status', (req, res) => {
    loadBrandConfig();
    res.json({
        status: 'success',
        enabled: Boolean(autoReplyConfig.enabled),
        cooldownMinutes: autoReplyConfig.cooldownMinutes,
        keywordMatching: autoReplyConfig.keywordMatching,
        timestamp: new Date().toISOString()
    });
});

app.post('/api/autoreply/toggle', (req, res) => {
    try {
        const { enabled, cooldownMinutes, keywordMatching } = req.body || {};
        autoReplyConfig.enabled = (typeof enabled === 'boolean') ? enabled : (enabled !== undefined ? Boolean(enabled) : !autoReplyConfig.enabled);
        if (typeof cooldownMinutes !== 'undefined') {
            autoReplyConfig.cooldownMinutes = Number(cooldownMinutes);
        }
        if (typeof keywordMatching === 'boolean') {
            autoReplyConfig.keywordMatching = keywordMatching;
        }

        // Persist to whatsapp_account_config.json
        if (fs.existsSync(configFilePath)) {
            try {
                const currentCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                currentCfg.autoReplyEnabled = autoReplyConfig.enabled;
                currentCfg.autoReplyCooldownMinutes = autoReplyConfig.cooldownMinutes;
                currentCfg.autoReplyKeywordMatching = autoReplyConfig.keywordMatching;
                fs.writeFileSync(configFilePath, JSON.stringify(currentCfg, null, 2), 'utf8');
            } catch (err) {
                console.warn('[AutoReply Config Save Warning]:', err.message);
            }
        }

        // Broadcast both legacy and structured events to connected Socket.IO CRM clients
        io.emit('autoreply:updated', { enabled: autoReplyConfig.enabled });
        io.emit('autoreply:status', {
            enabled: autoReplyConfig.enabled,
            cooldownMinutes: autoReplyConfig.cooldownMinutes,
            keywordMatching: autoReplyConfig.keywordMatching
        });

        console.log(`[Auto-Reply Engine] Auto-Reply REST toggle set to: ${autoReplyConfig.enabled ? 'ON' : 'OFF'}`);
        res.json({
            status: 'success',
            enabled: autoReplyConfig.enabled,
            cooldownMinutes: autoReplyConfig.cooldownMinutes,
            keywordMatching: autoReplyConfig.keywordMatching,
            message: `Auto-reply successfully toggled ${autoReplyConfig.enabled ? 'ON' : 'OFF'}`
        });
    } catch (err) {
        res.status(500).json({ status: 'error', message: err.message });
    }
});

app.get('/api/autoreply/rules', (req, res) => {
    loadBrandConfig();
    res.json({
        status: 'success',
        rules: autoReplyRules,
        timestamp: new Date().toISOString()
    });
});

app.post('/api/autoreply/rules', (req, res) => {
    try {
        const { rules } = req.body || {};
        if (!Array.isArray(rules)) {
            return res.status(400).json({ status: 'error', message: 'Rules must be an array.' });
        }
        autoReplyRules = rules;

        // Persist to whatsapp_account_config.json
        if (fs.existsSync(configFilePath)) {
            try {
                const currentCfg = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                currentCfg.autoReplyRules = rules;
                fs.writeFileSync(configFilePath, JSON.stringify(currentCfg, null, 2), 'utf8');
            } catch (err) {
                console.warn('[Bridge Rules Save Warning]:', err.message);
            }
        }

        // Broadcast to connected Socket.IO CRM clients
        io.emit('autoreply:rules_updated', { rules: autoReplyRules });

        console.log(`[Auto-Reply Engine] 📋 Updated ${autoReplyRules.length} pre-set template rules from CRM.`);
        res.json({
            status: 'success',
            message: `Successfully saved ${autoReplyRules.length} auto-reply rules.`,
            rules: autoReplyRules
        });
    } catch (err) {
        res.status(500).json({ status: 'error', message: err.message });
    }
});

app.get('/api/accounts', (req, res) => {
    res.json({
        status: 'success',
        accounts: getAccountsSummary(),
        timestamp: new Date().toISOString()
    });
});

app.post('/api/accounts/add', (req, res) => {
    const nextIdx = accounts.size + 1;
    const nextId = req.body.accountId || ('account_' + nextIdx);
    const label = req.body.label || `WhatsApp Account #${nextIdx}`;
    initAccountSession(nextId, label);
    res.json({ status: 'success', message: 'Account initialization started', account_id: nextId });
});

function triggerAccountRefreshQr(accountId, forceReset = true) {
    const targetId = accountId || 'account_1';
    const defaultDef = DEFAULT_ACCOUNT_DEFINITIONS.find(d => d.id === targetId);
    const label = accounts.get(targetId)?.label || (defaultDef ? defaultDef.label : (targetId === 'account_1' ? 'Primary WhatsApp' : 'WhatsApp Business'));

    clearReconnectTimer(targetId);
    accountLocks.set(targetId, { isConnecting: false, attempts: 0 });

    if (accounts.has(targetId)) {
        const acc = accounts.get(targetId);
        acc.intentionalLogout = false;
        if (!forceReset && acc.status === 'CONNECTED' && acc.connectedNumber) {
            return { alreadyConnected: true, message: `Account ${targetId} is already connected (${acc.connectedNumber}).` };
        }
        if (acc.sock) {
            try { acc.sock.ev.removeAllListeners(); acc.sock.end(); } catch (e) { }
            acc.sock = null;
        }
        if (forceReset) {
            acc.status = 'DISCONNECTED';
            acc.slotMismatch = null;
            acc.connectedNumber = null;
            acc.connectedName = null;
            acc.qrImage = null;
        }
    }

    const sessionDir = path.join(SESSIONS_BASE_DIR, targetId);

    // When forceReset is explicitly requested, wipe stale credentials and slot pin so a clean QR code is generated for new scans
    if (forceReset) {
        clearSlotPhonePin(targetId);
    }
    if (forceReset && fs.existsSync(sessionDir)) {
        try { fs.rmSync(sessionDir, { recursive: true, force: true }); } catch (e) { }
        if (targetId === 'account_1') {
            const legacyDir = path.join(__dirname, 'auth_session');
            if (fs.existsSync(legacyDir)) {
                try { fs.rmSync(legacyDir, { recursive: true, force: true }); } catch (e) { }
            }
        }
    }

    initAccountSession(targetId, label, { forceQr: true });
    return { alreadyConnected: false, message: `Refreshing connection for ${targetId}` };
}

app.post('/api/accounts/refresh_qr', async (req, res) => {
    try {
        const { accountId, forceReset } = req.body;
        const result = triggerAccountRefreshQr(accountId, Boolean(forceReset));
        res.json({ status: 'success', message: result.message });
    } catch (e) {
        res.status(500).json({ status: 'error', message: e.message });
    }
});

app.post('/api/accounts/delete', async (req, res) => {
    try {
        const { accountId } = req.body;
        if (!accountId || accountId === 'account_1') {
            return res.status(400).json({ status: 'error', message: 'Cannot delete primary account slot. Use disconnect instead.' });
        }
        if (accounts.has(accountId)) {
            const acc = accounts.get(accountId);
            if (acc.sock) {
                try { await acc.sock.logout(); } catch (e) { }
                try { acc.sock.end(); } catch (e) { }
            }
            accounts.delete(accountId);
            const sessionDir = path.join(SESSIONS_BASE_DIR, accountId);
            if (fs.existsSync(sessionDir)) {
                try { fs.rmSync(sessionDir, { recursive: true, force: true }); } catch (e) { }
            }
            broadcastAccountsUpdate();
            return res.json({ status: 'success', message: `Account ${accountId} deleted successfully.` });
        }
        res.status(404).json({ status: 'error', message: 'Account not found' });
    } catch (e) {
        res.status(500).json({ status: 'error', message: e.message });
    }
});

// Centralized Procedure: Disconnect and Logout WhatsApp session cleanly from WhatsApp servers & mobile phone
async function disconnectAccountSession(targetId = 'account_1') {
    try {
        console.log(`[Disconnect Request]: Disconnecting and logging out ${targetId} from WhatsApp servers & phone...`);
        clearReconnectTimer(targetId);
        accountLocks.set(targetId, { isConnecting: false, attempts: 0 });

        let acc = accounts.get(targetId);
        if (!acc) {
            acc = {
                id: targetId,
                label: targetId === 'account_1' ? 'Primary WhatsApp' : `WhatsApp Business (${targetId})`,
                status: 'DISCONNECTED',
                sock: null,
                qrImage: null,
                connectedNumber: null,
                connectedName: null,
                isStarting: false,
                intentionalLogout: true,
                lastActive: new Date().toISOString()
            };
            accounts.set(targetId, acc);
        } else {
            acc.intentionalLogout = true;
            acc.status = 'LOGGING_OUT';
            acc.isStarting = false;
        }

        // Inform clients logout is in progress
        broadcastAccountsUpdate();

        // Send remove-companion-device IQ node over active socket to unlink on the physical mobile phone
        if (acc.sock) {
            try {
                console.log(`[Disconnect] Transmitting remove-companion-device IQ to WhatsApp servers for ${targetId}...`);
                await Promise.race([
                    acc.sock.logout('User clicked Disconnect in CRM'),
                    new Promise((_, reject) => setTimeout(() => reject(new Error('Logout network timeout')), 4000))
                ]);
                console.log(`[Disconnect] WhatsApp servers successfully processed unbind for ${targetId}. Mobile phone is unlinked.`);
            } catch (e) {
                console.warn(`[Disconnect logout notice for ${targetId}]:`, e.message);
            }
            try {
                acc.sock.ev.removeAllListeners();
                acc.sock.end();
            } catch (err) {}
            acc.sock = null;
        }

        // Give WhatsApp network 400ms to propagate session termination before wiping local credentials
        await new Promise(r => setTimeout(r, 400));

        acc.sock = null;
        acc.status = 'DISCONNECTED';
        acc.slotMismatch = null;
        acc.connectedNumber = null;
        acc.connectedName = null;
        acc.qrImage = null;
        acc.isStarting = false;
        clearSlotPhonePin(targetId);

        const sessionDir = path.join(SESSIONS_BASE_DIR, targetId);
        if (fs.existsSync(sessionDir)) {
            try {
                fs.rmSync(sessionDir, { recursive: true, force: true });
            } catch (e) {
                console.warn(`[Session Remove Notice for ${targetId}]:`, e.message);
            }
        }

        // Purge session from MySQL database permanently on explicit CRM disconnect
        clearSessionFromDb(targetId);

        // Also clean legacy auth folder if primary
        if (targetId === 'account_1') {
            const legacyDir = path.join(__dirname, 'auth_session');
            if (fs.existsSync(legacyDir)) {
                try { fs.rmSync(legacyDir, { recursive: true, force: true }); } catch (e) { }
            }
        }

        syncLocalConfigFile(targetId, 'DISCONNECTED', null, null, acc.label);
        broadcastAccountsUpdate();

        // Also sync directly to Hostinger CRM API with force: true
        callCrmApi('sync_account_status', {
            account_slot: targetId,
            status: 'DISCONNECTED',
            phone_number: null,
            disconnect_reason: 'Admin disconnected via CRM',
            reconnect_attempts: 0,
            force: true,
            force_disconnect: true,
            label: acc.label
        }).catch(() => {});

        return {
            status: 'success',
            message: `Account ${targetId} disconnected. Mobile phone unlinked successfully.`
        };
    } catch (e) {
        console.error('[Disconnect Error]:', e.message);
        return { status: 'error', message: e.message };
    }
}

app.post('/api/accounts/disconnect', async (req, res) => {
    const { accountId } = req.body;
    const targetId = accountId || 'account_1';
    const result = await disconnectAccountSession(targetId);
    if (result.status === 'error') {
        return res.status(500).json(result);
    }
    res.json(result);
});

app.post('/api/accounts/update_profile', async (req, res) => {
    try {
        const { brandName, brandTagline } = req.body;
        if (brandName) {
            // 1. Update in-memory BRAND_NAME so auto-replies immediately use new name
            BRAND_NAME = brandName;
            if (brandTagline) BRAND_TAGLINE = brandTagline;
            console.log(`[Brand Config] BRAND_NAME updated to: "${BRAND_NAME}"`);

            // 2. Persist to whatsapp_account_config.json
            try {
                let cfgData = {};
                if (fs.existsSync(configFilePath)) {
                    cfgData = JSON.parse(fs.readFileSync(configFilePath, 'utf8'));
                }
                cfgData.brand_name = BRAND_NAME;
                if (brandTagline) cfgData.brand_tagline = BRAND_TAGLINE;
                fs.writeFileSync(configFilePath, JSON.stringify(cfgData, null, 4), 'utf8');
                console.log(`[Brand Config] Persisted brand_name to whatsapp_account_config.json`);
            } catch (saveErr) {
                console.warn('[Brand Config] Failed to persist brand name to config:', saveErr.message);
            }

            // 3. Update WhatsApp profile pushName on all connected accounts
            for (const [id, acc] of accounts.entries()) {
                if (acc.sock && acc.status === 'CONNECTED') {
                    try {
                        await acc.sock.updateProfileName(brandName);
                        acc.connectedName = brandName;
                        console.log(`[Account ${id}] Updated WhatsApp Profile PushName to: "${brandName}"`);
                    } catch (e) {
                        console.warn(`[Account ${id} Profile Name Update Notice]:`, e.message);
                    }
                }
            }
            broadcastAccountsUpdate();
        }
        res.json({ status: 'success', brandName, brandTagline });
    } catch (e) {
        res.status(500).json({ status: 'error', message: e.message });
    }
});

// GET current brand config (so CRM UI can populate brand settings fields on load)
app.get('/api/brand/config', (req, res) => {
    loadBrandConfig(); // Always read latest from file
    res.json({
        status: 'success',
        brand_name: BRAND_NAME,
        brand_tagline: BRAND_TAGLINE,
        autoReplyEnabled: autoReplyConfig.enabled,
        cooldownMinutes: autoReplyConfig.cooldownMinutes,
        keywordMatching: autoReplyConfig.keywordMatching
    });
});

app.get('/api/qr/status', (req, res) => {
    const summary = getAccountsSummary();
    const primary = summary.find(a => a.id === 'account_1') || summary[0] || { status: 'DISCONNECTED', connected_number: null, qr_image: null, connected_name: null };
    res.json({
        status: 'success',
        connection: primary.status,
        qr_image: primary.qr_image,
        connected_number: primary.connected_number,
        connected_name: primary.connected_name,
        accounts: summary,
        timestamp: new Date().toISOString()
    });
});

app.get('/api/status', (req, res) => {
    const summary = getAccountsSummary();
    const primary = summary.find(a => a.id === 'account_1') || summary[0] || { status: 'DISCONNECTED', connected_number: null, qr_image: null, connected_name: null };
    res.json({
        status: 'success',
        connection: primary.status,
        qr_image: primary.qr_image,
        connected_number: primary.connected_number,
        connected_name: primary.connected_name,
        accounts: summary,
        timestamp: new Date().toISOString()
    });
});

app.get('/', (req, res) => {
    res.json({
        status: 'UP',
        service: 'GRM_WHATSAPP_BAILEYS_BRIDGE',
        uptime: Math.floor(process.uptime()),
        timestamp: new Date().toISOString()
    });
});

app.get('/api/health', (req, res) => {
    const summary = getAccountsSummary();
    const connectedAccounts = summary.filter(a => a.status === 'CONNECTED');
    res.json({
        status: 'UP',
        service: 'GRM_WHATSAPP_BAILEYS_BRIDGE',
        uptime_seconds: Math.floor(process.uptime()),
        memory_usage_mb: Math.round(process.memoryUsage().rss / (1024 * 1024)),
        caches: {
            wa_messages: WA_MESSAGE_CACHE.size,
            contacts: CONTACTS_CACHE.size,
            unread_chats: UNREAD_KEYS_BY_CHAT.size,
            processed_ids: PROCESSED_MESSAGE_IDS.size,
            pending_receipts: PENDING_RECEIPTS.size,
            jid_map: jidMap.size
        },
        total_accounts: summary.length,
        connected_accounts: connectedAccounts.length,
        receipt_secret_configured: Boolean(BRIDGE_RECEIPT_SECRET),
        crm_api_base: CRM_BASE_URL,
        last_api_error: _lastApiError,
        accounts: summary.map(a => ({ id: a.id, status: a.status, phone: a.connected_number, pinned_phone_10: a.pinned_phone_10 || null, slot_mismatch: a.slot_mismatch || null })),
        timestamp: new Date().toISOString()
    });
});

app.get('/api/debug/events', (req, res) => {
    res.json({
        status: 'ok',
        active_socket_clients: io.sockets.sockets ? io.sockets.sockets.size : 0,
        pending_receipts_count: PENDING_RECEIPTS.size,
        unread_chats_tracked: UNREAD_KEYS_BY_CHAT.size,
        last_api_error: _lastApiError,
        events: BRIDGE_EVENT_DIAG
    });
});

app.get('/api/debug/devices', async (req, res) => {
    try {
        const accountId = String(req.query.account_id || 'account_1');
        const target = String(req.query.jid || req.query.phone || '').trim();
        if (!target) return res.status(400).json({ status: 'error', message: 'jid or phone is required' });
        const acc = accounts.get(accountId);
        if (!acc || !acc.sock || acc.status !== 'CONNECTED') {
            return res.status(503).json({ status: 'error', message: `${accountId} is not connected` });
        }
        const preferredJid = resolvePreferredSendJid(target, target, accountId);
        const forceRefresh = req.query.refresh === '1';
        const devs = await acc.sock.getUSyncDevices([preferredJid], !forceRefresh, false);
        const user = String(preferredJid).split('@')[0].split(':')[0].replace(/[^0-9]/g, '');
        const devFile = path.join(SESSIONS_BASE_DIR, accountId, `device-list-${user}.json`);
        const diskList = fs.existsSync(devFile) ? JSON.parse(fs.readFileSync(devFile, 'utf8')) : null;
        return res.json({
            status: 'ok',
            account_id: accountId,
            requested: target,
            preferred_jid: preferredJid,
            devices: Array.isArray(devs) ? devs.map(d => ({ jid: d.jid, device: d.device, user: d.user })) : [],
            disk_device_list: diskList
        });
    } catch (e) {
        return res.status(500).json({ status: 'error', message: e.message });
    }
});

// Broadcast Telephony Call Masking Events (call:incoming, call:claimed, call:ended)
// Edit a sent WhatsApp message (updates on customer's WhatsApp)
app.post('/api/messages/edit', async (req, res) => {
    try {
        const { whatsapp_msg_id, whatsapp_key, phone, jid, new_text, accountId, operation_uid } = req.body || {};
        const keyId = whatsapp_key?.id || whatsapp_msg_id;
        if (!keyId || !new_text || (!phone && !jid && !whatsapp_key?.remoteJid)) {
            return res.status(400).json({ status: 'error', message: 'whatsapp_msg_id, new_text, and phone/jid are required' });
        }

        let activeAcc = (accountId && accounts.has(accountId) && accounts.get(accountId).status === 'CONNECTED' && accounts.get(accountId).sock) ? accounts.get(accountId) : null;
        if (!activeAcc) {
            for (const acc of accounts.values()) {
                if (acc.status === 'CONNECTED' && acc.sock) { activeAcc = acc; break; }
            }
        }
        if (!activeAcc || !activeAcc.sock || activeAcc.status !== 'CONNECTED') {
            return res.status(503).json({ status: 'error', message: 'WhatsApp account is not connected' });
        }

        const targetJid = whatsapp_key?.remoteJid || jid || `${String(phone).replace(/[^0-9]/g, '')}@s.whatsapp.net`;
        const key = whatsapp_key && whatsapp_key.id
            ? {
                remoteJid: whatsapp_key.remoteJid || targetJid,
                fromMe: typeof whatsapp_key.fromMe === 'boolean' ? whatsapp_key.fromMe : true,
                id: whatsapp_key.id,
                ...(whatsapp_key.participant ? { participant: whatsapp_key.participant } : {})
            }
            : { remoteJid: targetJid, fromMe: true, id: keyId };
        await activeAcc.sock.sendMessage(targetJid, { text: new_text, edit: key });

        io.emit('message:edited', { whatsapp_msg_id: key.id, new_text, remote_jid: targetJid, operation_uid: operation_uid || null });
        return res.json({ status: 'success', whatsapp_msg_id: key.id, operation_uid: operation_uid || null });
    } catch (err) {
        console.error('[Bridge Edit Error]', err);
        return res.status(500).json({ status: 'error', message: err.message });
    }
});

// Delete a sent WhatsApp message for everyone (removes on customer's WhatsApp)
app.post('/api/messages/delete', async (req, res) => {
    try {
        const { whatsapp_msg_id, whatsapp_key, phone, jid, accountId, operation_uid } = req.body || {};
        const keyId = whatsapp_key?.id || whatsapp_msg_id;
        if (!keyId || (!phone && !jid && !whatsapp_key?.remoteJid)) {
            return res.status(400).json({ status: 'error', message: 'whatsapp_msg_id and phone/jid are required' });
        }

        let activeAcc = (accountId && accounts.has(accountId) && accounts.get(accountId).status === 'CONNECTED' && accounts.get(accountId).sock) ? accounts.get(accountId) : null;
        if (!activeAcc) {
            for (const acc of accounts.values()) {
                if (acc.status === 'CONNECTED' && acc.sock) { activeAcc = acc; break; }
            }
        }
        if (!activeAcc || !activeAcc.sock || activeAcc.status !== 'CONNECTED') {
            return res.status(503).json({ status: 'error', message: 'WhatsApp account is not connected' });
        }

        const targetJid = whatsapp_key?.remoteJid || jid || `${String(phone).replace(/[^0-9]/g, '')}@s.whatsapp.net`;
        const key = whatsapp_key && whatsapp_key.id
            ? {
                remoteJid: whatsapp_key.remoteJid || targetJid,
                fromMe: typeof whatsapp_key.fromMe === 'boolean' ? whatsapp_key.fromMe : true,
                id: whatsapp_key.id,
                ...(whatsapp_key.participant ? { participant: whatsapp_key.participant } : {})
            }
            : { remoteJid: targetJid, fromMe: true, id: keyId };
        await activeAcc.sock.sendMessage(targetJid, { delete: key });

        io.emit('message:deleted', { whatsapp_msg_id: key.id, remote_jid: targetJid, operation_uid: operation_uid || null });
        return res.json({ status: 'success', whatsapp_msg_id: key.id, operation_uid: operation_uid || null });
    } catch (err) {
        console.error('[Bridge Delete Error]', err);
        return res.status(500).json({ status: 'error', message: err.message });
    }
});

app.post('/api/calls/event', async (req, res) => {
    try {
        const { event, data } = req.body;
        if (!event) {
            return res.status(400).json({ status: 'error', message: 'Event name is required' });
        }
        // Broadcast across all connected Socket.IO staff client browser tabs
        io.emit(event, data || {});
        console.log(`[Call Masking Socket] Broadcasted "${event}" across clients:`, data);

        // If the event is call:claimed, immediately cut WhatsApp ringing on customer's phone & dispatch voice link!
        if (event === 'call:claimed') {
            await executeCallClaimProcedure(data);
        }

        res.json({ status: 'success', event, clients: io.engine ? io.engine.clientsCount : 0 });
    } catch (e) {
        res.status(500).json({ status: 'error', message: e.message });
    }
});

app.post('/api/calls/initiate', async (req, res) => {
    try {
        const { customerPhone, customerName, staffName, accountId } = req.body;
        const brand = BRAND_NAME || 'Blue Berry 💙';

        let activeAcc = null;
        if (accountId && accounts.has(accountId) && accounts.get(accountId).status === 'CONNECTED') {
            activeAcc = accounts.get(accountId);
        } else {
            for (const acc of accounts.values()) {
                if (acc.status === 'CONNECTED' && acc.sock) {
                    activeAcc = acc;
                    break;
                }
            }
        }

        if (activeAcc && activeAcc.sock) {
            try {
                await activeAcc.sock.updateProfileName(brand);
            } catch (e) { }
        }

        console.log(`[Call Initiated] Brand Call to ${customerPhone} by ${staffName || 'Staff'} under identity "${brand}"`);

        res.json({
            status: 'success',
            caller_identity: brand,
            masking: 'ACTIVE',
            message: `Call session active under brand identity "${brand}". Staff personal number is 100% masked.`
        });
    } catch (e) {
        res.status(500).json({ status: 'error', message: e.message });
    }
});

app.post('/api/bulk_request/event', (req, res) => {
    try {
        const { status, request, reason } = req.body || {};
        console.log(`⚡ [Bridge Event] Bulk Request ${request ? request.request_code : ''} updated to ${status}`);
        io.emit('bulk_request:updated', { status, request, reason });
        res.json({ success: true, status, code: request ? request.request_code : null });
    } catch (e) {
        res.status(500).json({ success: false, error: e.message });
    }
});

function recordBulkRejectionIfApplicable(body, sendMediaList, httpStatus, message) {
    try {
        const count = Array.isArray(sendMediaList) ? sendMediaList.length : 0;
        if (count > 1) {
            pushDiagEvent('bulkSend', {
                account_id: body?.accountId || null,
                status: `REJECTED_HTTP_${httpStatus}`,
                http_status: httpStatus,
                requested: count,
                downloaded: 0,
                delivered: 0,
                failed: count,
                errors: [String(message || 'Rejected before send').slice(0, 180)]
            });
        }
    } catch (e) {}
}

async function persistOutboundWaIdWithRetry(payload, actualAccId, actualWaMsgId) {
    if (!actualWaMsgId) return;
    const delays = [1500, 4000];
    for (let att = 1; att <= 3; att++) {
        try {
            const idRes = await callCrmApi('update_outbound_whatsapp_id', payload);
            if (idRes && idRes.status === 'success' && idRes.result === 'updated') {
                flushPendingReceipt(actualAccId, actualWaMsgId).catch(() => {});
                return;
            }
            if (att <= delays.length && (!idRes || idRes.result === 'unmatched')) {
                await new Promise(r => setTimeout(r, delays[att - 1]));
                continue;
            }
            return;
        } catch (e) {
            if (att <= delays.length) {
                await new Promise(r => setTimeout(r, delays[att - 1]));
            }
        }
    }
}

app.post('/api/send', async (req, res) => {
    let sendMediaList = [];
    try {
        const { phone, text, jid, accountId, mediaUrl, media_url, mediaUrls, media_urls, mediaData, media_data, mediaDataList, image, imageUrl } = req.body || {};
        sendMediaList = normalizeMediaList(mediaData || media_data || mediaUrl || media_url || image || imageUrl, mediaDataList || mediaUrls || media_urls);
        if (!phone && !jid) {
            recordBulkRejectionIfApplicable(req.body, sendMediaList, 400, 'Phone or JID is required');
            return res.status(400).json({ status: 'error', message: 'Phone or JID is required' });
        }
        const persistMediaList = normalizeMediaList(mediaUrl || media_url || mediaData || media_data || image || imageUrl, mediaUrls || media_urls || mediaDataList);
        if (!text && sendMediaList.length === 0) {
            return res.status(400).json({ status: 'error', message: 'Text or media is required' });
        }

        let finalTextToSend = text || '';
        const requestedAccId = accountId ? String(accountId).trim() : '';
        let activeAcc = null;
        if (requestedAccId) {
            if (accounts.has(requestedAccId) && accounts.get(requestedAccId).status === 'CONNECTED' && accounts.get(requestedAccId).sock) {
                activeAcc = accounts.get(requestedAccId);
            } else {
                const errMsg = `Selected WhatsApp account (${requestedAccId}) is not connected. Please connect it or switch to an active line.`;
                recordBulkRejectionIfApplicable(req.body, sendMediaList, 409, errMsg);
                return res.status(409).json({
                    status: 'error',
                    message: errMsg
                });
            }
        } else {
            for (const acc of accounts.values()) {
                if (acc.status === 'CONNECTED' && acc.sock) {
                    activeAcc = acc;
                    break;
                }
            }
        }
        if (activeAcc && activeAcc.connectedNumber) {
            const cleanCrmNum = activeAcc.connectedNumber.replace(/[^0-9]/g, '');
            if (cleanCrmNum) {
                finalTextToSend = finalTextToSend.replace(/https:\/\/wa\.me\/[0-9]+/g, `https://wa.me/${cleanCrmNum}`);
            }
        }
        const imageTarget = sendMediaList.length > 1 ? JSON.stringify(sendMediaList) : (sendMediaList[0] || null);
        const persistTarget = persistMediaList.length > 1 ? JSON.stringify(persistMediaList) : (persistMediaList[0] || imageTarget);
        const target = resolvePreferredSendJid(phone, jid, activeAcc.id);
        const reqMsgUid = req.body?.message_uid || req.body?.messageUid || null;
        const result = await runWithOutboundDedup(reqMsgUid, () =>
            sendWhatsAppMessage(target, finalTextToSend, accountId, imageTarget, sendMediaList, {
                message_uid: reqMsgUid,
                temp_client_id: req.body?.temp_client_id || null
            })
        );
        const actualAccId = result?.account_id || accountId || 'account_1';
        const actualWaMsgId = result?.whatsapp_msg_id || result?.message_id || null;
        if (actualWaMsgId) PROCESSED_MESSAGE_IDS.add(actualWaMsgId);
        // Broadcast SENT status to all open CRM browser tabs immediately so none stay stuck at SENDING (clock icon)
        if (actualWaMsgId) {
            const sentPayload = {
                message_uid: reqMsgUid || actualWaMsgId,
                temp_client_id: req.body?.temp_client_id || null,
                whatsapp_msg_id: actualWaMsgId,
                remote_jid: result?.remote_jid || result?.jid || jid || null,
                account_id: actualAccId,
                status: 'SENT'
            };
            io.emit('message_status_update', sentPayload);
            io.emit('message:status', { ...sentPayload, status: 'sent' });
        }
        persistOutboundWaIdWithRetry({
            temp_client_id: req.body?.temp_client_id || null,
            message_uid: req.body?.message_uid || req.body?.messageUid || null,
            whatsapp_msg_id: actualWaMsgId,
            whatsapp_key: result?.whatsapp_key || null,
            remote_jid: result?.remote_jid || result?.jid || jid || null,
            account_id: actualAccId
        }, actualAccId, actualWaMsgId).catch(() => {});
        res.json(result);
    } catch (err) {
        console.error('[REST Send Error]:', err.message);
        recordBulkRejectionIfApplicable(req.body, sendMediaList, 500, err.message);
        res.status(500).json({ status: 'error', message: err.message });
    }
});

// Start Server & All Saved WhatsApp Sessions
server.listen(PORT, () => {
    console.log(`=======================================================`);
    console.log(`🚀 GRM WhatsApp Multi-Account WebSocket & Baileys Bridge`);
    console.log(`📡 Server Address:  http://localhost:${PORT}`);
    console.log(`⚡ Socket.IO Ready: ws://localhost:${PORT}`);
    console.log(`🎙️ Voice Notes:     Enabled with instant download`);
    console.log(`=======================================================`);
    initializeAllSessions();
});

// Periodic memory hygiene (every 10m) — caps RAM caches only; NEVER deletes MySQL or WhatsApp messages
setInterval(() => {
    try {
        const stats = trimMemoryCaches();
        const totalTrimmed = stats.contacts + stats.unreadChats + stats.unreadKeysExpired + stats.jidMap + stats.processedIds + stats.outboundUids + stats.pendingReceipts;
        if (totalTrimmed > 0) {
            console.log(`[Memory Hygiene] Trimmed RAM caches: ${JSON.stringify(stats)}`);
        }
        if (typeof global.gc === 'function') {
            global.gc();
        }
    } catch (e) {
        console.warn('[Memory Hygiene Error]:', e.message);
    }
}, 10 * 60 * 1000).unref();

// Graceful Shutdown (SIGTERM / SIGINT): Flush pending auth state, release locks, and close sockets without logging out
async function handleGracefulShutdown(signal) {
    if (isShuttingDown) return;
    isShuttingDown = true;
    console.log(`\n🛑 [Graceful Shutdown] Received ${signal}. Saving auth sessions and releasing locks...`);

    const forceExitTimer = setTimeout(() => {
        console.warn('[Graceful Shutdown] Timeout reached, forcing exit.');
        process.exit(0);
    }, 8000);

    try {
        for (const [accId, timer] of reconnectTimers.entries()) {
            clearTimeout(timer);
            reconnectTimers.delete(accId);
        }

        const tasks = [];
        for (const [accId, accObj] of accounts.entries()) {
            tasks.push((async () => {
                const sDir = path.join(SESSIONS_BASE_DIR, accId);
                if (fs.existsSync(path.join(sDir, 'creds.json'))) {
                    await backupAllSessionFiles(accId, sDir);
                }
                if (accObj && accObj.sock) {
                    try {
                        accObj.sock.ev.removeAllListeners();
                        accObj.sock.end(undefined); // Close socket cleanly without sock.logout()
                    } catch (e) {}
                    accObj.sock = null;
                }
                await releaseAccountLock(accId);
            })());
        }
        await Promise.allSettled(tasks);
    } catch (e) {
        console.warn('[Graceful Shutdown Notice]:', e.message);
    }

    try {
        io.close();
        server.close(() => {
            clearTimeout(forceExitTimer);
            console.log('✅ [Graceful Shutdown] Bridge stopped cleanly.');
            process.exit(0);
        });
    } catch (e) {
        clearTimeout(forceExitTimer);
        process.exit(0);
    }
}

process.on('SIGTERM', () => handleGracefulShutdown('SIGTERM'));
process.on('SIGINT', () => handleGracefulShutdown('SIGINT'));
