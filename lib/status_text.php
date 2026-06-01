<?php
declare(strict_types=1);

// Format a Bikelog ride into a Mastodon status per brief §7. Target ≤350 chars
// so it fits on every instance without truncation.

function _bk_sport_label(string $sportType): array {
    // Returns [human_label, hashtag]. Mirrors Bikelog's bk_activity_label
    // vocabulary; the hashtag is the lowercase label with no spaces.
    $map = [
        'mtb'     => ['MTB',     'mtb'],
        'road'    => ['Road',    'road'],
        'gravel'  => ['Gravel',  'gravel'],
        'cx'      => ['CX',      'cx'],
        'trainer' => ['Trainer', 'trainer'],
        'ride'    => ['Ride',    'ride'],
    ];
    $k = strtolower(trim($sportType));
    return $map[$k] ?? ['Ride', 'ride'];
}

function _bk_format_distance(int $distanceM): string {
    $km = $distanceM / 1000.0;
    if ($km < 10) {
        return rtrim(rtrim(number_format($km, 1, '.', ''), '0'), '.') . ' km';
    }
    return ((string) (int) round($km)) . ' km';
}

function _bk_format_duration(int $durationS): string {
    $h = intdiv($durationS, 3600);
    $m = intdiv($durationS % 3600, 60);
    if ($h === 0) return $m . 'm';
    return $h . 'h ' . str_pad((string) $m, 2, '0', STR_PAD_LEFT) . 'm';
}

function _bk_format_when(string $workoutDate, ?string $timezone): string {
    try {
        $tz = $timezone !== null && $timezone !== ''
            ? new DateTimeZone($timezone)
            : new DateTimeZone('UTC');
    } catch (Throwable) {
        $tz = new DateTimeZone('UTC');
    }
    $dt = new DateTimeImmutable($workoutDate);
    $dt = $dt->setTimezone($tz);

    $today     = new DateTimeImmutable('today', $tz);
    $yesterday = $today->modify('-1 day');
    $ymd       = $dt->format('Y-m-d');

    $time = $dt->format('g:i A');
    if ($ymd === $today->format('Y-m-d'))     return "Today $time";
    if ($ymd === $yesterday->format('Y-m-d')) return "Yesterday $time";
    return $dt->format('M j, ') . $time;
}

function bridge_status_text(array $ride, ?string $timezone): string {
    $title       = trim((string) ($ride['title']        ?? ''));
    $distance    = (int)    ($ride['distance']     ?? 0);
    $duration    = (int)    ($ride['duration']     ?? 0);
    $sport       = (string) ($ride['sport_type']   ?? '');
    $workoutDate = (string) ($ride['workout_date'] ?? '');
    $rideUrl     = (string) ($ride['permalink']    ?? $ride['ride_url'] ?? '');

    [$sportLabel, $sportTag] = _bk_sport_label($sport);
    $distStr = _bk_format_distance($distance);
    $durStr  = _bk_format_duration($duration);
    $when    = $workoutDate !== '' ? _bk_format_when($workoutDate, $timezone) : '';

    $lines = [];
    if ($title !== '') {
        $lines[] = $title;
        $lines[] = '';
    }
    $lines[] = "$distStr · $durStr · $sportLabel";
    if ($when !== '') $lines[] = $when;
    if ($rideUrl !== '') {
        $lines[] = '';
        $lines[] = $rideUrl;
    }
    $lines[] = '';
    $lines[] = 'https://www.bikelog.de';
    $lines[] = '';
    $lines[] = "#cycling #$sportTag";

    return implode("\n", $lines);
}
