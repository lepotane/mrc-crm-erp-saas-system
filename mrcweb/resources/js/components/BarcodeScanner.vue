<!--
    Tam ekran kamera overlay — barkod tarayıcı .
    Koyu arayüz kimliği: karartılmış zemin, lime tarama çerçevesi, hap butonlar.
    Son okunan ürün kartı + manuel SKU/barkod girişi (kamerasız fallback).
    V2-3 sayım ekranı da bu bileşeni kullanır (onResolve prop'u sayım akışına bağlanır).
-->
<template>
    <Teleport to="body">
        <div v-if="open" class="fixed inset-0 z-[100] bg-black/95 flex flex-col select-none">
            <div class="flex items-center justify-between px-4 pt-4 pb-2">
                <button type="button" @click="close" class="w-10 h-10 rounded-full bg-white/10 flex items-center justify-center text-white" :title="$t('Kapat')">
                    <X class="w-5 h-5" />
                </button>
                <span class="text-xs font-bold text-white tracking-widest">{{ $t('Barkod tara') }}</span>
                <button
                    v-if="scanner.canTorch.value"
                    type="button"
                    @click="scanner.toggleTorch()"
                    class="w-10 h-10 rounded-full flex items-center justify-center transition-colors"
                    :class="scanner.torchOn.value ? 'bg-[#B9FF66] text-[#131722]' : 'bg-white/10 text-white'"
                    :title="$t('Fener')"
                >
                    <Flashlight class="w-5 h-5" />
                </button>
                <span v-else class="w-10"></span>
            </div>

            <div class="relative grow flex items-center justify-center overflow-hidden px-4">
                <!-- iOS: canlı getUserMedia akışı açılmaz. Fotoğraf çekme birincil yöntem;
                     izin/her açılışta sorulmaz ve yeşil-turuncu gizlilik ışığı yanmaz. -->
                <div v-if="useLiveOnIOS" class="relative grow flex items-center justify-center overflow-hidden">
                    <video ref="videoEl" class="absolute inset-0 w-full h-full object-cover" playsinline muted autoplay></video>
                    <div class="relative w-64 h-40 rounded-2xl border-2 border-[#B9FF66] shadow-[0_0_30px_rgba(185,255,102,0.35)]">
                        <span class="absolute -top-1 -left-1 w-6 h-6 border-t-4 border-l-4 border-[#B9FF66] rounded-tl-xl"></span>
                        <span class="absolute -top-1 -right-1 w-6 h-6 border-t-4 border-r-4 border-[#B9FF66] rounded-tr-xl"></span>
                        <span class="absolute -bottom-1 -left-1 w-6 h-6 border-b-4 border-l-4 border-[#B9FF66] rounded-bl-xl"></span>
                        <span class="absolute -bottom-1 -right-1 w-6 h-6 border-b-4 border-r-4 border-[#B9FF66] rounded-br-xl"></span>
                    </div>
                    <p v-if="scanner.usingFallback.value" class="absolute bottom-2 text-[11px] text-[#94A3B8]">{{ $t('Uyumluluk modu') }}</p>
                </div>
                <div v-else-if="preferNativeCapture" class="w-full max-w-sm p-6 rounded-3xl bg-white/[0.04] border border-white/10 text-center space-y-4">
                    <div class="mx-auto w-14 h-14 rounded-2xl bg-[#B9FF66]/15 flex items-center justify-center">
                        <Camera class="w-7 h-7 text-[#B9FF66]" />
                    </div>
                    <p class="text-sm font-extrabold text-white">{{ $t('Önerilen yöntem') }}</p>
                    <p class="text-[13px] leading-relaxed text-[#CBD5E1]">
                        {{ $t('Kamera görüntüsü açılmadan fotoğraf çekip okuruz — izin/her sefer sorulmaz, kayıt yapılmaz.') }}
                    </p>
                    <p v-if="isStandalone" class="text-[11px] leading-relaxed text-[#94A3B8]">
                        {{ $t('Ana ekrandan açılan uygulamada kamera izni her açılışta yeniden sorulur; fotoğraf yöntemi bunu önler.') }}
                    </p>
                    <button
                        type="button"
                        class="w-full px-5 py-4 rounded-2xl bg-[#B9FF66] text-[#131722] text-base font-extrabold shadow-[0_0_30px_rgba(185,255,102,0.35)] hover:brightness-95 active:scale-[0.99] transition"
                        @click="openNativeCamera"
                    >
                        {{ $t('Fotoğraf çekip oku') }}
                    </button>
                    <button
                        type="button"
                        class="w-full px-4 py-2.5 rounded-2xl bg-white/5 border border-white/10 text-xs font-bold text-[#94A3B8] hover:text-white"
                        @click="enableLiveCamera"
                    >
                        {{ $t('Canlı kamerayı kullan') }}
                    </button>
                    <button
                        type="button"
                        class="w-full px-4 py-2 rounded-2xl text-xs font-bold text-[#94A3B8] hover:text-white"
                        @click="close"
                    >
                        {{ $t('Vazgeç') }}
                    </button>
                    <p class="text-[10px] leading-relaxed text-[#64748B]">
                        {{ $t('Canlı kamera her açılışta izin ister ve iOS kamera göstergesini yakar; görüntü kaydedilmez.') }}
                    </p>
                </div>
                <template v-else>
                    <video ref="videoEl" class="absolute inset-0 w-full h-full object-cover" playsinline muted autoplay></video>
                    <div class="relative w-64 h-40 rounded-2xl border-2 border-[#B9FF66] shadow-[0_0_30px_rgba(185,255,102,0.35)]">
                        <span class="absolute -top-1 -left-1 w-6 h-6 border-t-4 border-l-4 border-[#B9FF66] rounded-tl-xl"></span>
                        <span class="absolute -top-1 -right-1 w-6 h-6 border-t-4 border-r-4 border-[#B9FF66] rounded-tr-xl"></span>
                        <span class="absolute -bottom-1 -left-1 w-6 h-6 border-b-4 border-l-4 border-[#B9FF66] rounded-bl-xl"></span>
                        <span class="absolute -bottom-1 -right-1 w-6 h-6 border-b-4 border-r-4 border-[#B9FF66] rounded-br-xl"></span>
                    </div>
                    <p v-if="scanner.usingFallback.value" class="absolute bottom-2 text-[11px] text-[#94A3B8]">{{ $t('Uyumluluk modu') }}</p>
                </template>
            </div>

            <div class="px-4 pb-5 pt-2 space-y-2 bg-[#131722] rounded-t-3xl border-t border-white/10">
                <div v-if="hasScannerError" class="p-2.5 rounded-xl bg-[#FFA0A0]/10 border border-[#FFA0A0]/40">
                    <p class="text-xs font-semibold text-[#FFA0A0]">{{ scannerMessage }}</p>
                    <p class="mt-1 text-[11px] text-[#94A3B8]">{{ $t('Kamerayı kullanamıyorsanız aşağıdan kodu elle yazabilirsiniz.') }}</p>
                    <button
                        type="button"
                        class="mt-2 px-3 py-1.5 rounded-lg bg-white/10 text-[11px] font-bold text-[#B9FF66] hover:bg-white/15"
                        @click="retryScan"
                    >
                        {{ $t('Tekrar dene') }}
                    </button>
                </div>
                <p v-if="notice" class="text-xs font-semibold text-center" :class="noticeOk ? 'text-[#B9FF66]' : 'text-[#FFA0A0]'">{{ notice }}</p>
                <div v-if="found" class="flex items-center justify-between gap-2 p-2.5 rounded-xl bg-white/[0.04] border border-white/10">
                    <div class="min-w-0">
                        <p class="text-sm font-bold text-white truncate">{{ found.name }}</p>
                        <p class="text-[11px] text-[#64748B] font-mono">{{ found.barcode || found.sku || '' }} · {{ formatMoney(found.sale_price || 0, 'TRY') }}</p>
                    </div>
                    <PillButton size="sm" variant="primary" @click="confirm(found)">{{ $t('Ekle') }}</PillButton>
                </div>
                <div class="flex gap-2">
                    <input
                        v-model="manual"
                        type="text"
                        inputmode="text"
                        :placeholder="$t('Elle barkod / kod yazın')"
                        @keyup.enter="lookupManual"
                        class="grow px-4 py-2.5 bg-black/40 border border-white/10 rounded-xl text-white text-sm placeholder-[#64748B] focus:outline-none focus:ring-2 focus:ring-[#B9FF66]"
                    />
                    <PillButton size="sm" variant="ghost" :loading="looking" @click="lookupManual">{{ $t('Bul') }}</PillButton>
                </div>
                <input
                    ref="photoInput"
                    type="file"
                    accept="image/*"
                    capture="environment"
                    class="hidden"
                    @change="scanPhoto"
                    @cancel="onPhotoCancel"
                />
                <button
                    v-if="!preferNativeCapture || useLiveOnIOS"
                    type="button"
                    class="w-full px-3 py-2 rounded-xl bg-white/5 text-[11px] font-bold text-[#B9FF66] hover:bg-white/10"
                    @click="openNativeCamera"
                >
                    {{ $t('Fotoğraf çekip oku') }}
                </button>
                <button
                    v-if="useLiveOnIOS"
                    type="button"
                    class="w-full px-3 py-2 rounded-xl bg-white/5 text-[11px] font-bold text-[#94A3B8] hover:text-white"
                    @click="disableLiveCamera"
                >
                    {{ $t('Fotoğraf yöntemine dön') }}
                </button>
                <p class="pt-1 text-center text-[10px] leading-relaxed text-[#64748B]">
                    {{ $t('Kamera yalnızca barkod okumak için kullanılır; görüntü kaydedilmez veya saklanmaz.') }}
                </p>
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount, nextTick } from 'vue';
import { X, Flashlight, Camera } from 'lucide-vue-next';
import PillButton from './ui/PillButton.vue';
import { useBarcodeScanner, resolveBarcode, isScannerSupported, decodeImage } from '../composables/useBarcodeScanner';
import { formatMoney } from '../utils/format';
import { t } from '../i18n';

const props = defineProps({
    open: { type: Boolean, default: false },
    autoAdd: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'resolve']);

const scanner = useBarcodeScanner();
const videoEl = ref(null);
const photoInput = ref(null);
const manual = ref('');
const found = ref(null);
const notice = ref('');
const noticeOk = ref(true);
const looking = ref(false);

// iOS (standalone PWA dahil) canlı kamera akışı yerine native fotoğraf yakalamayı tercih eder.
// WebKit kullanıcı iznini her soğuk açılışta yeniden sorar; getUserMedia yeşil/turuncu
// gizlilik ışığını yakar. `permissions.query` izin VEREMEZ, yalnızca durumu sorar.
const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
const isStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
const preferNativeCapture = computed(() => isIOS);

// iOS'ta kullanıcı açıkça "Canlı kamerayı kullan" derse akış açılır (Android gibi).
// Tercih cihazda saklanır; varsayılan yöntem fotoğraf çekip okumadır.
const LIVE_IOS_KEY = 'mrc_barcode_ios_live';
const liveCameraOnIOS = ref(readLivePreference());
const useLiveOnIOS = computed(() => isIOS && liveCameraOnIOS.value);

function readLivePreference() {
    try { return localStorage.getItem(LIVE_IOS_KEY) === '1'; } catch { return false; }
}

async function enableLiveCamera() {
    liveCameraOnIOS.value = true;
    try { localStorage.setItem(LIVE_IOS_KEY, '1'); } catch { /* sessiz */ }
    notice.value = '';
    await nextTick();
    if (!videoEl.value) await new Promise((resolve) => window.setTimeout(resolve, 80));
    if (!videoEl.value || !isScannerSupported()) {
        noticeOk.value = false;
        notice.value = t('Kamera bu cihazda açılamıyor; kodu elle yazın.');
        return;
    }
    await scanner.start(videoEl.value, onDetect);
}

function disableLiveCamera() {
    liveCameraOnIOS.value = false;
    try { localStorage.setItem(LIVE_IOS_KEY, '0'); } catch { /* sessiz */ }
    scanner.stop();
}

// Kullanıcı bir kez fotoğraf yöntemiyle başarılı okuttuysa sonraki açılışlarda
// native kamera arayüzünü kendiliğinden aç (her açılışta zorla açılmaz).
const NATIVE_AUTO_KEY = 'mrc_barcode_native_auto';
const nativeAutoOpen = ref(readNativeAutoOpen());

function readNativeAutoOpen() {
    try { return localStorage.getItem(NATIVE_AUTO_KEY) === '1'; } catch { return false; }
}

function rememberNativeUse() {
    nativeAutoOpen.value = true;
    try { localStorage.setItem(NATIVE_AUTO_KEY, '1'); } catch { /* yazılamazsa sessiz geç */ }
}

function openNativeCamera() {
    // iOS yalnızca gerçek kullanıcı dokunuşuyla açılan kamerayı düzgün kapatıyor.
    // Otomatik .click() (watch içinde) kamera ekranını kilitliyordu.
    if (event) event.preventDefault?.();
    const input = photoInput.value;
    if (!input) return;
    input.value = '';
    input.click();
}

function onPhotoCancel() {
    // Kullanıcı native kamerada iptal ettiyse arayüzü de kapat.
    notice.value = '';
    close();
}

// Kamera hata kodları -> kullanıcıya yapılabilir Türkçe açıklama.
// TR'de eksik anahtar anahtarın kendisi olduğu için yeni metinler doğrudan görünür.
const CAMERA_ERROR_MESSAGES = {
    'camera-denied': 'Kamera izni verilmedi. Tarayıcı ayarlarından kamera iznine izin verin veya kodu elle girin.',
    'camera-insecure': 'Kamera yalnız güvenli bağlantıda (HTTPS) çalışır. HTTPS ile açın veya kodu elle girin.',
    'camera-not-found': 'Bu cihazda kullanılabilir kamera bulunamadı. Kamera bağlantısını kontrol edin veya kodu elle girin.',
    'camera-busy': 'Başka bir uygulama kamerayı kullanıyor. Diğer uygulamayı kapatın veya kodu elle girin.',
    'camera-play-failed': 'Kamera görüntüsü başlatılamadı. Tekrar deneyin veya kodu elle girin.',
    'camera-timeout': 'Kamera görüntüsü zamanında gelmedi. Tekrar deneyin veya kodu elle girin.',
    'scanner-fallback-failed': 'Barkod okuyucu başlatılamadı. Tekrar deneyin veya kodu elle girin.',
    'camera-error': 'Kamera açılamadı. Tekrar deneyin veya kodu elle girin.',
};

const hasScannerError = computed(() => Object.prototype.hasOwnProperty.call(CAMERA_ERROR_MESSAGES, scanner.error.value));
const scannerMessage = computed(() => t(
    CAMERA_ERROR_MESSAGES[scanner.error.value] || CAMERA_ERROR_MESSAGES['camera-error'],
));

async function retryScan() {
    notice.value = '';
    // iOS'ta canlı akış hiç açılmadığı için yeniden deneme de fotoğrafa yönlendirir.
    if (preferNativeCapture.value) return;
    if (!isScannerSupported()) return;
    await nextTick();
    // Teleport + v-if nedeniyle video elementi bir sonraki tick'te DOM'a girer.
    if (!videoEl.value) await new Promise((resolve) => window.setTimeout(resolve, 80));
    if (!videoEl.value) return;
    await scanner.start(videoEl.value, onDetect);
}

async function onDetect(code) {
    await lookup(code, true);
}

async function lookup(code, fromCamera = false) {
    looking.value = true;
    notice.value = '';
    try {
        const product = await resolveBarcode(code);
        if (!product) {
            noticeOk.value = false;
            notice.value = fromCamera
                ? t('Ürün bulunamadı.')
                : t('Bu kodda ürün yok.');
            if (!fromCamera) found.value = null;
            return;
        }
        found.value = product;
        noticeOk.value = true;
        notice.value = product.name;
        if (props.autoAdd) {
            emit('resolve', product);
            found.value = null;
            notice.value = '';
        }
    } catch {
        noticeOk.value = false;
        notice.value = t('Liste yüklenemedi.');
    } finally {
        looking.value = false;
    }
}

async function lookupManual() {
    const code = manual.value.trim();
    if (!code) return;
    await lookup(code, false);
    manual.value = '';
}

async function scanPhoto(event) {
    const file = event?.target?.files?.[0];
    if (!file) return;
    notice.value = '';
    looking.value = true;
    try {
        const code = await decodeImage(file);
        if (!code) {
            noticeOk.value = false;
            notice.value = t('Fotoğrafta barkod okunamadı. Elle kod yazabilirsiniz.');
            return;
        }
        // İlk başarılı fotoğraf okutması kullanıcı tercihi olarak kaydedilir.
        rememberNativeUse();
        await lookup(code, true);
    } catch {
        noticeOk.value = false;
        notice.value = t('Fotoğraf okunamadı. Elle kod yazabilirsiniz.');
    } finally {
        looking.value = false;
        if (event?.target) event.target.value = '';
    }
}

function confirm(product) {
    emit('resolve', product);
    found.value = null;
    notice.value = '';
}

// Kapatma isteği "kesin": bir sonraki watch/izin geri çağrısı kamerayı
// yeniden başlatmasın (iOS izin diyaloğu kapanırken start() yarış yapıyordu).
let closing = false;
let openingToken = 0;

async function close() {
    closing = true;
    openingToken += 1;
    scanner.stop();
    emit('close');
}

watch(() => props.open, async (v) => {
    if (!v) {
        closing = true;
        openingToken += 1;
        scanner.stop();
        return;
    }
    closing = false;
    const token = ++openingToken;
    found.value = null;
    notice.value = '';
    manual.value = '';

    // iOS + kullanıcı canlı kamerayı seçtiyse Android gibi akışı başlat.
    if (useLiveOnIOS.value) {
        await nextTick();
        if (closing || token !== openingToken) return;
        if (!videoEl.value) await new Promise((resolve) => window.setTimeout(resolve, 80));
        if (closing || token !== openingToken) return;
        if (!videoEl.value || !isScannerSupported()) {
            noticeOk.value = false;
            notice.value = t('Kamera bu cihazda açılamıyor; kodu elle yazın.');
            return;
        }
        await scanner.start(videoEl.value, onDetect);
        return;
    }

    // iOS varsayılan: canlı stream açılmaz. Native kamera YALNIZCA kullanıcı
    // "Fotoğraf çekip oku" butonuna bastığında açılır (otomatik açma kaldırıldı).
    if (preferNativeCapture.value) {
        return;
    }

    // Teleport içindeki video bir sonraki DOM güncellemesinde oluşur;
    // 'pre' flush ile videoEl-null kalır ve kamera hiç açılmaz.
    await nextTick();
    if (closing || token !== openingToken) return;
    if (!videoEl.value) await new Promise((resolve) => window.setTimeout(resolve, 80));
    if (closing || token !== openingToken) return;
    if (!isScannerSupported()) {
        noticeOk.value = false;
        notice.value = t('Kamera bu cihazda açılamıyor; kodu elle yazın.');
        return;
    }
    if (!videoEl.value) {
        noticeOk.value = false;
        notice.value = t('Kamera görüntüsü hazırlanamadı. Fotoğraf çekip okuyabilir veya kodu elle yazabilirsiniz.');
        return;
    }
    // Hata kodları scanner.error üzerinden reaktif olarak gösterilir (bkz. hasScannerError).
    await scanner.start(videoEl.value, onDetect);
}, { flush: 'post' });

onBeforeUnmount(() => {
    closing = true;
    openingToken += 1;
    scanner.stop();
});

defineExpose({ lookup });
</script>
