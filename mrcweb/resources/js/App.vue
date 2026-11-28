<template>
    <RouterView />

    <!-- EKRAN KİLİDİ: oturum öldürülmez, yalnızca arayüz kilitlenir.
         z-[100] ile tüm banner/modal/prompt'lerin üstündedir; kapatma düğmesi
         YOKTUR (kullanıcı PIN veya hesap şifresiyle açmak zorundadır). -->
    <div
        v-if="locked"
        class="fixed inset-0 z-[100] flex items-center justify-center bg-[#0B0E17]/95 backdrop-blur-xl px-4"
        role="dialog"
        aria-modal="true"
    >
        <form
            class="w-full max-w-sm rounded-2xl bg-[#131722] border border-white/10 shadow-[0_30px_90px_rgba(0,0,0,0.8)] p-6 sm:p-8 space-y-4"
            @submit.prevent="submitUnlock"
        >
            <div class="flex items-center gap-3">
                <div class="w-11 h-11 rounded-xl bg-[#B9FF66]/15 text-[#B9FF66] flex items-center justify-center shrink-0">
                    <LockKeyhole class="w-5 h-5" />
                </div>
                <div class="min-w-0">
                    <h2 class="text-lg font-black text-white tracking-tight">{{ $t('Ekran kilitli') }}</h2>
                    <p class="text-xs text-[#94A3B8]">
                        {{ $t('Oturumunuz güvende. Devam etmek için PIN veya hesap şifrenizi girin.') }}
                    </p>
                </div>
            </div>

            <p v-if="remaining > 0" class="text-xs font-bold text-[#FFAE7C]">
                {{ $t('Çok fazla yanlış deneme. :count saniye sonra tekrar deneyin.', { count: remaining }) }}
            </p>
            <p v-if="unlockError" class="text-xs font-semibold text-[#FFA0A0]">{{ unlockError }}</p>

            <label class="block">
                <span class="text-[11px] font-bold text-[#94A3B8]">
                    {{ usePassword ? $t('Hesap şifreniz') : $t('PIN kodunuz') }}
                </span>
                <input
                    v-model="lockSecret"
                    type="password"
                    autocomplete="current-password"
                    :placeholder="usePassword ? '••••••••' : '••••••'"
                    :disabled="remaining > 0 || unlocking"
                    class="mt-1 w-full px-3 py-2.5 bg-[#0F1420] border border-white/10 rounded-xl text-sm text-white tracking-[0.2em] text-center focus:outline-none focus:ring-2 focus:ring-[#B9FF66] disabled:opacity-50"
                />
            </label>

            <button
                type="submit"
                :disabled="remaining > 0 || unlocking || !lockSecret"
                class="w-full py-2.5 rounded-xl bg-[#B9FF66] text-[#131722] text-sm font-black hover:bg-[#a6f050] disabled:opacity-50 cursor-pointer"
            >
                {{ unlocking ? $t('Açılıyor...') : $t('Kilidi aç') }}
            </button>
            <button
                type="button"
                class="w-full py-1 text-xs font-bold text-[#94A3B8] hover:text-white cursor-pointer"
                @click="usePassword = !usePassword; lockSecret = ''; unlockError = ''"
            >
                {{ usePassword ? $t('PIN ile aç') : $t('Şifremle aç') }}
            </button>
        </form>
    </div>

    <!-- Bağlantı durumu: çevrimdışıyken uyarı, geri gelince bekleyen taslaklar -->
    <div
        v-if="!isOnline"
        class="fixed inset-x-0 top-0 z-[70] bg-[#C55050]/95 backdrop-blur-md text-white px-4 py-2.5 flex items-center justify-center gap-3 shadow-lg"
    >
        <WifiOff class="w-4 h-4 shrink-0" />
        <span class="text-xs sm:text-sm font-bold text-center">
            {{ $t('Çevrimdışısınız. Değişiklikler taslak olarak kaydedilir.') }}
        </span>
        <button
            type="button"
            class="shrink-0 px-3 py-1 rounded-full bg-white/15 hover:bg-white/25 text-[11px] font-black"
            @click="draftsOpen = true"
        >
            {{ $t('Taslaklar') }}
        </button>
    </div>
    <div
        v-else-if="drafts.length && !onlineBannerDismissed"
        class="fixed inset-x-0 top-0 z-[70] bg-[#B9FF66]/95 text-[#131722] px-4 py-2.5 flex items-center justify-center gap-3 shadow-lg"
    >
        <Wifi class="w-4 h-4 shrink-0" />
        <span class="text-xs sm:text-sm font-bold text-center">
            {{ $t('Bağlantı geri geldi. :count taslak bekliyor.', { count: drafts.length }) }}
        </span>
        <button
            type="button"
            class="shrink-0 px-3 py-1 rounded-full bg-[#131722] text-[#B9FF66] text-[11px] font-black"
            @click="draftsOpen = true"
        >
            {{ $t('Yeniden dene') }}
        </button>
        <button
            type="button"
            class="shrink-0 p-1 rounded-full hover:bg-black/10"
            :title="$t('Kapat')"
            @click="onlineBannerDismissed = true"
        >
            <X class="w-3.5 h-3.5" />
        </button>
    </div>

    <!-- İlk girişte bildirim izni: TAM EKRAN DEĞİL, üstte küçük banner.
         Arkadaki sayfanın tıklamalarını ASLA engellemez. -->
    <div
        v-if="showNotifyPrompt"
        class="fixed top-20 left-1/2 -translate-x-1/2 z-[60] w-[min(26rem,calc(100vw-2rem))] rounded-2xl bg-[#212738] border border-white/15 shadow-[0_20px_50px_rgba(0,0,0,0.6)] p-4"
    >
        <div class="flex items-start gap-3">
            <div class="w-9 h-9 rounded-xl bg-[#B9FF66]/15 text-[#B9FF66] flex items-center justify-center shrink-0">
                <BellRing class="w-4 h-4" />
            </div>
            <div class="min-w-0 flex-1">
                <p class="text-xs font-black text-white leading-snug">
                    {{ $t('Bildirimleri açmak ister misiniz?') }}
                </p>
                <div class="flex gap-2 mt-2.5">
                    <button
                        type="button"
                        class="px-3 py-1.5 rounded-full bg-[#B9FF66] text-[#131722] text-[11px] font-black hover:bg-[#a6f050] cursor-pointer"
                        @click="allowNotifications"
                    >
                        {{ $t('İzin ver') }}
                    </button>
                    <button
                        type="button"
                        class="px-3 py-1.5 rounded-full bg-white/5 text-[#94A3B8] text-[11px] font-bold hover:text-white hover:bg-white/10 cursor-pointer"
                        @click="skipNotifications"
                    >
                        {{ $t('Şimdi değil') }}
                    </button>
                </div>
            </div>
            <button type="button" class="p-1 text-[#64748B] hover:text-white cursor-pointer" :title="$t('Kapat')" @click="skipNotifications">
                <X class="w-4 h-4" />
            </button>
        </div>
    </div>

    <!-- PWA kontrolleri sağ altta yüzen olarak DURMAZ; Ayarlar > Uygulama
         sekmesinden yönetilir. Ekranda sabit bir düğme/kart kalmaz. -->

    <OfflineDraftsModal
        :open="draftsOpen"
        :drafts="drafts"
        @close="draftsOpen = false"
        @remove="deleteDraft"
    />
</template>

<script setup>
import { ref, provide, watch, onMounted, onUnmounted } from 'vue';
import { RouterView } from 'vue-router';
import { WifiOff, Wifi, X, BellRing, LockKeyhole } from 'lucide-vue-next';
import { useScreenLock } from './composables/useScreenLock';
import client from './api/client';
import router from './router';
import { useAuthStore } from './stores/auth';
import { t } from './i18n';
import OfflineDraftsModal from './components/pwa/OfflineDraftsModal.vue';
import {
    usePwa,
    isOnline,
    requestNotifyPermission,
    getNotifyPermission,
    notify,
    hasSeenNotifyPrompt,
    markNotifyPromptSeen,
    loadDrafts,
    removeDraft,
    setPwaScope,
    clearPwaScope,
} from './composables/usePwa';

// online/offline + beforeinstallprompt dinleyicilerini bir kez kurar.
usePwa();

const authStore = useAuthStore();

// Ekran kilidi katmanı: oturum korunur, yalnızca arayüz engellenir.
const {
    locked,
    remaining,
    error: unlockError,
    start: startScreenLock,
    stop: stopScreenLock,
    unlock: unlockScreen,
    lockNow,
    refreshSettings,
} = useScreenLock();
const lockSecret = ref('');
const usePassword = ref(false);
const unlocking = ref(false);

async function submitUnlock() {
    if (unlocking.value || !lockSecret.value) return;
    unlocking.value = true;
    try {
        const result = await unlockScreen(lockSecret.value);
        if (result.ok) {
            lockSecret.value = '';
            usePassword.value = false;
        }
    } finally {
        unlocking.value = false;
    }
}

const drafts = ref([]);
const draftsOpen = ref(false);
const showNotifyPrompt = ref(false);
// Reaktif izin durumu: izin verildikten sonra sağ alttaki chip anında kaybolur.
const notifyPermission = ref(getNotifyPermission());
const onlineBannerDismissed = ref(false);

function refreshDrafts() {
    drafts.value = loadDrafts();
}

function deleteDraft(draft) {
    removeDraft(draft?.id);
    refreshDrafts();
}

/**
 * Modalın inject ettiği yeniden deneme geri çağrısı.
 * Taslak, üreten sayfa tarafından { endpoint, method, payload, route } bilgisiyle
 * kaydedilmişse axios istemcisiyle tekrar gönderilir; aksi halde kullanıcı
 * mevcut ilgili rotaya yönlendirilir ve taslak elle tamamlanır.
 */
async function retryDraft(draft) {
    if (!isOnline.value) {
        return { ok: false, message: t('Bağlantı geri gelene kadar bekleyin.') };
    }

    const meta = draft?.data || {};
    const endpoint = meta.endpoint || meta.url;
    if (!endpoint) {
        const target = typeof meta.route === 'string' && meta.route.startsWith('/') ? meta.route : '/urunler';
        await router.push(target);
        return {
            ok: true,
            message: t('Taslak için kayıtlı gönderim adresi yok; ilgili sayfaya yönlendirildiniz.'),
        };
    }

    try {
        const body = Object.prototype.hasOwnProperty.call(meta, 'payload') ? meta.payload : meta;
        await client.request({
            method: meta.method || 'post',
            url: endpoint,
            data: body,
        });
        removeDraft(draft.id);
        refreshDrafts();
        return { ok: true, message: t('Taslak gönderildi.') };
    } catch {
        return { ok: false, message: t('Taslak gönderilemedi.') };
    }
}

provide('pwaRetryDraft', retryDraft);

function syncScope() {
    if (authStore.token && (authStore.company || authStore.user)) {
        setPwaScope({
            companyId: authStore.company?.id,
            userId: authStore.user?.id,
        });
    } else if (!authStore.token) {
        clearPwaScope();
    }
    refreshDrafts();
}

async function allowNotifications() {
    // Önce kapat: izin isteği bazı tarayıcılarda (PWA standalone) yavaş veya
    // sessiz yanıt verir; buton donmuş görünmesin.
    showNotifyPrompt.value = false;
    markNotifyPromptSeen();
    try {
        await requestNotifyPermission();
        notifyPermission.value = getNotifyPermission();
    } catch { /* sessiz */ }
}

function skipNotifications() {
    markNotifyPromptSeen();
    showNotifyPrompt.value = false;
}

// GERÇEK WEB PUSH DEĞİL: yalnızca yerel uyarı. Sunucudan push almak için
// VAPID anahtarları + PushManager.subscribe() + abonelik endpoint'i gerekir.
const HEALTH_POLL_MS = 60_000;
let healthTimer = 0;
let notifyPromptTimer = 0;
let lastHealthFingerprint = '';

async function pollIntegrationHealth() {
    if (!isOnline.value || !authStore.token) return;
    try {
        const { data } = await client.get('/integrations/health');
        const channels = Object.values(data?.data || {});
        const failing = channels.filter((item) => item && (Number(item.failed_count) > 0 || item.last_error));
        const fingerprint = failing
            .map((item) => `${item.channel || '?'}|${Number(item.failed_count) || 0}|${item.last_error || ''}`)
            .join('||');

        if (failing.length && fingerprint !== lastHealthFingerprint) {
            const first = failing[0];
            notify(
                t('Entegrasyon hatası'),
                t(':channel entegrasyonunda senkronizasyon hatası.', {
                    channel: first.channel || t('Bilinmeyen kanal'),
                }),
                { tag: 'mrc-integration-health' },
            );
        }
        lastHealthFingerprint = fingerprint;
    } catch {
        // Endpoint yalnızca Admin kullanıcılara açık; diğerlerinde 403 gelir.
        // Ağ hatası/oturum kapalı olması da sessizce yoksayılır.
    }
}

watch(
    () => [authStore.token, authStore.company?.id, authStore.user?.id],
    ([token], [previousToken] = []) => {
        syncScope();
        if (!token) return;
        // Token yeni geldiyse (giriş/oturum değişimi) kilit anında devreye girer.
        if (token !== previousToken) lockNow();
        // Firma/kullanıcı değişince de sunucu ayarları yenilenir; hata durumunda
        // composable son bilinen değeri korur.
        refreshSettings();
    },
);

watch(isOnline, (online) => {
    if (!online) onlineBannerDismissed.value = false;
});

onMounted(() => {
    startScreenLock();
    syncScope();
    notifyPermission.value = getNotifyPermission();
    if (authStore.token && !hasSeenNotifyPrompt() && notifyPermission.value === 'default') {
        showNotifyPrompt.value = true;
        // Kullanıcı geçmezse banner kendiliğinden kaybolur; sayfayı engellemez.
        notifyPromptTimer = window.setTimeout(() => { showNotifyPrompt.value = false; }, 12000);
    } else if (notifyPermission.value === 'granted' || notifyPermission.value === 'denied') {
        // Kullanıcı tarayıcıdan izin vermiş/reddetmişse bir daha sorma.
        markNotifyPromptSeen();
    }
    healthTimer = window.setInterval(pollIntegrationHealth, HEALTH_POLL_MS);
});

onUnmounted(() => {
    stopScreenLock();
    if (healthTimer) window.clearInterval(healthTimer);
    if (notifyPromptTimer) window.clearTimeout(notifyPromptTimer);
});
</script>
