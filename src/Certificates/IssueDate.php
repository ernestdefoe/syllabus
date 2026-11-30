<?php

namespace Ernestdefoe\Syllabus\Certificates;

use Carbon\Carbon;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The date written on a certificate ("November 28, 2026"), in the forum's language. With Astrolabe
 * on, Astrolabe\AstrolabeIssueDate writes it in the forum's calendar and digits instead.
 */
class IssueDate
{
    public function __construct(private TranslatorInterface $translator)
    {
    }

    public function of(Carbon $issued): string
    {
        return $issued->copy()->locale($this->translator->getLocale())->isoFormat('LL');
    }
}
