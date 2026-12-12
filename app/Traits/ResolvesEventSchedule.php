<?php

namespace App\Traits;

use App\Models\EventSchedule;

trait ResolvesEventSchedule
{
    protected function resolveSchedule($eventId, $programmeId, $date, $section, $batch, $semester)
    {
        return EventSchedule::where('event_id', $eventId)
            ->where('programme_id', $programmeId)
            ->where('section', $section)
            ->where('batch', $batch)
            ->where('semester', $semester)
            ->whereDate('event_date', $date)
            ->first();
    }

    /**
     * Limit a registration/attendance query (anything with a `student`
     * relation) to students who actually belong to the schedule's class.
     *
     * A schedule row can hold registrations from another class when an admin
     * edits the schedule's programme/section after students registered — those
     * stale rows must not show up when searching for the new class.
     */
    protected function onlyScheduleStudents($query, EventSchedule $schedule)
    {
        return $query->whereHas('student', function ($q) use ($schedule) {
            if ($schedule->programme_id) {
                $q->where('programme_id', $schedule->programme_id);
            }
            if ($schedule->section) {
                $q->whereRaw('LOWER(section) = ?', [strtolower($schedule->section)]);
            }
            if ($schedule->batch) {
                $q->where('batch', $schedule->batch);
            }
            if ($schedule->semester) {
                $q->where('semester', $schedule->semester);
            }
        });
    }
}
