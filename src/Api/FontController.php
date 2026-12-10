<?php

namespace ErnestDefoe\Syllabus\Api;

use ErnestDefoe\Syllabus\Certificates\CustomFonts;
use ErnestDefoe\Syllabus\Certificates\Fonts;
use ErnestDefoe\Syllabus\Certificates\Images;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * GET /api/syllabus/fonts/{name} — one of the certificate's bundled woff2
 * fonts, by an allow-listed name. Served by PHP (with no file extension in
 * the address) so it works whether or not the forum republishes extension
 * assets, and cached for a year: the address carries the renderer's version.
 * The files come from the read-only syllabus-fonts disk; an admin's own
 * fonts (`custom-<id>`) from CustomFonts, with the type their bytes proved.
 */
class FontController implements RequestHandlerInterface
{
    public function __construct(private Factory $filesystems, private CustomFonts $custom)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = (string) Arr::get($request->getAttributes(), 'routeParameters.name');
        $headers = [
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];

        // An admin's font: its own random id never changes, so it caches like the bundled ones.
        if (str_starts_with($name, 'custom-')) {
            $font = $this->custom->file(substr($name, 7));
            if (! $font) {
                return new EmptyResponse(404);
            }
            $disk = $this->filesystems->disk(Images::DISK);

            return new Response(new Stream($disk->readStream($font[0])), 200, $headers + ['Content-Type' => $font[1], 'Content-Length' => (string) $disk->size($font[0])]);
        }

        $file = Fonts::webFile($name);
        $disk = $this->filesystems->disk('syllabus-fonts');
        if (! $file || ! $disk->exists($file)) {
            return new EmptyResponse(404);
        }

        return new Response(new Stream($disk->readStream($file)), 200, $headers + [
            'Content-Type' => 'font/woff2',
            'Content-Length' => (string) $disk->size($file),
        ]);
    }
}
