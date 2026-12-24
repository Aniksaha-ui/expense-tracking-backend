<?php

namespace App\Services;

/**
 * Reads the daily work format, one task per line under a date:
 *
 *   2026-12-01
 *   D(Done) Task 1  1h
 *   P(Pending) Task 2  1h 30m
 *   T(Todo) Task 3
 */
class JiraTextParser
{
    /** Letter => Jira status category, which is the same on every Jira site whatever the statuses are called. */
    private const STATUSES = ['D' => 'done', 'P' => 'indeterminate', 'T' => 'new'];

    /**
     * @return list<array<string, mixed>>|null null when the text is not in this format
     *
     * @throws \DomainException when it is in this format but a line cannot be read
     */
    public function parse(string $text): ?array
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/', $text)), fn (string $line) => $line !== '');
        $groups = [];
        $date = null;
        $dated = false;
        $unread = null;

        foreach ($lines as $index => $line) {
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $line, $m)) {
                if (! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                    throw new \DomainException("$line is not a real date.");
                }
                $date = $line;
                $dated = true;
            } elseif ($task = $this->task($line)) {
                $groups[$date ?? ''] ??= ['epic' => '', 'description' => '', 'date' => $date, 'tasks' => []];
                $groups[$date ?? '']['tasks'][] = $task;
            } else {
                $unread ??= 'Line '.($index + 1).' could not be read: "'.mb_substr($line, 0, 80).'". Write it like: D(Done) Task name 1h';
            }
        }

        if ($unread !== null) {
            return $dated ? throw new \DomainException($unread) : null;
        }

        return $groups ? array_values($groups) : ($dated ? throw new \DomainException('There are no tasks under that date.') : null);
    }

    private function task(string $line): ?array
    {
        if (! preg_match('/^([DPT])(?:\s*\([^)]*\)\s*[:.-]?\s*|\s*[:.-]\s+|\s+)(.+)$/iu', $line, $m)) {
            return null;
        }
        $summary = trim($m[2]);
        $minutes = null;
        if (preg_match('/^(.+?)\s+(?:(\d+(?:\.\d+)?)\s*h(?:\s*(\d+)\s*m)?|(\d+)\s*m)$/iu', $summary, $time, PREG_UNMATCHED_AS_NULL)) {
            $summary = $time[1];
            $minutes = (int) round((float) $time[2] * 60) + (int) $time[3] + (int) $time[4] ?: null;
        }

        return ['summary' => mb_substr($summary, 0, 255), 'description' => '', 'status' => self::STATUSES[strtoupper($m[1])], 'minutes' => $minutes];
    }
}
