<!--
    Hızlı satış — POS . Mobil öncelikli: ürün ara/barkodla ekle, sepet,
    indirim, ödeme yöntemi, para üstü. "Satışı Bitir" → ONAYLANMIŞ satış fişi
    (sales_order) + stok çıkışı + isteğe bağlı tahsilat; fatura/fiş YOK.
    "Tahsilat al" ayrı bir işlemdir; "Faturalandır" resmîleştirmedir (yeni
    stok/tahsilat olmadan fatura açılır). Fiş yazdırma/paylaşma yalnızca
    resmîleştirilmiş belgede kullanılabilir.
-->
<template>
    <div class="space-y-4 select-none max-w-3xl mx-auto pb-12">
        <div class="flex items-center justify-between gap-4">
            <div>
                <div class="flex items-center gap-2 text-xs text-[#94A3B8] mb-1">
                    <router-link to="/" class="hover:text-white transition-colors">{{ $t('Dashboard') }}</router-link>
                    <span>/</span>
                    <span class="text-white font-medium">{{ $t('Hızlı Satış') }}</span>
                </div>
                <h1 class="text-2xl sm:text-3xl font-black text-white tracking-tight">{{ $t('Hızlı Satış') }}</h1>
            </div>
            <StatusPill color="lime" :dot="true">POS</StatusPill>
        </div>

        <div v-if="error" class="flex items-center gap-3 p-4 rounded-2xl bg-[#C55050]/15 border border-[#C55050]/40 text-[#FFA0A0]">
            <AlertCircle class="w-5 h-5 shrink-0" />
            <span class="text-sm font-semibold">{{ error }}</span>
        </div>

        <!-- Müşteri + ürün arama -->
        <Card rounded="2xl" padding="md">
            <label class="block text-xs font-semibold text-[#94A3B8] tracking-wide mb-1.5">{{ $t('Müşteri') }}</label>
            <div ref="partyBox" class="mb-3">
                <div class="relative">
                    <Search class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-[#64748B]" />
                    <input
                        v-model="partyQuery"
                        type="text"
                        :placeholder="$t('Ad, kod veya telefon ile ara...')"
                        @input="onPartyInput"
                        @focus="openPartyDropdown"
                        @keydown.esc="partyDropdownOpen = false"
                        @keydown.down.prevent="movePartyActive(1)"
                        @keydown.up.prevent="movePartyActive(-1)"
                        @keydown.enter.prevent="pickFirstParty"
                        class="w-full pl-9 pr-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm placeholder-[#64748B] focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all"
                    />
                    <div
                        v-if="partyDropdownOpen && partyResults.length"
                        class="absolute z-30 left-0 right-0 top-full mt-1 max-h-60 overflow-y-auto rounded-xl bg-[#131722] border border-white/10 shadow-xl shadow-black/40"
                    >
                        <button
                            v-for="(c, i) in partyResults"
                            :key="c.id"
                            type="button"
                            @click="selectParty(c)"
                            :class="i === partyActiveIndex ? 'bg-white/[0.06]' : ''"
                            class="w-full flex items-start gap-2 p-2.5 text-left hover:bg-white/[0.04] transition-colors border-b border-white/[0.05] last:border-0"
                        >
                            <span class="mt-0.5 shrink-0 text-[#B9FF66]"><User class="w-4 h-4" /></span>
                            <span class="min-w-0">
                                <b class="text-white text-sm truncate block">{{ c.name }}</b>
                                <span class="text-[11px] text-[#64748B]">{{ partySecondary(c) }}</span>
                            </span>
                        </button>
                    </div>
                </div>
                <router-link to="/musteriler" class="inline-flex items-center gap-1 mt-1.5 text-[11px] font-semibold text-[#B9FF66] hover:text-white transition-colors">
                    <Plus class="w-3.5 h-3.5" /> {{ $t('Yeni Cari') }}
                </router-link>
            </div>
            <label class="block text-xs font-semibold text-[#94A3B8] tracking-wide mb-1.5">{{ $t('Ürün ara / barkod okut') }}</label>
            <div class="flex gap-2">
                <input
                    v-model="query"
                    type="text"
                    :placeholder="$t('Ad, kod veya barkod yazın')"
                    @input="searchProducts"
                    @keyup.enter="addFirst"
                    class="grow px-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm placeholder-[#64748B] focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all"
                />
                <button
                    type="button"
                    @click="scanOpen = true"
                    class="shrink-0 w-[46px] rounded-xl bg-[#B9FF66] text-[#131722] flex items-center justify-center shadow-[0_0_16px_rgba(185,255,102,0.35)]"
                    :title="$t('Kamerayla tara')"
                >
                    <ScanBarcode class="w-5 h-5" />
                </button>
            </div>
            <div v-if="results.length" class="mt-2 space-y-1.5 max-h-56 overflow-y-auto">
                <button
                    v-for="p in results"
                    :key="p.id"
                    type="button"
                    @click="addLine(p)"
                    class="w-full flex items-center justify-between gap-2 p-2.5 rounded-xl bg-[#131722]/70 border border-white/10 hover:bg-white/[0.04] transition-colors text-left"
                >
                    <span class="min-w-0"><b class="text-white text-sm truncate block">{{ p.name }}</b>
                    <span class="text-[11px] text-[#64748B]">{{ p.barcode || p.sku || '' }}</span></span>
                    <span class="shrink-0 text-sm font-bold text-[#B9FF66]">{{ formatMoney(posFiyat(p), posCcy) }}</span>
                </button>
            </div>
        </Card>

        <!-- Sepet -->
        <Card v-if="lines.length" rounded="2xl" padding="md">
            <div class="space-y-2">
                <div v-for="(l, i) in lines" :key="i" class="p-3 rounded-xl bg-[#131722]/70 border border-white/10">
                    <div class="flex items-center justify-between gap-2">
                        <b class="text-white text-sm truncate">{{ l.name }}</b>
                        <button type="button" @click="lines.splice(i, 1)" class="text-[#64748B] hover:text-white text-xs px-2 py-1">{{ $t('Sil') }}</button>
                    </div>
                    <div class="flex flex-wrap items-center gap-2 mt-2">
                        <div class="flex items-center gap-1">
                            <button type="button" @click="l.quantity = Math.max(0.5, round2(l.quantity - 1))" class="w-8 h-8 rounded-lg bg-white/5 text-white font-bold">−</button>
                            <input v-model.number="l.quantity" type="number" min="0.5" step="0.5" class="w-16 px-2 py-1.5 bg-[#131722] border border-white/10 rounded-lg text-white text-sm text-center" />
                            <button type="button" @click="l.quantity = round2(l.quantity + 1)" class="w-8 h-8 rounded-lg bg-white/5 text-white font-bold">+</button>
                        </div>
                        <input v-model.number="l.unit_price" type="number" min="0" step="0.01" :title="$t('Birim fiyat')" class="w-24 px-2 py-1.5 bg-[#131722] border border-white/10 rounded-lg text-white text-sm text-right" />
                        <input v-model.number="l.discount_rate" type="number" min="0" max="100" step="1" title="%" placeholder="%" class="w-16 px-2 py-1.5 bg-[#131722] border border-white/10 rounded-lg text-white text-sm text-right" />
                        <span class="ml-auto text-sm font-bold text-white">{{ formatMoney(lineTotal(l), posCcy) }}</span>
                    </div>
                </div>
            </div>
            <div class="mt-3 pt-3 border-t border-white/[0.08] space-y-1 text-sm">
                <div class="flex justify-between text-[#94A3B8]"><span>{{ $t('Ara toplam') }}</span><span>{{ formatMoney(totals.subtotal, posCcy) }}</span></div>
                <div v-if="totals.discount > 0" class="flex justify-between text-[#94A3B8]"><span>{{ $t('İskonto') }}</span><span>−{{ formatMoney(totals.discount, posCcy) }}</span></div>
                <div class="flex justify-between text-[#94A3B8]"><span>{{ $t('KDV') }}</span><span>{{ formatMoney(totals.tax, posCcy) }}</span></div>
                <div class="flex justify-between text-lg font-black text-white"><span>{{ $t('TOPLAM') }}</span><span>{{ formatMoney(totals.grand, posCcy) }}</span></div>
            </div>
        </Card>

        <!-- Ödeme -->
        <Card v-if="lines.length" rounded="2xl" padding="md">
            <div class="flex flex-wrap gap-1.5 mb-3">
                <button
                    v-for="m in methods"
                    :key="m.value"
                    type="button"
                    @click="method = m.value"
                    class="px-4 py-1.5 rounded-full text-xs font-semibold transition-all cursor-pointer"
                    :class="method === m.value ? 'bg-[#B9FF66] text-[#131722]' : 'text-[#94A3B8] hover:text-white bg-[#131722] border border-white/10'"
                >
                    {{ $t(m.label) }}
                </button>
            </div>
            <div v-if="method !== 'cash'" class="mb-3">
                <label class="block text-xs font-semibold text-[#94A3B8] tracking-wide mb-1.5">{{ $t('Tahsilat hesabı') }}</label>
                <select
                    v-model="bankAccountId"
                    class="w-full px-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all"
                >
                    <option value="">{{ $t('Hesapsız kaydet') }}</option>
                    <option v-for="h in accounts" :key="h.id" :value="h.id">{{ h.name }}</option>
                </select>
            </div>
            <div class="flex flex-wrap items-end gap-3">
                <div class="grow min-w-[140px]">
                    <label class="block text-xs font-semibold text-[#94A3B8] tracking-wide mb-1.5">{{ $t('Alınan') }}</label>
                    <input v-model.number="tendered" type="number" min="0" step="0.01" class="w-full px-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm text-right focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all" />
                </div>
                <div class="text-right">
                    <p class="text-[11px] text-[#64748B]">{{ $t('Para üstü') }}</p>
                    <p class="text-xl font-black text-[#B9FF66]">{{ formatMoney(change, posCcy) }}</p>
                </div>
            </div>
            <PillButton
                v-if="!sale"
                class="mt-4 w-full"
                variant="primary"
                size="lg"
                :loading="saving"
                :disabled="!partyId || !lines.length || saving"
                @click="submit"
            >
                {{ $t('Satışı Bitir') }} · {{ formatMoney(totals.grand, posCcy) }}
            </PillButton>
            <p v-if="!partyId" class="text-[11px] text-[#64748B] mt-2">{{ $t('Önce müşteri seçin.') }}</p>
            <p v-if="sale" class="text-[11px] text-[#64748B] mt-2">
                {{ $t('Yeni satış için fişi değiştirin veya Yeni Satış butonuna basın.') }}
            </p>
        </Card>

        <!-- Sonuç: satış fişi (informal) anında oluşur; resmileştirme ayrı adım.
             Fiş yazdırma/paylaşma yalnızca resmîleştirilmiş belgede açılır. -->
        <Card v-if="sale" rounded="2xl" padding="md">
            <div class="text-center py-2">
                <p class="text-sm font-bold text-[#B9FF66]">
                    {{ isInformal ? $t('Satış fişi oluşturuldu') : $t('Satış tamamlandı.') }}
                </p>
                <p class="text-xs text-[#94A3B8] mt-1">{{ sale.document.serial }} · {{ formatMoney(sale.document.grand_total, sale.document.currency_code) }}</p>
                <p v-if="saleChange > 0" class="text-2xl font-black text-white mt-1">{{ $t('Para üstü') }}: {{ formatMoney(saleChange, sale.document.currency_code) }}</p>
                <p v-if="sale.payment" class="text-xs font-semibold text-[#B9FF66] mt-1.5">
                    ✓ {{ $t('Tahsilat alındı') }}: {{ formatMoney(sale.payment.amount, sale.document.currency_code) }}
                    <span v-if="sale.payment.method"> · {{ $t(methodLabel(sale.payment.method)) }}</span>
                </p>
                <p v-else class="text-xs text-[#94A3B8] mt-1.5">{{ $t('Henüz tahsilat alınmadı') }}</p>
            </div>

            <!-- Ayrı tahsilat: satış fişine sonradan / kısmen ödeme alınır. -->
            <div v-if="showCollect" class="mt-3 p-3 rounded-xl bg-[#131722]/70 border border-white/10 space-y-2.5">
                <button
                    v-if="!collectOpen"
                    type="button"
                    @click="openCollect"
                    class="w-full py-2.5 rounded-xl bg-[#B9FF66]/15 border border-[#B9FF66]/40 text-sm font-bold text-[#B9FF66] hover:bg-[#B9FF66]/25 transition-colors cursor-pointer"
                >
                    {{ $t('Tahsilat al') }} · {{ formatMoney(outstanding, sale.document.currency_code) }}
                </button>
                <template v-else>
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="grow min-w-[140px]">
                            <label class="block text-xs font-semibold text-[#94A3B8] mb-1.5">{{ $t('Tahsilat tutarı') }}</label>
                            <input v-model.number="collectAmount" type="number" min="0.01" step="0.01" class="w-full px-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm text-right focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all" />
                        </div>
                        <div class="text-right">
                            <p class="text-[11px] text-[#64748B]">{{ $t('Kalan tutar') }}</p>
                            <p class="text-lg font-black text-white">{{ formatMoney(outstanding, sale.document.currency_code) }}</p>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="m in methods"
                            :key="m.value"
                            type="button"
                            @click="collectMethod = m.value"
                            class="px-3 py-1.5 rounded-full text-xs font-semibold transition-all cursor-pointer"
                            :class="collectMethod === m.value ? 'bg-[#B9FF66] text-[#131722]' : 'text-[#94A3B8] hover:text-white bg-[#212738] border border-white/10'"
                        >
                            {{ $t(m.label) }}
                        </button>
                    </div>
                    <div v-if="collectMethod !== 'cash'">
                        <label class="block text-xs font-semibold text-[#94A3B8] mb-1.5">{{ $t('Tahsilat hesabı') }}</label>
                        <select v-model="collectBankId" class="w-full px-4 py-2.5 bg-[#131722] border border-white/10 rounded-xl text-white text-sm focus:outline-none focus:ring-2 focus:ring-[#B9FF66] transition-all">
                            <option value="">{{ $t('Hesapsız kaydet') }}</option>
                            <option v-for="h in accounts" :key="h.id" :value="h.id">{{ h.name }}</option>
                        </select>
                    </div>
                    <p v-if="collectError" class="text-xs text-[#FFA0A0]">{{ collectError }}</p>
                    <div class="flex items-center gap-2">
                        <PillButton
                            variant="primary"
                            size="sm"
                            :loading="collectSaving"
                            :disabled="collectSaving || !(collectAmount > 0)"
                            @click="submitCollection"
                        >
                            {{ $t('Tahsilat al') }}
                        </PillButton>
                        <button type="button" @click="collectOpen = false" class="text-xs text-[#94A3B8] hover:text-white px-3 py-2">{{ $t('Vazgeç') }}</button>
                    </div>
                </template>
            </div>

            <PillButton
                v-if="!formalized"
                class="mt-3 w-full"
                variant="primary"
                size="lg"
                :loading="invoicing"
                :disabled="invoicing"
                @click="invoiceSale"
            >
                {{ $t('Faturalandır') }} · {{ formatMoney(sale.document.grand_total, sale.document.currency_code) }}
            </PillButton>
            <div v-else class="mt-3 w-full rounded-xl bg-[#B9FF66]/15 border border-[#B9FF66]/40 py-2.5 text-center text-sm font-bold text-[#B9FF66]">
                ✓ {{ $t('Resmileştirildi') }}
            </div>
            <template v-if="receiptReady">
                <div class="flex flex-wrap items-end gap-2 mt-3">
                    <div>
                        <label class="block text-xs font-semibold text-[#94A3B8] mb-1.5">{{ $t('Çıktı dili') }}</label>
                        <select v-model="receiptLang" class="px-3 py-2 bg-[#131722] border border-white/10 rounded-xl text-white text-sm cursor-pointer">
                            <option value="tr">TR</option>
                            <option value="en">EN</option>
                        </select>
                    </div>
                    <PillButton size="sm" variant="primary" :loading="printing === '80'" @click="printReceipt('80')">{{ $t('Fiş yazdır (80 mm)') }}</PillButton>
                    <PillButton size="sm" variant="ghost" :loading="printing === '58'" @click="printReceipt('58')">{{ $t('58 mm') }}</PillButton>
                    <PillButton size="sm" variant="ghost" :loading="printing === 'a5'" @click="printReceipt('a5')">A5 PDF</PillButton>
                    <button type="button" @click="shareReceipt" class="text-xs text-[#94A3B8] hover:text-white px-3 py-2">{{ $t('Paylaş') }}</button>
                </div>
                <div v-if="bridges.length" class="flex flex-wrap items-end gap-2 mt-3 pt-3 border-t border-white/[0.08]">
                    <div class="grow min-w-[140px]">
                        <label class="block text-xs font-semibold text-[#94A3B8] mb-1.5">{{ $t('Köprü yazıcısı') }}</label>
                        <select v-model="bridgeKey" class="w-full px-3 py-2 bg-[#131722] border border-white/10 rounded-xl text-white text-sm cursor-pointer">
                            <option value="">{{ $t('Seçiniz') }}</option>
                            <option v-for="b in bridges" :key="b.device + b.printer" :value="b.device + '|' + b.printer">{{ b.device }} → {{ b.printer }}</option>
                        </select>
                    </div>
                    <PillButton size="sm" variant="ghost" :loading="printing === 'bridge'" :disabled="!bridgeKey" @click="printBridge">{{ $t('Yazıcıya gönder') }}</PillButton>
                </div>
            </template>
            <div class="flex justify-end mt-3">
                <button type="button" @click="reset" class="text-xs text-[#94A3B8] hover:text-white px-3 py-2">{{ $t('Yeni satış') }}</button>
            </div>
        </Card>

        <!-- Kısa başarı bildirimi (resmileştirme sonrası) -->
        <div
            v-if="toast"
            role="status"
            class="fixed bottom-5 left-1/2 -translate-x-1/2 z-[65] max-w-[calc(100vw-2rem)] rounded-xl bg-[#B9FF66] text-[#131722] px-5 py-3 text-sm font-bold shadow-[0_12px_40px_rgba(0,0,0,0.5)]"
        >
            {{ toast }}
        </div>

        <!-- Tarayıcı kök seviyede her zaman mount edilir: sepet boşken de barkod okutulabilir. -->
        <BarcodeScanner :open="scanOpen" :auto-add="true" @resolve="addLine" @close="scanOpen = false" />
    </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import Card from '../components/ui/Card.vue';
import PillButton from '../components/ui/PillButton.vue';
import StatusPill from '../components/ui/StatusPill.vue';
import BarcodeScanner from '../components/BarcodeScanner.vue';
import client from '../api/client';
import { t } from '../i18n';
import { formatMoney } from '../utils/format';
import { companySettings, loadCompanySettings } from '../api/settings';
import { AlertCircle, ScanBarcode, Search, User, Plus } from 'lucide-vue-next';

const scanOpen = ref(false);

const parties = ref([]);        // ilk 50 cari (odak/visibility yenileme havuzu)
const partyResults = ref([]);   // açılır listede gösterilen satırlar
const partyQuery = ref('');
const partyId = ref('');
const partyDropdownOpen = ref(false);
const partyActiveIndex = ref(-1);
const partyBox = ref(null);
const accounts = ref([]);
const results = ref([]);
const query = ref('');
const lines = ref([]);
const method = ref('cash');
const bankAccountId = ref('');
const tendered = ref(null);
const error = ref('');
const saving = ref(false);
const invoicing = ref(false);
const printing = ref('');
const sale = ref(null);
const saleChange = ref(0);
const toast = ref('');
let toastTimer = null;
const bridges = ref([]);
const bridgeKey = ref('');
const receiptLang = ref('tr');

// Ayrı tahsilat (informal satış fişi) formu — ana sepet formundan bağımsızdır;
// bu yüzden form-değişim watcher'ını tetiklemez.
const collectOpen = ref(false);
const collectAmount = ref(null);
const collectMethod = ref('cash');
const collectBankId = ref('');
const collectSaving = ref(false);
const collectError = ref('');

// Satış fişi (informal) → fatura resmileştirme ile ayrılır. Fiş, yazdırma ve
// paylaşma yalnızca resmileştirilmiş belgede açılır.
const isInformal = computed(() => sale.value?.document?.type === 'sales_order');
// Resmileştirme yanıtı `formalized` bayrağı taşımayabilir (yeni fatura döner);
// işlem başarısını yerel olarak da saklarız.
const formalizedLocal = ref(false);
const formalized = computed(() =>
    formalizedLocal.value
    || sale.value?.formalized === true
    || sale.value?.document?.channel_meta?.formalized === true
);
const paidTotal = computed(() => Number(sale.value?.payment?.amount || 0));
const outstanding = computed(() => {
    if (!sale.value?.document) return 0;
    return Math.max(0, round2(Number(sale.value.document.grand_total || 0) - paidTotal.value));
});
const showCollect = computed(() => isInformal.value && !formalized.value && outstanding.value > 0);
// Eski kayıtlarda fatura satış anında kesilmiş olabilir; onlar için fiş hazırdır.
const receiptReady = computed(() => !!sale.value?.receipt_pdf_url
    && (formalized.value || sale.value?.document?.type === 'invoice'));

function methodLabel(value) {
    return methods.find((m) => m.value === value)?.label || value || '';
}

function showToast(text) {
    toast.value = text;
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { toast.value = ''; }, 3500);
}

async function fetchBridges() {
    try {
        const res = await client.get('/devices');
        const list = [];
        for (const d of res.data?.data || []) {
            for (const p of d.printers || []) {
                list.push({ device: d.name, deviceId: d.id, printer: p });
            }
        }
        bridges.value = list;
    } catch {
        bridges.value = [];
    }
}

async function printBridge() {
    if (!bridgeKey.value || !sale.value?.document?.id) return;
    printing.value = 'bridge';
    error.value = '';
    try {
        const [deviceName, printer] = bridgeKey.value.split('|');
        const dev = bridges.value.find((b) => b.device === deviceName && b.printer === printer);
        await client.post('/print-jobs', {
            device_id: dev.deviceId,
            printer_name: printer,
            kind: 'escpos',
            lang: receiptLang.value,
            document_id: sale.value.document.id,
        });
        error.value = '';
        alert(t('Yazdırma kuyruğa alındı.'));
    } catch (err) {
        error.value = err.response?.data?.errors?.printer_name?.[0]
            || err.response?.data?.message
            || t('Yazdırma kuyruğa alınamadı.');
    } finally {
        printing.value = '';
    }
}

const methods = [
    { value: 'cash', label: 'Nakit' },
    { value: 'card', label: 'Kart' },
    { value: 'bank', label: 'Banka' },
    { value: 'transfer', label: 'Havale / EFT' },
];

const round2 = (v) => Math.round(Number(v) * 100) / 100;

// POS'un para birimi = şirket para birimi (Ayarlar → Genel). Fiş/fatura da
// sunucuda bu para biriminde kesilir (QuickSaleController::companyCurrency).
const posCcy = computed(() => companySettings.value.currency_code || 'TRY');

/** Ürünün POS para birimindeki satış fiyatı: fiyat sınıfı varsa o, yoksa ana fiyat. */
function posFiyat(p) {
    if (!p) return 0;
    const hedef = posCcy.value;
    const liste = Array.isArray(p.prices) ? p.prices : [];
    const satir = liste.find((r) => r.currency_code === hedef);
    if (satir) {
        const v = Number(satir.sale_price);
        if (Number.isFinite(v)) return v;
    }
    return Number(p.sale_price) || 0;
}

function lineTotal(l) {
    const sub = l.quantity * l.unit_price;
    const disc = sub * (Number(l.discount_rate) || 0) / 100;
    return round2(sub - disc);
}

const totals = computed(() => {
    let sub = 0, disc = 0, tax = 0;
    for (const l of lines.value) {
        const s = l.quantity * l.unit_price;
        const d = s * (Number(l.discount_rate) || 0) / 100;
        // KDV istemcide %20 varsayılır; sunucu ürün/ayar KDV'sini uygular (nihai toplam sunucudadır).
        const rate = l.tax_rate ?? 20;
        sub += s; disc += d; tax += (s - d) * rate / 100;
    }
    sub = round2(sub); disc = round2(disc); tax = round2(tax);
    return { subtotal: sub, discount: disc, tax, grand: round2(sub - disc + tax) };
});

const change = computed(() => {
    if (tendered.value === null || tendered.value === '') return 0;
    return Math.max(0, round2(Number(tendered.value) - totals.value.grand));
});

let searchTimer = null;

async function searchProducts() {
    clearTimeout(searchTimer);
    const q = query.value.trim();
    if (q.length < 2) { results.value = []; return; }
    searchTimer = setTimeout(async () => {
        try {
            const res = await client.get('/products', { params: { search: q, per_page: 10 } });
            results.value = res.data?.data || [];
        } catch {
            results.value = [];
        }
    }, 250);
}

/* ---------- Cari otomatik tamamlama ---------- */
let partySearchTimer = null;

const partySecondary = (c) => [c.code, c.phone, c.tax_number].filter(Boolean).join(' · ');

async function fetchCustomers() {
    try {
        const res = await client.get('/parties', { params: { type: 'customer', per_page: 50 } });
        parties.value = res.data?.data || [];
        if (!partyId.value) {
            partyResults.value = parties.value;
            partyActiveIndex.value = -1;
        }
    } catch {
        error.value = t('Liste yüklenemedi.');
    }
}

function openPartyDropdown() {
    if (!partyResults.value.length) partyResults.value = parties.value;
    partyActiveIndex.value = -1;
    partyDropdownOpen.value = true;
}

async function searchCustomers() {
    clearTimeout(partySearchTimer);
    const q = partyQuery.value.trim();
    partyDropdownOpen.value = true;
    partyActiveIndex.value = -1;
    if (q.length < 2) {
        // Kısa sorguda API'ye gitmeden mevcut listede istemci tarafı süzme.
        const needle = q.toLocaleLowerCase('tr');
        partyResults.value = needle
            ? parties.value.filter((c) => [c.name, c.code, c.phone, c.tax_number]
                .some((v) => v && String(v).toLocaleLowerCase('tr').includes(needle)))
            : parties.value;
        return;
    }
    partySearchTimer = setTimeout(async () => {
        try {
            const res = await client.get('/parties', { params: { search: q, type: 'customer', per_page: 20 } });
            partyResults.value = res.data?.data || [];
        } catch {
            partyResults.value = [];
        }
    }, 250);
}

function onPartyInput() {
    // Metin değişince eski cari seçimi geçersiz; submit stale id kullanmasın.
    partyId.value = '';
    searchCustomers();
}

function selectParty(c) {
    partyId.value = c.id;
    partyQuery.value = c.name;
    partyDropdownOpen.value = false;
    partyResults.value = [];
    partyActiveIndex.value = -1;
}

function movePartyActive(delta) {
    if (!partyResults.value.length) return;
    if (!partyDropdownOpen.value) openPartyDropdown();
    const n = partyResults.value.length;
    partyActiveIndex.value = (partyActiveIndex.value + delta + n) % n;
}

function pickFirstParty() {
    if (!partyResults.value.length) return;
    selectParty(partyResults.value[partyActiveIndex.value >= 0 ? partyActiveIndex.value : 0]);
}

function onDocumentClick(e) {
    if (partyBox.value && !partyBox.value.contains(e.target)) partyDropdownOpen.value = false;
}

function onVisibilityChange() {
    // Yeni cari oluşturulup geri dönüldüğünde listeyi tazele.
    if (document.visibilityState === 'visible') fetchCustomers();
}

function addLine(p) {
    const found = lines.value.find((l) => l.product_id === p.id);
    if (found) {
        found.quantity = round2(found.quantity + 1);
    } else {
        lines.value.push({
            product_id: p.id,
            name: p.name,
            quantity: 1,
            unit_price: posFiyat(p),
            price_currency_code: posCcy.value,
            discount_rate: 0,
            tax_rate: p.tax_rate ?? 20,
        });
    }
    query.value = '';
    results.value = [];
}

function addFirst() {
    if (results.value.length) addLine(results.value[0]);
}

async function submit() {
    if (saving.value) return;
    if (sale.value) return; // değişiklik olmadan ikinci satış engelli
    saving.value = true;
    FORM_WATCH_ARMED = false;
    error.value = '';
    try {
        const payload = {
            party_id: Number(partyId.value),
            items: lines.value.map((l) => ({
                product_id: l.product_id,
                quantity: l.quantity,
                unit_price: l.unit_price,
                price_currency_code: l.price_currency_code || posCcy.value,
                discount_rate: l.discount_rate || 0,
            })),
            payment_method: method.value,
        };
        if (bankAccountId.value) payload.bank_account_id = Number(bankAccountId.value);
        if (tendered.value !== null && tendered.value !== '') payload.amount_tendered = Number(tendered.value);
        const res = await client.post('/quick-sales', payload);
        sale.value = res.data?.sale || null;
        formalizedLocal.value = false;
        saleChange.value = Number(res.data?.change || 0);
        if (sale.value) sale.value.receipt_pdf_url = res.data?.receipt_pdf_url ?? null;
    } catch (err) {
        const bag = err.response?.data?.errors || {};
        error.value = Object.values(bag).flat()[0]
            || err.response?.data?.message
            || t('Satış kaydedilemedi.');
    } finally {
        saving.value = false;
        // Form watcher'ı satış sonrası yeniden kollar; submit'in kendi
        // değişiklikleri "yeni satış" sayılmasın diye bir tick bekler.
        window.setTimeout(() => { FORM_WATCH_ARMED = true; }, 0);
    }
}

async function invoiceSale() {
    if (invoicing.value || formalized.value || !sale.value?.document?.id) return;
    invoicing.value = true;
    error.value = '';
    try {
        const res = await client.post(`/quick-sales/${sale.value.document.id}/invoice`);
        sale.value = res.data?.sale || sale.value;
        formalizedLocal.value = true;
        saleChange.value = Number(res.data?.change || 0);
        sale.value.receipt_pdf_url = res.data?.receipt_pdf_url ?? null;
        showToast(res.data?.message || t('Satış faturası resmileştirildi.'));
    } catch (err) {
        const bag = err.response?.data?.errors || {};
        error.value = Object.values(bag).flat()[0]
            || err.response?.data?.message
            || t('Satış faturası resmileştirilemedi.');
    } finally {
        invoicing.value = false;
    }
}

function openCollect() {
    if (!showCollect.value || collectSaving.value) return;
    collectAmount.value = outstanding.value;
    collectMethod.value = 'cash';
    collectBankId.value = '';
    collectError.value = '';
    collectOpen.value = true;
}

/** Satış fişine ayrı tahsilat: POST /payments (document_id = sales_order). */
async function submitCollection() {
    if (collectSaving.value || !sale.value?.document?.id) return;
    const amount = Number(collectAmount.value);
    if (!(amount > 0)) {
        collectError.value = t('Tutar sıfırdan büyük olmalıdır.');
        return;
    }
    collectSaving.value = true;
    collectError.value = '';
    try {
        const payload = {
            party_id: Number(sale.value.document.party_id || partyId.value),
            direction: 'in',
            amount,
            document_id: sale.value.document.id,
            method: collectMethod.value,
        };
        if (collectBankId.value) payload.bank_account_id = Number(collectBankId.value);
        if (sale.value.document.currency_code) payload.currency_code = sale.value.document.currency_code;
        const res = await client.post('/payments', payload);
        // POST /payments yeni ödemeyi döner; satış fişi üzerindeki toplam
        // tahsilatı (kısmi ödemeler dahil) güncel tutarız.
        const added = Number(res.data?.payment?.amount ?? amount);
        sale.value.payment = {
            ...(res.data?.payment || {}),
            amount: round2(paidTotal.value + added),
            method: collectMethod.value,
        };
        if (res.data?.document_status) sale.value.document.status = res.data.document_status;
        collectOpen.value = false;
        showToast(t('Tahsilat kaydedildi.'));
    } catch (err) {
        const bag = err.response?.data?.errors || {};
        collectError.value = Object.values(bag).flat()[0]
            || err.response?.data?.message
            || t('Tahsilat alınamadı.');
    } finally {
        collectSaving.value = false;
    }
}

async function fetchReceiptPdf(size, inline) {
    const res = await client.get(sale.value.receipt_pdf_url, {
        params: { size, inline: inline ? 1 : 0, lang: receiptLang.value },
        responseType: 'blob',
    });
    return res.data instanceof Blob ? res.data : new Blob([res.data], { type: 'application/pdf' });
}

async function printReceipt(size) {
    printing.value = size;
    error.value = '';
    try {
        const blob = await fetchReceiptPdf(size, true);
        const url = URL.createObjectURL(blob);
        const w = window.open(url, '_blank');
        if (!w) {
            const a = document.createElement('a');
            a.href = url;
            a.download = `fis-${sale.value.document.serial}-${size}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
        }
        setTimeout(() => URL.revokeObjectURL(url), 30000);
    } catch {
        error.value = t('Fiş alınamadı.');
    } finally {
        printing.value = '';
    }
}

async function shareReceipt() {
    error.value = '';
    try {
        const blob = await fetchReceiptPdf('80', true);
        const file = new File([blob], `fis-${sale.value.document.serial}.pdf`, { type: 'application/pdf' });
        if (navigator.canShare && navigator.canShare({ files: [file] })) {
            await navigator.share({ files: [file], title: t('Satış fişi') });
        } else {
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `fis-${sale.value.document.serial}.pdf`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 5000);
        }
    } catch {
        if (!error.value) error.value = t('Fiş alınamadı.');
    }
}

function reset() {
    partyId.value = '';
    partyQuery.value = '';
    lines.value = [];
    results.value = [];
    query.value = '';
    method.value = 'cash';
    tendered.value = null;
    bankAccountId.value = '';
    sale.value = null;
    saleChange.value = 0;
    formalizedLocal.value = false;
    saving.value = false;
    invoicing.value = false;
    printing.value = '';
    error.value = '';
    toast.value = '';
    clearTimeout(toastTimer);
    collectOpen.value = false;
    collectAmount.value = null;
    collectMethod.value = 'cash';
    collectBankId.value = '';
    collectSaving.value = false;
    collectError.value = '';
    formVersion.value += 1;
}

// Kayıt sonrası form değiştirilmedikçe "Satışı Bitir" gizli kalır.
// Müşteri/ürün/ödeme değişirse yeni satış niyeti doğar ve buton geri gelir.
const formVersion = ref(0);
let FORM_WATCH_ARMED = true;

watch(
    [partyId, lines, method, tendered, bankAccountId],
    () => {
        if (!FORM_WATCH_ARMED || !sale.value || saving.value || invoicing.value) return;
        // Satış fişi tamamlandıktan sonra form değişimi her zaman yeni satış
        // niyetidir; tamamlanmış fiş ekranı artık korunmaz.
        sale.value = null;
        saleChange.value = 0;
        formalizedLocal.value = false;
        collectOpen.value = false;
        collectError.value = '';
        formVersion.value += 1;
    },
    { deep: true },
);

onMounted(async () => {
    loadCompanySettings();
    document.addEventListener('click', onDocumentClick);
    document.addEventListener('visibilitychange', onVisibilityChange);
    try {
        const h = await client.get('/bank-accounts');
        accounts.value = h.data?.bank_accounts || [];
    } catch {
        error.value = t('Liste yüklenemedi.');
    }
    await fetchCustomers();
    await fetchBridges();
});

onBeforeUnmount(() => {
    clearTimeout(partySearchTimer);
    clearTimeout(searchTimer);
    clearTimeout(toastTimer);
    document.removeEventListener('click', onDocumentClick);
    document.removeEventListener('visibilitychange', onVisibilityChange);
});
</script>
