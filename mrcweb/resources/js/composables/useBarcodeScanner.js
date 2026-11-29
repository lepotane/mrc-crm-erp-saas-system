// Kamera barkod okuma — V2-4 (PWA).
// Öncelik: BarcodeDetector (Chrome/Android native); yoksa zxing-wasm fallback (iOS Safari).
// - Arka kamera, fener (torch), başarıda bip + titreşim, çift okuma koruması (debounce).
// - resolveBarcode: tek API araması + 60 sn lokal önbellek (<500 ms hedefi).
// - Kamera açma hataları kullanıcıya özel kodlarla döner; tüm yollar iz bırakmadan kapanır.

import { ref } from 'vue';
import client from '../api/client';

const NATIVE_FORMATS = [
    'ean_13', 'ean_8', 'code_128', 'code_39', 'itf', 'qr_code', 'upc_a', 'upc_e',
];

const cache = new Map(); // barkod -> { product, at }
const CACHE_TTL_MS = 60_000;
const METADATA_TIMEOUT_MS = 5000;
const FALLBACK_ERROR_LIMIT = 3;

// Yalnızca geliştirme ortamında, hata adı/kodu dışında veri yazılmaz
// (kamera etiketi, cihaz kimliği, barkod veya kullanıcı bilgisi asla loglanmaz).
function devLog(...args) {
    if (import.meta.env?.DEV) console.warn('[BarcodeScanner]', ...args);
}

export function isScannerSupported() {
    return typeof window !== 'undefined'
        && (('BarcodeDetector' in window) || isSecureCameraContext());
}

function isSecureCameraContext() {
    if (typeof window === 'undefined' || !navigator.mediaDevices?.getUserMedia) return false;
    return window.isSecureContext === true;
}

function mediaErrorCode(err) {
    const name = err && err.name ? String(err.name) : '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') return 'camera-denied';
    if (name === 'NotFoundError' || name === 'DevicesNotFoundError') return 'camera-not-found';
    if (name === 'NotReadableError' || name === 'TrackStartError') return 'camera-busy';
    // Kısıt karşılanamadıysa arka kamera yok demektir; sade constraints ile yeniden denenir.
    if (name === 'OverconstrainedError' || name === 'ConstraintNotSatisfiedError') return 'camera-not-found';
    return 'camera-error';
}

const ERROR_PRIORITY = ['camera-denied', 'camera-busy', 'camera-not-found', 'camera-error'];

function pickErrorCode(codes) {
    for (const code of ERROR_PRIORITY) {
        if (codes.includes(code)) return code;
    }
    return 'camera-error';
}

function beep() {
    try {
        const Ctx = window.AudioContext || window.webkitAudioContext;
        if (!Ctx) return;
        const ctx = new Ctx();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.connect(gain);
        gain.connect(ctx.destination);
        osc.frequency.value = 880;
        gain.gain.setValueAtTime(0.12, ctx.currentTime);
        osc.start();
        osc.stop(ctx.currentTime + 0.12);
        osc.onended = () => ctx.close();
    } catch { /* sessiz devam */ }
}

function buzz() {
    try {
        if (navigator.vibrate) navigator.vibrate(60);
    } catch { /* sessiz devam */ }
}

export function useBarcodeScanner() {
    const running = ref(false);
    const torchOn = ref(false);
    const canTorch = ref(false);
    const lastCode = ref('');
    const error = ref('');
    const usingFallback = ref(false);

    let stream = null;
    let rafId = 0;
    let timerId = 0;
    let metadataTimerId = 0;
    let metadataCleanup = null;
    let detector = null;
    let zxing = null;
    let lastEmitAt = 0;
    let lastEmitCode = '';
    let onDetectCb = null;
    let emitTimer = 0;
    let generation = 0;
    let fallbackErrors = 0;
    let lastVideoEl = null;
    let lastOnDetect = null;

    // Canlı akış sayfa gizlenince / kapanırken mutlaka kapanır; çift dinleyici olmaz.
    let lifecycleBound = false;

    function stopOnHidden() {
        if (document.visibilityState === 'hidden') stop();
    }

    function onPageHide() {
        stop();
    }

    function bindLifecycle() {
        if (lifecycleBound || typeof document === 'undefined') return;
        document.addEventListener('visibilitychange', stopOnHidden);
        window.addEventListener('pagehide', onPageHide);
        lifecycleBound = true;
    }

    function unbindLifecycle() {
        if (!lifecycleBound) return;
        document.removeEventListener('visibilitychange', stopOnHidden);
        window.removeEventListener('pagehide', onPageHide);
        lifecycleBound = false;
    }

    const DEBOUNCE_MS = 1500;

    function emit(code) {
        const now = Date.now();
        if (code === lastEmitCode && now - lastEmitAt < DEBOUNCE_MS) return;
        lastEmitCode = code;
        lastEmitAt = now;
        lastCode.value = code;
        beep();
        buzz();
        if (onDetectCb) onDetectCb(code);
    }

    // Bir açılışın async adımlarını (kamera izni, play, metadata, wasm init) iptal etmek için.
    // stop()/retry() generation'ı artırır; eski döngüler bundan sonra zamanlayıcı kurmaz.
    function clearMetadataWait(ok) {
        if (!metadataCleanup) return;
        const done = metadataCleanup;
        metadataCleanup = null;
        done(ok);
    }

    function waitForMetadata(video) {
        return new Promise((resolve) => {
            if (video.videoWidth > 0 && video.videoHeight > 0) {
                resolve(true);
                return;
            }
            let settled = false;
            const finish = (ok) => {
                if (settled) return;
                settled = true;
                video.removeEventListener('loadedmetadata', onLoaded);
                window.clearTimeout(metadataTimerId);
                metadataTimerId = 0;
                if (metadataCleanup === finish) metadataCleanup = null;
                resolve(ok);
            };
            const onLoaded = () => finish(true);
            metadataCleanup = finish;
            video.addEventListener('loadedmetadata', onLoaded);
            metadataTimerId = window.setTimeout(() => finish(false), METADATA_TIMEOUT_MS);
        });
    }

    function fail(code, token) {
        if (token !== generation) return false;
        error.value = code;
        stop();
        return false;
    }

    async function detectNative(video) {
        try {
            const codes = await detector.detect(video);
            if (codes && codes.length) {
                const raw = codes[0].rawValue || '';
                if (raw) emit(raw);
            }
        } catch { /* kare atlanır, döngü sürer */ }
    }

    async function detectFallback(video, canvas, token) {
        try {
            if (!zxing) {
                try {
                    zxing = await import('zxing-wasm/reader');
                    // Vite, emscripten wasm'ını derleme çıktısına `?url` ile alır
                    // (ham dosya public/ altında durmaz; sürümle birlikte hash'lenir).
                    // Bildirilmezse /build/assets/zxing_reader.wasm arar ve iOS
                    // taraması sessizce hiç çalışmaz.
                    const { default: wasmUrl } = await import('zxing-wasm/reader/zxing_reader.wasm?url');
                    if (typeof zxing.setZXingModuleOverrides === 'function') {
                        zxing.setZXingModuleOverrides({ locateFile: () => wasmUrl });
                    }
                    if (typeof zxing.prepareZXingModule === 'function') await zxing.prepareZXingModule();
                } catch (err) {
                    zxing = null;
                    devLog('zxing init failed:', err?.name);
                    fail('scanner-fallback-failed', token);
                    return;
                }
            }
            const w = video.videoWidth, h = video.videoHeight;
            if (!w || !h) return;
            canvas.width = w;
            canvas.height = h;
            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            ctx.drawImage(video, 0, 0, w, h);
            const imageData = ctx.getImageData(0, 0, w, h);
            const results = await zxing.readBarcodesFromImageData(imageData, {
                formats: ['EAN-13', 'EAN-8', 'Code128', 'Code39', 'ITF', 'UPC-A', 'UPC-E', 'QRCode'],
                tryHarder: true,
            });
            fallbackErrors = 0;
            if (results && results.length && results[0].text) emit(results[0].text);
        } catch (err) {
            fallbackErrors += 1;
            devLog('zxing decode failed:', err?.name, `(${fallbackErrors}/${FALLBACK_ERROR_LIMIT})`);
            if (fallbackErrors >= FALLBACK_ERROR_LIMIT) fail('scanner-fallback-failed', token);
        }
    }

    // Arka kamera -> etiketle eşleşen fiziksel kamera -> tek kamera (video:true) sırası.
    // OverconstrainedError ve NotFoundError bu zincirde sonuçlanmazsa camera-not-found döner.
    async function acquireStream(token) {
        const errors = [];
        const gum = (constraints) => navigator.mediaDevices.getUserMedia(constraints);

        try {
            return await gum({
                video: { facingMode: 'environment', width: { ideal: 1280 }, height: { ideal: 720 } },
                audio: false,
            });
        } catch (err) {
            errors.push(mediaErrorCode(err));
            devLog('getUserMedia(environment) failed:', err?.name);
        }

        if (token !== generation) return null;

        let rearId = '';
        try {
            if (typeof navigator.mediaDevices.enumerateDevices === 'function') {
                const devices = await navigator.mediaDevices.enumerateDevices();
                const rear = (devices || []).find(
                    (d) => d && d.kind === 'videoinput' && d.deviceId && /back|rear|environment/i.test(d.label || ''),
                );
                rearId = rear ? rear.deviceId : '';
            }
        } catch (err) {
            devLog('enumerateDevices failed:', err?.name);
        }

        if (token !== generation) return null;

        if (rearId) {
            try {
                return await gum({ video: { deviceId: { exact: rearId } }, audio: false });
            } catch (err) {
                errors.push(mediaErrorCode(err));
                devLog('getUserMedia(rear device) failed:', err?.name);
            }
        }

        if (token !== generation) return null;

        try {
            return await gum({ video: true, audio: false });
        } catch (err) {
            errors.push(mediaErrorCode(err));
            devLog('getUserMedia(default) failed:', err?.name);
        }

        if (token === generation) error.value = pickErrorCode(errors);
        return null;
    }

    async function start(videoEl, onDetect) {
        stop();
        error.value = '';
        fallbackErrors = 0;
        lastVideoEl = videoEl || null;
        lastOnDetect = onDetect || null;
        onDetectCb = lastOnDetect;
        const token = ++generation;

        if (!videoEl) {
            error.value = 'camera-error';
            return false;
        }

        if (!isSecureCameraContext()) {
            error.value = 'camera-insecure';
            return false;
        }

        // permissions.query yalnızca durumu SORAR; 'granted' izin verdiği anlamına gelmez
        // (WebKit yine de sorabilir). Yalnızca kesin 'denied' durumunda akışı atla.
        // Desteklenmeyen tarayıcılarda sessizce normal getUserMedia akışına devam et.
        if (typeof navigator !== 'undefined' && navigator.permissions?.query) {
            try {
                const status = await navigator.permissions.query({ name: 'camera' });
                if (status?.state === 'denied') {
                    fail('camera-denied', token);
                    return false;
                }
            } catch { /* permission API desteklenmiyor veya name bilinmiyor: devam */ }
        }

        stream = await acquireStream(token);
        if (!stream) return false;
        bindLifecycle();

        videoEl.srcObject = stream;
        try {
            await videoEl.play();
        } catch (err) {
            devLog('video.play failed:', err?.name);
            fail('camera-play-failed', token);
            return false;
        }

        if (token !== generation) {
            stop();
            return false;
        }

        try {
            const track = stream.getVideoTracks()[0];
            const caps = track && typeof track.getCapabilities === 'function' ? track.getCapabilities() : {};
            canTorch.value = !!caps?.torch;
        } catch {
            canTorch.value = false;
        }

        if (typeof window !== 'undefined' && typeof window.BarcodeDetector === 'function') {
            try {
                const getSupportedFormats = window.BarcodeDetector.getSupportedFormats;
                const supported = typeof getSupportedFormats === 'function'
                    ? await getSupportedFormats.call(window.BarcodeDetector)
                    : null;
                if (Array.isArray(supported)) {
                    const formats = NATIVE_FORMATS.filter((f) => supported.includes(f));
                    detector = new window.BarcodeDetector({ formats: formats.length ? formats : NATIVE_FORMATS });
                } else {
                    // getSupportedFormats yoksa native destek yok sayılır, zxing'e geçilir.
                    detector = null;
                }
            } catch (err) {
                devLog('BarcodeDetector init failed:', err?.name);
                detector = null;
            }
        }
        usingFallback.value = !detector;

        if (token !== generation) {
            stop();
            return false;
        }

        // iOS'ta play() çözülse bile videoWidth bir süre 0 kalabilir; döngü buna göre başlatılır.
        const hasMetadata = await waitForMetadata(videoEl);
        if (token !== generation) return false;
        if (!hasMetadata || !videoEl.videoWidth || !videoEl.videoHeight) {
            fail('camera-timeout', token);
            return false;
        }

        running.value = true;

        if (detector) {
            const loop = async () => {
                if (!running.value || token !== generation) return;
                try {
                    if (videoEl.videoWidth > 0 && videoEl.videoHeight > 0) await detectNative(videoEl);
                } catch { /* kare atlanır, döngü sürer */ }
                if (running.value && token === generation) timerId = window.setTimeout(loop, 220);
            };
            loop();
        } else {
            usingFallback.value = true;
            const canvas = document.createElement('canvas');
            const loop = async () => {
                if (!running.value || token !== generation) return;
                if (videoEl.videoWidth > 0 && videoEl.videoHeight > 0) {
                    await detectFallback(videoEl, canvas, token);
                }
                if (running.value && token === generation) timerId = window.setTimeout(loop, 450);
            };
            loop();
        }

        return true;
    }

    function stop() {
        generation += 1;
        unbindLifecycle();
        running.value = false;
        window.clearTimeout(timerId);
        timerId = 0;
        window.clearTimeout(emitTimer);
        emitTimer = 0;
        clearMetadataWait(false);
        cancelAnimationFrame(rafId);
        rafId = 0;
        if (stream) {
            stream.getTracks().forEach((t) => {
                try { t.stop(); } catch { /* zaten kapalı */ }
            });
            stream = null;
        }
        if (lastVideoEl && lastVideoEl.srcObject) {
            try { lastVideoEl.srcObject = null; } catch { /* zaten kapalı */ }
        }
        setTorch(false);
        detector = null;
        fallbackErrors = 0;
        onDetectCb = null;
    }

    function retry() {
        if (!lastVideoEl) return false;
        return start(lastVideoEl, lastOnDetect);
    }

    async function setTorch(on) {
        torchOn.value = false;
        if (!stream) return false;
        const track = stream.getVideoTracks()[0];
        if (!track) return false;
        try {
            const caps = typeof track.getCapabilities === 'function' ? track.getCapabilities() : {};
            if (!caps.torch) return false;
            await track.applyConstraints({ advanced: [{ torch: !!on }] });
            torchOn.value = !!on;
            return !!on;
        } catch {
            return false;
        }
    }

    async function toggleTorch() {
        return setTorch(!torchOn.value);
    }

    return {
        running, torchOn, canTorch, lastCode, error, usingFallback,
        start, stop, retry, setTorch, toggleTorch, isScannerSupported,
    };
}

// Barkod → ürün: tek API araması + kısa ömürlü lokal önbellek.
export async function resolveBarcode(code, { ttlMs = CACHE_TTL_MS } = {}) {
    const key = String(code || '').trim();
    if (!key) return null;

    const hit = cache.get(key);
    if (hit && Date.now() - hit.at < ttlMs) return hit.product;

    const res = await client.get('/products', { params: { search: key, per_page: 5 } });
    const list = res.data?.data || [];
    const exact = list.find((p) => p.barcode === key || p.sku === key) || list[0] || null;
    cache.set(key, { product: exact, at: Date.now() });
    return exact;
}

export function clearBarcodeCache() {
    cache.clear();
}

// Fotoğraftan barkod okuma: iOS/Android PWA'da getUserMedia izin/otomatik oynatma
// sorunlarına karşı güvenli yedek. Kamera açılamıyorsa kullanıcı fotoğraf çeker.
let zxingModulePromise = null;

async function ensureZxing() {
    if (!zxingModulePromise) {
        zxingModulePromise = (async () => {
            const mod = await import('zxing-wasm/reader');
            const { default: wasmUrl } = await import('zxing-wasm/reader/zxing_reader.wasm?url');
            if (typeof mod.setZXingModuleOverrides === 'function') {
                mod.setZXingModuleOverrides({ locateFile: () => wasmUrl });
            }
            if (typeof mod.prepareZXingModule === 'function') await mod.prepareZXingModule();
            return mod;
        })().catch((err) => {
            zxingModulePromise = null;
            throw err;
        });
    }
    return zxingModulePromise;
}

export async function decodeImage(file) {
    if (!file) return '';

    let bitmap = null;
    try {
        bitmap = typeof createImageBitmap === 'function'
            ? await createImageBitmap(file)
            : await new Promise((resolve, reject) => {
                const img = new Image();
                img.onload = () => resolve(img);
                img.onerror = () => reject(new Error('image-load'));
                img.src = URL.createObjectURL(file);
            });
    } catch {
        return '';
    }

    const width = bitmap.width || bitmap.naturalWidth || 0;
    const height = bitmap.height || bitmap.naturalHeight || 0;
    if (!width || !height) return '';

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d', { willReadFrequently: true });
    ctx.drawImage(bitmap, 0, 0, width, height);

    // Native BarcodeDetector varsa önce onu dene (hızlı ve güvenilir).
    if (typeof window !== 'undefined' && typeof window.BarcodeDetector === 'function') {
        try {
            const detector = new window.BarcodeDetector({ formats: NATIVE_FORMATS });
            const codes = await detector.detect(canvas);
            const raw = codes?.[0]?.rawValue || '';
            if (raw) return String(raw);
        } catch { /* zxing'e düş */ }
    }

    try {
        const zxing = await ensureZxing();
        const imageData = ctx.getImageData(0, 0, width, height);
        const results = await zxing.readBarcodesFromImageData(imageData, {
            formats: ['EAN-13', 'EAN-8', 'Code128', 'Code39', 'ITF', 'UPC-A', 'UPC-E', 'QRCode'],
            tryHarder: true,
        });
        return results?.[0]?.text ? String(results[0].text) : '';
    } catch {
        return '';
    }
}
