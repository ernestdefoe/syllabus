<?php

namespace ErnestDefoe\Syllabus\Api;

use ErnestDefoe\Syllabus\Certificates\CustomFonts;
use Flarum\Http\RequestUtil;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * DELETE /api/syllabus/certificate-fonts/{id} — an admin removes a font
 * from the certificate font library, and from every template using it.
 * Answers with the library as the admin page shows it.
 */
class DeleteCertificateFontController implements RequestHandlerInterface
{
    public function __construct(private CustomFonts $fonts)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertAdmin();

        $this->fonts->remove((string) Arr::get($request->getAttributes(), 'routeParameters.id'));

        return new JsonResponse(['data' => $this->fonts->editable()]);
    }
}
