<?php

namespace App\Services;

use App\Models\CreditPoint;
use App\Models\EventSchedule;
use App\Models\Student;
use App\Models\StudentEventRegistration;

/**
 * Student credit summary for the current semester.
 *
 *   scheduled = credits of all events scheduled for the student
 *               (their programme / section / batch / semester, or common
 *               first-year events), published + active
 *   completed = credits of those events that have a grade entered
 *   earned    = credits of graded events that were not disqualified (grade "d")
 *   pending   = scheduled - completed   (events still waiting for a grade)
 *
 * Each event counts once, even if it has several dates for the student or the
 * student registered more than once.
 */
class StudentCreditService
{
    public static function summary(Student $student): array
    {
        $required = CreditPoint::where('semester', $student->semester)->value('credit_points');

        // Credit per scheduled event (an event with several dates counts once).
        $scheduledByEvent = EventSchedule::query()
            ->matchesStudent($student)
            ->whereHas('event', fn ($q) => $q->where('publish', 1)->where('is_active', 'y'))
            ->get(['id', 'event_id', 'credit_points'])
            ->groupBy('event_id')
            ->map(fn ($schedules) => (float) $schedules->max('credit_points'));

        // Grade per event: prefer a passing grade if the student has several registrations.
        $gradeByEvent = StudentEventRegistration::query()
            ->where('student_id', $student->id)
            ->whereIn('event_id', $scheduledByEvent->keys())
            ->whereNotNull('grade')
            ->get(['event_id', 'grade'])
            ->groupBy('event_id')
            ->map(fn ($regs) => $regs->contains(fn ($r) => strtolower($r->grade) !== 'd') ? 'pass' : 'd');

        $scheduled = $scheduledByEvent->sum();
        $completed = $scheduledByEvent->only($gradeByEvent->keys()->all())->sum();
        $earned = $scheduledByEvent->only($gradeByEvent->filter(fn ($g) => $g === 'pass')->keys()->all())->sum();

        return [
            'required'  => $required !== null ? (float) $required : null,
            'scheduled' => $scheduled,
            'completed' => $completed,
            'earned'    => $earned,
            'pending'   => max($scheduled - $completed, 0),
            'events'    => [
                'scheduled' => $scheduledByEvent->count(),
                'completed' => $gradeByEvent->count(),
            ],
        ];
    }

    /** 1.00 -> "1", 1.50 -> "1.5" */
    public static function format($value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }
}
