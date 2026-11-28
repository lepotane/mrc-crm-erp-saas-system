import { ref, computed } from 'vue';
import client from '../api/client';
import { t } from '../i18n';

// Modül düzeyinde TEK durum: App.vue'daki katman ile Ayarlar kartı aynı
// kilidi görür. İki ayrı composable örneği oluşsaydı kart ve ekran birbirini
// bilmezdi.
const ACTIVITY_KEY = 'mrc_screen_lock_last_activity';
const ENABLED_KEY = 'mrc_screen_lock_enabled';
const TIMEOUT_KEY = 'mrc_screen_lock_timeout';
// sessionStorage: sekme/kapama ile silinir, sayfa yenilemesinde KALIR.
// Böylece "yenileme" ile "uygulamayı yeniden açma" birbirinden ayrılır.
const SESSION_KEY = 'mrc_screen_lock_session_active';

function isWarmReload() {
    try { return sessionStorage.getItem(SESSION_KEY) === '1'; } catch { return false; }
}

function markSessionUnlocked() {
    try { sessionStorage.setItem(SESSION_KEY, '1'); } catch { /* sessiz */ }
}

function clearSessionUnlocked() {
    try { sessionStorage.removeItem(SESSION_KEY); } catch { /* sessiz */ }
}

function hasToken() {
    return typeof localStorage !== 'undefined' && !!localStorage.getItem('mrc_token');
}

// Katman start() içinde karar verir: yenileme değilse (yeni açılış) kilitli,
// aynı oturumda sayfa yenilemede açık. enabled varsayılan true.
const locked = ref(false);
const enabled = ref(true);
const hasPin = ref(false);
const timeoutMinutes = ref(15);
const blockedUntil = ref(null); // ISO 8601 veya null
const remaining = ref(0);       // blokaj bitişine kalan saniye
const error = ref('');
const loading = ref(false);
const lastActivity = ref(Date.now());
const clock = ref(Date.now());

let started = false;
let idleTimer = 0;
const listeners = [];

function isGuest() {
    return !hasToken();
}

function readActivity() {
    const raw = Number(localStorage.getItem(ACTIVITY_KEY));
    // Kayıt yoksa "eski" kabul et; duvar saati değeri her aktivitede yazılır.
    return Number.isFinite(raw) && raw > 0 ? raw : 0;
}

function persistEnabled() {
    localStorage.setItem(ENABLED_KEY, enabled.value ? '1' : '0');
    localStorage.setItem(TIMEOUT_KEY, String(timeoutMinutes.value));
}

function isIdle() {
    return Date.now() - lastActivity.value >= timeoutMinutes.value * 60_000;
}

function touch() {
    if (locked.value || isGuest()) return;
    lastActivity.value = Date.now();
    localStorage.setItem(ACTIVITY_KEY, String(lastActivity.value));
}

/** Sunucu cevabını Tek gerçek kaynak olarak uygula (sır içermez). */
function applySettings(data) {
    if (!data) return;
    enabled.value = !!data.enabled;
    hasPin.value = !!data.has_pin;
    timeoutMinutes.value = Number(data.timeout_minutes) || 15;
    blockedUntil.value = data.blocked_until || null;
    persistEnabled();

    // Sunucu "kapalı" dese bile mevcut katman KALDIRILMAZ: kilit yalnızca
    // başarılı PIN/şifreyle açılır. Kapatma profildeki açık kullanıcı eylemidir.
    if (blockedUntil.value && Date.parse(blockedUntil.value) > Date.now()) {
        locked.value = true;
    }
}

async function refreshSettings() {
    if (isGuest()) return null;
    loading.value = true;
    try {
        const res = await client.get('/me/screen-lock');
        const data = res.data?.data ?? res.data;
        applySettings(data);
        return data;
    } catch {
        // Ağ hatası / 403: son bilinen ayarları koru. enabled=true varsayılanı
        // nedeniyle hata "kilit kapalı" gibi görünmez.
        return null;
    } finally {
        loading.value = false;
    }
}

function lockNow() {
    if (isGuest()) return;
    locked.value = true;
    clearSessionUnlocked();
    error.value = '';
    lastActivity.value = Date.now();
    localStorage.setItem(ACTIVITY_KEY, String(lastActivity.value));
}

async function unlock(secret) {
    const value = String(secret ?? '').trim();
    if (!value) {
        error.value = t('PIN veya hesap şifrenizi girin.');
        return { ok: false };
    }

    try {
        // İstemci hangi tür girildiğini ayırt etmez: iki alan da gönderilir,
        // sunucu PIN'i sonra hesap şifresini dener (tek genel hata mesajı).
        const res = await client.post('/me/screen-lock/unlock', {
            pin: value,
            password: value,
        });
        if (res.data?.ok) {
            locked.value = false;
            markSessionUnlocked();
            error.value = '';
            blockedUntil.value = null;
            remaining.value = 0;
            touch();
            return { ok: true };
        }
    } catch (err) {
        error.value = err.response?.data?.message || t('Kilit açılamadı.');
        const until = err.response?.data?.blocked_until;
        if (until) {
            blockedUntil.value = until;
            remaining.value = Math.max(0, Math.ceil((Date.parse(until) - Date.now()) / 1000));
        }
    }
    return { ok: false };
}

function tick() {
    clock.value = Date.now();
    if (isGuest()) {
        if (locked.value) {
            locked.value = false;
            blockedUntil.value = null;
            remaining.value = 0;
        }
        return;
    }

    if (blockedUntil.value) {
        remaining.value = Math.max(0, Math.ceil((Date.parse(blockedUntil.value) - Date.now()) / 1000));
        if (remaining.value === 0) {
            // Blokaj bitti; katman yine de kilitli kalır, kullanıcı giriş yapar.
            blockedUntil.value = null;
        }
    }

    if (enabled.value && !locked.value && !blockedUntil.value && isIdle()) {
        lockNow();
    }
}

function onShortcut(event) {
    if ((event.ctrlKey || event.metaKey) && event.shiftKey
        && (event.key === 'L' || event.key === 'l')) {
        event.preventDefault();
        lockNow();
    }
}

function onActivity() {
    touch();
}

function onVisibility() {
    if (document.visibilityState === 'visible') {
        // Arka planda geçen süre sayaca dahildir: saklanan son etkinliği oku.
        lastActivity.value = readActivity();
        tick();
    }
    // Gizlenince touch() YAPILMAZ; aksi halde sayaç her arka plan geçişinde
    // sıfırlanırdı. setInterval çalışmaya devam eder, dönünce tick() karar verir.
}

function start() {
    if (started) return;
    started = true;

    lastActivity.value = readActivity();
    const cachedTimeout = Number(localStorage.getItem(TIMEOUT_KEY));
    if (cachedTimeout >= 1 && cachedTimeout <= 240) timeoutMinutes.value = cachedTimeout;
    // Yeni uygulama açılışı → kilit. Aynı sekmede sayfa yenileme → kilit yok.
    locked.value = !isGuest() && !isWarmReload();

    const events = ['mousemove', 'keydown', 'touchstart', 'pointerdown'];
    events.forEach((name) => {
        window.addEventListener(name, onActivity, { passive: true });
        listeners.push([name, onActivity]);
    });
    window.addEventListener('keydown', onShortcut);
    listeners.push(['keydown', onShortcut]);
    document.addEventListener('visibilitychange', onVisibility);
    listeners.push(['visibilitychange', onVisibility]);

    idleTimer = window.setInterval(tick, 1000);
    refreshSettings();
}

function stop() {
    if (!started) return;
    started = false;
    if (idleTimer) window.clearInterval(idleTimer);
    idleTimer = 0;
    listeners.forEach(([name, handler]) => {
        if (name === 'visibilitychange') document.removeEventListener(name, handler);
        else window.removeEventListener(name, handler);
    });
    listeners.length = 0;
}

export function useScreenLock() {
    return {
        locked,
        enabled,
        hasPin,
        timeoutMinutes,
        blockedUntil,
        remaining,
        idleRemaining: computed(() => Math.max(
            0,
            Math.ceil((timeoutMinutes.value * 60_000 - (clock.value - lastActivity.value)) / 1000),
        )),
        error,
        loading,
        start,
        stop,
        touch,
        lockNow,
        unlock,
        refreshSettings,
        applySettings,
    };
}

export default useScreenLock;
