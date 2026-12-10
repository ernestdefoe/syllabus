<?php

namespace ErnestDefoe\Syllabus\Certificates;

use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fonts an admin uploads for certificates, and which template uses which.
 *
 * One setting holds the library (id, name, format, path, the scripts it
 * covers) and the per-template choice. Files are checked before they are
 * kept: WOFF2, TrueType or OpenType only, by their bytes, never their name;
 * a sane table directory with a character map and a header; and no SVG glyphs
 * (an OpenType "SVG " table), so nothing in a font is a document. They are
 * stored under random names on the private certificates disk and served only
 * by FontController, with their font type and nosniff.
 *
 * The browser draws a certificate's page, print and download with the chosen
 * font (falling back glyph by glyph), so every script it covers, right to left
 * included, shows as the font designer intended. The server's share image can
 * draw only TrueType and OpenType, and only text the font covers (from its
 * character map, read on upload); everything else keeps the template's font.
 */
class CustomFonts
{
    public const SETTING = 'ernestdefoe-syllabus.certificate_fonts';
    public const MAX_BYTES = 10 * 1024 * 1024;
    public const MAX_FONTS = 20;
    public const FORMATS = ['woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'otf' => 'font/otf'];

    /** One sample character per script, checked in the font's character map (Arabic: the joined forms Shaper draws with). */
    private const SAMPLES = [
        'latin' => [0x41, 0x61, 0xE9], 'greek' => [0x3B1], 'cyrillic' => [0x430], 'hebrew' => [0x5D0],
        'arabic' => [0xFE8E, 0xFEFB, 0xFEE3], 'persian' => [0xFB93, 0xFBFE, 0xFB58],
    ];

    /** WOFF2's known-table index: the ones this class looks for. */
    private const WOFF2_TAGS = [0 => 'cmap', 1 => 'head', 36 => 'SVG '];

    public function __construct(private SettingsRepositoryInterface $settings, private Images $images, private TranslatorInterface $translator, private Cache $cache)
    {
    }

    /** @return list<array{id: string, name: string, format: string, path: string, size: int, covers: list<string>}> */
    public function library(): array
    {
        return $this->stored()['library'];
    }

    /** @return array<string, string> template => font id */
    public function templates(): array
    {
        return $this->stored()['templates'];
    }

    /** The font a template is drawn with, or null for the template's own. $draft (a font id, or '') wins, for the preview. */
    public function forTemplate(string $template, ?string $draft = null): ?array
    {
        $id = $draft ?? ($this->templates()[$template] ?? '');
        foreach ($this->library() as $font) {
            if ($font['id'] === $id) {
                return $font + ['file' => $this->localPath($font['path'])];
            }
        }

        return null;
    }

    /** What the admin page shows. */
    public function editable(): array
    {
        return [
            'fonts' => array_map(fn ($f) => ['id' => $f['id'], 'name' => $f['name'], 'format' => $f['format'], 'size' => $f['size'], 'drawsShareImage' => $f['format'] !== 'woff2'], $this->library()),
            'fontTemplates' => (object) $this->templates(),
        ];
    }

    /** Choose fonts for templates: template => font id, or '' for the template's own. */
    public function choose(array $choices): void
    {
        $this->locked(function () use ($choices) {
            $this->chooseNow($choices);
        });
    }

    private function chooseNow(array $choices): void
    {
        $stored = $this->stored();
        $ids = array_column($stored['library'], 'id');
        foreach ($choices as $template => $id) {
            if (! in_array($template, Design::TEMPLATES, true)) {
                continue;
            }
            if (is_string($id) && in_array($id, $ids, true)) {
                $stored['templates'][$template] = $id;
            } else {
                unset($stored['templates'][$template]);
            }
        }
        $this->save($stored);
    }

    /** Check and keep an uploaded font; returns its id. */
    public function add(UploadedFileInterface $file, string $name): string
    {
        if ($file->getError() !== UPLOAD_ERR_OK || (int) $file->getSize() <= 0) {
            $this->fail(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'font_too_big' : 'upload_failed', ['{mb}' => (string) intdiv(self::MAX_BYTES, 1048576)]);
        }
        if ((int) $file->getSize() > self::MAX_BYTES) {
            $this->fail('font_too_big', ['{mb}' => (string) intdiv(self::MAX_BYTES, 1048576)]);
        }
        $bytes = (string) $file->getStream();
        [$format, $covers] = $this->inspect($bytes);

        $clientName = pathinfo((string) $file->getClientFilename(), PATHINFO_FILENAME);
        $name = trim(mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $name !== '' ? $name : $clientName), 0, 60)) ?: 'Font';

        // One change to the library at a time; the file goes with its entry, or not at all.
        return $this->locked(function () use ($bytes, $format, $covers, $name) {
            $stored = $this->stored();
            if (count($stored['library']) >= self::MAX_FONTS) {
                $this->fail('too_many_fonts', ['{max}' => (string) self::MAX_FONTS]);
            }
            $id = Str::lower(Str::random(24));
            $path = 'fonts/'.$id.'.'.$format;
            $this->images->disk()->put($path, $bytes);

            try {
                $stored['library'][] = ['id' => $id, 'name' => $name, 'format' => $format, 'path' => $path, 'size' => strlen($bytes), 'covers' => $covers];
                $this->save($stored);
            } catch (\Throwable $e) {
                $this->images->disk()->delete($path);

                throw $e;
            }

            return $id;
        });
    }

    public function remove(string $id): void
    {
        $this->locked(function () use ($id) {
            $stored = $this->stored();
            $gone = [];
            foreach ($stored['library'] as $i => $font) {
                if ($font['id'] === $id) {
                    $gone[] = $font['path'];
                    unset($stored['library'][$i]);
                }
            }
            $stored['library'] = array_values($stored['library']);
            $stored['templates'] = array_filter($stored['templates'], fn ($fontId) => $fontId !== $id);
            $this->save($stored);
            // The file goes once nothing points at it.
            $this->images->disk()->delete($gone);
        });
    }

    /** Runs a change to the library under a lock, where the cache store offers one. */
    private function locked(callable $change): mixed
    {
        $store = $this->cache->getStore();
        if (! $store instanceof LockProvider) {
            return $change();
        }

        return $store->lock('syllabus-certificate-fonts', 30)->block(10, $change);
    }

    /** @return array{0: string, 1: string}|null the font's path on the certificates disk and its content type, for FontController */
    public function file(string $id): ?array
    {
        foreach ($this->library() as $font) {
            if ($font['id'] === $id && $this->images->disk()->exists($font['path'])) {
                return [$font['path'], self::FORMATS[$font['format']]];
            }
        }

        return null;
    }

    /**
     * The font's format, from its bytes, and the scripts it covers (TrueType
     * and OpenType only: the share image can't draw WOFF2).
     *
     * @return array{0: string, 1: list<string>}
     */
    public function inspect(string $bytes): array
    {
        $signature = substr($bytes, 0, 4);
        if ($signature === 'wOF2') {
            $tags = $this->woff2Tags($bytes);
            $format = 'woff2';
        } elseif (in_array($signature, ["\x00\x01\x00\x00", 'true', 'OTTO'], true)) {
            $tables = $this->sfntTables($bytes);
            $tags = array_keys($tables);
            $format = $signature === 'OTTO' ? 'otf' : 'ttf';
        } else {
            // WOFF 1, collections, SVG fonts, anything else.
            $this->fail('not_a_font');
        }

        if (in_array('SVG ', $tags, true)) {
            $this->fail('svg_font');
        }
        if (! in_array('cmap', $tags, true) || ! in_array('head', $tags, true)) {
            $this->fail('not_a_font');
        }

        $covers = [];
        if ($format !== 'woff2') {
            $map = $this->cmap($bytes, $tables['cmap']);
            foreach (self::SAMPLES as $script => $codes) {
                if (array_filter($codes, fn ($c) => $map($c)) === $codes) {
                    $covers[] = $script;
                }
            }
        }

        return [$format, $covers];
    }

    /** @return array<string, array{0: int, 1: int}> tag => [offset, length] */
    private function sfntTables(string $bytes): array
    {
        $size = strlen($bytes);
        $count = $this->u16($bytes, 4);
        if ($count < 1 || $count > 100 || 12 + 16 * $count > $size) {
            $this->fail('not_a_font');
        }
        $tables = [];
        for ($i = 0; $i < $count; $i++) {
            $at = 12 + 16 * $i;
            $offset = $this->u32($bytes, $at + 8);
            $length = $this->u32($bytes, $at + 12);
            if ($offset + $length > $size) {
                $this->fail('not_a_font');
            }
            $tables[substr($bytes, $at, 4)] = [$offset, $length];
        }

        return $tables;
    }

    /** @return list<string> the WOFF2 table directory's tags */
    private function woff2Tags(string $bytes): array
    {
        $size = strlen($bytes);
        if ($size < 48 || $this->u32($bytes, 8) !== $size) {
            $this->fail('not_a_font');
        }
        $count = $this->u16($bytes, 12);
        if ($count < 1 || $count > 100) {
            $this->fail('not_a_font');
        }
        $at = 48;
        $tags = [];
        for ($i = 0; $i < $count; $i++) {
            if ($at >= $size) {
                $this->fail('not_a_font');
            }
            $flags = ord($bytes[$at++]);
            $index = $flags & 0x3F;
            if ($index === 63) {
                $tag = substr($bytes, $at, 4);
                $at += 4;
            } else {
                $tag = self::WOFF2_TAGS[$index] ?? 'known';
            }
            $tags[] = $tag;
            $this->base128($bytes, $at);
            // glyf and loca carry a transform length unless their transform is null (3); other tables only when it isn't null (0).
            $version = $flags >> 6;
            if (in_array($index, [10, 11], true) ? $version !== 3 : $version !== 0) {
                $this->base128($bytes, $at);
            }
        }

        return $tags;
    }

    /** A lookup for the font's Unicode character map (format 4 or 12). */
    private function cmap(string $bytes, array $table): \Closure
    {
        $best = $this->cmapSubtable($bytes, $table);
        if (! $best) {
            return fn () => false;
        }
        [$format, $sub] = $best;

        return $format === 12 ? $this->format12($bytes, $sub) : $this->format4($bytes, $sub);
    }

    /** @return array{0: int, 1: int}|null the best Unicode subtable: format 12 (all planes), else format 4 */
    private function cmapSubtable(string $bytes, array $table): ?array
    {
        [$base, $length] = $table;
        $best = null;
        for ($i = 0; $i < min($this->u16($bytes, $base + 2), 40); $i++) {
            $at = $base + 4 + 8 * $i;
            [$platform, $encoding, $offset] = [$this->u16($bytes, $at), $this->u16($bytes, $at + 2), $this->u32($bytes, $at + 4)];
            if ($offset >= $length || ! ($platform === 0 || ($platform === 3 && in_array($encoding, [1, 10], true)))) {
                continue;
            }
            $format = $this->u16($bytes, $base + $offset);
            if ($format === 12 || ($format === 4 && ! $best)) {
                $best = [$format, $base + $offset];
            }
        }

        return $best;
    }

    /** Format 12: sorted groups of code ranges; a binary search. */
    private function format12(string $bytes, int $sub): \Closure
    {
        $groups = min($this->u32($bytes, $sub + 12), intdiv(max(0, strlen($bytes) - $sub - 16), 12));

        return function (int $c) use ($bytes, $sub, $groups): bool {
            [$lo, $hi] = [0, $groups - 1];
            while ($lo <= $hi) {
                $mid = intdiv($lo + $hi, 2);
                $at = $sub + 16 + 12 * $mid;
                if ($c < $this->u32($bytes, $at)) {
                    $hi = $mid - 1;
                } elseif ($c > $this->u32($bytes, $at + 4)) {
                    $lo = $mid + 1;
                } else {
                    return true;
                }
            }

            return false;
        };
    }

    /** Format 4: segments of the basic plane; in a segment is not enough, glyph 0 means missing. */
    private function format4(string $bytes, int $sub): \Closure
    {
        $segments = intdiv($this->u16($bytes, $sub + 6), 2);

        return function (int $c) use ($bytes, $sub, $segments): bool {
            if ($c > 0xFFFF) {
                return false;
            }
            for ($s = 0; $s < $segments; $s++) {
                $end = $this->u16($bytes, $sub + 14 + 2 * $s);
                $start = $this->u16($bytes, $sub + 16 + 2 * $segments + 2 * $s);
                if ($c < $start || $c > $end) {
                    continue;
                }
                $delta = $this->u16($bytes, $sub + 16 + 4 * $segments + 2 * $s);
                $rangeAt = $sub + 16 + 6 * $segments + 2 * $s;
                $range = $this->u16($bytes, $rangeAt);
                if ($range === 0) {
                    return (($c + $delta) & 0xFFFF) !== 0;
                }
                $glyphAt = $rangeAt + $range + 2 * ($c - $start);

                return $glyphAt + 2 <= strlen($bytes) && $this->u16($bytes, $glyphAt) !== 0;
            }

            return false;
        };
    }

    private function base128(string $bytes, int &$at): int
    {
        $value = 0;
        for ($i = 0; $i < 5; $i++) {
            if ($at >= strlen($bytes)) {
                $this->fail('not_a_font');
            }
            $byte = ord($bytes[$at++]);
            $value = ($value << 7) | ($byte & 0x7F);
            if (! ($byte & 0x80)) {
                return $value;
            }
        }
        $this->fail('not_a_font');
    }

    private function u16(string $bytes, int $at): int
    {
        return $at + 2 <= strlen($bytes) ? unpack('n', $bytes, $at)[1] : 0;
    }

    private function u32(string $bytes, int $at): int
    {
        return $at + 4 <= strlen($bytes) ? unpack('N', $bytes, $at)[1] : 0;
    }

    private function localPath(string $path): ?string
    {
        // GD reads fonts from a file: the disk's own local path (the certificates disk is local).
        $disk = $this->images->disk();

        return $disk->exists($path) ? $disk->path($path) : null;
    }

    /** @return array{library: list<array<string, mixed>>, templates: array<string, string>} */
    private function stored(): array
    {
        $data = json_decode((string) $this->settings->get(self::SETTING), true);
        $library = [];
        foreach ((array) ($data['library'] ?? []) as $font) {
            if (is_array($font) && is_string($font['id'] ?? null) && preg_match('/^[a-z0-9]{24}$/', $font['id'])
                && isset(self::FORMATS[$font['format'] ?? '']) && ($font['path'] ?? '') === 'fonts/'.$font['id'].'.'.$font['format']) {
                $library[] = ['id' => $font['id'], 'name' => (string) ($font['name'] ?? 'Font'), 'format' => $font['format'], 'path' => $font['path'],
                    'size' => (int) ($font['size'] ?? 0), 'covers' => array_values(array_filter((array) ($font['covers'] ?? []), 'is_string'))];
            }
        }
        $ids = array_column($library, 'id');
        $templates = array_filter((array) ($data['templates'] ?? []), fn ($id, $template) => in_array($template, Design::TEMPLATES, true) && in_array($id, $ids, true), ARRAY_FILTER_USE_BOTH);

        return ['library' => $library, 'templates' => $templates];
    }

    private function save(array $stored): void
    {
        $this->settings->set(self::SETTING, json_encode(['library' => array_values($stored['library']), 'templates' => (object) $stored['templates']], JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, string> $params */
    private function fail(string $key, array $params = []): never
    {
        throw new ValidationException(['font' => $this->translator->trans('ernestdefoe-syllabus.api.'.$key, $params)]);
    }
}
