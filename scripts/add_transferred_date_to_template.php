<?php

/**
 * Adds a TRANSFERRED DATE line to the accountability template.
 *
 *     docker compose exec app php scripts/add_transferred_date_to_template.php
 *
 * The template's unit-cost block lists PURCHASED DATE, DEPLOYED DATE and LIFE
 * SPAN. A machine that was handed on from someone else has a fourth date that
 * matters to whoever signs for it, and the form had nowhere to put it — people
 * were typing "TRANSFERRED DATE:" into the downloaded file by hand.
 *
 * This inserts a paragraph carrying ${transferred_date} straight after the
 * DEPLOYED DATE line, inside ${block_unit} so it is cloned once per asset.
 *
 * Safe to run twice: it does nothing if the placeholder is already there.
 * The template is tracked in git, so `git checkout` undoes it either way.
 */

const TEMPLATE = __DIR__ . '/../resources/templates/accountability.docx';
const PART     = 'word/document.xml';

$path = realpath(TEMPLATE);
if (!$path) {
    fwrite(STDERR, "ABORT: template not found at " . TEMPLATE . "\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($path) !== true) {
    fwrite(STDERR, "ABORT: cannot open the template as a zip.\n");
    exit(1);
}

$xml = $zip->getFromName(PART);
if ($xml === false) {
    fwrite(STDERR, "ABORT: " . PART . " is missing from the template.\n");
    exit(1);
}

if (str_contains($xml, 'transferred_date')) {
    echo "Already present: the template has a transferred_date placeholder. Nothing to do.\n";
    $zip->close();
    exit(0);
}

// The new line copies the formatting of the lines around it: bold, 9pt
// (18 half-points), the same near-black the rest of the block uses.
$runProperties = '<w:rPr><w:rFonts w:eastAsia="Times New Roman" w:cstheme="minorHAnsi"/>'
    . '<w:b/><w:color w:val="212121"/><w:sz w:val="18"/><w:szCs w:val="18"/></w:rPr>';

$paragraph = '<w:p><w:pPr><w:spacing w:line="240" w:lineRule="auto"/>'
    . $runProperties . '</w:pPr>'
    . '<w:r>' . $runProperties
    . '<w:t xml:space="preserve">TRANSFERRED DATE: ${transferred_date}</w:t></w:r></w:p>';

// Land it immediately after the paragraph that holds ${deployed_date}.
$anchor = strpos($xml, 'deployed_date');
if ($anchor === false) {
    fwrite(STDERR, "ABORT: no deployed_date placeholder to anchor against.\n");
    exit(1);
}

$insertAt = strpos($xml, '</w:p>', $anchor);
if ($insertAt === false) {
    fwrite(STDERR, "ABORT: the deployed_date paragraph is never closed.\n");
    exit(1);
}
$insertAt += strlen('</w:p>');

// It has to sit inside the per-asset block, or it would be written once for
// the whole document instead of once per device.
//
// Word splits a placeholder across runs — "${", then the name, then "}" —
// each wrapped in its own tags, so "${block_unit}" never appears as one
// string in the XML. The bare name does: the opening marker is its first
// occurrence, the closing one its last.
$blockStart = strpos($xml, 'block_unit');
$blockEnd   = strrpos($xml, 'block_unit');
if ($blockStart === false || $blockEnd === false || $insertAt < $blockStart || $insertAt > $blockEnd) {
    fwrite(STDERR, "ABORT: the insertion point is not inside \${block_unit}.\n");
    exit(1);
}

$patched = substr($xml, 0, $insertAt) . $paragraph . substr($xml, $insertAt);

// Refuse to write XML Word would reject.
libxml_use_internal_errors(true);
if (!(new DOMDocument())->loadXML($patched)) {
    $errors = libxml_get_errors();
    fwrite(STDERR, 'ABORT: the patched XML does not parse: '
        . ($errors ? trim($errors[0]->message) : 'unknown') . "\n");
    exit(1);
}

copy($path, $path . '.bak');
$zip->addFromString(PART, $patched);
$zip->close();

// Read it back rather than trusting the write.
$check = new ZipArchive();
$check->open($path);
$after = $check->getFromName(PART);
$check->close();

$ok = str_contains($after, 'transferred_date') && (new DOMDocument())->loadXML($after);

echo $ok
    ? "Added TRANSFERRED DATE to the template. Previous copy kept at accountability.docx.bak\n"
    : "FAILED: restore from accountability.docx.bak\n";

exit($ok ? 0 : 1);
