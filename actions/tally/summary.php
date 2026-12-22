<?php

declare(strict_types=1);

/**
 * Prints the job summary section of the Tally composite: one table row per case with the instructions, cycles and
 * memory of the base and head runs and their change, or the head counts alone when the base commit has none.
 *
 * Usage: php summary.php <results-directory> [<base-sha> [<head-sha>]]
 *
 * The results directory holds the `base` and `head` directories of `tally run --output`, one JSON file per case, and
 * `report.txt`, the console report of the head run, whose "Allowed difference" lines state the tolerances in force.
 *
 * Only the json and pcre extensions are used, which every PHP 8 build includes. The section is printed at once when it
 * is complete, so an error prints nothing to the standard output, explains itself on the error output, and exits with
 * code 1.
 */

const MAX_NAME_LENGTH = 200;
const MAX_ROWS = 500;
const MAX_TABLE_BYTES = 512 * 1024;
const METRICS = ['instructions' => 'Instructions', 'cycles' => 'Cycles', 'memory' => 'Memory'];

set_error_handler(
    static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    },
);

try {
    echo main($argv);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot write the Tally summary: ' . $exception->getMessage() . "\n");

    exit(1);
}

/**
 * @param list<string> $arguments
 */
function main(array $arguments): string
{
    $directory = $arguments[1] ?? '';

    if ($directory === '') {
        throw new InvalidArgumentException('the results directory is missing; usage: summary.php <results> [<base> [<head>]].');
    }

    $baseSha = shortSha($arguments[2] ?? '');
    $headSha = shortSha($arguments[3] ?? '');
    $base = readResults($directory . '/base');
    $head = readResults($directory . '/head');

    // The blank line ends an HTML block that the job summary may end with, such as the details of Tally's report.
    $output = "\n### Tally base and head counts on PHP " . PHP_VERSION . "\n\n";
    $commits = [];

    if ($baseSha !== '') {
        $commits[] = 'Base `' . $baseSha . '`';
    }

    if ($headSha !== '') {
        $commits[] = ($commits === [] ? 'Head' : 'head') . ' `' . $headSha . '`';
    }

    $sentences = $commits === [] ? [] : [implode(', ', $commits) . '.'];

    foreach (tolerances($directory . '/report.txt') as $tolerance) {
        $sentences[] = 'Allowed difference: ' . $tolerance . '.';
    }

    if ($head === []) {
        $sentences[] = 'The head run kept no results.';

        return $output . implode(' ', $sentences) . "\n\n";
    }

    $measuredBase = array_filter($base, static fn (?array $metrics): bool => $metrics !== null);

    if ($measuredBase === []) {
        $sentences[] = match (true) {
            $baseSha === '' => 'There is no base commit; the head commit is measured alone.',
            $base === [] => 'The base run kept no results; the head commit is measured alone.',
            default => 'The base run measured none of the cases; the head commit is measured alone.',
        };

        return $output . implode(' ', $sentences) . "\n\n" . headTable($head);
    }

    $sentences[] = "Tally's report compares the head counts with the expected numbers, which `tally accept` rounds; "
        . 'this table compares the counts of both runs as measured.';

    return $output . implode(' ', $sentences) . "\n\n" . comparisonTable($base, $head);
}

/**
 * @param array<string, array<string, int>|null> $base
 * @param array<string, array<string, int>|null> $head
 */
function comparisonTable(array $base, array $head): string
{
    $header = ['Case'];

    foreach (METRICS as $label) {
        array_push($header, $label . ' (base)', $label . ' (head)', 'Change');
    }

    // A numeric case ID would be an integer key.
    $ids = array_map(strval(...), array_keys($base + $head));
    usort($ids, strnatcmp(...));
    $rows = [];
    $counts = [];

    foreach ($ids as $id) {
        $state = match (true) {
            !array_key_exists($id, $base) => 'new at head',
            !array_key_exists($id, $head) => 'missing at head',
            $base[$id] === null => 'failed at base',
            $head[$id] === null => 'failed at head',
            default => 'compared',
        };
        $counts[$state] = ($counts[$state] ?? 0) + 1;
        $row = [caseCell($id, $state === 'compared' ? '' : $state)];

        foreach (array_keys(METRICS) as $metric) {
            $before = $base[$id][$metric] ?? null;
            $after = $head[$id][$metric] ?? null;
            array_push($row, quantity($metric, $before), quantity($metric, $after), change($before, $after));
        }

        $rows[] = $row;
    }

    $parts = [];

    foreach (['compared', 'new at head', 'missing at head', 'failed at base', 'failed at head'] as $state) {
        if (isset($counts[$state])) {
            $parts[] = number_format($counts[$state]) . ' ' . $state;
        }
    }

    $total = count($ids);
    $note = number_format($total) . ($total === 1 ? ' case: ' : ' cases: ') . implode(', ', $parts) . '.';

    return table($header, $rows, $note);
}

/**
 * @param array<string, array<string, int>|null> $head
 */
function headTable(array $head): string
{
    $ids = array_map(strval(...), array_keys($head));
    usort($ids, strnatcmp(...));
    $rows = [];

    foreach ($ids as $id) {
        $row = [caseCell($id, $head[$id] === null ? 'failed at head' : '')];

        foreach (array_keys(METRICS) as $metric) {
            $row[] = quantity($metric, $head[$id][$metric] ?? null);
        }

        $rows[] = $row;
    }

    $total = count($ids);

    return table(['Case', ...array_values(METRICS)], $rows, number_format($total) . ($total === 1 ? ' case.' : ' cases.'));
}

/**
 * Renders a table whose first column is text and the others are right-aligned numbers, within the row and size limits.
 *
 * @param list<string> $header
 * @param list<list<string>> $rows
 */
function table(array $header, array $rows, string $note): string
{
    $table = '| ' . implode(' | ', $header) . " |\n| --- |" . str_repeat(' --: |', count($header) - 1) . "\n";
    $shown = 0;

    foreach ($rows as $row) {
        $line = '| ' . implode(' | ', $row) . " |\n";

        if ($shown === MAX_ROWS || strlen($table) + strlen($line) > MAX_TABLE_BYTES) {
            break;
        }

        $table .= $line;
        $shown++;
    }

    if ($shown < count($rows)) {
        $note .= ' Only the first ' . number_format($shown) . ' are shown; the results directory has all of them.';
    }

    return $table . "\n" . $note . "\n\n";
}

/**
 * Reads the results of one run: the metrics by case ID, or null for a case that failed.
 *
 * @return array<string, array<string, int>|null> empty when the directory does not exist
 */
function readResults(string $directory): array
{
    if (!is_dir($directory)) {
        return [];
    }

    $files = array_filter(scandir($directory), static fn (string $file): bool => str_ends_with($file, '.json'));
    sort($files, SORT_STRING);
    $results = [];

    foreach ($files as $file) {
        $path = $directory . '/' . $file;
        $data = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);

        if (!is_array($data) || !is_string($data['id'] ?? null) || $data['id'] === '') {
            throw new UnexpectedValueException($path . ' is not a Tally result: it has no case ID.');
        }

        if (is_string($data['failure'] ?? null)) {
            $results[$data['id']] = null;

            continue;
        }

        if (!is_array($data['metrics'] ?? null)) {
            throw new UnexpectedValueException($path . ' is not a Tally result: it has neither metrics nor a failure.');
        }

        $metrics = [];

        foreach ($data['metrics'] as $metric => $value) {
            if (!isset(METRICS[$metric]) || !is_int($value)) {
                throw new UnexpectedValueException($path . ' is not a Tally result: ' . json_encode($metric) . ' is not a metric with an integer.');
            }

            $metrics[$metric] = $value;
        }

        $results[$data['id']] = $metrics;
    }

    return $results;
}

/**
 * @return list<string> the tolerances that the console report of the head run states, each once
 */
function tolerances(string $report): array
{
    if (!is_file($report)) {
        return [];
    }

    $text = (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', file_get_contents($report));
    preg_match_all('/^Allowed difference: (.+?)\r?$/m', $text, $matches);
    $tolerances = [];

    foreach (array_unique($matches[1]) as $tolerance) {
        $tolerances[] = escapeText($tolerance);
    }

    return $tolerances;
}

function caseCell(string $id, string $state): string
{
    return '<code>' . escapeText($id, MAX_NAME_LENGTH) . '</code>' . ($state === '' ? '' : ' (' . $state . ')');
}

/**
 * Makes untrusted text inert in Markdown and HTML: ASCII punctuation becomes a character reference, so no pipe,
 * backtick, bracket, emphasis or tag survives, control and format characters become U+FFFD, and invalid UTF-8 is
 * substituted. The text is shortened to `$length` characters when that is not null.
 */
function escapeText(string $text, ?int $length = null): string
{
    $text = json_decode(json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true, 1, JSON_THROW_ON_ERROR);
    $text = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', "\u{FFFD}", $text);

    if ($length !== null && preg_match('/^.{' . $length . '}(?=.)/su', $text, $match) === 1) {
        $text = $match[0] . "\u{2026}";
    }

    return (string) preg_replace_callback(
        '/[^A-Za-z0-9 %(),.:\/=+\-\x{80}-\x{10FFFF}]/u',
        static fn (array $character): string => '&#' . ord($character[0]) . ';',
        $text,
    );
}

/**
 * Formats a count like Tally does, with four significant digits and a unit: 436.6K instructions or 61.95KiB.
 */
function quantity(string $metric, ?int $value): string
{
    if ($value === null) {
        return '-';
    }

    [$base, $units, $smallest] = $metric === 'memory' ? [1024, ['KiB', 'MiB', 'GiB', 'TiB'], 'B'] : [1000, ['K', 'M', 'B', 'T'], ''];

    return scaled($value, $base, $units, $smallest);
}

/**
 * @param list<string> $units the units of `$base`, `$base` squared, and so on
 */
function scaled(int $value, int $base, array $units, string $smallest): string
{
    $sign = $value < 0 ? '-' : '';
    $absolute = abs($value);
    $sizes = [];
    $size = 1;

    foreach ($units as $unit) {
        $size *= $base;
        $sizes[$size] = $unit;
    }

    $larger = null;

    // Integer arithmetic, from the largest unit, so that 999.95K rounds to 1.000M as it does in Tally's report.
    foreach (array_reverse($sizes, true) as $size => $unit) {
        if ($absolute < $size) {
            $larger = $size;

            continue;
        }

        $digits = strlen((string) intdiv($absolute, $size));
        $decimals = max(0, 4 - $digits);
        $rounded = intdiv(2 * $absolute * 10 ** $decimals + $size, 2 * $size);

        if ($decimals > 0 && strlen((string) intdiv($rounded, 10 ** $decimals)) > $digits) {
            $decimals--;
            $rounded = intdiv(2 * $absolute * 10 ** $decimals + $size, 2 * $size);
        }

        if ($larger !== null && $decimals === 0 && $rounded >= $base) {
            return $sign . scaled($larger, $base, $units, $smallest);
        }

        $text = (string) $rounded;

        return $sign . ($decimals === 0 ? $text : substr_replace($text, '.', -$decimals, 0)) . $unit;
    }

    return $sign . $absolute . $smallest;
}

/**
 * The relative change from base to head with two decimals, or - when either is missing or the base is zero.
 */
function change(?int $base, ?int $head): string
{
    if ($base === null || $head === null || ($base === 0 && $head !== 0)) {
        return '-';
    }

    $text = number_format($base === 0 ? 0.0 : ($head - $base) / $base * 100, 2);

    return match (true) {
        $text === '0.00', $text === '-0.00' => '0.00 %',
        str_starts_with($text, '-') => $text . ' %',
        default => '+' . $text . ' %',
    };
}

function shortSha(string $sha): string
{
    if ($sha !== '' && preg_match('/^[0-9a-f]{7,64}$/', $sha) !== 1) {
        throw new InvalidArgumentException(json_encode($sha) . ' is not a commit SHA.');
    }

    return substr($sha, 0, 7);
}
