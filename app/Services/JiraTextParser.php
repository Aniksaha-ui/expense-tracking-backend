<?php

namespace App\Services;

use Carbon\CarbonImmutable;

/**
 * Reads a work log: a date, then one task per line for that date.
 *
 *   10-10-2026
 *   Task 1 1h
 *   Task 2 - 1h 30m
 *   P(Pending) Task 3 1h
 *
 * Dates are dd-mm-yyyy or yyyy-mm-dd. A task is done unless it starts with P (pending) or T (todo).
 */
class JiraTextParser
{
    /** Letter => Jira status category, which is the same on every Jira site whatever the statuses are called. */
    private const STATUSES = ['D' => 'done', 'P' => 'indeterminate', 'T' => 'new'];

    /**
     * @return list<array{date: string, tasks: list<array{summary: string, status: string, minutes: int|null}>}>
     *
     * @throws \DomainException naming the first line that cannot be read
     */
    public function parse(string $text): array
    {
        $groups = [];
        $date = null;

        foreach (preg_split('/\R/', $text) as $index => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $number = $index + 1;
            if (preg_match('/^\d{1,4}[-\/.]\d{1,2}[-\/.]\d{1,4}$/', $line)) {
                $date = $this->date($line) ?? throw new \DomainException("Line $number: \"$line\" is not a valid date. Use dd-mm-yyyy.");
            } elseif ($date === null) {
                throw new \DomainException("Line $number: start with a date (dd-mm-yyyy), then add tasks under it.");
            } else {
                $groups[$date][] = $this->task($line) ?? throw new \DomainException("Line $number: \"$line\" has no task title.");
            }
        }
        if (! $groups) {
            throw new \DomainException('Add at least one task under a date.');
        }

        return array_map(fn (string $day, array $tasks) => ['date' => $day, 'tasks' => $tasks], array_keys($groups), $groups);
    }

    private function date(string $value): ?string
    {
        [$first, $month, $last] = array_map('intval', preg_split('/[-\/.]/', $value));
        [$year, $day] = $first > 31 ? [$first, $last] : [$last, $first];

        return $year >= 2000 && $year <= 2100 && checkdate($month, $day, $year) ? CarbonImmutable::create($year, $month, $day)->toDateString() : null;
    }

    private function task(string $line): ?array
    {
        $status = 'D';
        // A bare letter must be a capital, so that a title such as "p value check" is left alone.
        if (preg_match('/^([DPTdpt])\s*\([^)]*\)\s*[:.-]?\s*(.*)$/u', $line, $m) || preg_match('/^([DPT])(?:\s*[:.-]\s+|\s+)(.*)$/u', $line, $m)) {
            [$status, $line] = [strtoupper($m[1]), $m[2]];
        }
        $minutes = null;
        if (preg_match('/^(.*?)(?:^|\s+(?:[-–—]\s*)?)(?:(\d+(?:\.\d+)?)\s*h(?:\s*(\d+)\s*m)?|(\d+)\s*m)$/iu', $line, $time, PREG_UNMATCHED_AS_NULL)) {
            $line = $time[1];
            $minutes = (int) round((float) $time[2] * 60) + (int) $time[3] + (int) $time[4] ?: null;
        }
        $line = trim($line);

        return $line === '' ? null : ['summary' => mb_substr($line, 0, 255), 'status' => self::STATUSES[$status], 'minutes' => $minutes];
    }
}
