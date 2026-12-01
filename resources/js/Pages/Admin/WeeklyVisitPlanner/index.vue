<script setup>
import { computed, ref, watch } from "vue";
import { router, usePage } from "@inertiajs/vue3";
import AdminLayout from "@/Layouts/AdminLayout.vue";

defineOptions({ layout: AdminLayout });

const props = defineProps({
    week_start: { type: String, required: true },
    plan: { type: Object, default: null },
    sales_users: { type: Array, default: () => [] },
    items: { type: Array, default: () => [] },
});

const page = usePage();
const selectedWeek = ref(props.week_start);
const selectedFile = ref(null);
const savingItemId = ref(null);
const rows = ref([]);

watch(
    () => [props.week_start, props.items],
    ([weekStart, items]) => {
        selectedWeek.value = weekStart;
        rows.value = items.map((item) => ({ ...item }));
    },
    { immediate: true, deep: true },
);

const hasBlockingErrors = computed(() =>
    rows.value.some((item) => Object.keys(item.errors ?? {}).length > 0),
);
const unassignedRows = computed(() =>
    rows.value.filter((item) => item.sales_user_id == null),
);
const pendingResendRows = computed(() =>
    rows.value.filter(
        (item) => props.plan?.published_at && item.sales_user_id != null && !item.sent_at,
    ),
);
const flashMessage = computed(() => page.props.flash?.status ?? "");
const formErrors = computed(() => page.props.errors ?? {});

function mondayFor(value) {
    const date = new Date(`${value}T12:00:00`);
    date.setDate(date.getDate() - ((date.getDay() + 6) % 7));
    return date.toISOString().slice(0, 10);
}

function loadWeek(value) {
    selectedWeek.value = mondayFor(value);
    router.get(
        route("admin.weekly-visit-planner.index"),
        { week_start: selectedWeek.value },
        { preserveScroll: true, preserveState: false },
    );
}

function shiftWeek(offset) {
    const date = new Date(`${selectedWeek.value}T12:00:00`);
    date.setDate(date.getDate() + offset * 7);
    loadWeek(date.toISOString().slice(0, 10));
}

function upload() {
    if (!selectedFile.value) return;
    const data = new FormData();
    data.append("week_start", selectedWeek.value);
    data.append("file", selectedFile.value);
    router.post(route("admin.weekly-visit-planner.upload"), data, {
        forceFormData: true,
        preserveScroll: true,
    });
}

function saveRow(row) {
    savingItemId.value = row.id;
    router.patch(
        route("admin.weekly-visit-planner.items.update", row.id),
        {
            scheduled_date: row.scheduled_date,
            sales_name: row.sales_name,
            sales_user_id: row.sales_user_id,
            partner_identifier: row.partner_identifier,
            priority: row.priority,
            task: row.task,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                savingItemId.value = null;
            },
        },
    );
}

function publish() {
    if (!props.plan || hasBlockingErrors.value) return;
    router.post(
        route("admin.weekly-visit-planner.publish", props.plan.id),
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <div class="mx-auto max-w-[1720px] space-y-6 p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="text-sm font-semibold uppercase tracking-wide text-orange-600">
                    Perencanaan kunjungan
                </p>
                <h1 class="mt-1 text-2xl font-bold text-slate-900">Weekly Visit Planner</h1>
                <p class="mt-1 text-sm text-slate-600">
                    Upload dan periksa seluruh jadwal sebelum dipublikasikan kepada sales.
                </p>
            </div>
            <div class="flex items-center gap-2">
                <button
                    class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50"
                    type="button"
                    @click="shiftWeek(-1)"
                >
                    Minggu sebelumnya
                </button>
                <input
                    :value="selectedWeek"
                    class="rounded-lg border-slate-300 text-sm"
                    type="date"
                    aria-label="Pilih minggu"
                    @change="loadWeek($event.target.value)"
                />
                <button
                    class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50"
                    type="button"
                    @click="shiftWeek(1)"
                >
                    Minggu berikutnya
                </button>
            </div>
        </header>

        <section class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-end gap-3">
                <label class="min-w-[240px] flex-1 text-sm font-medium text-slate-700">
                    File jadwal (.xlsx, .ods, atau .csv)
                    <input
                        class="mt-1 block w-full rounded-lg border border-slate-300 p-2 text-sm"
                        type="file"
                        accept=".xlsx,.ods,.csv"
                        @change="selectedFile = $event.target.files?.[0] ?? null"
                    />
                </label>
                <button
                    class="rounded-lg bg-blue-700 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-800 disabled:cursor-not-allowed disabled:opacity-50"
                    type="button"
                    :disabled="!selectedFile"
                    @click="upload"
                >
                    Upload / Ganti Minggu Ini
                </button>
            </div>
            <p class="mt-2 text-xs text-slate-500">
                Header harus: Tanggal, Sales, ID Pelanggan, Nama, Prioritas, Tugas, Status, Hasil.
                Status dan Hasil pada file diabaikan.
            </p>
            <p v-if="flashMessage" class="mt-3 text-sm font-medium text-emerald-700">
                {{ flashMessage }}
            </p>
            <p v-if="formErrors.file" class="mt-3 text-sm text-red-700">
                {{ formErrors.file }}
            </p>
            <p v-if="formErrors.schedule" class="mt-3 text-sm text-red-700">
                {{ formErrors.schedule }}
            </p>
        </section>

        <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
                <div>
                    <h2 class="font-semibold text-slate-900">Preview jadwal</h2>
                    <p class="mt-1 text-sm text-slate-500">
                        {{ rows.length }} baris
                        <span v-if="plan?.published_at">· Sudah dipublikasikan</span>
                        <span v-else>· Draft</span>
                    </p>
                </div>
                <button
                    class="rounded-lg bg-orange-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-orange-700 disabled:cursor-not-allowed disabled:opacity-50"
                    type="button"
                    :disabled="!plan || !rows.length || hasBlockingErrors"
                    @click="publish"
                >
                    {{ plan?.published_at ? "Kirim Ulang Jadwal" : "Publikasikan & Kirim Jadwal" }}
                </button>
            </div>

            <div
                v-if="unassignedRows.length"
                class="border-b border-amber-200 bg-amber-50 px-5 py-3 text-sm text-amber-900"
                role="status"
            >
                <p class="font-semibold">
                    {{ unassignedRows.length }} jadwal belum terkirim karena penerima belum ditetapkan.
                </p>
                <p class="mt-1 text-xs">
                    {{ [...new Set(unassignedRows.map((row) => row.sales_name || "Sales kosong"))].join(", ") }}
                </p>
            </div>
            <div
                v-if="pendingResendRows.length"
                class="border-b border-blue-200 bg-blue-50 px-5 py-3 text-sm text-blue-900"
                role="status"
            >
                Ada {{ pendingResendRows.length }} perubahan yang belum tersedia untuk sales. Simpan perubahan lalu tekan
                <strong>Kirim Ulang Jadwal</strong>.
            </div>

            <div v-if="!rows.length" class="p-10 text-center text-sm text-slate-500">
                Belum ada jadwal untuk minggu ini. Upload Excel untuk memulai.
            </div>
            <div v-else class="overflow-x-auto">
                <table class="w-full min-w-[1180px] text-left text-sm">
                    <thead class="bg-slate-50 text-xs uppercase text-slate-500">
                        <tr>
                            <th class="px-4 py-3">Baris</th>
                            <th class="px-4 py-3">Tanggal</th>
                            <th class="px-4 py-3">Sales pada Excel</th>
                            <th class="px-4 py-3">Penerima (User System)</th>
                            <th class="px-4 py-3">ID Pelanggan</th>
                            <th class="px-4 py-3">Nama (Odoo)</th>
                            <th class="px-4 py-3">Prioritas</th>
                            <th class="px-4 py-3">Tugas</th>
                            <th class="px-4 py-3">Status</th>
                            <th class="px-4 py-3">Validasi</th>
                            <th class="px-4 py-3">Pengiriman</th>
                            <th class="px-4 py-3">Aksi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr v-for="row in rows" :key="row.id" class="align-top">
                            <td class="px-4 py-3 text-slate-500">{{ row.row_number }}</td>
                            <td class="px-2 py-2">
                                <input v-model="row.scheduled_date" type="date" class="w-36 rounded border-slate-300 text-sm" />
                            </td>
                            <td class="px-2 py-2">
                                <span class="px-2 text-sm">{{ row.sales_name || "—" }}</span>
                            </td>
                            <td class="px-2 py-2">
                                <select
                                    v-model.number="row.sales_user_id"
                                    class="w-48 rounded border-slate-300 text-sm"
                                >
                                    <option :value="null">Pilih sales penerima</option>
                                    <option
                                        v-for="user in sales_users"
                                        :key="user.id"
                                        :value="user.id"
                                    >
                                        {{ user.name }}
                                    </option>
                                </select>
                            </td>
                            <td class="px-2 py-2">
                                <input v-model="row.partner_identifier" type="text" class="w-32 rounded border-slate-300 text-sm" />
                            </td>
                            <td class="px-4 py-3">{{ row.customer_name || "—" }}</td>
                            <td class="px-2 py-2">
                                <input v-model="row.priority" type="text" class="w-28 rounded border-slate-300 text-sm" />
                            </td>
                            <td class="px-2 py-2">
                                <textarea v-model="row.task" rows="2" class="w-48 rounded border-slate-300 text-sm" />
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="rounded-full px-2.5 py-1 text-xs font-semibold"
                                    :class="{
                                        'bg-emerald-100 text-emerald-800': row.status === 'Visited',
                                        'bg-red-100 text-red-800': row.status === 'Missed',
                                        'bg-blue-100 text-blue-800': row.status === 'Planned',
                                    }"
                                >
                                    {{ row.status }}
                                </span>
                            </td>
                            <td class="max-w-64 px-4 py-3 text-xs">
                                <div v-for="(message, field) in row.errors" :key="field">
                                    <p class="text-red-700">{{ message }}</p>
                                </div>
                                <div v-for="(message, field) in row.warnings" :key="field">
                                    <p class="text-amber-700">{{ message }}</p>
                                </div>
                                <span
                                    v-if="!Object.keys(row.errors ?? {}).length && !Object.keys(row.warnings ?? {}).length"
                                    class="text-emerald-700"
                                >
                                    Valid
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    :class="row.sent_at ? 'font-semibold text-emerald-700' : 'font-medium text-amber-700'"
                                >
                                    {{ row.delivery_status }}
                                </span>
                                <p v-if="row.recipient_name" class="mt-1 text-slate-600">
                                    Penerima: {{ row.recipient_name }}
                                </p>
                                <p v-if="row.sent_at" class="mt-1 text-slate-500">
                                    {{ new Date(row.sent_at).toLocaleString("id-ID") }}
                                </p>
                            </td>
                            <td class="px-4 py-3">
                                <button
                                    class="rounded-md border border-slate-300 px-3 py-1.5 text-xs font-semibold hover:bg-slate-50 disabled:opacity-50"
                                    type="button"
                                    :disabled="savingItemId === row.id"
                                    @click="saveRow(row)"
                                >
                                    {{ savingItemId === row.id ? "Menyimpan..." : "Simpan" }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
