<?php

declare(strict_types=1);

namespace App\Modules\Tutorials\Support;

use App\Core\Support\FileNames;
use App\Modules\Tutorials\Enums\MediaKind;

/**
 * What a guide's file is, told by its first bytes — never by the name or type its sender gave —: a JPEG, PNG or WebP is a
 * photo, a GIF an animation, an MP4 a video; anything else a document, served only as a download. A document is never a
 * script or a page (by its name, and by its first bytes). Each kind's Content-Type comes from this list alone.
 */
final class FileKinds
{
    /** A document's names that are a script or a page: refused, whatever the bytes. */
    public const REFUSED_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'pht', 'phpt',
        'html', 'htm', 'xhtml', 'xht', 'shtml', 'shtm', 'xml', 'xsl', 'xslt', 'hta', 'svg', 'svgz', 'js', 'mjs', 'cgi',
        'pl', 'py', 'sh', 'bat', 'cmd', 'asp', 'aspx', 'jsp', 'jspx', 'htaccess',
    ];

    /** The bytes enough to tell a kind — and a page behind an XML declaration and a comment or two. */
    public const HEAD = 512;

    /** The longest file name kept (`tutorial_media.file_name`). */
    public const NAME_MAX = 128;

    /** What a document is served as: a download, never rendered. */
    public const DOWNLOAD = 'application/octet-stream';

    /** The MP4 brands (an ISO media file's `ftyp`) a video is: not QuickTime's, not a HEIC or AVIF picture's. */
    private const MP4_BRANDS = ['isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'mp71', 'avc1', 'M4V ', 'M4VP', 'dash', 'mmp4', 'MSNV', 'f4v '];

    /** The Content-Type each kind is served with, by what its bytes were. */
    private const SERVED = [
        'photo' => ['image/jpeg', 'image/png', 'image/webp'],
        'video' => ['video/mp4'],
        'animation' => ['image/gif', 'video/mp4'],
    ];

    /**
     * A picture, a GIF or an MP4 by its first bytes: [its kind, its type, the extension it is kept under]; null for any
     * other file (a document).
     *
     * @return array{MediaKind, string, string}|null
     */
    public static function sniff(string $head): ?array
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => [MediaKind::Photo, 'image/jpeg', 'jpg'],
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => [MediaKind::Photo, 'image/png', 'png'],
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => [MediaKind::Photo, 'image/webp', 'webp'],
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => [MediaKind::Animation, 'image/gif', 'gif'],
            substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), self::MP4_BRANDS, true) => [MediaKind::Video, 'video/mp4', 'mp4'],
            default => null,
        };
    }

    /**
     * Whether a document's first bytes are a script or a page whatever its name: PHP; HTML as a browser would sniff it —
     * a comment, a doctype, or one of the tags it looks for at the start —; SVG; an XML document that is a page or an SVG
     * (past its declaration and any comments). Another XML document (an iOS profile's plist) is none.
     */
    public static function isMarkup(string $head): bool
    {
        $start = strtolower(ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head));
        $page = '<!doctype\s+(?:html|svg)|<(?:html|head|body|script|iframe|svg|style|title|h1|div|font|table|a|b|br|p)[\s>\/]';

        return preg_match("/^(?:<\\?php|<\\?=|<!--|{$page}|<\\?xml[^>]*>\\s*(?:<!--.*?-->\\s*)*(?:{$page}|<!--))/s", $start) === 1;
    }

    /** A name's extension, lower-case — the one a document is kept under —; null for none, or one that is no plain word. */
    public static function extension(?string $name): ?string
    {
        $extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));

        return preg_match('/^[a-z0-9]{1,10}$/D', $extension) === 1 ? $extension : null;
    }

    /** Whether a document's name is a script's or a page's (REFUSED_EXTENSIONS) — `.htaccess` is all extension. */
    public static function refusedName(?string $name): bool
    {
        $extension = strtolower(pathinfo((string) $name, PATHINFO_EXTENSION));

        return in_array($extension, self::REFUSED_EXTENSIONS, true) || preg_match('/^ph(p\d*|t\w*|ar)$/D', $extension) === 1;
    }

    /**
     * A file name as the sender's device gave it, cleaned as every upload's is (FileNames::clean()): NAME_MAX characters at
     * most, a longer one cut before its extension; null for none.
     */
    public static function cleanName(?string $name): ?string
    {
        return FileNames::clean($name, self::NAME_MAX);
    }

    /**
     * The Content-Type a kind's file is served with — its stored type when the kind allows it —; null for a download
     * (a document, or a type the kind does not have).
     */
    public static function served(MediaKind $kind, ?string $mime): ?string
    {
        return in_array($mime, self::SERVED[$kind->value] ?? [], true) ? $mime : null;
    }
}
