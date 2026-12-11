<?php

namespace ErnestDefoe\Syllabus\Api;

use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;

/** For controllers that refuse input: they inject the translator as $translator. */
trait ReportsInvalidInput
{
    protected TranslatorInterface $translator;

    /** @param array<string, string> $params */
    protected function invalid(string $field, string $key, array $params = []): never
    {
        throw new ValidationException([$field => $this->translator->trans('ernestdefoe-syllabus.api.'.$key, $params)]);
    }
}
