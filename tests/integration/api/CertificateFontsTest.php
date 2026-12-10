<?php

namespace ErnestDefoe\Syllabus\Tests\integration\api;

use ErnestDefoe\Syllabus\Certificates\CustomFonts;
use ErnestDefoe\Syllabus\Certificates\Fonts;
use ErnestDefoe\Syllabus\Tests\integration\SyllabusTestCase;
use PHPUnit\Framework\Attributes\Test;

class CertificateFontsTest extends SyllabusTestCase
{
    private function fontFile(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/resources/fonts/'.$name);
    }

    /** @return array{0: int, 1: ?array, 2: string} */
    private function uploadFont(string $bytes, string $filename, int $actor = 1): array
    {
        return $this->multipart('/api/syllabus/certificate-fonts', $actor, [], ['font' => $this->file($bytes, $filename, 'application/octet-stream')]);
    }

    /** A TrueType font whose table directory also lists an "SVG " table. */
    private function withSvgTable(string $ttf): string
    {
        $count = unpack('n', $ttf, 4)[1];
        for ($i = 0; $i < $count; $i++) {
            $at = 12 + 16 * $i;
            if (substr($ttf, $at, 4) === 'name') {
                return substr_replace($ttf, 'SVG ', $at, 4);
            }
        }
        $this->fail('no name table');
    }

    #[Test]
    public function admins_upload_woff2_truetype_and_opentype_fonts_checked_by_their_bytes(): void
    {
        [$status, $body, $raw] = $this->uploadFont($this->fontFile('Vazirmatn-Regular.ttf'), 'Vazirmatn.ttf');
        $this->assertSame(200, $status, $raw);
        $this->assertSame('Vazirmatn', $body['data']['fonts'][0]['name']);
        $this->assertSame('ttf', $body['data']['fonts'][0]['format']);
        $this->assertTrue($body['data']['fonts'][0]['drawsShareImage']);

        [$status, $body, $raw] = $this->uploadFont($this->fontFile('web/Lato-Regular.woff2'), 'Lato.woff2');
        $this->assertSame(200, $status, $raw);
        $this->assertSame('woff2', $body['data']['fonts'][1]['format']);
        $this->assertFalse($body['data']['fonts'][1]['drawsShareImage']);

        $library = $this->app()->getContainer()->make(CustomFonts::class)->library();
        $this->assertContains('arabic', $library[0]['covers']);
        $this->assertContains('persian', $library[0]['covers']);
        $this->assertSame([], $library[1]['covers']);

        // Not fonts, or not allowed: an SVG font, a PNG named .ttf, WOFF 1, SVG glyphs, empty, too big.
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><defs><font id="x"><glyph unicode="a"/></font></defs><script>alert(1)</script></svg>';
        foreach ([
            [$svg, 'evil.svg', 'not_a_font'],
            [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'x.ttf', 'not_a_font'],
            ['wOFF'.str_repeat("\0", 60), 'old.woff', 'not_a_font'],
            [$this->withSvgTable($this->fontFile('Vazirmatn-Regular.ttf')), 'color.ttf', 'svg_font'],
            ["\x00\x01\x00\x00".str_repeat("\xFF", 40), 'broken.ttf', 'not_a_font'],
            ['OTTO'.str_repeat("\0", CustomFonts::MAX_BYTES), 'huge.otf', 'font_too_big'],
        ] as [$bytes, $name, $error]) {
            [$status, $body] = $this->uploadFont($bytes, $name);
            $this->assertSame(422, $status, $name);
            $this->assertSame(resolve('translator')->trans('ernestdefoe-syllabus.api.'.$error, ['{mb}' => '10']), $body['errors'][0]['detail'], $name);
        }
        $this->assertCount(2, $this->app()->getContainer()->make(CustomFonts::class)->library());
    }

    #[Test]
    public function only_admins_manage_fonts(): void
    {
        foreach ([2, 4, 6] as $actor) {
            [$status] = $this->uploadFont($this->fontFile('Vazirmatn-Regular.ttf'), 'V.ttf', $actor);
            $this->assertSame(403, $status, "user $actor");
        }
        [, $body] = $this->uploadFont($this->fontFile('Vazirmatn-Regular.ttf'), 'V.ttf');
        $id = $body['data']['fonts'][0]['id'];
        foreach ([2, 4, 6] as $actor) {
            [$status] = $this->json('DELETE', "/api/syllabus/certificate-fonts/$id", $actor);
            $this->assertSame(403, $status, "user $actor");
            [$status] = $this->json('PATCH', '/api/syllabus/certificate-design', $actor, ['data' => ['fontTemplates' => ['classic' => $id]]]);
            $this->assertSame(403, $status, "user $actor");
        }
    }

    #[Test]
    public function a_templates_font_draws_its_certificates_and_is_served_safely(): void
    {
        [, $body] = $this->uploadFont($this->fontFile('Vazirmatn-Bold.ttf'), 'Display.ttf');
        $id = $body['data']['fonts'][0]['id'];
        [$status, $body] = $this->json('PATCH', '/api/syllabus/certificate-design', 1, ['data' => ['template' => 'classic', 'fontTemplates' => ['classic' => $id, 'modern' => 'nope', 'nonsense' => $id]]]);
        $this->assertSame(200, $status);
        $this->assertSame(['classic' => $id], $body['data']['fontTemplates']);

        $course = $this->course(['title' => 'آموزش برنامه‌نویسی']);
        $lesson = $this->lesson($course['id']);
        $this->enrol($course['id']);
        $this->complete($lesson['id']);
        $code = (string) $this->database()->table('syllabus_certificates')->value('code');

        // The page, print and download (SVG): the font first, the template's after it.
        $svg = (string) $this->send($this->request('GET', "/api/syllabus/certificates/$code/svg"))->getBody();
        $this->assertStringContainsString("font-family:SylCustom;font-display:block;src:url('http://localhost/api/syllabus/fonts/custom-$id?v=", $svg);
        $this->assertStringContainsString("format('truetype')", $svg);
        $this->assertStringContainsString('font-family="SylCustom, SylCrimson', $svg);
        $this->assertStringContainsString('>آموزش برنامه‌نویسی</text>', $svg);
        // The share image draws with it too.
        $jpeg = $this->send($this->request('GET', "/api/syllabus/certificates/$code/image"));
        $this->assertSame('image/jpeg', $jpeg->getHeaderLine('Content-Type'));

        // Served with the type its bytes proved, to anyone holding a certificate link.
        $font = $this->send($this->request('GET', "/api/syllabus/fonts/custom-$id"));
        $this->assertSame(200, $font->getStatusCode());
        $this->assertSame('font/ttf', $font->getHeaderLine('Content-Type'));
        $this->assertSame($this->fontFile('Vazirmatn-Bold.ttf'), (string) $font->getBody());
        $this->assertSame((string) strlen($this->fontFile('Vazirmatn-Bold.ttf')), $font->getHeaderLine('Content-Length'));
        $this->assertSame('nosniff', $font->getHeaderLine('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', $font->getHeaderLine('Content-Security-Policy'));
        $this->assertSame(404, $this->send($this->request('GET', '/api/syllabus/fonts/custom-'.str_repeat('a', 24)))->getStatusCode());

        // Removing it removes its file and its use.
        [$status, $body] = $this->json('DELETE', "/api/syllabus/certificate-fonts/$id", 1);
        $this->assertSame(200, $status);
        $this->assertSame([], $body['data']['fonts']);
        $this->assertSame(404, $this->send($this->request('GET', "/api/syllabus/fonts/custom-$id"))->getStatusCode());
        $svg = (string) $this->send($this->request('GET', "/api/syllabus/certificates/$code/svg"))->getBody();
        $this->assertStringNotContainsString('SylCustom', $svg);
    }

    #[Test]
    public function the_share_image_uses_a_font_only_for_text_it_covers(): void
    {
        $this->assertTrue(Fonts::covers(['latin'], 'Jordan Rivera, 2026!'));
        $this->assertFalse(Fonts::covers(['latin'], 'محمد'));
        $this->assertTrue(Fonts::covers(['arabic', 'persian'], 'ﻣﺤﻤﺪ ﺭﺿﺎﯾﯽ'));
        $this->assertFalse(Fonts::covers(['arabic'], 'ﮔﻞ'), 'Persian letters need the Persian forms');
        $this->assertFalse(Fonts::covers(['latin', 'arabic', 'persian'], '王小明'));

        $custom = ['file' => '/fonts/custom.ttf', 'format' => 'ttf', 'covers' => ['latin']];
        $this->assertSame('/fonts/custom.ttf', Fonts::file('Jordan', 'Lato-Bold', $custom));
        $this->assertStringEndsWith('Vazirmatn-Bold.ttf', Fonts::file('ﻣﺤﻤﺪ', 'Lato-Bold', $custom));
        $this->assertStringEndsWith('Lato-Bold.ttf', Fonts::file('Jordan', 'Lato-Bold', ['format' => 'woff2'] + $custom), 'GD never draws WOFF2');
    }
}
