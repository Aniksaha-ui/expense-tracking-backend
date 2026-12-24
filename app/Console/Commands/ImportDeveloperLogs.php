<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportDeveloperLogs extends Command
{
    private const BATCH = 200;

    private const HEAD_BYTES = 256;

    private const MAX_DETAILS = 60000;

    protected $signature = 'developer-logs:import';

    protected $description = 'Store new lines from storage/logs in the database for the Developer Logs screen';

    private string $cutoff;

    public function handle(): int
    {
        $this->cutoff = now()->subDays(config('developer_logs.retention_days'))->toDateTimeString();
        $files = glob(config('developer_logs.path').'/*.log') ?: [];
        $stored = 0;
        foreach ($files as $file) {
            $stored += $this->importFile($file);
        }
        DB::table('developer_log_files')->whereNotIn('name', array_map('basename', $files))->delete();
        $this->info("Stored {$stored} log entries.");

        return self::SUCCESS;
    }

    private function importFile(string $file): int
    {
        $handle = @fopen($file, 'rb');
        if (! $handle) {
            $this->warn('Cannot read '.basename($file));

            return 0;
        }

        try {
            $name = basename($file);
            $state = DB::table('developer_log_files')->where('name', $name)->first();
            $position = (int) ($state->position ?? 0);
            // A shorter file or a different beginning means it was emptied or replaced: read it from the start.
            if ($state && (fstat($handle)['size'] < $position || $this->headHash($handle, $position) !== $state->head_hash)) {
                $position = 0;
            }

            $stored = 0;
            $rows = [];
            $entry = null;
            $entryStart = $position;
            fseek($handle, $position);
            while (($line = fgets($handle)) !== false) {
                // The app is still writing; leave the last entry, which this line may belong to, for the next run.
                if (! str_ends_with($line, "\n")) {
                    $position = $entry ? $entryStart : $position;
                    $entry = null;
                    break;
                }
                if (preg_match('/^\[(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)\] \S+?\.([A-Z]+): (.*)/s', $line, $match)) {
                    if ($entry) {
                        $rows[] = $entry;
                    }
                    if (count($rows) >= self::BATCH) {
                        $stored += $this->save($handle, $name, $rows, $position);
                        $rows = [];
                    }
                    $entryStart = $position;
                    $entry = ['logged_at' => $match[1], 'level' => strtolower($match[2]), 'source' => $name, 'text' => $match[3]];
                } elseif ($entry && strlen($entry['text']) < self::MAX_DETAILS) {
                    $entry['text'] .= $line;
                }
                $position += strlen($line);
            }
            if ($entry) {
                $rows[] = $entry;
            }

            return $stored + $this->save($handle, $name, $rows, $position);
        } finally {
            fclose($handle);
        }
    }

    /** Entries and the file position are saved together, so a failed run is repeated without duplicates. */
    private function save($handle, string $name, array $entries, int $position): int
    {
        $rows = array_map($this->toRow(...), array_filter($entries, fn (array $entry) => $entry['logged_at'] >= $this->cutoff));
        $next = ftell($handle);
        $hash = $this->headHash($handle, $position);
        fseek($handle, $next);

        DB::transaction(function () use ($name, $rows, $position, $hash) {
            DB::table('developer_logs')->insert(array_values($rows));
            DB::table('developer_log_files')->updateOrInsert(['name' => $name], ['position' => $position, 'head_hash' => $hash]);
        });

        return count($rows);
    }

    private function toRow(array $entry): array
    {
        // The live CLI has no mbstring, and its polyfill neither cuts by bytes nor repairs broken UTF-8; the html functions do the repair.
        $text = trim(htmlspecialchars_decode(htmlspecialchars(substr($entry['text'], 0, self::MAX_DETAILS), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES));
        // Laravel writes "message {json context}"; stack traces continue on the next lines.
        [$message, $details] = preg_split('/ (?=\{")|\n/', $text, 2) + [1 => null];
        preg_match('/"trace_id":"([\w.-]{8,64})"/', $entry['text'], $trace);

        return [
            'logged_at' => $entry['logged_at'],
            'level' => $entry['level'],
            'source' => mb_substr($entry['source'], 0, 150),
            'trace_id' => $trace[1] ?? null,
            'message' => mb_substr($message, 0, 1000),
            'details' => $details,
        ];
    }

    private function headHash($handle, int $position): string
    {
        $length = min($position, self::HEAD_BYTES);
        rewind($handle);

        return sha1($length ? (string) fread($handle, $length) : '');
    }
}
