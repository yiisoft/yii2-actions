<?php

declare(strict_types=1);

/**
 * Prints the job summary section of the PHPBench composite: one table row per benchmark case, that is a subject with
 * one parameter set, with the mode time and peak memory of the base and head runs and their change, or the head
 * results alone when there is no baseline, then the assertion outcome and the console report, collapsed.
 *
 * Usage: php summary.php <results-directory> [<base-sha> [<head-sha>]]
 *
 * The results directory holds `base.xml` and `head.xml`, the results that `phpbench run --dump-file` writes, and
 * `report.txt`, the console report of the head run.
 *
 * The dom extension reads the results; PHPBench needs it too. The section is printed at once when it is complete, so
 * an error prints nothing to the standard output, explains itself on the error output, and exits with code 1.
 */

const MAX_NAME_LENGTH = 200;
const MAX_REPORT_BYTES = 384 * 1024;
const MAX_ROWS = 500;
const MAX_TABLE_BYTES = 512 * 1024;
const TIME_UNITS = [
    'microseconds' => [1, "\u{3bc}s"],
    'milliseconds' => [1_000, 'ms'],
    'seconds' => [1_000_000, 's'],
    'minutes' => [60_000_000, 'm'],
    'hours' => [3_600_000_000, 'h'],
    'days' => [86_400_000_000, 'd'],
];

set_error_handler(
    static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    },
);

try {
    echo main($argv);
} catch (Throwable $exception) {
    fwrite(STDERR, 'Cannot write the PHPBench summary: ' . $exception->getMessage() . "\n");

    exit(1);
}

/**
 * @param list<string> $arguments
 */
function main(array $arguments): string
{
    if (!extension_loaded('dom')) {
        throw new RuntimeException('the dom extension is missing; add it to the PHP extensions, PHPBench needs it too.');
    }

    $directory = $arguments[1] ?? '';

    if ($directory === '') {
        throw new InvalidArgumentException('the results directory is missing; usage: summary.php <results> [<base> [<head>]].');
    }

    $baseSha = shortSha($arguments[2] ?? '');
    $headSha = shortSha($arguments[3] ?? '');
    $base = is_file($directory . '/base.xml') ? readResults($directory . '/base.xml') : null;
    $head = is_file($directory . '/head.xml') ? readResults($directory . '/head.xml') : [];
    $report = is_file($directory . '/report.txt') ? file_get_contents($directory . '/report.txt') : null;

    // The blank line ends an HTML block that the job summary may end with, such as the details of Tally's report.
    $output = "\n### PHPBench on PHP " . PHP_VERSION . "\n\n";
    $commits = [];

    if ($baseSha !== '') {
        $commits[] = 'Base `' . $baseSha . '`';
    }

    if ($headSha !== '') {
        $commits[] = ($commits === [] ? 'Head' : 'head') . ' `' . $headSha . '`';
    }

    $sentences = $commits === [] ? [] : [implode(', ', $commits) . '.'];
    $sentences[] = match (true) {
        $baseSha === '' => 'There is no base commit; the head commit is measured alone.',
        $base === null => 'The base run kept no results; the head commit is measured alone.',
        $base === [] => 'The base run measured none of the benchmarks; the head commit is measured alone.',
        default => 'The head run is compared with the results of the base run.',
    };

    if ($head === []) {
        $sentences[] = 'The head run kept no results.';
    }

    $output .= implode(' ', $sentences) . "\n\n";

    if ($head !== []) {
        $output .= $base === null || $base === [] || $baseSha === '' ? headTable($head) : comparisonTable($base, $head);
    }

    if ($report !== null) {
        $output .= assertionOutcome($report) . "\n\n" . reportDetails($report);
    }

    return $output;
}

/**
 * @param array<string, array<string, mixed>> $base
 * @param array<string, array<string, mixed>> $head
 */
function comparisonTable(array $base, array $head): string
{
    $header = [
        'Benchmark',
        'Subject',
        'Set',
        'Mode (base)',
        'Mode (head)',
        'Change',
        'Peak memory (base)',
        'Peak memory (head)',
        'Change',
        'Status',
    ];
    $names = displayNames($base + $head);
    $unpaired = unpairedVariants($base, $head);
    $rows = [];

    // The order of the head run, then the cases that only the base run has or that are not compared.
    foreach ($head as $key => $after) {
        $before = isset($unpaired[variantIdentity($after)]) ? null : $base[$key] ?? null;
        $status = status($after);

        if (isset($unpaired[variantIdentity($after)])) {
            $status = $status === ['ok'] ? ['not compared'] : ['not compared', ...$status];
        } elseif ($before === null) {
            $status = $status === ['ok'] ? ['new at head'] : ['new at head', ...$status];
        }

        $rows[] = comparisonRow($names[$key], $before, $after, $status);
    }

    foreach ($base as $key => $before) {
        if (isset($unpaired[variantIdentity($before)])) {
            $rows[] = comparisonRow($names[$key], $before, null, ['not compared']);
        } elseif (!isset($head[$key])) {
            $rows[] = comparisonRow($names[$key], $before, null, ['missing at head']);
        }
    }

    return table($header, $rows, 3);
}

/**
 * @param array{string, string, string} $name
 * @param array<string, mixed>|null $before
 * @param array<string, mixed>|null $after
 * @param non-empty-list<string> $status
 *
 * @return list<string>
 */
function comparisonRow(array $name, array|null $before, array|null $after, array $status): array
{
    return [
        ...$name,
        formatTime($before),
        formatTime($after),
        change($before['mode'] ?? null, $after['mode'] ?? null),
        formatMemory($before['memory'] ?? null),
        formatMemory($after['memory'] ?? null),
        change($before['memory'] ?? null, $after['memory'] ?? null),
        implode(', ', $status),
    ];
}

/**
 * The class, subject, parameter set, revolutions and warmup of a variant, which the variants of a subject that differ
 * only in their number of iterations share.
 *
 * @param array<string, mixed> $case
 */
function variantIdentity(array $case): string
{
    return implode("\0", [$case['class'], $case['subject'], $case['set'], $case['revs'], $case['warmup']]);
}

/**
 * The identities that both runs have with a different number of variants. Such variants differ only in their number
 * of iterations, which the results do not keep for a failed variant, so their position does not say which base
 * variant belongs to which head variant, and they are listed without a comparison.
 *
 * @param array<string, array<string, mixed>> $base
 * @param array<string, array<string, mixed>> $head
 *
 * @return array<string, true>
 */
function unpairedVariants(array $base, array $head): array
{
    $counts = [];

    foreach ([$base, $head] as $run => $cases) {
        foreach ($cases as $case) {
            $identity = variantIdentity($case);
            $counts[$identity][$run] = ($counts[$identity][$run] ?? 0) + 1;
        }
    }

    $unpaired = [];

    foreach ($counts as $identity => $count) {
        if (isset($count[0], $count[1]) && $count[0] !== $count[1]) {
            $unpaired[$identity] = true;
        }
    }

    return $unpaired;
}

/**
 * @param array<string, array<string, mixed>> $head
 */
function headTable(array $head): string
{
    $names = displayNames($head);
    $rows = [];

    foreach ($head as $key => $case) {
        $rows[] = [...$names[$key], formatTime($case), formatMemory($case['memory']), implode(', ', status($case))];
    }

    return table(['Benchmark', 'Subject', 'Set', 'Mode', 'Peak memory', 'Status'], $rows, 3);
}

/**
 * @param array<string, mixed> $case
 *
 * @return non-empty-list<string>
 */
function status(array $case): array
{
    return match (true) {
        $case['errors'] => ['error'],
        $case['failures'] > 0 => ['assertion failed'],
        default => ['ok'],
    };
}

/**
 * The benchmark as PHPBench's aggregate report shows it, by the short class name unless two classes share it, then the
 * subject and the parameter set, with its revolutions and warmup when a subject repeats it, and a number when those
 * repeat too.
 *
 * @param array<string, array<string, mixed>> $cases
 *
 * @return array<string, array{string, string, string}>
 */
function displayNames(array $cases): array
{
    $classes = [];

    foreach ($cases as $case) {
        $classes[shortClass($case['class'])][$case['class']] = true;
    }

    $variants = [];
    $repetitions = [];

    foreach ($cases as $case) {
        $subject = implode("\0", [$case['class'], $case['subject'], $case['set']]);
        $variants[$subject] = ($variants[$subject] ?? 0) + 1;
        $repetitions[$subject . "\0" . $case['revs'] . "\0" . $case['warmup']][$case['repetition']] = true;
    }

    $names = [];

    foreach ($cases as $key => $case) {
        $class = count($classes[shortClass($case['class'])]) > 1 ? $case['class'] : shortClass($case['class']);
        $subject = implode("\0", [$case['class'], $case['subject'], $case['set']]);
        $set = $case['set'];

        if ($variants[$subject] > 1) {
            $set .= ' (revs ' . $case['revs'] . ', warmup ' . $case['warmup'] . ')';
        }

        // Variants that differ only in their number of iterations share revolutions and warmup, so they are numbered.
        if (count($repetitions[$subject . "\0" . $case['revs'] . "\0" . $case['warmup']]) > 1) {
            $set .= ' #' . $case['repetition'];
        }

        $names[$key] = [
            '<code>' . escapeText($class, MAX_NAME_LENGTH) . '</code>',
            '<code>' . escapeText($case['subject'], MAX_NAME_LENGTH) . '</code>',
            escapeText($set, MAX_NAME_LENGTH),
        ];
    }

    return $names;
}

function shortClass(string $class): string
{
    $position = strrpos($class, '\\');

    return $position === false ? $class : substr($class, $position + 1);
}

/**
 * Renders a table whose first `$textColumns` columns and the last one are text and the others are right-aligned
 * numbers, within the row and size limits.
 *
 * @param list<string> $header
 * @param list<list<string>> $rows
 */
function table(array $header, array $rows, int $textColumns): string
{
    $table = '| ' . implode(' | ', $header) . " |\n|"
        . str_repeat(' --- |', $textColumns) . str_repeat(' --: |', count($header) - $textColumns - 1) . " --- |\n";
    $shown = 0;

    foreach ($rows as $row) {
        $line = '| ' . implode(' | ', $row) . " |\n";

        if ($shown === MAX_ROWS || strlen($table) + strlen($line) > MAX_TABLE_BYTES) {
            break;
        }

        $table .= $line;
        $shown++;
    }

    $total = count($rows);
    $note = number_format($total) . ($total === 1 ? ' case.' : ' cases.');

    if ($shown < $total) {
        $note .= ' Only the first ' . number_format($shown) . ' are shown; the results directory has all of them.';
    }

    return $table . "\n" . $note . "\n\n";
}

/**
 * Reads the variants of a results file by benchmark class, subject, parameter set, revolutions and warmup.
 *
 * @return array<string, array<string, mixed>>
 */
function readResults(string $file): array
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);

    try {
        if (!$document->load($file, LIBXML_NONET)) {
            $error = libxml_get_last_error();

            throw new UnexpectedValueException($file . ' is not a PHPBench result: ' . trim($error === false ? 'it is not XML.' : $error->message));
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    if ($document->documentElement?->nodeName !== 'phpbench') {
        throw new UnexpectedValueException($file . ' is not a PHPBench result: its root element is not phpbench.');
    }

    $xpath = new DOMXPath($document);
    $results = [];

    foreach ($xpath->query('/phpbench/suite/benchmark') as $benchmark) {
        $class = $benchmark->getAttribute('class');

        foreach ($xpath->query('subject', $benchmark) as $subject) {
            $name = $subject->getAttribute('name');
            $repetitions = [];

            foreach ($xpath->query('variant', $subject) as $variant) {
                $set = $xpath->evaluate('string(parameter-set/@name)', $variant);
                $revs = $variant->getAttribute('revs');
                $warmup = $variant->getAttribute('warmup');

                // PHPBench builds one variant for each parameter set, number of iterations, revolutions and warmup. The
                // results keep no iteration count for a failed variant, so the set, revolutions and warmup identify a
                // variant in both files, and its position only among the variants that share all three.
                $identity = implode("\0", [$set, $revs, $warmup]);
                $repetition = $repetitions[$identity] = ($repetitions[$identity] ?? 0) + 1;
                $mode = $xpath->evaluate('string(stats/@mode)', $variant);
                $memory = null;

                foreach ($xpath->query('iteration/@mem-peak', $variant) as $peak) {
                    $memory = max($memory ?? 0, (int) $peak->value);
                }

                $unit = $variant->getAttribute('output-time-unit');
                $precision = $variant->getAttribute('output-time-precision');
                $results[implode("\0", [$class, $name, $identity, $repetition])] = [
                    'class' => $class,
                    'errors' => $xpath->query('errors/error', $variant)->length > 0,
                    'failures' => $xpath->query('failures/failure', $variant)->length,
                    'memory' => $memory,
                    'mode' => is_numeric($mode) ? (float) $mode : null,
                    'precision' => preg_match('/^\d+$/', $precision) === 1 ? min((int) $precision, 6) : 3,
                    'repetition' => $repetition,
                    'revs' => $revs,
                    'set' => $set,
                    'subject' => $name,
                    'unit' => isset(TIME_UNITS[$unit]) ? $unit : 'microseconds',
                    'warmup' => $warmup,
                ];
            }
        }
    }

    return $results;
}

/**
 * The outcome line of the console report, such as "Subjects: 2, Assertions: 22, Failures: 0, Errors: 0".
 */
function assertionOutcome(string $report): string
{
    $pattern = '/^Subjects: [\d,]+, Assertions: [\d,]+, Failures: [\d,]+, Errors: [\d,]+(?=\r?$)/m';

    if (preg_match_all($pattern, $report, $matches) === 0) {
        return 'The report has no assertion outcome.';
    }

    return end($matches[0]) . '.';
}

/**
 * The console report in a code block, collapsed; a report too large for the job summary keeps its end, which has the
 * assertion failures and the report table.
 */
function reportDetails(string $report): string
{
    $report = json_decode(json_encode($report, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), true, 1, JSON_THROW_ON_ERROR);
    $report = rtrim(str_replace("\r", '', (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $report)), "\n");
    $note = '';

    if (strlen($report) > MAX_REPORT_BYTES) {
        $tail = substr($report, -MAX_REPORT_BYTES);
        $newline = strpos($tail, "\n");
        $report = $newline === false ? '' : substr($tail, $newline + 1);
        $note = "Only the end of the report is shown; report.txt in the results directory has all of it.\n\n";
    }

    preg_match_all('/`+/', $report, $runs);
    $fence = str_repeat('`', max(3, 1 + max([0, ...array_map(strlen(...), $runs[0])])));

    return "<details><summary>PHPBench report</summary>\n\n" . $note . $fence . "text\n" . $report . "\n" . $fence
        . "\n\n</details>\n\n";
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
 * The mode time in the output time unit of the subject, as PHPBench's report shows it, or - when there is none.
 *
 * @param array<string, mixed>|null $case
 */
function formatTime(?array $case): string
{
    if ($case === null || $case['mode'] === null) {
        return '-';
    }

    [$divisor, $symbol] = TIME_UNITS[$case['unit']];

    return number_format($case['mode'] / $divisor, $case['precision']) . ' ' . $symbol;
}

/**
 * Bytes in decimal units with three decimals, as PHPBench's report shows them, or - when there are none.
 */
function formatMemory(?int $bytes): string
{
    if ($bytes === null) {
        return '-';
    }

    foreach ([[1_000_000_000, 'GB'], [1_000_000, 'MB'], [1_000, 'kB']] as [$size, $symbol]) {
        if ($bytes >= $size) {
            return number_format($bytes / $size, 3) . ' ' . $symbol;
        }
    }

    return $bytes . ' B';
}

/**
 * The relative change from base to head with two decimals, or - when either is missing or the base is zero.
 */
function change(int|float|null $base, int|float|null $head): string
{
    if ($base === null || $head === null || ($base == 0 && $head != 0)) {
        return '-';
    }

    $text = number_format($base == 0 ? 0.0 : ($head - $base) / $base * 100, 2);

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
