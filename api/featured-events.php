<?php
/**
 * Featured events proxy
 *
 * GET api/featured-events.php?site=engr&count=3
 *
 * Returns the next few events from the same Localist widget feed a department
 * website shows on its events page. For engr that is engr.ncsu.edu/events/,
 * which embeds calendar.ncsu.edu's widget for the College of Engineering
 * department. Reading the widget, rather than the Localist API, keeps the slide
 * in step with the page: the API's group filter returns fewer events than the
 * widget does for the same department (it leaves out events the widget picks up
 * through the department tag), so an API-built slide and the website would
 * disagree.
 *
 * Response:
 * {
 *   "site":   { "key","label","page" },
 *   "events": [ { "title","url","dateISO","startISO","endISO","timeText",
 *                 "venue","image","imageAlt" } ]
 * }
 *
 * timeText is already in AP style ("10-11 a.m.", "11:15 a.m.-1:15 p.m.").
 * startISO/endISO are null when the widget's time could not be parsed (all-day
 * or multi-day events); such events drop off the list once their date passes.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');

$config = require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib.php';

/* ------------------------------------------------------------------ input */

$feeds = (array) ($config['featured_events'] ?? []);
$site  = strtolower((string) ($_GET['site'] ?? 'engr'));

if (!isset($feeds[$site]) || !is_array($feeds[$site])) {
    fail(400, 'Unknown featured events key. Allowed: ' . implode(', ', array_keys($feeds)));
}

$feed = $feeds[$site];
$host = strtolower((string) ($feed['host'] ?? 'calendar.ncsu.edu'));
if (!preg_match('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*\.ncsu\.edu$/', $host)) {
    fail(500, 'Configured events host is not an ncsu.edu hostname.');
}

$count = isset($_GET['count']) ? (int) $_GET['count'] : 3;
$count = max(1, min(6, $count));

$refresh = isset($_GET['refresh']) && filter_var($_GET['refresh'], FILTER_VALIDATE_BOOLEAN);
$budget  = $refresh ? (int) ($config['warm_time_budget'] ?? 120) : (int) ($config['time_budget'] ?? 20);
$timeout = $refresh ? (int) ($config['warm_http_timeout'] ?? 45) : (int) ($config['http_timeout'] ?? 15);
if ($refresh) {
    @set_time_limit($budget + 60);
}

upstream_user_agent((string) ($config['user_agent'] ?? ''));

$tz  = new DateTimeZone((string) ($config['timezone'] ?? 'America/New_York'));
$now = new DateTimeImmutable('now', $tz);

/* ------------------------------------------------------------------ cache */

$cacheDir = (string) $config['cache_dir'];
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}

// One cache per feed, sliced at serve time, so every count shares it.
$cacheFile = rtrim($cacheDir, '/') . '/featured-events-' . sha1($site . '|' . json_encode($feed['widget'] ?? [])) . '.json';
$cacheAge  = (is_readable($cacheFile) && filemtime($cacheFile) !== false)
    ? time() - (int) filemtime($cacheFile)
    : PHP_INT_MAX;
$cached    = is_readable($cacheFile) ? @file_get_contents($cacheFile) : false;
$haveCache = $cached !== false && $cached !== '';
$ttl       = (int) ($feed['cache_ttl'] ?? 1800);

/**
 * Drop events that have already ended, then slice to the requested count.
 *
 * Runs on every response, cached or fresh, so a finished event leaves the wall
 * on time even if the cache is half an hour old.
 */
function featured_serve(array $payload, int $count, DateTimeImmutable $now): string
{
    $nowIso   = $now->format('c');
    $todayIso = $now->format('Y-m-d');

    $payload['events'] = array_values(array_filter(
        (array) ($payload['events'] ?? []),
        static function (array $e) use ($nowIso, $todayIso): bool {
            if (!empty($e['endISO'])) {
                return $e['endISO'] >= $nowIso;
            }
            return ($e['dateISO'] ?? '') >= $todayIso;
        }
    ));
    $payload['events'] = array_slice($payload['events'], 0, $count);

    return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

if (!$refresh && $haveCache && $cacheAge < $ttl) {
    $data = json_decode((string) $cached, true);
    if (is_array($data)) {
        echo featured_serve($data, $count, $now);
        exit;
    }
}

$alreadySent = false;
if (!$refresh && $haveCache && $cacheAge < (int) $config['stale_ttl']) {
    $data = json_decode((string) $cached, true);
    if (is_array($data)) {
        $data['stale']    = true;
        $data['cacheAge'] = $cacheAge;
        echo featured_serve($data, $count, $now);
        if (finish_request_and_continue()) {
            $alreadySent = true;
        } else {
            exit;
        }
    }
}

/* ------------------------------------------------------------------ fetch */

// The widget parameters the department page itself uses, minus the ones that
// only affect presentation on that page.
$widget = array_merge([
    'schools'    => 'ncsu',
    'days'       => 365,
    'num'        => 20,
    'hide_past'  => 1,
    'experience' => 'hybrid',
    'template'   => 'widget-template10',
    'container'  => 'billboard-featured-events',
], (array) ($feed['widget'] ?? []));

$raw = http_get(
    'https://' . $host . '/widget/view?' . http_build_query($widget),
    min($timeout, time_left($budget)),
    'application/javascript, text/javascript, */*'
);

if ($raw === null || $raw === '') {
    if ($alreadySent) {
        exit;
    }
    serve_stale_or_fail($cacheFile, $cacheAge, (int) $config['stale_ttl'], 'Could not read the events widget at ' . $host . '.');
}

/* ------------------------------------------------------------------ parse */

/**
 * The widget is JavaScript that writes HTML into the page, so the markup sits
 * inside JS string literals. json_decode on a quoted copy unescapes it exactly
 * as the browser would.
 */
function featured_unescape_js(string $js): string
{
    // The markup is one long string: .innerHTML="...";}catch(err){};
    // A regex over the whole literal can exhaust PCRE's backtracking limit on
    // a long widget, so the literal is cut out by position instead.
    $start = strpos($js, '.innerHTML="');
    if ($start !== false) {
        $start += strlen('.innerHTML="');
        $end = strrpos($js, '";}catch');
        if ($end !== false && $end > $start) {
            $s = json_decode('"' . substr($js, $start, $end - $start) . '"');
            if (is_string($s)) {
                return $s;
            }
        }
    }
    // Fallback for a template that does not quote the markup the way we expect.
    return stripcslashes($js);
}

/**
 * Parse the widget's time line ("11:15 - 1:15 pm", "10:00 - 11:00 am",
 * "5:00 pm") into start and end times plus an AP-style label.
 *
 * The widget only puts am/pm on the end time when both share it, and on the
 * end time alone even when they do not ("11:15 - 1:15 pm" starts at 11:15
 * a.m.). A start hour later on the clock than the end hour means the start is
 * in the other half of the day; 12 counts as the earliest hour.
 *
 * Returns null when the line is not a plain time range (all-day, multi-day).
 */
function featured_parse_time(string $text): ?array
{
    $t = strtolower(preg_replace('/\s+/', ' ', trim($text)));
    $t = str_replace(['a.m.', 'p.m.'], ['am', 'pm'], $t);

    $re = '/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)?(?:\s*[-\x{2013}\x{2014}]\s*(\d{1,2})(?::(\d{2}))?\s*(am|pm))?$/u';
    if (!preg_match($re, $t, $m)) {
        // Single time with its meridiem: "5:00 pm".
        if (preg_match('/^(\d{1,2})(?::(\d{2}))?\s*(am|pm)$/', $t, $s)) {
            $m = [$t, $s[1], $s[2] ?? '', $s[3], '', '', ''];
        } else {
            return null;
        }
    }

    $sh = (int) $m[1]; $sm = (int) ($m[2] !== '' ? $m[2] : 0); $sp = $m[3] ?? '';
    $eh = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : null;
    $em = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : 0;
    $ep = $m[6] ?? '';

    if ($eh === null) {
        if ($sp === '') {
            return null;
        }
        $ep = $sp;
    }
    if ($sp === '') {
        $sp = $ep;
        if ($eh !== null && ($sh % 12) > ($eh % 12)) {
            $sp = $ep === 'pm' ? 'am' : 'pm';
        }
    }

    $to24 = static fn (int $h, string $p): int => ($h % 12) + ($p === 'pm' ? 12 : 0);

    $ap = static function (int $h, int $min, ?string $p): string {
        $s = (string) $h;
        if ($min !== 0) {
            $s .= ':' . sprintf('%02d', $min);
        }
        if ($p !== null) {
            $s .= $p === 'am' ? ' a.m.' : ' p.m.';
        }
        return $s;
    };
    $apHour = static function (int $h, int $min, ?string $p) use ($ap): string {
        if ($h === 12 && $min === 0) {
            return $p === 'pm' ? 'noon' : 'midnight';
        }
        return $ap($h, $min, $p);
    };

    if ($eh === null) {
        $label = $apHour($sh, $sm, $sp);
    } elseif ($sp === $ep && !($sh === 12 && $sm === 0) && !($eh === 12 && $em === 0)) {
        $label = $ap($sh, $sm, null) . '-' . $ap($eh, $em, $ep);
    } else {
        $label = $apHour($sh, $sm, $sp) . '-' . $apHour($eh, $em, $ep);
    }

    return [
        'start' => [$to24($sh, $sp), $sm],
        'end'   => $eh === null ? null : [$to24($eh, $ep), $em],
        'label' => $label,
    ];
}

$html    = featured_unescape_js($raw);
$blocks  = preg_split('/<li class="widget-event"/', $html);
array_shift($blocks);
$tighten = (bool) ($config['tighten_dashes'] ?? true);
$events  = [];

foreach ($blocks as $b) {
    if (!preg_match('/<div class="title">.*?<a href="([^"]+)"[^>]*>(.*?)<\/a>/s', $b, $tm)) {
        continue;
    }
    $url   = html_entity_decode($tm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $url   = preg_replace('/\?utm_[^#]*$/', '', $url);
    $title = plain_text($tm[2], $tighten);
    if ($title === '') {
        continue;
    }

    // Usually "2026-12-09", but the widget writes "Tue, Jan 5, 2027" for some
    // events, so anything else goes through the date parser.
    $date = '';
    if (preg_match('/<time datetime="([^"]+)"/', $b, $dm)) {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $dm[1], $iso)) {
            $date = $iso[0];
        } else {
            try {
                $date = (new DateTimeImmutable(html_entity_decode($dm[1]), $tz))->format('Y-m-d');
            } catch (Exception $e) {
                $date = '';
            }
        }
    }
    if ($date === '') {
        continue;
    }

    $timeRaw = preg_match('/<time[^>]*>(.*?)<\/time>/s', $b, $xm) ? plain_text($xm[1], false) : '';
    $parsed  = $timeRaw !== '' ? featured_parse_time($timeRaw) : null;

    $startIso = $endIso = null;
    if ($parsed !== null) {
        $day      = new DateTimeImmutable($date . ' 00:00:00', $tz);
        $start    = $day->setTime($parsed['start'][0], $parsed['start'][1]);
        $startIso = $start->format('c');
        $end      = $parsed['end'] !== null ? $day->setTime($parsed['end'][0], $parsed['end'][1]) : $start->modify('+1 hour');
        if ($end < $start) {
            $end = $end->modify('+1 day');
        }
        $endIso = $end->format('c');
    }

    $venue = '';
    if (preg_match('/<div class="lw_event_item_location">(.*?)<\/div>/s', $b, $vm)) {
        $venue = plain_text($vm[1], false);
    }

    $image = $imageAlt = '';
    if (preg_match('/<img[^>]*\ssrc="([^"]+)"/s', $b, $im)) {
        // The widget asks for 300px thumbnails. Localist serves the same photo
        // at larger fixed sizes on the same stable, unsigned CDN path.
        $image = preg_replace('#/big_300(@2x)?/#', '/huge/', html_entity_decode($im[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if (preg_match('/<img[^>]*\salt="([^"]*)"/s', $b, $am)) {
        $imageAlt = html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    $events[] = [
        'title'    => $title,
        'url'      => $url,
        'dateISO'  => $date,
        'startISO' => $startIso,
        'endISO'   => $endIso,
        'timeText' => $parsed['label'] ?? $timeRaw,
        'venue'    => $venue,
        'image'    => $image,
        'imageAlt' => $imageAlt,
    ];
}

if ($events === []) {
    if ($alreadySent) {
        exit;
    }
    serve_stale_or_fail($cacheFile, $cacheAge, (int) $config['stale_ttl'], 'The events widget at ' . $host . ' returned no events.');
}

/* ---------------------------------------------------------------- respond */

$payload = [
    'site' => [
        'key'   => $site,
        'label' => (string) ($feed['label'] ?? ''),
        'page'  => (string) ($feed['page'] ?? ''),
    ],
    'generated' => date('c'),
    'stale'     => false,
    'events'    => $events,
];

$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if (is_dir($cacheDir) && is_writable($cacheDir)) {
    $tmp = $cacheFile . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $json) !== false) {
        @rename($tmp, $cacheFile);
    }
}

if (!$alreadySent) {
    echo featured_serve($payload, $count, $now);
}
