<?php

namespace Ernestdefoe\Syllabus\Astrolabe;

use Ernestdefoe\Syllabus\Certificates\IssueDate;
use Flarum\Foundation\AbstractServiceProvider;

/** Registered only while Astrolabe is enabled (extend.php), so its classes are there. */
class AstrolabeServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->bind(IssueDate::class, AstrolabeIssueDate::class);
    }
}
