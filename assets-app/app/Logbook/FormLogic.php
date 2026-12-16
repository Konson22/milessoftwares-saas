<?php

namespace App\Logbook;

/**
 * Rules and calculated fields of a log sheet (ADR-0037 A4, A5).
 *
 * A field may carry rules, each "when these conditions hold, then show
 * it, require it, or warn":
 *
 *   "rules": [{"when": {"all": [{"field": "running", "op": "eq", "value": "yes"},
 *                               {"field": "hours", "op": "gt", "value": 12}]},
 *              "then": "warn", "message": "Over 12 hours: check the reading."}]
 *
 * Conditions name fields ABOVE the field only (so there are no cycles),
 * checked at publish. A field with "show" rules appears only when one of
 * them holds; a hidden field (or a field in a hidden section) is not
 * asked, not required, raises nothing, and its value is dropped. A
 * condition on an unanswered or hidden field holds only for "is empty".
 *
 * A calculated field is a structured operation over fields above it (or a
 * table's column, or earlier columns of the same row), never typed code:
 *
 *   "calc": {"op": "difference", "fields": ["closing_km", "opening_km"], "decimals": 1}
 *
 * A missing input gives a missing result (never 0); dividing by zero
 * gives a missing result with "Cannot divide by zero". Results are
 * rounded half away from zero and kept as exact decimal strings.
 *
 * The phone and the web form run the same rules (resources/js/lib/form-logic.ts,
 * logbook-mobile-app/src/logbook/form-logic.ts), checked against one table of
 * cases (tests/fixtures/form-logic.json). The server always recomputes.
 */
final class FormLogic
{
    public const OPS = [
        'eq' => 'is', 'neq' => 'is not', 'gt' => 'is more than', 'gte' => 'is at least', 'lt' => 'is less than', 'lte' => 'is at most',
        'between' => 'is between', 'in' => 'is one of', 'contains' => 'contains', 'empty' => 'is empty', 'not_empty' => 'is answered',
    ];

    public const ACTIONS = ['show', 'require', 'warn'];

    public const CALCS = [
        'sum' => 'Sum', 'average' => 'Average', 'min' => 'Lowest', 'max' => 'Highest', 'count' => 'Count of answers',
        'product' => 'Product', 'difference' => 'Difference (first minus second)', 'ratio' => 'Ratio (first ÷ second)',
        'percentage' => 'Percentage (first ÷ second × 100)', 'duration' => 'Duration between two times',
    ];

    /** Operations over a list of inputs; the rest take exactly two. */
    public const LIST_CALCS = ['sum', 'average', 'min', 'max', 'count', 'product'];

    /** Types whose answer a condition compares as a number. */
    public const NUMBER_TYPES = ['integer', 'decimal', 'rating', 'calculated'];

    /** Types whose answer a condition compares as text (ISO dates and times sort as text). */
    public const ORDERED_TEXT = ['date', 'time', 'datetime'];

    /** Types a condition may only test for an answer (is empty / is answered). */
    public const PRESENCE_ONLY = ['file', 'user', 'resource', 'checklist', 'signature', 'location', 'table'];

    public const MAX_RULES = 10;

    public const MAX_CONDITIONS = 10;

    // ---- Publishing ----

    /**
     * A field's rules checked against the fields above it: the clean list,
     * with errors keyed under $at.
     *
     * @param  array<string, array<string, mixed>>  $earlier  name => field (above this one, sections excluded)
     * @param  array<string, string>  $errors
     * @return list<array<string, mixed>>
     */
    public static function checkRules(mixed $raw, array $earlier, string $at, array &$errors): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }
        if (count($raw) > self::MAX_RULES) {
            $errors["{$at}.rules"] = 'At most '.self::MAX_RULES.' rules on a field.';

            return [];
        }
        $out = [];
        foreach (array_values($raw) as $r => $rule) {
            $where = "{$at}.rules.{$r}";
            if (! is_array($rule) || ! in_array($rule['then'] ?? null, self::ACTIONS, true)) {
                $errors[$where] = 'Choose what the rule does: show, require or warn.';

                continue;
            }
            $join = is_array($rule['when']['any'] ?? null) ? 'any' : 'all';
            $list = is_array($rule['when'][$join] ?? null) ? array_values($rule['when'][$join]) : [];
            if ($list === [] || count($list) > self::MAX_CONDITIONS) {
                $errors[$where] = 'Give between 1 and '.self::MAX_CONDITIONS.' conditions.';

                continue;
            }
            $conditions = [];
            foreach ($list as $c => $condition) {
                [$clean, $error] = self::checkCondition($condition, $earlier);
                if ($error !== null) {
                    $errors["{$where}.when.{$c}"] = $error;
                } else {
                    $conditions[] = $clean;
                }
            }
            $clean = ['when' => [$join => $conditions], 'then' => $rule['then']];
            $message = is_string($rule['message'] ?? null) ? trim($rule['message']) : '';
            if ($rule['then'] === 'warn') {
                if ($message === '' || mb_strlen($message) > 200) {
                    $errors["{$where}.message"] = 'A warning needs a message of up to 200 characters.';
                }
                $clean['message'] = mb_substr($message, 0, 200);
            }
            $out[] = $clean;
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $earlier
     * @return array{0: array<string, mixed>, 1: string|null}
     */
    private static function checkCondition(mixed $raw, array $earlier): array
    {
        if (! is_array($raw)) {
            return [[], 'This condition is not valid.'];
        }
        $name = is_string($raw['field'] ?? null) ? $raw['field'] : '';
        $field = $earlier[$name] ?? null;
        if ($field === null) {
            return [[], 'A condition names a field above this one.'];
        }
        $op = is_string($raw['op'] ?? null) ? $raw['op'] : '';
        if (! array_key_exists($op, self::OPS)) {
            return [[], 'Choose how to compare.'];
        }
        $label = '"'.($field['label'] ?? $name).'"';
        $type = (string) $field['type'];
        if (in_array($type, self::PRESENCE_ONLY, true) && ! in_array($op, ['empty', 'not_empty'], true)) {
            return [[], "{$label} can only be tested for an answer."];
        }
        $clean = ['field' => $name, 'op' => $op];
        if (in_array($op, ['empty', 'not_empty'], true)) {
            return [$clean, null];
        }
        $choices = $type === 'yes_no' ? ['yes', 'no'] : array_column($field['choices'] ?? [], 'value');
        $isChoice = in_array($type, ['yes_no', 'select_one', 'select_multiple'], true);
        if (in_array($op, ['gt', 'gte', 'lt', 'lte', 'between'], true) && ! in_array($type, [...self::NUMBER_TYPES, ...self::ORDERED_TEXT], true)) {
            return [[], "{$label} has no order: use is, is not or is one of."];
        }
        if ($op === 'contains' && ! in_array($type, ['text', 'textarea', 'select_multiple'], true)) {
            return [[], "Only text or a multiple choice can contain something; {$label} cannot."];
        }
        $one = fn (mixed $v): ?string => self::operand($type, $v, $choices, $isChoice);
        if ($op === 'in') {
            $values = is_array($raw['value'] ?? null) ? $raw['value'] : [];
            $listed = [];
            foreach ($values as $v) {
                $value = $one($v);
                if ($value === null) {
                    return [[], "Choose answers of {$label}."];
                }
                $listed[] = $value;
            }
            if ($listed === []) {
                return [[], "Choose answers of {$label}."];
            }

            return [[...$clean, 'value' => array_values(array_unique($listed))], null];
        }
        $value = $one($raw['value'] ?? null);
        if ($value === null) {
            return [[], $isChoice ? "Choose an answer of {$label}." : "Give a value to compare {$label} with."];
        }
        $clean['value'] = $value;
        if ($op === 'between') {
            $to = $one($raw['value2'] ?? null);
            if ($to === null || self::compare($type, $value, $to) > 0) {
                return [[], "Give the upper end for {$label}, not below the lower one."];
            }
            $clean['value2'] = $to;
        }

        return [$clean, null];
    }

    /** @param  list<string>  $choices */
    private static function operand(string $type, mixed $v, array $choices, bool $isChoice): ?string
    {
        if (is_bool($v)) {
            $v = $v ? 'yes' : 'no';
        }
        if (! is_scalar($v) || trim((string) $v) === '') {
            return null;
        }
        $v = trim((string) $v);
        if ($isChoice) {
            return in_array($v, $choices, true) ? $v : null;
        }
        if (in_array($type, self::NUMBER_TYPES, true)) {
            return is_numeric($v) ? self::decimal((float) $v, 6) : null;
        }

        return mb_substr($v, 0, 200);
    }

    /**
     * A calculated field's operation checked against what it may read: the
     * fields above it (and their table columns) or, in a table row, the
     * columns before it.
     *
     * @param  array<string, array<string, mixed>>  $earlier
     * @param  array<string, string>  $errors
     * @return array<string, mixed>|null
     */
    public static function checkCalc(mixed $raw, array $earlier, string $at, array &$errors, bool $inRow = false): ?array
    {
        if (! is_array($raw) || ! array_key_exists((string) ($raw['op'] ?? ''), self::CALCS)) {
            $errors["{$at}.calc"] = 'Choose a calculation.';

            return null;
        }
        $op = (string) $raw['op'];
        $decimals = filter_var($raw['decimals'] ?? 2, FILTER_VALIDATE_INT);
        $clean = ['op' => $op, 'decimals' => $decimals === false ? 2 : max(0, min(6, $decimals))];

        // A table's column, added up over its rows.
        if (! $inRow && is_array($raw['column'] ?? null)) {
            if (! in_array($op, self::LIST_CALCS, true) || $op === 'product') {
                $errors["{$at}.calc"] = 'Over a table column: sum, average, lowest, highest or count.';

                return null;
            }
            $table = $earlier[(string) ($raw['column']['table'] ?? '')] ?? null;
            $column = $table === null ? null : (array_column($table['columns'] ?? [], null, 'name')[(string) ($raw['column']['column'] ?? '')] ?? null);
            if ($table === null || $table['type'] !== 'table' || $column === null) {
                $errors["{$at}.calc"] = 'Choose a column of a table above.';

                return null;
            }
            if ($op !== 'count' && ! in_array($column['type'], self::NUMBER_TYPES, true)) {
                $errors["{$at}.calc"] = '"'.$column['label'].'" is not a number.';

                return null;
            }

            return [...$clean, 'column' => ['table' => $table['name'], 'column' => $column['name']]];
        }

        $names = array_values(array_unique(array_filter(is_array($raw['fields'] ?? null) ? $raw['fields'] : [], 'is_string')));
        $inputs = [];
        foreach ($names as $name) {
            if (! isset($earlier[$name])) {
                $errors["{$at}.calc"] = $inRow ? 'A calculation reads columns before it.' : 'A calculation reads fields above it.';

                return null;
            }
            $inputs[] = $earlier[$name];
        }
        $two = ! in_array($op, self::LIST_CALCS, true);
        if (($two && count($inputs) !== 2) || (! $two && $inputs === []) || count($inputs) > 20) {
            $errors["{$at}.calc"] = $two ? 'Choose exactly two fields, in order.' : 'Choose the fields to calculate over.';

            return null;
        }
        if ($op === 'duration') {
            $types = array_unique(array_column($inputs, 'type'));
            if (count($types) !== 1 || ! in_array($types[0], self::ORDERED_TEXT, true)) {
                $errors["{$at}.calc"] = 'A duration is between two times, two dates or two dates and times.';

                return null;
            }
            $unit = in_array($raw['unit'] ?? null, ['minutes', 'hours', 'days'], true) ? $raw['unit'] : ($types[0] === 'date' ? 'days' : 'hours');

            return [...$clean, 'fields' => $names, 'unit' => $unit];
        }
        if ($op !== 'count') {
            foreach ($inputs as $input) {
                if (! in_array($input['type'], self::NUMBER_TYPES, true)) {
                    $errors["{$at}.calc"] = '"'.$input['label'].'" is not a number.';

                    return null;
                }
            }
            // Adding litres to kilometres means nothing.
            if (in_array($op, ['sum', 'average', 'min', 'max', 'difference'], true)) {
                $units = array_unique(array_map(fn (array $f) => mb_strtolower(trim((string) ($f['unit'] ?? ''))), $inputs));
                if (count($units) > 1) {
                    $errors["{$at}.calc"] = 'These fields have different units ('.implode(', ', array_map(fn ($u) => $u === '' ? 'none' : $u, $units)).').';

                    return null;
                }
            }
        }

        return [...$clean, 'fields' => $names];
    }

    // ---- Running ----

    /**
     * Whether a field shows, is required, and its warnings, from the answers
     * above it (hidden ones already left out of $values).
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $byName
     * @return array{visible: bool, required: bool, warnings: list<string>}
     */
    public static function state(array $field, array $values, array $byName): array
    {
        $visible = self::legacyShows($field, $values);
        $required = ($field['required'] ?? false) === true;
        $warnings = [];
        $shows = null;
        foreach (is_array($field['rules'] ?? null) ? $field['rules'] : [] as $rule) {
            $holds = self::holds($rule['when'] ?? [], $values, $byName);
            match ($rule['then'] ?? null) {
                'show' => $shows = ($shows ?? false) || $holds,
                'require' => $required = $required || $holds,
                'warn' => $holds ? $warnings[] = (string) ($rule['message'] ?? 'Check this answer.') : null,
                default => null,
            };
        }
        $visible = $visible && ($shows ?? true);

        return ['visible' => $visible, 'required' => $visible && $required, 'warnings' => $visible ? $warnings : []];
    }

    /**
     * Visibility, requirement, warnings and calculated values of a whole
     * form, for answers already valid: what the phone and web form show
     * (the case table runs this on both sides).
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array{visible: array<string, bool>, required: array<string, bool>, warnings: array<string, list<string>>, values: array<string, mixed>, errors: array<string, string>}
     */
    public static function evaluate(array $fields, array $values): array
    {
        $out = ['visible' => [], 'required' => [], 'warnings' => [], 'values' => [], 'errors' => []];
        $byName = Fields::byName($fields);
        $section = true;
        foreach ($fields as $field) {
            $name = (string) $field['name'];
            $state = self::state($field, $out['values'], $byName);
            if ($field['type'] === 'section') {
                $section = $state['visible'];
                $out['visible'][$name] = $section;

                continue;
            }
            $shown = $section && $state['visible'];
            $out['visible'][$name] = $shown;
            $out['required'][$name] = $shown && $state['required'];
            if (! $shown) {
                continue;
            }
            if ($state['warnings'] !== []) {
                $out['warnings'][$name] = $state['warnings'];
            }
            if ($field['type'] === 'calculated') {
                [$value, $error] = self::calculate($field['calc'] ?? [], $out['values']);
                if ($value !== null) {
                    $out['values'][$name] = $value;
                }
                if ($error !== null) {
                    $out['errors'][$name] = $error;
                }

                continue;
            }
            if ($field['type'] === 'table' && is_array($values[$name] ?? null)) {
                $rows = [];
                foreach (array_values($values[$name]) as $row) {
                    if (is_array($row)) {
                        $rows[] = ['id' => (string) ($row['id'] ?? ''), ...self::evaluate($field['columns'] ?? [], $row)['values']];
                    }
                }
                $out['values'][$name] = $rows;

                continue;
            }
            if (Fields::filled($values[$name] ?? null)) {
                $out['values'][$name] = $values[$name];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $when  {all: [...]} or {any: [...]}
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $byName
     */
    public static function holds(array $when, array $values, array $byName): bool
    {
        $any = is_array($when['any'] ?? null);
        $list = $any ? $when['any'] : (is_array($when['all'] ?? null) ? $when['all'] : []);
        if ($list === []) {
            return false;
        }
        foreach ($list as $condition) {
            $ok = is_array($condition) && self::matches($condition, $values, $byName);
            if ($any && $ok) {
                return true;
            }
            if (! $any && ! $ok) {
                return false;
            }
        }

        return ! $any;
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $values
     * @param  array<string, array<string, mixed>>  $byName
     */
    public static function matches(array $condition, array $values, array $byName): bool
    {
        $name = (string) ($condition['field'] ?? '');
        $type = (string) ($byName[$name]['type'] ?? 'text');
        $answer = $values[$name] ?? null;
        $op = (string) ($condition['op'] ?? '');
        $has = Fields::filled($answer);
        if ($op === 'empty' || $op === 'not_empty') {
            return ($op === 'empty') === ! $has;
        }
        if (! $has) {
            return false;
        }
        $answers = is_array($answer) && array_is_list($answer)
            ? array_map(fn ($a) => self::answerText($a), $answer)
            : [self::answerText($answer)];
        $value = is_scalar($condition['value'] ?? null) ? (string) $condition['value'] : '';

        $multiple = $type === 'select_multiple';
        $first = $answers[0];
        $listed = array_map('strval', (array) ($condition['value'] ?? []));

        return match ($op) {
            'eq' => $multiple ? in_array($value, $answers, true) : self::compare($type, $first, $value) === 0,
            'neq' => $multiple ? ! in_array($value, $answers, true) : self::compare($type, $first, $value) !== 0,
            'gt' => self::compare($type, $first, $value) > 0,
            'gte' => self::compare($type, $first, $value) >= 0,
            'lt' => self::compare($type, $first, $value) < 0,
            'lte' => self::compare($type, $first, $value) <= 0,
            'between' => self::compare($type, $first, $value) >= 0 && self::compare($type, $first, (string) ($condition['value2'] ?? '')) <= 0,
            'in' => $multiple ? array_intersect($answers, $listed) !== [] : array_filter($listed, fn (string $v) => self::compare($type, $first, $v) === 0) !== [],
            'contains' => $multiple ? in_array($value, $answers, true) : str_contains(mb_strtolower($first), mb_strtolower($value)),
            default => false,
        };
    }

    /**
     * A calculation over the answers so far: [exact decimal string, null],
     * [null, null] when an input is missing, or [null, why].
     *
     * @param  array<string, mixed>  $calc
     * @param  array<string, mixed>  $values
     * @return array{0: string|null, 1: string|null}
     */
    public static function calculate(array $calc, array $values): array
    {
        $op = (string) ($calc['op'] ?? '');
        $decimals = (int) ($calc['decimals'] ?? 2);
        if (is_array($calc['column'] ?? null)) {
            $rows = is_array($values[(string) $calc['column']['table']] ?? null) ? $values[(string) $calc['column']['table']] : [];
            $inputs = array_map(fn ($row) => is_array($row) ? ($row[(string) $calc['column']['column']] ?? null) : null, $rows);
        } else {
            $inputs = array_map(fn ($name) => $values[$name] ?? null, (array) ($calc['fields'] ?? []));
        }
        if ($op === 'count') {
            return [(string) count(array_filter($inputs, fn ($v) => Fields::filled($v))), null];
        }
        if ($op === 'duration') {
            [$from, $to] = [$inputs[0] ?? null, $inputs[1] ?? null];
            $minutes = is_string($from) && is_string($to) ? self::minutesBetween($from, $to) : null;
            if ($minutes === null) {
                return [null, null];
            }
            $per = match ($calc['unit'] ?? 'hours') {
                'minutes' => 1, 'days' => 1440, default => 60,
            };

            return [self::decimal($minutes / $per, $decimals), null];
        }
        $numbers = [];
        foreach ($inputs as $v) {
            if (Fields::filled($v) && is_numeric($v)) {
                $numbers[] = (float) $v;
            } elseif (! in_array($op, self::LIST_CALCS, true)) {
                return [null, null];
            }
        }
        if ($numbers === []) {
            return [null, null];
        }
        if (in_array($op, ['ratio', 'percentage'], true) && $numbers[1] === 0.0) {
            return [null, 'Cannot divide by zero.'];
        }
        $result = match ($op) {
            'sum' => array_sum($numbers),
            'average' => array_sum($numbers) / count($numbers),
            'min' => min($numbers),
            'max' => max($numbers),
            'product' => array_product($numbers),
            'difference' => $numbers[0] - $numbers[1],
            'ratio' => $numbers[0] / $numbers[1],
            'percentage' => $numbers[0] / $numbers[1] * 100,
            default => null,
        };

        return $result === null ? [null, null] : [self::decimal((float) $result, $decimals), null];
    }

    /**
     * Rounded half away from zero, as an exact decimal string without
     * trailing zeros ("12.5", "-3", "0"). The phone rounds the same way.
     */
    public static function decimal(float $n, int $decimals): string
    {
        $factor = 10 ** $decimals;
        // 137.85 is 137.8499… as a float: settle the scaled value to six places first
        // (%F and JavaScript's toFixed round the same way), then half away from zero.
        $scaled = (float) sprintf('%.6F', abs($n) * $factor);
        $rounded = ($n < 0 ? -1 : 1) * floor($scaled + 0.5) / $factor;
        $text = number_format($rounded, $decimals, '.', '');
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text === '-0' ? '0' : $text;
    }

    // ---- Internals ----

    /**
     * ADR-0026's show_if: kept for versions published before rules.
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     */
    private static function legacyShows(array $field, array $values): bool
    {
        $condition = $field['show_if'] ?? null;
        if (! is_array($condition) || ! is_string($condition['field'] ?? null)) {
            return true;
        }
        $answer = $values[$condition['field']] ?? null;
        $listed = array_map('strval', (array) ($condition['in'] ?? []));

        return match (true) {
            is_bool($answer) => in_array($answer ? 'yes' : 'no', $listed, true),
            is_array($answer) => array_intersect(array_map('strval', $answer), $listed) !== [],
            is_scalar($answer) => in_array((string) $answer, $listed, true),
            default => false,
        };
    }

    private static function answerText(mixed $answer): string
    {
        return match (true) {
            is_bool($answer) => $answer ? 'yes' : 'no',
            is_scalar($answer) => (string) $answer,
            default => '',
        };
    }

    /** <0, 0 or >0: numbers by value, everything else as text. */
    private static function compare(string $type, string $a, string $b): int
    {
        if (in_array($type, self::NUMBER_TYPES, true) && is_numeric($a) && is_numeric($b)) {
            return (float) $a <=> (float) $b;
        }

        return strcmp($a, $b);
    }

    /** Minutes from one time, date or date-time to another; a time past midnight is the next day. */
    private static function minutesBetween(string $from, string $to): ?int
    {
        $parse = function (string $v): ?int {
            if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $v, $m) === 1) {
                return (int) $m[1] * 60 + (int) $m[2];
            }
            if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d))?$/', $v, $m) === 1) {
                $days = intdiv((int) gmmktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]), 86400);

                return $days * 1440 + (int) ($m[4] ?? 0) * 60 + (int) ($m[5] ?? 0);
            }

            return null;
        };
        [$a, $b] = [$parse($from), $parse($to)];
        if ($a === null || $b === null) {
            return null;
        }
        $isTime = ! str_contains($from, '-');
        if ($isTime && $b < $a) {
            $b += 1440;
        }

        return $b - $a;
    }
}
