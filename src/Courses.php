<?php

namespace Ernestdefoe\Syllabus;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;

/**
 * Courses as other extensions see them. Part of Syllabus's public contract
 * (see the README): other extensions may resolve this class and call its
 * methods, and their signatures and results are stable.
 */
class Courses
{
    public const ATTACHABLE_LIMIT = 100;
    public const LABELS_LIMIT = 500;

    /**
     * The ids of the courses a viewer may open, as a query (one column, `id`)
     * to use as a subquery. The rule is Syllabus's own: anyone who may view
     * courses sees published ones; instructors also see the drafts they teach;
     * course managers see all of them; someone without "View courses" sees none.
     */
    public function visibleIdsTo(User $user): Builder
    {
        return Course::query()->visibleTo($user)->select('id')->toBase();
    }

    /**
     * Titles and slugs for course ids, for labels and links (the forum route
     * is `syllabus.course`, with the id and slug as `{id}-{slug}`). Pass the
     * viewer as $actor to keep only courses they may open; without one, every
     * existing course of the ids is labelled, so filter the ids yourself first
     * (with visibleIdsTo). Unknown ids are left out; at most 500 ids.
     *
     * @param list<int> $ids
     * @return array<int, array{title: string, slug: string}>
     */
    public function labels(array $ids, ?User $actor = null): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0))), 0, self::LABELS_LIMIT);
        if (! $ids) {
            return [];
        }

        $query = $actor ? Course::query()->visibleTo($actor) : Course::query();

        return $query->whereIn('id', $ids)->get(['id', 'title', 'slug'])
            ->mapWithKeys(fn (Course $course) => [(int) $course->id => ['title' => (string) $course->title, 'slug' => (string) $course->slug]])
            ->all();
    }

    /**
     * The published courses a user may attach something to (a quiz, a
     * resource): the ones they teach and may still edit (owner or
     * co-instructor, with "Create and teach courses"), or every published
     * course for course managers and admins. Ordered by title, at most
     * $limit (1–100). A guest may attach to none.
     *
     * @return list<array{id: int, title: string}>
     */
    public function attachableBy(User $user, int $limit = 50): array
    {
        if ($user->isGuest()) {
            return [];
        }

        $query = Course::query()->where('status', 'published');
        if (! Access::isManager($user)) {
            if (! $user->hasPermission('syllabus.create')) {
                return [];
            }
            $query->where(fn ($q) => $q->where('user_id', $user->id)
                ->orWhereIn('id', fn ($sub) => $sub->select('course_id')->from('syllabus_instructors')->where('user_id', $user->id)));
        }

        return $query->orderBy('title')->orderBy('id')->limit(max(1, min(self::ATTACHABLE_LIMIT, $limit)))->get(['id', 'title'])
            ->map(fn (Course $course) => ['id' => (int) $course->id, 'title' => (string) $course->title])
            ->values()->all();
    }
}
