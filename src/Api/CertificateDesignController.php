<?php

namespace ErnestDefoe\Syllabus\Api;

use ErnestDefoe\Syllabus\Certificates\CustomFonts;
use ErnestDefoe\Syllabus\Certificates\Design;
use ErnestDefoe\Syllabus\Certificates\Images;
use ErnestDefoe\Syllabus\Course;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The forum's default certificate design, and the images of either design.
 *
 *   GET|PATCH /api/syllabus/certificate-design                   admins
 *   POST|DELETE /api/syllabus/certificate-design/{kind}          admins
 *   POST|DELETE /api/syllabus/courses/{id}/certificate/{kind}    who may edit the course
 *
 * {kind} is logo, background or signature; POST takes multipart `image`. A
 * course's template and signer are saved with the rest of the course.
 */
class CertificateDesignController implements RequestHandlerInterface
{
    use Concerns;
    use ReportsInvalidInput;

    public function __construct(private Design $design, private Images $images, private CustomFonts $fonts, protected TranslatorInterface $translator)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $course = null;
        if (Arr::get($request->getAttributes(), 'routeParameters.id') !== null) {
            $course = $this->editableCourse($request, $actor);
        } else {
            $actor->assertAdmin();
        }

        $stored = $course ? $this->design->course($course) : $this->design->forum();
        $kind = (string) Arr::get($request->getAttributes(), 'routeParameters.kind', '');

        if ($kind === '') {
            if ($request->getMethod() === 'PATCH') {
                $body = $this->body($request);
                $stored = array_filter(array_merge($stored, $this->design->text($body)), fn ($v) => $v !== '');
                $this->design->saveForum($stored);
                if (isset($body['fontTemplates']) && is_array($body['fontTemplates'])) {
                    $this->fonts->choose($body['fontTemplates']);
                }
            }

            return new JsonResponse(['data' => $this->design->editable($stored) + $this->fonts->editable()]);
        }

        $old = $stored[$kind] ?? null;
        if ($request->getMethod() === 'DELETE') {
            unset($stored[$kind]);
        } else {
            $file = $request->getUploadedFiles()['image'] ?? null;
            if (! $file instanceof UploadedFileInterface) {
                $this->invalid($kind, 'upload_failed');
            }
            $stored[$kind] = $this->images->store($file, $kind);
        }

        if ($course) {
            $this->design->saveCourse($course, $stored);
            $course->save();
        } else {
            $this->design->saveForum($stored);
        }
        if ($old && $old !== ($stored[$kind] ?? null)) {
            $this->images->delete($old);
        }

        return $this->answer($stored);
    }

    private function answer(array $stored): JsonResponse
    {
        return new JsonResponse(['data' => $this->design->editable($stored)]);
    }
}
