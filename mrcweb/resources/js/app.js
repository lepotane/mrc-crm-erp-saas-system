import './bootstrap';
import { createApp, computed } from 'vue';
import { createPinia } from 'pinia';
import router from './router';
import App from './App.vue';
import { t, locale, localeTag } from './i18n';
import { initTheme } from './composables/useTheme';

initTheme();

const app = createApp(App);
const pinia = createPinia();

app.use(pinia);
app.use(router);

// Hafif i18n katmanı: şablonlarda {{ $t('...') }} kullanımı
app.config.globalProperties.$t = t;
app.config.globalProperties.$locale = locale;
app.config.globalProperties.$localeTag = computed(() => localeTag());

app.mount('#app');

// Zoom kilidi: iOS Safari viewport meta'daki user-scalable=no'yu yok sayar.
// İki parmaklı pinch ve çift dokunuşla zoom'u yakalayıp engelle; text input
// alanlarında normal davranış korunur.
(function lockViewportZoom() {
    const isEditable = (target) => target instanceof Element
        && !!target.closest('input, textarea, select, [contenteditable="true"]');

    // Safari / WebKit özel olayı.
    document.addEventListener('gesturestart', (e) => { e.preventDefault(); }, { passive: false });
    document.addEventListener('gesturechange', (e) => { e.preventDefault(); }, { passive: false });

    document.addEventListener('touchmove', (e) => {
        if (e.touches.length > 1 && !isEditable(e.target)) e.preventDefault();
    }, { passive: false });

    let lastTouchEnd = 0;
    document.addEventListener('touchend', (e) => {
        const now = Date.now();
        if (now - lastTouchEnd <= 320 && !isEditable(e.target)) e.preventDefault();
        lastTouchEnd = now;
    }, { passive: false });

    // Yatay kaydırmada adres çubuğunun geri gelmesiyle ölçek değişmesin.
    window.addEventListener('resize', () => {
        if (window.visualViewport && window.visualViewport.scale > 1.01) {
            window.visualViewport.scale = 1;
        }
    });
})();

// PWA: service worker yalnızca HTTPS/Localhost'ta kaydedilir.
// API verileri önbelleğe alınmaz (bkz. public/sw.js).
if ('serviceWorker' in navigator && (location.protocol === 'https:' || ['localhost', '127.0.0.1'].includes(location.hostname))) {
    window.addEventListener('load', () => {
        // Sürümlü URL Cloudflare önbelleğini aşar; update() yeni worker'ı çeker.
        navigator.serviceWorker.register('/sw.js?v=5', { scope: '/' })
            .then(async (registration) => {
                await registration.update();
                if (registration.waiting) {
                    registration.waiting.postMessage({ type: 'SKIP_WAITING' });
                }
                // Yeni worker devraldığında bir kez yenile → eski arayüz kalmasın.
                navigator.serviceWorker.addEventListener('controllerchange', () => {
                    if (!window.__mrcSwReloaded) {
                        window.__mrcSwReloaded = true;
                        window.location.reload();
                    }
                });
            })
            .catch(() => {
                // PWA olmadan da uygulama normal çalışır.
            });
    });
}
