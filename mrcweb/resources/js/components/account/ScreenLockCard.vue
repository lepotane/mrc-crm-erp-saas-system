<!-- Kullanıcı bazlı ekran kilidi: firma ayarı değildir, herkes kendi oturumunu korur. -->
<template>
    <Card rounded="2xl" padding="lg">
        <div class="flex items-center justify-between pb-4 border-b border-white/[0.08] mb-6">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-xl bg-[#131722] border border-white/10 flex items-center justify-center text-[#B9FF66]">
                    <LockKeyhole class="w-5 h-5" />
                </div>
                <div>
                    <h2 class="text-lg font-bold text-white tracking-tight">{{ $t('Ekran Kilidi') }}</h2>
                    <p class="text-xs text-[#94A3B8]">
                        {{ $t('Boşta kalan oturumu otomatik kilitler; PIN veya hesap şifrenle aç.') }}
                    </p>
                </div>
            </div>
            <StatusPill v-if="!loading" :color="enabled ? 'lime' : 'neutral'" :dot="false">
                {{ enabled ? $t('Etkin') : $t('Kapalı') }}
            </StatusPill>
        </div>

        <div v-if="loading" class="h-16 bg-[#131722]/60 rounded-xl animate-pulse"></div>

        <template v-else>
            <p v-if="error" class="mb-3 text-xs font-semibold text-[#FFA0A0]">{{ error }}</p>
            <p v-if="notice" class="mb-3 text-xs font-semibold text-[#B9FF66]">{{ notice }}</p>

            <div class="flex flex-wrap items-center gap-2">
                <PillButton size="sm" :variant="enabled ? 'secondary' : 'primary'" :loading="saving" @click="toggleEnabled">
                    {{ enabled ? $t('Ekran kilidini kapat') : $t('Ekran kilidini aç') }}
                </PillButton>
                <PillButton size="sm" variant="ghost" :disabled="!enabled" @click="lockNow">
                    {{ $t('Şimdi kilitle') }}
                </PillButton>
                <span class="text-[11px] text-[#64748B]">{{ $t('Kısayol: Ctrl/Cmd + Shift + L') }}</span>
            </div>

            <p v-if="justEnabledWithDefault" class="mt-3 text-[11px] text-[#FFAE7C]">
                {{ $t('Varsayılan PIN 123456 atandı. Güvenlik için hemen değiştirin.') }}
            </p>

            <!-- BOŞTA KALMA SÜRESİ -->
            <div class="mt-5 max-w-xs">
                <label class="block text-[11px] font-bold text-[#94A3B8] mb-1.5">
                    {{ $t('Otomatik kilitleme süresi') }}
                </label>
                <select
                    v-model.number="timeoutDraft"
                    :disabled="saving"
                    class="w-full px-3 py-2 bg-[#0F1420] border border-white/10 rounded-xl text-sm text-white focus:outline-none focus:ring-2 focus:ring-[#B9FF66]"
                    @change="saveTimeout"
                >
                    <option v-for="opt in timeoutOptions" :key="opt.value" :value="opt.value">
                        {{ $t(opt.label) }}
                    </option>
                </select>
            </div>

            <!-- PIN DEĞİŞTİRME: hesap şifresiyle onay -->
            <div class="mt-5 pt-4 border-t border-white/[0.08]">
                <PillButton v-if="!changingPin" size="sm" variant="ghost" @click="changingPin = true; pinForm.pin = ''; pinForm.current_password = ''">
                    {{ hasPin ? $t('PIN değiştir') : $t('PIN belirle') }}
                </PillButton>
                <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="savePin">
                    <label class="block">
                        <span class="text-[11px] font-bold text-[#94A3B8]">{{ $t('Yeni PIN (4-8 rakam)') }}</span>
                        <input
                            v-model="pinForm.pin"
                            type="password"
                            inputmode="numeric"
                            maxlength="8"
                            placeholder="••••••"
                            class="mt-1 w-36 px-3 py-2 bg-[#0F1420] border border-white/10 rounded-xl text-sm text-white text-center tracking-[0.2em] focus:outline-none focus:ring-2 focus:ring-[#B9FF66]"
                        />
                    </label>
                    <label class="block">
                        <span class="text-[11px] font-bold text-[#94A3B8]">{{ $t('Hesap şifreniz') }}</span>
                        <input
                            v-model="pinForm.current_password"
                            type="password"
                            autocomplete="current-password"
                            placeholder="••••••••"
                            class="mt-1 w-48 px-3 py-2 bg-[#0F1420] border border-white/10 rounded-xl text-sm text-white focus:outline-none focus:ring-2 focus:ring-[#B9FF66]"
                        />
                    </label>
                    <PillButton size="sm" :loading="saving" type="submit">
                        {{ $t('Kaydet') }}
                    </PillButton>
                    <PillButton size="sm" variant="ghost" type="button" @click="changingPin = false">
                        {{ $t('Vazgeç') }}
                    </PillButton>
                </form>
            </div>
        </template>
    </Card>
</template>

<script setup>
import { ref, reactive, onMounted } from 'vue';
import { LockKeyhole } from 'lucide-vue-next';
import Card from '../ui/Card.vue';
import PillButton from '../ui/PillButton.vue';
import StatusPill from '../ui/StatusPill.vue';
import client from '../../api/client';
import { t } from '../../i18n';
import { useScreenLock } from '../../composables/useScreenLock';

// App.vue katmanıyla aynı reaktif durumu paylaşır.
const {
    enabled,
    hasPin,
    applySettings,
    lockNow,
    refreshSettings,
} = useScreenLock();

const loading = ref(true);
const saving = ref(false);
const error = ref('');
const notice = ref('');
const changingPin = ref(false);
const justEnabledWithDefault = ref(false);
const timeoutDraft = ref(15);
const pinForm = reactive({ pin: '', current_password: '' });

const timeoutOptions = [
    { value: 1, label: '1 dakika' },
    { value: 5, label: '5 dakika' },
    { value: 15, label: '15 dakika' },
    { value: 30, label: '30 dakika' },
    { value: 60, label: '60 dakika' },
];

function fail(err, fallback) {
    const bag = err.response?.data?.errors || {};
    error.value = Object.values(bag).flat()[0]
        || err.response?.data?.message
        || fallback;
    notice.value = '';
}

async function refresh() {
    loading.value = true;
    error.value = '';
    const data = await refreshSettings();
    if (data) {
        timeoutDraft.value = Number(data.timeout_minutes) || 15;
    } else {
        error.value = t('Ekran kilidi durumu yüklenemedi.');
    }
    loading.value = false;
}

async function patch(payload, successMessage) {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await client.patch('/me/screen-lock', payload);
        const data = res.data?.data ?? res.data;
        applySettings(data);
        if (data?.timeout_minutes) timeoutDraft.value = Number(data.timeout_minutes);
        notice.value = successMessage || '';
        return data;
    } catch (err) {
        fail(err, t('Ekran kilidi ayarları güncellenemedi.'));
        return null;
    } finally {
        saving.value = false;
    }
}

async function toggleEnabled() {
    const next = !enabled.value;
    const hadPin = hasPin.value;
    const data = await patch(
        { enabled: next },
        next ? t('Ekran kilidi açıldı.') : t('Ekran kilidi kapatıldı.'),
    );
    // Varsayılan PIN yalnızca hiç PIN yokken ve özel PIN verilmediyse atanır.
    justEnabledWithDefault.value = !!data && next && !hadPin && !!data.has_pin;
}

async function saveTimeout() {
    const value = Number(timeoutDraft.value);
    if (![1, 5, 15, 30, 60].includes(value)) return;
    await patch({ timeout_minutes: value }, '');
}

async function savePin() {
    if (saving.value || !pinForm.pin || !pinForm.current_password) return;
    const data = await patch(
        { pin: pinForm.pin, current_password: pinForm.current_password },
        t('PIN güncellendi.'),
    );
    if (data) {
        changingPin.value = false;
        justEnabledWithDefault.value = false;
        pinForm.pin = '';
        pinForm.current_password = '';
    }
}

onMounted(refresh);
defineExpose({ refresh });
</script>
