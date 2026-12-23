<script setup>
import { computed, ref, onMounted } from 'vue';
import { formatDateNumeric } from '@/lib/date';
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

// The rows that are always printed. The transferred date joins them only
// once there has been a transfer — see `rows` below.
const BASE_LABELS = ['ASSET TYPE', 'ASSET CODE', 'SERIAL NUMBER',
                     'PURCHASED DATE', 'DEPLOYED DATE'];
const TRANSFERRED_LABEL = 'TRANSFERRED DATE';

// The code's squares were made bigger by cutting what it carries, not by
// growing the box: at 41 squares a side instead of 65 each one is over
// half again as wide. Growing the box instead would have taken the room
// the longest serials need — one runs to 30 characters.
//
// It did move right. A QR code needs four blank squares around it to be
// found at all, and four of the new, larger squares are wider than four of
// the old ones, so the gap to the text had to grow with them.
const QR_SIZE = 216, QR_X = 365, QR_Y = 98;
const LABEL_X = 16, TEXT_RIGHT = 344, LABEL_FONT = 13;
// Rows are centred on the tag rather than started at a fixed height, so a
// sticker with five rows sits as evenly as one with six.
const ROW_STEP = 36, ROW_CENTRE = 206;
const VALUE_MAX = 15, VALUE_MIN = 9;

// Measuring real glyphs beats guessing an average width: a row of capitals
// and a row of digits are not the same width at the same size.
let measureCtx = null;
const measure = (text, px, weight) => {
    if (!measureCtx) measureCtx = document.createElement('canvas').getContext('2d');
    measureCtx.font = `${weight} ${px}px Arial, Helvetica, sans-serif`;
    return measureCtx.measureText(String(text)).width;
};

// The sticker says 'N/A' where the rest of the app says a dash: a dash
// printed on a label reads as a smudge. Numbers rather than the month
// spelled out — the label has to leave the QR code its room.
const stickerDate = (value) => formatDateNumeric(value, 'N/A');

/**
 * The date this asset was moved to its current holder or place.
 *
 * Null, not 'N/A', while the asset has never moved — a brand-new sticker
 * leaves the row off altogether rather than printing a blank promise. The
 * row appears the next time the sticker is printed after a transfer.
 */
const transferredDate = computed(() => {
    const a = props.asset;
    if (!a.current_holder || a.is_first_issuance || !a.assigned_since) return null;

    return stickerDate(a.assigned_since);
});

const labels = computed(() => transferredDate.value
    ? [...BASE_LABELS, TRANSFERRED_LABEL]
    : BASE_LABELS);

const values = computed(() => {
    const base = [
        (props.asset.category?.name || props.asset.description || 'N/A').toUpperCase(),
        props.asset.asset_tag || 'N/A',
        props.asset.serial_number || 'N/A',
        stickerDate(props.asset.purchase_date),
        stickerDate(props.asset.deployment_date),
    ];

    return transferredDate.value ? [...base, transferredDate.value] : base;
});

// The value column starts past the longest label, so the two columns line up
// whichever row you read.
const valueX = computed(() => {
    const widest = Math.max(...labels.value.map((l) => measure(l + ':', LABEL_FONT, 700)));
    return Math.round(LABEL_X + widest + 10);
});

// One size for every value — the largest at which the longest of them still
// clears the QR code's quiet zone. Sizing each row on its own would fit more
// text, but the rows would no longer read as a set.
const valueFont = computed(() => {
    const room = TEXT_RIGHT - valueX.value;
    for (let size = VALUE_MAX; size >= VALUE_MIN; size -= 0.25) {
        if (values.value.every((v) => measure(v, size, 400) <= room)) return size;
    }
    return VALUE_MIN;
});

// Centred on the tag: the block of rows is laid out around ROW_CENTRE so
// that dropping the transferred date re-balances the sticker instead of
// leaving a gap at the bottom.
const rows = computed(() => {
    const first = ROW_CENTRE - ((labels.value.length - 1) * ROW_STEP) / 2;

    return labels.value.map((label, i) => ({
        label, value: String(values.value[i]), y: first + i * ROW_STEP,
    }));
});

// The code carries a few readable details and the link together: a QR code
// is one fixed string and cannot tell whether the phone reading it is
// online. Kept short on purpose — the more it carries, the finer its
// printed squares, and a code a phone cannot read carries nothing.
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
