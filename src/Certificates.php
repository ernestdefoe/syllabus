<?php

namespace Ernestdefoe\Syllabus;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;

/**
 * Who holds a certificate where. Part of Syllabus's public contract (see the
 * README): other extensions may resolve this class and call its methods, and
 * their signatures and results are stable. (The Certificates\ namespace next
 * to it holds the certificate designer; this class is only the read.).
 */
class Certificates
{
    /**
     * The ids of the courses a member holds a certificate for, as a query
     * (one column, `course_id`) to use as a subquery, so a caller's own check
     * stays one query:
     *
     *     $query->whereIn('syllabus_course_id', resolve(Certificates::class)->courseIdsFor($actor));
     *
     * A guest holds none: the query matches no rows. Certificates never
     * expire and are never revoked; one whose course was deleted keeps no
     * course to match.
     */
    public function courseIdsFor(User $user): Builder
    {
        $query = Certificate::query()->toBase()->select('course_id')->whereNotNull('course_id');

        return $user->isGuest() ? $query->whereRaw('1 = 0') : $query->where('user_id', $user->id);
    }
}
