<?php

/**
 * -------------------------------------------------------------------------
 * glpi-oncall - On-call rotations, P1 escalations & shift handover for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE: GPL-3.0-or-later
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Oncall;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * RFC 5545 iCalendar (.ics) exporter for on-call schedules, rotations, and custom shifts.
 *
 * Guarantees:
 * - UTC DTSTART / DTEND / DTSTAMP formatting (YYYYMMDDTHHMMSSZ)
 * - Strict CRLF (\r\n) line endings
 * - UTF-8-safe 75-octet line folding (RFC 5545 §3.1)
 * - RFC 5545 §3.3.11 TEXT escaping for SUMMARY, DESCRIPTION, and CATEGORIES
 * - Deterministic UIDs for idempotent calendar subscription syncs
 */
final class IcalExporter
{
    public const CRLF = "\r\n";
    public const MAX_LINE_OCTETS = 75;
    public const DEFAULT_PRODID = '-//0xNath//glpi-oncall 0.2.0//EN';
    public const DEFAULT_UID_DOMAIN = 'glpi-oncall.local';

    public function __construct(
        private readonly string $prodId = self::DEFAULT_PRODID,
        private readonly string $uidDomain = self::DEFAULT_UID_DOMAIN,
    ) {
        if (trim($prodId) === '') {
            throw new InvalidArgumentException('prodId must not be empty');
        }
        if (trim($uidDomain) === '' || preg_match('/\s/', $uidDomain) === 1) {
            throw new InvalidArgumentException('uidDomain must be a non-empty host/domain without whitespace');
        }
    }

    /**
     * Export a Schedule (rotations + overrides + holidays resolved) over [rangeStart, rangeEnd) as RFC 5545 .ics.
     *
     * @param array<int, string> $userNames Optional map of user_id => display name
     * @param list<string> $tiers Tiers to include (default: primary and secondary)
     */
    public function exportSchedule(
        Schedule $schedule,
        int $rangeStart,
        int $rangeEnd,
        array $userNames = [],
        ?int $filterUserId = null,
        array $tiers = [Rotation::TIER_PRIMARY, Rotation::TIER_SECONDARY],
        ?int $dtstamp = null,
    ): string {
        if ($rangeEnd <= $rangeStart) {
            throw new InvalidArgumentException('rangeEnd must be strictly greater than rangeStart');
        }
        if ($tiers === []) {
            throw new InvalidArgumentException('At least one tier must be specified');
        }

        $segments = $this->collectScheduleSegments($schedule, $rangeStart, $rangeEnd, $tiers, $filterUserId);
        $events = [];

        foreach ($segments as $seg) {
            $uid = $this->buildUid(
                'schedule',
                $schedule->id,
                $seg['tier'],
                $seg['start'],
                $seg['end'],
                $seg['user_id']
            );
            $userLabel = $userNames[$seg['user_id']] ?? "User #{$seg['user_id']}";
            $tierLabel = ucfirst($seg['tier']);

            $summary = "[On-Call {$tierLabel}] {$schedule->name}: {$userLabel}";
            if ($seg['source'] === 'override') {
                $summary .= ' (Override)';
            } elseif ($seg['source'] === 'holiday') {
                $summary .= ' (Holiday)';
            }

            $descLines = [
                "Schedule: {$schedule->name} (Group #{$schedule->groupId})",
                "Tier: {$tierLabel}",
                "Responder: {$userLabel} (ID: {$seg['user_id']})",
                "Source: {$seg['source']}",
                "Timezone: {$schedule->timezone}",
            ];
            if ($seg['reason'] !== null && $seg['reason'] !== '') {
                $descLines[] = "Reason: {$seg['reason']}";
            }
            if ($seg['override_id'] !== null) {
                $descLines[] = "Override ID: #{$seg['override_id']}";
            }

            $categories = ['GLPI-ONCALL', strtoupper($seg['tier'])];
            if ($seg['source'] !== 'rotation') {
                $categories[] = strtoupper($seg['source']);
            }

            $events[] = [
                'uid'         => $uid,
                'start'       => $seg['start'],
                'end'         => $seg['end'],
                'summary'     => $summary,
                'description' => implode("\n", $descLines),
                'categories'  => $categories,
            ];
        }

        $calName = $schedule->name . ' — On-Call';
        if ($filterUserId !== null) {
            $calName .= ' (' . ($userNames[$filterUserId] ?? "User #{$filterUserId}") . ')';
        }

        return $this->renderCalendar($calName, $schedule->timezone, $events, $dtstamp);
    }

    /**
     * Export a single Rotation over [rangeStart, rangeEnd) as RFC 5545 .ics.
     *
     * @param array<int, string> $userNames Optional map of user_id => display name
     */
    public function exportRotation(
        Rotation $rotation,
        string $calendarName,
        int $rangeStart,
        int $rangeEnd,
        array $userNames = [],
        ?int $filterUserId = null,
        ?int $dtstamp = null,
    ): string {
        if ($rangeEnd <= $rangeStart) {
            throw new InvalidArgumentException('rangeEnd must be strictly greater than rangeStart');
        }

        $events = [];
        $cursor = $rangeStart;
        $safety = 0;

        while ($cursor < $rangeEnd && $safety < 10000) {
            $safety++;
            $window = $rotation->currentShiftWindow($cursor);
            $segStart = max($rangeStart, $window['start']);
            $segEnd = min($rangeEnd, $window['end']);

            if ($segEnd <= $segStart) {
                break;
            }

            $userId = $window['user_id'];
            if ($filterUserId === null || $userId === $filterUserId) {
                $userLabel = $userNames[$userId] ?? "User #{$userId}";
                $tierLabel = ucfirst($rotation->tier);
                $uid = $this->buildUid(
                    'rotation',
                    $rotation->id,
                    $rotation->tier,
                    $segStart,
                    $segEnd,
                    $userId
                );

                $events[] = [
                    'uid'         => $uid,
                    'start'       => $segStart,
                    'end'         => $segEnd,
                    'summary'     => "[On-Call {$tierLabel}] {$calendarName}: {$userLabel}",
                    'description' => implode("\n", [
                        "Rotation: {$calendarName} (#{$rotation->id})",
                        "Tier: {$tierLabel}",
                        "Responder: {$userLabel} (ID: {$userId})",
                        "Cadence: {$rotation->cadence} (every {$rotation->intervalLength})",
                        "Timezone: {$rotation->timezone}",
                    ]),
                    'categories'  => ['GLPI-ONCALL', strtoupper($rotation->tier)],
                ];
            }

            if ($window['end'] <= $cursor) {
                break;
            }
            $cursor = $window['end'];
        }

        return $this->renderCalendar($calendarName, $rotation->timezone, $events, $dtstamp);
    }

    /**
     * Export explicit shift entries (e.g. from FollowTheSunScheduler) as RFC 5545 .ics.
     *
     * @param list<array{
     *   start: int,
     *   end: int,
     *   user_id: int,
     *   tier?: string,
     *   summary?: string,
     *   description?: string,
     *   region?: ?string,
     *   source?: string
     * }> $shifts
     * @param array<int, string> $userNames
     */
    public function exportShifts(
        array $shifts,
        string $calendarName,
        string $timezone = 'UTC',
        array $userNames = [],
        ?int $dtstamp = null,
    ): string {
        $events = [];
        foreach ($shifts as $idx => $shift) {
            $start = (int) $shift['start'];
            $end = (int) $shift['end'];
            $userId = (int) $shift['user_id'];
            if ($end <= $start || $userId <= 0) {
                continue;
            }
            $tier = (string) ($shift['tier'] ?? Rotation::TIER_PRIMARY);
            $region = isset($shift['region']) && is_string($shift['region']) && $shift['region'] !== ''
                ? $shift['region']
                : null;
            $userLabel = $userNames[$userId] ?? "User #{$userId}";
            $tierLabel = ucfirst($tier);

            $summary = $shift['summary'] ?? (
                $region !== null
                    ? "[On-Call {$region} {$tierLabel}] {$userLabel}"
                    : "[On-Call {$tierLabel}] {$calendarName}: {$userLabel}"
            );
            $description = $shift['description'] ?? implode("\n", array_filter([
                "Calendar: {$calendarName}",
                $region !== null ? "Region: {$region}" : null,
                "Tier: {$tierLabel}",
                "Responder: {$userLabel} (ID: {$userId})",
                'Source: ' . ($shift['source'] ?? 'schedule'),
            ]));

            $uid = $this->buildUid(
                'shift',
                $idx + 1,
                $region !== null ? "{$region}-{$tier}" : $tier,
                $start,
                $end,
                $userId
            );

            $events[] = [
                'uid'         => $uid,
                'start'       => $start,
                'end'         => $end,
                'summary'     => $summary,
                'description' => $description,
                'categories'  => array_values(array_filter(['GLPI-ONCALL', strtoupper($tier), $region !== null ? strtoupper($region) : null])),
            ];
        }

        return $this->renderCalendar($calendarName, $timezone, $events, $dtstamp);
    }

    /**
     * Collect contiguous resolved shift segments for a Schedule over [rangeStart, rangeEnd).
     *
     * @param list<string> $tiers
     * @return list<array{
     *   start: int,
     *   end: int,
     *   tier: string,
     *   user_id: int,
     *   source: string,
     *   override_id: ?int,
     *   reason: ?string
     * }>
     */
    public function collectScheduleSegments(
        Schedule $schedule,
        int $rangeStart,
        int $rangeEnd,
        array $tiers = [Rotation::TIER_PRIMARY, Rotation::TIER_SECONDARY],
        ?int $filterUserId = null,
    ): array {
        $boundaries = [$rangeStart => true, $rangeEnd => true];

        // 1. Rotation handoff boundaries
        foreach ($schedule->getRotations() as $rotation) {
            $cursor = $rangeStart;
            $safety = 0;
            while ($cursor < $rangeEnd && $safety < 10000) {
                $safety++;
                $window = $rotation->currentShiftWindow($cursor);
                if ($window['start'] > $rangeStart && $window['start'] < $rangeEnd) {
                    $boundaries[$window['start']] = true;
                }
                if ($window['end'] > $rangeStart && $window['end'] < $rangeEnd) {
                    $boundaries[$window['end']] = true;
                }
                if ($window['end'] <= $cursor) {
                    break;
                }
                $cursor = $window['end'];
            }
        }

        // 2. Override start/end boundaries
        foreach ($schedule->getOverrides() as $override) {
            if ($override->endTimestamp <= $rangeStart || $override->startTimestamp >= $rangeEnd) {
                continue;
            }
            $s = max($rangeStart, $override->startTimestamp);
            $e = min($rangeEnd, $override->endTimestamp);
            $boundaries[$s] = true;
            $boundaries[$e] = true;
        }

        // 3. Holiday local-day boundaries in schedule timezone
        $tz = new DateTimeZone($schedule->timezone);
        foreach ($schedule->getHolidays() as $dateYmd => $_holiday) {
            $dayStart = (new DateTimeImmutable($dateYmd . ' 00:00:00', $tz))->getTimestamp();
            $dayEnd = (new DateTimeImmutable($dateYmd . ' 00:00:00', $tz))->modify('+1 day')->getTimestamp();
            if ($dayEnd <= $rangeStart || $dayStart >= $rangeEnd) {
                continue;
            }
            $boundaries[max($rangeStart, $dayStart)] = true;
            $boundaries[min($rangeEnd, $dayEnd)] = true;
        }

        $sorted = array_keys($boundaries);
        sort($sorted, SORT_NUMERIC);

        $segments = [];
        $count = count($sorted);

        foreach ($tiers as $tier) {
            $current = null;
            for ($i = 0; $i < $count - 1; $i++) {
                $t0 = $sorted[$i];
                $t1 = $sorted[$i + 1];
                if ($t1 <= $t0) {
                    continue;
                }

                $resolved = $schedule->resolveAt($t0);
                $info = $resolved[$tier] ?? null;
                $userId = is_array($info) ? ($info['user_id'] ?? null) : null;

                if ($userId === null || ($filterUserId !== null && $userId !== $filterUserId)) {
                    if ($current !== null) {
                        $segments[] = $current;
                        $current = null;
                    }
                    continue;
                }

                $sameAsCurrent = $current !== null
                    && $current['end'] === $t0
                    && $current['user_id'] === $userId
                    && $current['source'] === $info['source']
                    && $current['override_id'] === $info['override_id']
                    && $current['reason'] === $info['reason'];

                if ($sameAsCurrent) {
                    $current['end'] = $t1;
                } else {
                    if ($current !== null) {
                        $segments[] = $current;
                    }
                    $current = [
                        'start'       => $t0,
                        'end'         => $t1,
                        'tier'        => $tier,
                        'user_id'     => $userId,
                        'source'      => (string) $info['source'],
                        'override_id' => $info['override_id'],
                        'reason'      => $info['reason'],
                    ];
                }
            }
            if ($current !== null) {
                $segments[] = $current;
            }
        }

        usort($segments, static function (array $a, array $b): int {
            if ($a['start'] !== $b['start']) {
                return $a['start'] <=> $b['start'];
            }
            if ($a['tier'] !== $b['tier']) {
                return strcmp($a['tier'], $b['tier']);
            }
            return $a['user_id'] <=> $b['user_id'];
        });

        return $segments;
    }

    /**
     * Format a Unix timestamp as an RFC 5545 UTC DATE-TIME string (YYYYMMDDTHHMMSSZ).
     */
    public static function formatUtcTimestamp(int $timestamp): string
    {
        return gmdate('Ymd\THis\Z', $timestamp);
    }

    /**
     * Escape a TEXT property value per RFC 5545 §3.3.11.
     */
    public static function escapeText(string $text): string
    {
        // Normalize CRLF and CR to LF first, then escape backslash, semicolon, comma, and LF.
        $normalized = str_replace(["\r\n", "\r"], "\n", $text);
        return str_replace(
            ['\\', ';', ',', "\n"],
            ['\\\\', '\\;', '\\,', '\\n'],
            $normalized
        );
    }

    /**
     * Fold a single iCalendar content line to <= 75 octets per RFC 5545 §3.1 without splitting UTF-8 codepoints.
     */
    public static function foldLine(string $line, int $maxOctets = self::MAX_LINE_OCTETS): string
    {
        if (strlen($line) <= $maxOctets) {
            return $line;
        }

        $chunks = [];
        $remaining = $line;
        $isFirst = true;

        while ($remaining !== '') {
            $limit = $isFirst ? $maxOctets : ($maxOctets - 1); // account for leading space on continuation lines
            if (strlen($remaining) <= $limit) {
                $chunks[] = $isFirst ? $remaining : ' ' . $remaining;
                break;
            }

            // Cut at $limit bytes, then back up if we landed inside a UTF-8 continuation byte (10xxxxxx).
            $cut = $limit;
            while ($cut > 0 && (ord($remaining[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            if ($cut === 0) {
                // Fallback for degenerate very small limit: advance to next codepoint boundary
                $cut = 1;
                while ($cut < strlen($remaining) && (ord($remaining[$cut]) & 0xC0) === 0x80) {
                    $cut++;
                }
            }

            $piece = substr($remaining, 0, $cut);
            $chunks[] = $isFirst ? $piece : ' ' . $piece;
            $remaining = substr($remaining, $cut);
            $isFirst = false;
        }

        return implode(self::CRLF, $chunks);
    }

    /**
     * Generate a deterministic RFC 5545 UID for an event.
     */
    public function buildUid(
        string $kind,
        int $entityId,
        string $tier,
        int $start,
        int $end,
        int $userId,
    ): string {
        $safeTier = preg_replace('/[^a-zA-Z0-9\-_]/', '-', strtolower($tier)) ?? 'primary';
        $fingerprint = substr(hash('sha256', "{$kind}|{$entityId}|{$safeTier}|{$start}|{$end}|{$userId}"), 0, 16);
        return "oncall-{$kind}-{$entityId}-{$safeTier}-{$start}-u{$userId}-{$fingerprint}@{$this->uidDomain}";
    }

    /**
     * @param list<array{
     *   uid: string,
     *   start: int,
     *   end: int,
     *   summary: string,
     *   description: string,
     *   categories: list<string>
     * }> $events
     */
    private function renderCalendar(string $calName, string $timezone, array $events, ?int $dtstamp): string
    {
        $stamp = self::formatUtcTimestamp($dtstamp ?? time());

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:' . $this->prodId,
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escapeText($calName),
            'X-WR-TIMEZONE:' . self::escapeText($timezone),
        ];

        foreach ($events as $event) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $event['uid'];
            $lines[] = 'DTSTAMP:' . $stamp;
            $lines[] = 'DTSTART:' . self::formatUtcTimestamp($event['start']);
            $lines[] = 'DTEND:' . self::formatUtcTimestamp($event['end']);
            $lines[] = 'SUMMARY:' . self::escapeText($event['summary']);
            $lines[] = 'DESCRIPTION:' . self::escapeText($event['description']);
            if ($event['categories'] !== []) {
                $escapedCats = array_map([self::class, 'escapeText'], $event['categories']);
                $lines[] = 'CATEGORIES:' . implode(',', $escapedCats);
            }
            $lines[] = 'STATUS:CONFIRMED';
            $lines[] = 'TRANSP:TRANSPARENT';
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        $folded = array_map(static fn (string $l): string => self::foldLine($l), $lines);
        return implode(self::CRLF, $folded) . self::CRLF;
    }
}
