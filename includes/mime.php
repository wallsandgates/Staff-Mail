<?php

declare(strict_types=1);

/*
 * Building and reading MIME messages.
 *
 * Outgoing mail is sent as text + HTML. The signature image travels inside the
 * message as an inline part (Content-ID), so recipients see the picture instead
 * of a file name or a broken link.
 */

function mime_boundary(string $label): string
{
    return '=_' . $label . '_' . bin2hex(random_bytes(10));
}

/** Escapes plain text for HTML and keeps its line breaks. */
function mime_text_to_html(string $text): string
{
    return nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false);
}

function mime_safe_filename(string $name): string
{
    $name = basename(str_replace('\\', '/', $name));
    $name = trim((string) preg_replace('/[\x00-\x1F"\x7F]/', '', $name));
    return $name !== '' ? $name : 'attachment';
}

function mime_filename_param(string $param, string $name): string
{
    if (!preg_match('/[^\x20-\x7E]/', $name)) {
        return $param . '="' . $name . '"';
    }
    // RFC 2231 encoding for non-ASCII file names.
    return $param . '*=UTF-8\'\'' . rawurlencode($name);
}

function mime_text_part(string $type, string $content): string
{
    $content = str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", $content));
    return "Content-Type: {$type}; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
        . quoted_printable_encode($content);
}

function mime_binary_part(string $type, string $data, string $filename, string $disposition, ?string $cid = null): string
{
    $type = preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $type) ? $type : 'application/octet-stream';
    $filename = mime_safe_filename($filename);
    $head = "Content-Type: {$type}; " . mime_filename_param('name', $filename) . "\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: {$disposition}; " . mime_filename_param('filename', $filename) . "\r\n";
    if ($cid !== null) {
        $head .= "Content-ID: <{$cid}>\r\n";
    }
    return $head . "\r\n" . rtrim(chunk_split(base64_encode($data), 76, "\r\n"));
}

function mime_multipart(string $subtype, array $parts, string $label): array
{
    $boundary = mime_boundary($label);
    $body = '';
    foreach ($parts as $part) {
        $body .= '--' . $boundary . "\r\n" . $part . "\r\n";
    }
    $body .= '--' . $boundary . "--\r\n";
    return ["Content-Type: multipart/{$subtype}; boundary=\"{$boundary}\"", $body];
}

/**
 * Builds a complete message.
 *
 * @param string[] $headers     Header lines without Content-Type / MIME-Version.
 * @param array    $signature   From user_signature().
 * @param array    $attachments Each ['name' => string, 'type' => string, 'data' => binary].
 */
function mime_build_message(array $headers, string $body, array $signature, bool $includeSignature, array $attachments): string
{
    $text = $body;
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#222">'
        . mime_text_to_html($body);

    $inline = null;
    if ($includeSignature && ($signature['text'] !== '' || $signature['image'] !== null)) {
        $text .= "\n\n-- \n" . $signature['text'];
        $html .= '<br><br><div class="signature">';
        if ($signature['text'] !== '') {
            $html .= mime_text_to_html($signature['text']);
        }
        if ($signature['image'] !== null) {
            $cid = 'signature.' . bin2hex(random_bytes(8)) . '@office-mail';
            [$width] = @getimagesizefromstring($signature['image']) ?: [0];
            $widthAttr = $width > 0 ? ' width="' . min(320, (int) $width) . '"' : ' width="320"';
            $html .= ($signature['text'] !== '' ? '<br>' : '')
                . '<img src="cid:' . $cid . '" alt=""' . $widthAttr . ' style="max-width:320px;height:auto;border:0;display:block">';
            $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif'][$signature['type']] ?? 'png';
            $inline = mime_binary_part((string) $signature['type'], $signature['image'], 'signature.' . $extension, 'inline', $cid);
        }
        $html .= '</div>';
    }
    $html .= '</div>';
    $htmlDocument = "<!DOCTYPE html><html><head><meta charset=\"utf-8\"></head><body>{$html}</body></html>";

    $htmlPart = mime_text_part('text/html', $htmlDocument);
    if ($inline !== null) {
        [$type, $relatedBody] = mime_multipart('related', [$htmlPart, $inline], 'rel');
        $htmlPart = $type . "\r\n\r\n" . $relatedBody;
    }
    [$altType, $altBody] = mime_multipart('alternative', [mime_text_part('text/plain', $text), $htmlPart], 'alt');

    if ($attachments) {
        $parts = [$altType . "\r\n\r\n" . $altBody];
        foreach ($attachments as $file) {
            $parts[] = mime_binary_part($file['type'], $file['data'], $file['name'], 'attachment');
        }
        [$topType, $topBody] = mime_multipart('mixed', $parts, 'mix');
    } else {
        [$topType, $topBody] = [$altType, $altBody];
    }

    $headers[] = 'MIME-Version: 1.0';
    $headers[] = $topType;
    return implode("\r\n", $headers) . "\r\n\r\n" . $topBody;
}

/* ---------------------------------------------------------------------------
 * Parsing
 * ------------------------------------------------------------------------- */

function mime_split(string $raw): array
{
    $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
    $headers = (string) preg_replace("/\r?\n[ \t]+/", ' ', $parts[0] ?? '');
    return [$headers, $parts[1] ?? ''];
}

function mime_header(string $headers, string $name): string
{
    if (!preg_match('/^' . preg_quote($name, '/') . ':[ \t]*(.*)$/mi', $headers, $match)) {
        return '';
    }
    return trim($match[1]);
}

/** Splits "text/plain; charset=utf-8; name=\"a b.txt\"" into its value and parameters. */
function mime_header_params(string $value): array
{
    $pieces = explode(';', $value, 2);
    $params = [];
    if (isset($pieces[1]) && preg_match_all('/([^=;\s]+)\s*=\s*("(?:[^"\\\\]|\\\\.)*"|[^;]*)/', $pieces[1], $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $key = strtolower(trim($match[1]));
            $val = trim($match[2]);
            if (strlen($val) >= 2 && $val[0] === '"') {
                $val = stripcslashes(substr($val, 1, -1));
            }
            $params[$key] = $val;
        }
    }
    // RFC 2231: filename*=UTF-8''name and continuations filename*0*=...
    foreach (['filename', 'name'] as $key) {
        if (isset($params[$key . '*'])) {
            $params[$key] = mime_decode_2231($params[$key . '*']);
            continue;
        }
        if (isset($params[$key . '*0*']) || isset($params[$key . '*0'])) {
            $joined = '';
            $encoded = isset($params[$key . '*0*']);
            for ($i = 0; isset($params["{$key}*{$i}*"]) || isset($params["{$key}*{$i}"]); $i++) {
                $joined .= $params["{$key}*{$i}*"] ?? $params["{$key}*{$i}"];
            }
            $params[$key] = $encoded ? mime_decode_2231($joined) : $joined;
        }
    }
    return ['value' => strtolower(trim($pieces[0])), 'params' => $params];
}

function mime_decode_2231(string $value): string
{
    if (preg_match("/^([^']*)'[^']*'(.*)$/", $value, $match)) {
        return mime_to_utf8(rawurldecode($match[2]), $match[1] !== '' ? $match[1] : 'UTF-8');
    }
    return rawurldecode($value);
}

function mime_to_utf8(string $text, string $charset): string
{
    $charset = strtoupper(trim($charset, " \"'"));
    if ($charset === '' || $charset === 'UTF-8' || $charset === 'US-ASCII' || $charset === 'UTF8') {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1');
    }
    try {
        $converted = @mb_convert_encoding($text, 'UTF-8', $charset);
        if (is_string($converted)) {
            return $converted;
        }
    } catch (Throwable $error) {
        // Unknown charset — fall through.
    }
    $converted = @iconv($charset, 'UTF-8//IGNORE', $text);
    return is_string($converted) ? $converted : $text;
}

function mime_decode_body(string $body, string $encoding): string
{
    $encoding = strtolower(trim($encoding));
    if ($encoding === 'base64') {
        return (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
    }
    if ($encoding === 'quoted-printable') {
        return quoted_printable_decode($body);
    }
    return $body;
}

/**
 * Parses a raw message into its readable text, HTML, attachments and inline images.
 *
 * @return array{text:string, html:string, attachments:array, inline:array}
 */
function mime_parse(string $raw): array
{
    $out = ['text' => '', 'html' => '', 'attachments' => [], 'inline' => []];
    [$headers, $body] = mime_split($raw);
    mime_walk($headers, $body, $out, 0);

    if ($out['html'] !== '') {
        // Inline images the HTML refers to are shown in place, not listed as attachments.
        $out['attachments'] = array_values(array_filter($out['attachments'], function ($file) use ($out) {
            return $file['cid'] === '' || stripos($out['html'], 'cid:' . $file['cid']) === false;
        }));
    }
    return $out;
}

function mime_walk(string $headers, string $body, array &$out, int $depth): void
{
    if ($depth > 10) {
        return;
    }
    $type = mime_header_params(mime_header($headers, 'Content-Type') ?: 'text/plain');
    $disposition = mime_header_params(mime_header($headers, 'Content-Disposition'));
    $encoding = mime_header($headers, 'Content-Transfer-Encoding');
    $mime = $type['value'] ?: 'text/plain';

    if (strpos($mime, 'multipart/') === 0 && !empty($type['params']['boundary'])) {
        $boundary = '--' . $type['params']['boundary'];
        $chunks = explode($boundary, $body);
        array_shift($chunks); // preamble
        foreach ($chunks as $chunk) {
            if (strpos($chunk, '--') === 0) {
                break; // closing boundary
            }
            $chunk = (string) preg_replace('/^[ \t]*\r?\n/', '', $chunk);
            $chunk = (string) preg_replace('/\r?\n$/', '', $chunk);
            [$partHeaders, $partBody] = mime_split($chunk);
            mime_walk($partHeaders, $partBody, $out, $depth + 1);
        }
        return;
    }

    $filename = (string) ($disposition['params']['filename'] ?? $type['params']['name'] ?? '');
    if ($filename !== '' && strpos($filename, '=?') !== false) {
        $filename = mb_decode_mimeheader($filename);
    }
    $isAttachment = $disposition['value'] === 'attachment'
        || ($filename !== '' && !in_array($mime, ['text/plain', 'text/html'], true))
        || ($filename !== '' && $disposition['value'] !== 'inline')
        || strpos($mime, 'image/') === 0
        || $mime === 'message/rfc822';
    $decoded = mime_decode_body($body, $encoding);

    if (!$isAttachment && ($mime === 'text/plain' || $mime === 'text/html')) {
        $text = mime_to_utf8($decoded, (string) ($type['params']['charset'] ?? 'UTF-8'));
        $key = $mime === 'text/html' ? 'html' : 'text';
        if ($out[$key] === '') {
            $out[$key] = $text;
        }
        return;
    }

    $cid = trim(mime_header($headers, 'Content-ID'), " <>");
    if ($filename === '') {
        $filename = $mime === 'message/rfc822' ? 'message.eml' : 'attachment';
    }
    $file = [
        'name' => mime_safe_filename($filename),
        'type' => $mime,
        'data' => $decoded,
        'size' => strlen($decoded),
        'cid' => $cid,
    ];
    $out['attachments'][] = $file;
    if ($cid !== '') {
        $out['inline'][$cid] = $file;
    }
}

/** Swaps cid: references for data: URIs so inline pictures (such as signatures) display. */
function mime_inline_images(string $html, array $inline): string
{
    if (!$inline) {
        return $html;
    }
    return (string) preg_replace_callback('/cid:([^"\'\s)>]+)/i', function ($match) use ($inline) {
        $cid = $match[1];
        if (!isset($inline[$cid]) || strpos($inline[$cid]['type'], 'image/') !== 0) {
            return $match[0];
        }
        return 'data:' . $inline[$cid]['type'] . ';base64,' . base64_encode($inline[$cid]['data']);
    }, $html);
}

/** Readable plain text for the list snippet and as a fallback. */
function mime_plain_text(array $parsed): string
{
    if (trim($parsed['text']) !== '') {
        return trim($parsed['text']);
    }
    $html = (string) preg_replace('#<(style|script|head)[^>]*>.*?</\1>#is', '', $parsed['html']);
    $html = (string) preg_replace('#<br\s*/?>|</p>|</div>#i', "\n", $html);
    return trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
}

function format_bytes(int $bytes): string
{
    if ($bytes >= 1048576) {
        return round($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes >= 1024) {
        return round($bytes / 1024) . ' KB';
    }
    return $bytes . ' B';
}
