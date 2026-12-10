<?php

declare(strict_types=1);

namespace App\Memory;

use App\ObservationalMemory\Observer\SessionEventDTO;

/**
 * Read-only AGY transcripts: `<brain path>/<lowercase session uuid>/.system_generated/logs/transcript.jsonl`.
 *
 * The AGY brain path stores every project's sessions flat, so transcripts cannot be attributed
 * to a registered project: sessionIds() is always [] and observe signals are the only entry.
 * Transcripts are append-only JSONL, so the 1-based physical line number is the stable sequence
 * number. Records are mapped onto the canonical Hatfield event shapes OmSourceBlockBuilder
 * renders, so the Observer, coverage and recall stay source-agnostic. Never writes transcripts
 * and never accepts client paths.
 */
final readonly class AgyTranscriptReader implements SessionSourceReader
{
    /** AGY session ids are lowercase UUIDs; anything else is not a session directory name. */
    public const string SESSION_ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    private const string TRANSCRIPT_DIRECTORY = '.system_generated';
    private const string LOGS_DIRECTORY = 'logs';
    private const string TRANSCRIPT_FILENAME = 'transcript.jsonl';

    private const string RECORD_USER_INPUT = 'USER_INPUT';
    private const string RECORD_PLANNER_RESPONSE = 'PLANNER_RESPONSE';
    private const string RECORD_TOOL_RESULT = 'GENERIC';

    private const string FIELD_REQUEST = 'USER_REQUEST';
    private const string FIELD_CONTENT = 'content';
    private const string FIELD_TOOL_CALLS = 'tool_calls';
    private const string FIELD_NAME = 'name';
    private const string FIELD_ARGUMENTS = 'args';
    private const string FIELD_TIMESTAMP = 'created_at';
    private const string FIELD_IS_ERROR = 'is_error';

    /** Injected sections inside the USER_REQUEST text that are not the user's own words. */
    private const string METADATA_TAG = 'ADDITIONAL_METADATA';
    private const string SETTINGS_CHANGE_TAG = 'USER_SETTINGS_CHANGE';

    /** Canonical Hatfield event types rendered by OmSourceBlockBuilder. */
    private const string EVENT_USER = 'agent_command_applied';
    private const string EVENT_ASSISTANT = 'llm_step_completed';
    private const string EVENT_TOOL_RESULT = 'tool_execution_end';

    /** AGY records carry no tool-call ids; a call is identified by its line and position in it. */
    private const string TOOL_CALL_ID_FORMAT = 'agy:%d:%d';
    private const string FALLBACK_TOOL_NAME = 'tool';

    public function __construct(
        private string $agyBrainPath,
    ) {
    }

    /**
     * The AGY brain directory, or null when AGY transcripts are not configured or absent.
     * Flat cross-project storage: the same root for every registered project.
     */
    public function brainDirectory(): ?string
    {
        $base = rtrim(trim($this->agyBrainPath), \DIRECTORY_SEPARATOR);
        if ('' === $base) {
            return null;
        }
        clearstatcache(true, $base);

        return is_dir($base) && is_readable($base) ? $base : null;
    }

    /**
     * Flat cross-project storage: nothing enumerates a registration's AGY sessions, so backfill
     * never presents AGY availability (SessionBackfill skips this kind).
     *
     * @return list<string>
     */
    public function sessionIds(string $sourceRoot): array
    {
        return [];
    }

    /** Unterminated last lines are still being written and are ignored; ranges never end between a call and its result. */
    public function rangeEndSeqs(string $sourceRoot, string $sessionId, int $coveredSeq, int $rangeBytes): array
    {
        if ($coveredSeq < 0 || $rangeBytes < 1) {
            throw new \InvalidArgumentException('Transcript ranges require covered_seq >= 0 and range_bytes >= 1.');
        }
        $pathOrError = $this->resolveTranscriptPath($sourceRoot, $sessionId);
        if (!isset($pathOrError['path'])) {
            throw new \RuntimeException($pathOrError['message']);
        }
        $handle = @fopen($pathOrError['path'], 'rb');
        if (false === $handle) {
            throw new \RuntimeException('AGY transcript is unreadable.');
        }

        $ends = [];
        $seq = 0;
        $bytes = 0;
        /** @var list<array{id: string, name: string}> $openToolCalls */
        $openToolCalls = [];
        try {
            foreach (JsonlLines::completeLines($handle, 0, JsonlLines::size($handle)) as $read) {
                if (++$seq <= $coveredSeq) {
                    // Correlation spans the covered prefix too: a result may pair with a call
                    // read before the coverage boundary.
                    $record = $this->decode($read['line']);
                    if (null !== $record) {
                        $this->eventsFor($record, $sessionId, $seq, $openToolCalls);
                    }
                    continue;
                }
                $bytes += $read['end'] - $read['start'];
                $record = $this->decode($read['line']);
                if (null !== $record) {
                    $this->eventsFor($record, $sessionId, $seq, $openToolCalls);
                }
                // A requested end flushes unmatched calls, so only cut where none is waiting.
                if ($bytes >= $rangeBytes && [] === $openToolCalls) {
                    $ends[] = $seq;
                    $bytes = 0;
                }
            }
        } finally {
            fclose($handle);
        }
        if ($bytes > 0) {
            $ends[] = $seq;
        }

        return $ends;
    }

    public function readRange(string $sourceRoot, string $sessionId, int $startSeq, int $endSeq, ?SourceCheckpoint $from = null): SessionSourceRange
    {
        if ($startSeq < 1 || $endSeq < $startSeq) {
            throw new \InvalidArgumentException('Transcript range requires 1 <= start_seq <= end_seq.');
        }
        $pathOrError = $this->resolveTranscriptPath($sourceRoot, $sessionId);
        if (!isset($pathOrError['path'])) {
            throw new \RuntimeException($pathOrError['message']);
        }
        $handle = @fopen($pathOrError['path'], 'rb');
        if (false === $handle) {
            throw new \RuntimeException('AGY transcript is unreadable.');
        }

        try {
            $cut = JsonlLines::size($handle);
            $from = JsonlLines::usable($handle, $from, $cut, $startSeq);
            // Re-reading carried calls reconstructs only the calls still waiting for a result;
            // sibling calls already paired before the cut stay out.
            $carried = BudgetedRangeCollector::readCarried(
                $handle,
                $cut,
                $from->openToolCalls ?? [],
                function (string $line, int $seq) use ($sessionId): array {
                    $record = $this->decode($line);
                    /** @var list<array{id: string, name: string}> $openToolCalls */
                    $openToolCalls = [];

                    return null === $record ? [] : $this->eventsFor($record, $sessionId, $seq, $openToolCalls);
                },
            );
            $collector = new BudgetedRangeCollector($endSeq, $carried['refs']);
            $pending = new OpenToolCalls($carried['refs']);
            $openToolCalls = $this->carriedCalls($carried['events']);
            // Line numbers are positions, so a checkpoint also fixes the numbering base.
            $lineNo = $from->seq ?? 0;
            // Unterminated last lines are still being written and are never yielded.
            foreach (JsonlLines::completeLines($handle, $from->offset ?? 0, $cut) as $read) {
                ++$lineNo;
                if ($lineNo > $endSeq) {
                    break;
                }
                $record = $this->decode($read['line']);
                $events = null === $record ? [] : $this->eventsFor($record, $sessionId, $lineNo, $openToolCalls);
                foreach ($events as $event) {
                    $pending->track($event, $read['start'], $read['end']);
                }
                if ($lineNo < $startSeq) {
                    // AGY results carry no call ids, so pairing needs the open calls of every
                    // line before the requested start, not only the in-range lines.
                    continue;
                }
                if (!$collector->add($lineNo, $read['start'], $read['end'], \strlen($read['line']), $events)) {
                    break;
                }
            }

            $range = $collector->result($handle, $carried['events']);
            // Unlike Claude results, AGY results contain no call identity. Preserve the FIFO
            // even at an ordinary requested end, not just a forced budget cut.
            $end = $range->end;

            return new SessionSourceRange(
                $range->events,
                $range->lastSeq,
                null === $end ? null : new SourceCheckpoint($end->seq, $end->offset, $end->boundaryHash, $pending->sorted()),
                $range->truncated,
                $range->carried,
            );
        } finally {
            fclose($handle);
        }
    }

    public function loadForSession(string $sourceRoot, string $sessionId, array $seqs, ?callable $checkpoint = null, ?SourceCheckpoint $from = null): array
    {
        /** @var array<int, true> $wanted */
        $wanted = [];
        foreach ($seqs as $seq) {
            if ($seq >= 1) {
                $wanted[$seq] = true;
            }
        }
        if ([] === $wanted) {
            return [];
        }
        $maxSeq = max(array_keys($wanted));

        $pathOrError = $this->resolveTranscriptPath($sourceRoot, $sessionId);
        if (!isset($pathOrError['path'])) {
            return $pathOrError;
        }
        $handle = @fopen($pathOrError['path'], 'rb');
        if (false === $handle) {
            return $this->failure(MemoryErrorCode::EventsUnreadable, 'AGY transcript is unreadable.');
        }

        $events = [];
        try {
            $cut = JsonlLines::size($handle);
            $from = JsonlLines::usable($handle, $from, $cut, min(array_keys($wanted)));
            $lineNo = $from->seq ?? 0;
            foreach (JsonlLines::completeLines($handle, $from->offset ?? 0, $cut) as $read) {
                if (null !== $checkpoint && \is_array($interrupt = $checkpoint())) {
                    return $interrupt;
                }
                ++$lineNo;
                if ($lineNo > $maxSeq) {
                    break;
                }
                if (!isset($wanted[$lineNo])) {
                    continue;
                }
                try {
                    $record = $this->decode($read['line']);
                } catch (\RuntimeException $e) {
                    return $this->failure(MemoryErrorCode::EventsUnreadable, $e->getMessage());
                }
                if (null === $record) {
                    continue;
                }
                $type = \is_string($record['type'] ?? null) ? $record['type'] : '';
                $events[] = [
                    'run_id' => $sessionId,
                    'seq' => $lineNo,
                    'type' => $type,
                    'created_at' => \is_string($record[self::FIELD_TIMESTAMP] ?? null) ? $record[self::FIELD_TIMESTAMP] : '',
                    'payload' => $this->evidencePayload($record, $type),
                ];
            }
        } catch (\RuntimeException $e) {
            return $this->failure(MemoryErrorCode::EventsUnreadable, $e->getMessage());
        } finally {
            fclose($handle);
        }

        return $events;
    }

    /**
     * Extract the user request from AGY's content envelope, omitting injected metadata.
     *
     * @param array<string, mixed> $record
     */
    private function userRequestText(array $record): string
    {
        $content = \is_string($record[self::FIELD_CONTENT] ?? null) ? $record[self::FIELD_CONTENT] : '';
        $request = 1 === preg_match('#<'.self::FIELD_REQUEST.'>(.*?)</'.self::FIELD_REQUEST.'>#s', $content, $matches)
            ? $matches[1] : $content;

        return trim((string) preg_replace(
            [self::sectionPattern(self::METADATA_TAG), self::sectionPattern(self::SETTINGS_CHANGE_TAG)],
            '',
            $request,
        ));
    }

    private static function sectionPattern(string $tag): string
    {
        return '#<'.$tag.'>.*?</'.$tag.'>#s';
    }

    /**
     * @param array<string, mixed>                  $record
     * @param list<array{id: string, name: string}> $openToolCalls FIFO of calls still waiting for
     *                                                             a GENERIC result, updated in place
     *
     * @return list<SessionEventDTO>
     */
    private function eventsFor(array $record, string $sessionId, int $seq, array &$openToolCalls): array
    {
        $type = \is_string($record['type'] ?? null) ? $record['type'] : '';
        $createdAt = \is_string($record[self::FIELD_TIMESTAMP] ?? null) ? $record[self::FIELD_TIMESTAMP] : '';

        if (self::RECORD_USER_INPUT === $type) {
            $text = $this->userRequestText($record);

            return '' === $text ? [] : [new SessionEventDTO($sessionId, $seq, 0, self::EVENT_USER, ['text' => $text], $createdAt)];
        }

        if (self::RECORD_PLANNER_RESPONSE === $type) {
            $toolCalls = [];
            $index = 0;
            foreach (\is_array($record[self::FIELD_TOOL_CALLS] ?? null) ? $record[self::FIELD_TOOL_CALLS] : [] as $call) {
                if (!\is_array($call)) {
                    continue;
                }
                $id = \sprintf(self::TOOL_CALL_ID_FORMAT, $seq, $index++);
                $name = \is_string($call[self::FIELD_NAME] ?? null) && '' !== $call[self::FIELD_NAME] ? $call[self::FIELD_NAME] : self::FALLBACK_TOOL_NAME;
                $toolCalls[] = ['id' => $id, 'name' => $name, 'arguments' => $call[self::FIELD_ARGUMENTS] ?? []];
                $openToolCalls[] = ['id' => $id, 'name' => $name];
            }
            $content = \is_string($record[self::FIELD_CONTENT] ?? null) ? $record[self::FIELD_CONTENT] : '';
            // Thinking-only records are ignored; the builder renders thinking nowhere.
            if ('' === trim($content) && [] === $toolCalls) {
                return [];
            }

            return [new SessionEventDTO($sessionId, $seq, 0, self::EVENT_ASSISTANT, [
                'assistant_message' => ['role' => 'assistant', 'content' => $content, 'tool_calls' => $toolCalls],
            ], $createdAt)];
        }

        if (self::RECORD_TOOL_RESULT === $type) {
            // GENERIC results name no call: the earliest still-open call is theirs (FIFO).
            $call = array_shift($openToolCalls);

            return [new SessionEventDTO($sessionId, $seq, 0, self::EVENT_TOOL_RESULT, [
                'tool_result' => [
                    'tool_call_id' => \is_array($call) ? $call['id'] : null,
                    'is_error' => true === ($record[self::FIELD_IS_ERROR] ?? false),
                    'result' => [
                        'tool_name' => \is_array($call) ? $call['name'] : self::FALLBACK_TOOL_NAME,
                        'content' => \is_string($record[self::FIELD_CONTENT] ?? null) ? $record[self::FIELD_CONTENT] : '',
                    ],
                ],
            ], $createdAt)];
        }

        return [];
    }

    /**
     * Carried calls in FIFO order, seeded from the re-read lines so continuation results pair
     * with the calls a previous forced cut left open.
     *
     * @param list<SessionEventDTO> $carried
     *
     * @return list<array{id: string, name: string}>
     */
    private function carriedCalls(array $carried): array
    {
        $calls = [];
        foreach ($carried as $event) {
            $assistant = $event->payload['assistant_message'] ?? null;
            $toolCalls = \is_array($assistant) ? ($assistant['tool_calls'] ?? null) : null;
            foreach (\is_array($toolCalls) ? $toolCalls : [] as $call) {
                if (\is_array($call) && \is_string($call['id'] ?? null)) {
                    $calls[] = [
                        'id' => $call['id'],
                        'name' => \is_string($call['name'] ?? null) ? $call['name'] : self::FALLBACK_TOOL_NAME,
                    ];
                }
            }
        }

        return $calls;
    }

    /**
     * Bounded source-faithful evidence: the extracted user request text, planner content with
     * name/args tool calls (thinking ignored), or the tool result text.
     *
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     */
    private function evidencePayload(array $record, string $type): array
    {
        if (self::RECORD_USER_INPUT === $type) {
            $text = $this->userRequestText($record);

            return '' === $text ? [] : ['text' => $text];
        }
        if (self::RECORD_PLANNER_RESPONSE === $type) {
            $toolCalls = [];
            foreach (\is_array($record[self::FIELD_TOOL_CALLS] ?? null) ? $record[self::FIELD_TOOL_CALLS] : [] as $call) {
                if (\is_array($call)) {
                    $toolCalls[] = [
                        'name' => \is_string($call[self::FIELD_NAME] ?? null) && '' !== $call[self::FIELD_NAME] ? $call[self::FIELD_NAME] : self::FALLBACK_TOOL_NAME,
                        'args' => $call[self::FIELD_ARGUMENTS] ?? [],
                    ];
                }
            }
            $content = \is_string($record[self::FIELD_CONTENT] ?? null) ? $record[self::FIELD_CONTENT] : '';
            if ('' === trim($content) && [] === $toolCalls) {
                return [];
            }

            return ['content' => $content, 'tool_calls' => $toolCalls];
        }
        if (self::RECORD_TOOL_RESULT === $type) {
            return [
                'is_error' => true === ($record[self::FIELD_IS_ERROR] ?? false),
                'content' => \is_string($record[self::FIELD_CONTENT] ?? null) ? $record[self::FIELD_CONTENT] : '',
            ];
        }

        return [];
    }

    /**
     * @return array<string, mixed>|null null for blank lines
     */
    private function decode(string $line): ?array
    {
        $line = trim($line);
        if ('' === $line) {
            return null;
        }
        try {
            $decoded = json_decode($line, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('AGY transcript contains corrupt JSON.', previous: $e);
        }

        return \is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{path: string}|array{ok: false, error: string, message: string}
     */
    private function resolveTranscriptPath(string $brainDirectory, string $sessionId): array
    {
        if (1 !== preg_match(self::SESSION_ID_PATTERN, $sessionId)) {
            return $this->failure(MemoryErrorCode::EventsUnreadable, 'The matched memory has an invalid AGY session identifier.');
        }
        clearstatcache(true, $brainDirectory);
        $root = realpath($brainDirectory);
        if ('' === trim($brainDirectory) || false === $root || !is_dir($root) || !is_readable($root)) {
            return $this->failure(MemoryErrorCode::SessionsUnavailable, 'AGY brain directory is missing or unreadable.');
        }
        $path = $root.\DIRECTORY_SEPARATOR.$sessionId.\DIRECTORY_SEPARATOR.self::TRANSCRIPT_DIRECTORY
            .\DIRECTORY_SEPARATOR.self::LOGS_DIRECTORY.\DIRECTORY_SEPARATOR.self::TRANSCRIPT_FILENAME;
        clearstatcache(true, $path);
        // Brain directory readable but transcript gone: the client deleted the session.
        if (!file_exists($path) && !is_link($path)) {
            return $this->failure(MemoryErrorCode::SessionDeleted, 'The matched memory belongs to a session that has been deleted; its AGY transcript is no longer available.');
        }
        $resolved = realpath($path);
        // Session directories may be symlinks, but the transcript must stay inside the brain path.
        if (false === $resolved || !is_file($resolved) || !str_starts_with($resolved, $root.\DIRECTORY_SEPARATOR)) {
            return $this->failure(MemoryErrorCode::EventsUnreadable, 'AGY transcript is missing or outside the AGY brain directory.');
        }

        return ['path' => $resolved];
    }

    /**
     * @return array{ok: false, error: string, message: string}
     */
    private function failure(MemoryErrorCode $code, string $message): array
    {
        return ['ok' => false, 'error' => $code->value, 'message' => $message];
    }
}
