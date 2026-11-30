<?php

namespace Ernestdefoe\Syllabus\Astrolabe;

use Carbon\Carbon;
use Ernestdefoe\Syllabus\Certificates\IssueDate;
use ErnestDefoe\Astrolabe\Formatter;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The certificate's date in the forum's calendar and digits ("۷ آذر ۱۴۰۵"). The forum's choice,
 * not the viewer's: a certificate is one drawing, shared and verified by anyone.
 */
class AstrolabeIssueDate extends IssueDate
{
    public function __construct(private Formatter $formatter, TranslatorInterface $translator)
    {
        parent::__construct($translator);
    }

    public function of(Carbon $issued): string
    {
        return $this->formatter->date($issued);
    }
}
