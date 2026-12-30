<template>
    <div v-if="open" class="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-black/70 backdrop-blur-xs" @click.self="close">
        <div class="bg-[#212738] border border-white/15 rounded-3xl p-6 sm:p-8 max-w-lg w-full shadow-[0_20px_50px_rgba(0,0,0,0.8)] space-y-5 max-h-[92vh] overflow-y-auto">
            <div class="flex items-center justify-between">
                <div>
                    <h3 class="text-lg font-bold text-white">{{ $t(title) }}</h3>
                    <p class="text-xs text-[#94A3B8] mt-0.5">{{ $t('Örnek Excel\'i indirip doldurun, sonra dosyayı yükleyin.') }}</p>
                </div>
                <button type="button" @click="close" class="p-2 rounded-full text-[#94A3B8] hover:text-white hover:bg-white/10 transition-colors cursor-pointer">
                    <X class="w-5 h-5" />
                </button>
            </div>

            <div v-if="errorMessage" class="p-3 rounded-xl bg-[#C55050]/15 border border-[#C55050]/30 text-[#FFA0A0] text-xs font-semibold">
                {{ errorMessage }}
            </div>

            <!-- Adım 1: şablon -->
            <div class="p-4 bg-[#131722] rounded-2xl border border-white/10 space-y-2">
                <p class="text-sm font-bold text-white">1. {{ $t('Örnek Excel dosyasını indir') }}</p>
                <p class="text-xs text-[#94A3B8] leading-relaxed">{{ $t(description) }}</p>
                <PillButton type="button" variant="secondary" size="sm" :loading="templateLoading" @click="downloadTemplate">
                    <Download class="w-4 h-4" /> {{ $t('Örnek Excel\'i İndir (.xlsx)') }}
                </PillButton>
            </div>

            <!-- Adım 2: dosya seç -->
            <div class="p-4 bg-[#131722] rounded-2xl border border-white/10 space-y-3">
                <p class="text-sm font-bold text-white">2. {{ $t('Doldurduğunuz dosyayı yükleyin') }}</p>
                <label
                    class="flex flex-col items-center justify-center gap-2 p-6 rounded-xl border-2 border-dashed cursor-pointer transition-colors"
                    :class="selectedFile ? 'border-[#B9FF66]/50 bg-[#B9FF66]/10' : 'border-white/15 hover:border-white/35'"
                >
                    <Upload class="w-6 h-6 text-[#8CD5F4]" />
                    <span class="text-xs text-[#94A3B8] text-center">
                        {{ selectedFile ? selectedFile.name : $t('Dosya seçmek için tıklayın (.xlsx veya .csv)') }}
                    </span>
                    <span v-if="selectedFile" class="text-[11px] text-[#64748B]">{{ formatFileSize(selectedFile.size) }}</span>
                    <input ref="fileInput" type="file" accept=".xlsx,.csv" class="hidden" @change="onFileChange" />
                </label>
                <p class="text-[11px] text-[#64748B] leading-relaxed">
                    {{ $t('En fazla 5000 satır. Aynı stok kodu / vergi numarası varsa kayıt güncellenir; hatalı satırlar atlanıp raporda gösterilir.') }}
                </p>
            </div>

            <!-- Sonuç -->
            <div v-if="result" class="p-4 bg-[#131722] rounded-2xl border border-white/10 space-y-3">
                <p class="text-sm font-bold text-white flex items-center gap-2">
                    <Check class="w-4 h-4 text-[#B9FF66]" /> {{ $t('Toplu ekleme tamamlandı') }}
                </p>
                <div class="grid grid-cols-3 gap-2 text-center">
                    <div class="p-2.5 rounded-xl bg-[#B9FF66]/10 border border-[#B9FF66]/25">
                        <p class="text-lg font-black text-[#B9FF66]">{{ result.created ?? 0 }}</p>
                        <p class="text-[10px] uppercase tracking-wide text-[#94A3B8]">{{ $t('Yeni') }}</p>
                    </div>
                    <div class="p-2.5 rounded-xl bg-[#8CD5F4]/10 border border-[#8CD5F4]/25">
                        <p class="text-lg font-black text-[#8CD5F4]">{{ result.updated ?? 0 }}</p>
                        <p class="text-[10px] uppercase tracking-wide text-[#94A3B8]">{{ $t('Güncellenen') }}</p>
                    </div>
                    <div class="p-2.5 rounded-xl bg-[#C55050]/10 border border-[#C55050]/25">
                        <p class="text-lg font-black text-[#FFA0A0]">{{ result.failed ?? 0 }}</p>
                        <p class="text-[10px] uppercase tracking-wide text-[#94A3B8]">{{ $t('Hatalı') }}</p>
                    </div>
                </div>
                <div v-if="result.errors && result.errors.length" class="max-h-40 overflow-y-auto space-y-1.5 pr-1">
                    <p v-for="(err, i) in result.errors" :key="i" class="text-xs text-[#FFA0A0] bg-[#C55050]/10 border border-[#C55050]/20 rounded-lg px-2.5 py-1.5">
                        {{ $t('Satır') }} {{ err.row }}: {{ err.message }}
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-2 border-t border-white/[0.08]">
                <PillButton type="button" variant="ghost" size="md" :disabled="uploading" @click="close">{{ $t('Vazgeç') }}</PillButton>
                <PillButton v-if="!result" type="button" variant="primary" size="md" :loading="uploading" :disabled="!selectedFile" @click="upload">
                    <Upload class="w-4 h-4" /> {{ $t('Toplu Ekle') }}
                </PillButton>
                <PillButton v-else type="button" variant="primary" size="md" @click="close">{{ $t('Kapat') }}</PillButton>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, watch } from 'vue';
import PillButton from '../ui/PillButton.vue';
import client from '../../api/client';
import { t } from '../../i18n';
import { Check, Download, Upload, X } from 'lucide-vue-next';

const props = defineProps({
    open: { type: Boolean, default: false },
    // 'products' | 'parties'
    kind: { type: String, required: true },
    title: { type: String, required: true },
    description: { type: String, default: '' },
});

const emit = defineEmits(['close', 'done']);

const fileInput = ref(null);
const selectedFile = ref(null);
const uploading = ref(false);
const templateLoading = ref(false);
const errorMessage = ref('');
const result = ref(null);

watch(() => props.open, (isOpen) => {
    if (isOpen) {
        selectedFile.value = null;
        uploading.value = false;
        templateLoading.value = false;
        errorMessage.value = '';
        result.value = null;
        if (fileInput.value) fileInput.value.value = '';
    }
});

function close() {
    if (uploading.value) return;
    emit('close');
    if (result.value && (result.value.created > 0 || result.value.updated > 0)) {
        emit('done');
    }
}

function onFileChange(event) {
    errorMessage.value = '';
    result.value = null;
    const file = event.target.files?.[0] || null;
    selectedFile.value = file;
    if (file && !/\.(xlsx|csv)$/i.test(file.name)) {
        errorMessage.value = t('Yalnızca .xlsx veya .csv dosyası yüklenebilir.');
        selectedFile.value = null;
        event.target.value = '';
    }
}

function formatFileSize(bytes) {
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`;
    return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
}

async function downloadTemplate() {
    templateLoading.value = true;
    errorMessage.value = '';
    try {
        const res = await client.get(`/imports/${props.kind}/template`, { responseType: 'blob' });
        const url = URL.createObjectURL(new Blob([res.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }));
        const link = document.createElement('a');
        link.href = url;
        link.download = props.kind === 'products' ? 'urun-toplu-ekleme-sablonu.xlsx' : 'cari-toplu-ekleme-sablonu.xlsx';
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    } catch (err) {
        errorMessage.value = err.response?.data?.message || t('Örnek dosya indirilemedi.');
    } finally {
        templateLoading.value = false;
    }
}

async function upload() {
    if (!selectedFile.value || uploading.value) return;
    uploading.value = true;
    errorMessage.value = '';
    try {
        const form = new FormData();
        form.append('file', selectedFile.value);
        const res = await client.post(`/imports/${props.kind}`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        result.value = res.data?.data || res.data;
    } catch (err) {
        if (err.response?.status === 422 && err.response.data?.errors?.file) {
            const fileErrors = err.response.data.errors.file;
            errorMessage.value = Array.isArray(fileErrors) ? fileErrors[0] : fileErrors;
        } else {
            errorMessage.value = err.response?.data?.message || t('Toplu ekleme yapılamadı.');
        }
    } finally {
        uploading.value = false;
    }
}
</script>
