<script setup>
import { computed, ref, onMounted } from 'vue';
import QrcodeVue from 'qrcode.vue';

const props = defineProps({
    asset: { type: Object, required: true },
});

// ── the printed size ─────────────────────────────────────────────────────
// The artwork is drawn in 600 x 340 units and printed at 77.1 x 43.7 mm —
// the same proportion, so nothing is stretched. The PNG is written at 600
// dots per inch and told as much, which is what lets Word drop it in at the
// right size instead of guessing.
const TAG_W = 600, TAG_H = 340;
const PRINT_W_MM = 77.1, PRINT_H_MM = 43.7;
const PRINT_DPI  = 600;

// ── layout ───────────────────────────────────────────────────────────────
const LABELS = ['ASSET TYPE', 'ASSET CODE', 'SERIAL NUMBER',
                'PURCHASED DATE', 'DEPLOYED DATE', 'TRANSFERRED DATE'];
const QR_SIZE = 216, QR_X = 360, QR_Y = 96;
const LABEL_X = 16, TEXT_RIGHT = 344, LABEL_FONT = 13;
const ROW_FIRST = 116, ROW_STEP = 36;
const VALUE_MAX = 15, VALUE_MIN = 9;

// Measuring real glyphs beats guessing an average width: a row of capitals
// and a row of digits are not the same width at the same size.
let measureCtx = null;
const measure = (text, px, weight) => {
    if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d');
    measureCtx.font = `${weight} ${px}px Arial, Helvetica, sans-serif`;
    return measureCtx.measureText(String(text)).width;
};

const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
                'July', 'August', 'September', 'October', 'November', 'December'];

/**
 * A date as it is written out: "October 21, 2026".
 *
 * The parts are read off the string rather than passed through Date, because
 * new Date('2026-10-21') is read as midnight UTC and prints as the 20th for
 * anyone west of Greenwich. A printed label cannot be argued with, so the
 * date on it must not depend on where the browser thinks it is.
 */
const prettyDate = (value) => {
    const parts = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value || ''));
    if (!parts) return value || 'N/A';

    const month = MONTHS[Number(parts[2]) - 1];
    return month ? `${month} ${Number(parts[3])}, ${parts[1]}` : value;
};

// N/A when brand-new — never issued yet or first issuance.
const transferredDate = computed(() => {
    const a = props.asset;
    if (!a.current_holder) return 'N/A';
    if (a.is_first_issuance) return 'N/A';
    return a.assigned_since ? prettyDate(a.assigned_since) : 'N/A';
});

const values = computed(() => [
    (props.asset.category?.name || props.asset.description || 'N/A').toUpperCase(),
    props.asset.asset_tag || 'N/A',
    props.asset.serial_number || 'N/A',
    props.asset.purchase_date ? prettyDate(props.asset.purchase_date) : 'N/A',
    props.asset.deployment_date ? prettyDate(props.asset.deployment_date) : 'N/A',
    transferredDate.value,
]);

// The value column starts past the longest label, so the two columns line up
// whichever row you read.
const valueX = computed(() => {
    const widest = Math.max(...LABELS.map((l) => measure(l + ':', LABEL_FONT, 700)));
    return Math.round(LABEL_X + widest + 10);
});

// One size for all six values — the largest at which the longest of them
// still clears the QR code's quiet zone. Sizing each row on its own would
// fit more text, but the rows would no longer read as a set.
const valueFont = computed(() => {
    const room = TEXT_RIGHT - valueX.value;
    for (let size = VALUE_MAX; size >= VALUE_MIN; size -= 0.25) {
        if (values.value.every((v) => measure(v, size, 400) <= room)) return size;
    }
    return VALUE_MIN;
});

const rows = computed(() => LABELS.map((label, i) => ({
    label, value: String(values.value[i]), y: ROW_FIRST + i * ROW_STEP,
})));

// The code carries the readable details and the link together: a QR code is
// one fixed string and cannot tell whether the phone reading it is online.
// Built on the server — @see App\Services\AssetTagPayload.
const qrValue = computed(() => props.asset.tag_payload
    || `${typeof window !== 'undefined' ? window.location.origin : ''}/scan/lookup?tag=${encodeURIComponent(props.asset.asset_tag || '')}`);

// Preload logo as a base64 data URI so the serialized SVG is fully self-contained
// (needed so the rasterized canvas doesn't hit tainted-image issues on download).
const logoDataUri = ref('');
onMounted(async () => {
    try {
        const res = await fetch('/arvin-logo.png');
        const blob = await res.blob();
        logoDataUri.value = await new Promise((resolve) => {
            const r = new FileReader();
            r.onloadend = () => resolve(r.result);
            r.readAsDataURL(blob);
        });
    } catch (e) { /* logo just won't show */ }
});

const svgRoot = ref(null);

// ── writing the print size into the PNG ──────────────────────────────────
// A PNG from a canvas carries no physical size, so Word falls back to 96 dpi
// and drops the sticker in about five times too wide. A pHYs chunk states
// the real resolution and the sticker lands at 7.71 x 4.37 cm by itself.
const CRC_TABLE = (() => {
    const table = new Uint32Array(256);
    for (let n = 0; n < 256; n++) {
        let c = n;
        for (let k = 0; k < 8; k++) c = (c & 1) ? (0xEDB88320 ^ (c >>> 1)) : (c >>> 1);
        table[n] = c >>> 0;
    }
    return table;
})();

const crc32 = (bytes) => {
    let c = 0xFFFFFFFF;
    for (let i = 0; i < bytes.length; i++) c = CRC_TABLE[(c ^ bytes[i]) & 0xFF] ^ (c >>> 8);
    return (c ^ 0xFFFFFFFF) >>> 0;
};

const withPrintDensity = (bytes, dpi) => {
    // A PNG is an 8-byte signature followed by chunks; IHDR is always first,
    // and pHYs has to sit before the image data, so it goes straight after.
    const SIG = 8, IHDR_LEN = 25;             // 4 length + 4 type + 13 data + 4 crc
    if (bytes.length < SIG + IHDR_LEN) return bytes;

    const perMetre = Math.round(dpi / 0.0254);
    const chunk = new Uint8Array(21);         // 4 length + 4 type + 9 data + 4 crc
    const view  = new DataView(chunk.buffer);
    view.setUint32(0, 9);
    chunk.set([0x70, 0x48, 0x59, 0x73], 4);   // "pHYs"
    view.setUint32(8, perMetre);              // pixels per metre, across
    view.setUint32(12, perMetre);             // pixels per metre, down
    chunk[16] = 1;                            // unit: metres
    view.setUint32(17, crc32(chunk.subarray(4, 17)));

    const out = new Uint8Array(bytes.length + chunk.length);
    out.set(bytes.subarray(0, SIG + IHDR_LEN), 0);
    out.set(chunk, SIG + IHDR_LEN);
    out.set(bytes.subarray(SIG + IHDR_LEN), SIG + IHDR_LEN + chunk.length);
    return out;
};

// Public: rasterize the SVG to a PNG and trigger download.
const download = async (filename) => {
    if (!svgRoot.value) return;
    const clone = svgRoot.value.cloneNode(true);
    if (!clone.getAttribute('xmlns')) clone.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
    const svgString = new XMLSerializer().serializeToString(clone);
    const blob = new Blob([svgString], { type: 'image/svg+xml;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    let outUrl = null;
    try {
        const img = new Image();
        await new Promise((resolve, reject) => {
            img.onload = resolve;
            img.onerror = reject;
            img.src = url;
        });

        // Whole pixels at the stated resolution, so the printed size is exact.
        const canvas = document.createElement('canvas');
        canvas.width  = Math.round(PRINT_W_MM / 25.4 * PRINT_DPI);
        canvas.height = Math.round(PRINT_H_MM / 25.4 * PRINT_DPI);
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

        const raw   = await new Promise((resolve) => canvas.toBlob(resolve, 'image/png'));
        const bytes = new Uint8Array(await raw.arrayBuffer());
        const sized = new Blob([withPrintDensity(bytes, PRINT_DPI)], { type: 'image/png' });

        outUrl = URL.createObjectURL(sized);
        const link = document.createElement('a');
        link.download = filename || `asset-tag-${props.asset.asset_tag || 'tag'}.png`;
        link.href = outUrl;
        link.click();
    } finally {
        URL.revokeObjectURL(url);
        if (outUrl) setTimeout(() => URL.revokeObjectURL(outUrl), 10000);
    }
};

defineExpose({ download });
</script>

<template>
    <div class="asset-tag-wrap">
        <svg
            ref="svgRoot"
            class="asset-tag"
            xmlns="http://www.w3.org/2000/svg"
            :width="TAG_W"
            :height="TAG_H"
            :viewBox="`0 0 ${TAG_W} ${TAG_H}`"
            preserveAspectRatio="xMidYMid meet"
            font-family="Arial, Helvetica, sans-serif"
        >
            <!-- Outer frame -->
            <rect x="1.5" y="1.5" width="597" height="337" fill="#ffffff" stroke="#111827" stroke-width="3"/>

            <!-- Header: logo + company name -->
            <image
                v-if="logoDataUri"
                :href="logoDataUri"
                x="16" y="12"
                width="54" height="50"
                preserveAspectRatio="xMidYMid meet"
            />
            <text x="76" y="45" font-size="16.5" font-weight="700" fill="#111827">
                ARVIN INTERNATIONAL MARKETING INC.
            </text>

            <!-- Divider -->
            <line x1="16" y1="72" x2="584" y2="72" stroke="#111827" stroke-width="2"/>

            <!-- Info rows: evenly spaced down the full height, one value size -->
            <g fill="#111827">
                <template v-for="row in rows" :key="row.label">
                    <text :x="LABEL_X" :y="row.y" :font-size="LABEL_FONT" font-weight="700">{{ row.label }}:</text>
                    <text :x="valueX"  :y="row.y" :font-size="valueFont"  font-weight="400">{{ row.value }}</text>
                </template>
            </g>

            <!-- QR: no border box, so the code gets the room and keeps the
                 white quiet zone it needs to be read. -->
            <g :transform="`translate(${QR_X}, ${QR_Y})`">
                <QrcodeVue :value="qrValue" :size="QR_SIZE" level="M" :margin="0" render-as="svg" />
            </g>
        </svg>
    </div>
</template>

<style>
.asset-tag-wrap {
    display: block;
    width: 100%;
    max-width: 600px;
    background: #ffffff;
}
.asset-tag {
    display: block;
    width: 100%;
    height: auto;
}
</style>
