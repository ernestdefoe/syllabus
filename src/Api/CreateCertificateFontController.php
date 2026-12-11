<?php

namespace ErnestDefoe\Syllabus\Api;

use ErnestDefoe\Syllabus\Certificates\CustomFonts;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * POST /api/syllabus/certificate-fonts — an admin adds a font to the
 * certificate font library (see CustomFonts): multipart `font`, optional
 * `name`. A file upload, so not a JSON:API resource. Answers with the
 * library and each template's font, as the admin page shows them.
 */
class CreateCertificateFontController implements RequestHandlerInterface
{
    use Concerns;
    use ReportsInvalidInput;

    public function __construct(private CustomFonts $fonts, protected TranslatorInterface $translator)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $file = $request->getUploadedFiles()['font'] ?? null;
        if (! $file instanceof UploadedFileInterface) {
            $this->invalid('font', 'upload_failed');
        }
        $name = Arr::get((array) $request->getParsedBody(), 'name');
        $this->fonts->add($file, is_string($name) ? $name : '');

        return new JsonResponse(['data' => $this->fonts->editable()]);
    }
}
