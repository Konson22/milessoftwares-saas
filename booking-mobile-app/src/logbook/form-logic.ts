/*
 * Rules and calculated fields of a log sheet (ADR-0037 A4, A5): the
 * server's App\Logbook\FormLogic, line for line. The same file lives in
 * logbook-mobile-app/src/logbook/form-logic.ts; both are checked against
 * logbook-app/tests/fixtures/form-logic.json. The server always
 * recomputes and decides; this only shows the form as it will be saved.
 * No imports: the two copies must stay the same.
 */

export type LogicCondition = {
    field: string;
    op: string;
    value?: unknown;
    value2?: unknown;
};

export type LogicRule = {
    when: { all?: LogicCondition[]; any?: LogicCondition[] };
    then: 'show' | 'require' | 'warn';
    message?: string;
};

export type LogicCalc = {
    op: string;
    fields?: string[];
    column?: { table: string; column: string };
    decimals?: number;
    unit?: string;
};

export type LogicField = {
    name: string;
    type: string;
    label?: string;
    required?: boolean;
    show_if?: { field: string; in: string[] } | null;
    rules?: LogicRule[];
    calc?: LogicCalc;
    columns?: LogicField[];
    [key: string]: unknown;
};

export type LogicValues = Record<string, unknown>;

export type LogicResult = {
    visible: Record<string, boolean>;
    required: Record<string, boolean>;
    warnings: Record<string, string[]>;
    values: LogicValues;
    errors: Record<string, string>;
};

export const NUMBER_TYPES = ['integer', 'decimal', 'rating', 'calculated'];
export const LIST_CALCS = ['sum', 'average', 'min', 'max', 'count', 'product'];

export function filled(value: unknown): boolean {
    return !(
        value === undefined ||
        value === null ||
        value === '' ||
        (Array.isArray(value) && value.length === 0) ||
        (typeof value === 'object' &&
            !Array.isArray(value) &&
            Object.keys(value as object).length === 0)
    );
}

/** Whether a field shows, is required, and its warnings, from the answers above it. */
export function fieldState(
    field: LogicField,
    values: LogicValues,
    byName: Record<string, LogicField>,
): { visible: boolean; required: boolean; warnings: string[] } {
    let visible = legacyShows(field, values);
    let required = field.required === true;
    const warnings: string[] = [];
    let shows: boolean | null = null;
    for (const rule of field.rules ?? []) {
        const holds = conditionsHold(rule.when ?? {}, values, byName);
        if (rule.then === 'show') shows = (shows ?? false) || holds;
        else if (rule.then === 'require') required = required || holds;
        else if (rule.then === 'warn' && holds)
            warnings.push(String(rule.message ?? 'Check this answer.'));
    }
    visible = visible && (shows ?? true);

    return {
        visible,
        required: visible && required,
        warnings: visible ? warnings : [],
    };
}

/** Visibility, requirement, warnings and calculated values of a whole form. */
export function evaluate(
    fields: LogicField[],
    values: LogicValues,
): LogicResult {
    const out: LogicResult = {
        visible: {},
        required: {},
        warnings: {},
        values: {},
        errors: {},
    };
    const byName: Record<string, LogicField> = {};
    for (const f of fields) byName[f.name] = f;
    let section = true;
    for (const field of fields) {
        const name = field.name;
        const state = fieldState(field, out.values, byName);
        if (field.type === 'section') {
            section = state.visible;
            out.visible[name] = section;
            continue;
        }
        const shown = section && state.visible;
        out.visible[name] = shown;
        out.required[name] = shown && state.required;
        if (!shown) continue;
        if (state.warnings.length > 0) out.warnings[name] = state.warnings;
        if (field.type === 'calculated') {
            const [value, error] = calculate(field.calc ?? { op: '' }, out.values);
            if (value !== null) out.values[name] = value;
            if (error !== null) out.errors[name] = error;
            continue;
        }
        if (field.type === 'table' && Array.isArray(values[name])) {
            out.values[name] = (values[name] as unknown[])
                .filter((row) => row !== null && typeof row === 'object')
                .map((row) => {
                    const r = row as LogicValues;
                    return {
                        id: String(r.id ?? ''),
                        ...evaluate(field.columns ?? [], r).values,
                    };
                });
            continue;
        }
        if (filled(values[name])) out.values[name] = values[name];
    }

    return out;
}

export function conditionsHold(
    when: { all?: LogicCondition[]; any?: LogicCondition[] },
    values: LogicValues,
    byName: Record<string, LogicField>,
): boolean {
    const any = Array.isArray(when.any);
    const list = any ? when.any! : Array.isArray(when.all) ? when.all : [];
    if (list.length === 0) return false;
    for (const condition of list) {
        const ok = matches(condition, values, byName);
        if (any && ok) return true;
        if (!any && !ok) return false;
    }
    return !any;
}

export function matches(
    condition: LogicCondition,
    values: LogicValues,
    byName: Record<string, LogicField>,
): boolean {
    const name = String(condition.field ?? '');
    const type = String(byName[name]?.type ?? 'text');
    const answer = values[name];
    const op = String(condition.op ?? '');
    const has = filled(answer);
    if (op === 'empty' || op === 'not_empty') return (op === 'empty') === !has;
    if (!has) return false;
    const answers = Array.isArray(answer)
        ? answer.map(answerText)
        : [answerText(answer)];
    const v = condition.value;
    const value =
        typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean'
            ? String(v)
            : '';
    const multiple = type === 'select_multiple';
    const first = answers[0];
    const listed = (Array.isArray(v) ? v : v === undefined ? [] : [v]).map(
        String,
    );
    switch (op) {
        case 'eq':
            return multiple
                ? answers.includes(value)
                : compare(type, first, value) === 0;
        case 'neq':
            return multiple
                ? !answers.includes(value)
                : compare(type, first, value) !== 0;
        case 'gt':
            return compare(type, first, value) > 0;
        case 'gte':
            return compare(type, first, value) >= 0;
        case 'lt':
            return compare(type, first, value) < 0;
        case 'lte':
            return compare(type, first, value) <= 0;
        case 'between':
            return (
                compare(type, first, value) >= 0 &&
                compare(type, first, String(condition.value2 ?? '')) <= 0
            );
        case 'in':
            return multiple
                ? answers.some((a) => listed.includes(a))
                : listed.some((l) => compare(type, first, l) === 0);
        case 'contains':
            return multiple
                ? answers.includes(value)
                : first.toLowerCase().includes(value.toLowerCase());
    }
    return false;
}

/** [exact decimal string, null], [null, null] when an input is missing, or [null, why]. */
export function calculate(
    calc: LogicCalc,
    values: LogicValues,
): [string | null, string | null] {
    const op = String(calc.op ?? '');
    const decimals = Number(calc.decimals ?? 2);
    let inputs: unknown[];
    if (calc.column && typeof calc.column === 'object') {
        const rows = values[calc.column.table];
        inputs = (Array.isArray(rows) ? rows : []).map((row) =>
            row !== null && typeof row === 'object'
                ? (row as LogicValues)[calc.column!.column]
                : null,
        );
    } else {
        inputs = (calc.fields ?? []).map((name) => values[name]);
    }
    if (op === 'count') return [String(inputs.filter(filled).length), null];
    if (op === 'duration') {
        const [from, to] = [inputs[0], inputs[1]];
        const minutes =
            typeof from === 'string' && typeof to === 'string'
                ? minutesBetween(from, to)
                : null;
        if (minutes === null) return [null, null];
        const per =
            calc.unit === 'minutes' ? 1 : calc.unit === 'days' ? 1440 : 60;
        return [decimal(minutes / per, decimals), null];
    }
    const numbers: number[] = [];
    for (const v of inputs) {
        if (filled(v) && isNumeric(v)) numbers.push(Number(v));
        else if (!LIST_CALCS.includes(op)) return [null, null];
    }
    if (numbers.length === 0) return [null, null];
    if ((op === 'ratio' || op === 'percentage') && numbers[1] === 0)
        return [null, 'Cannot divide by zero.'];
    let result: number | null = null;
    switch (op) {
        case 'sum':
            result = numbers.reduce((a, b) => a + b, 0);
            break;
        case 'average':
            result = numbers.reduce((a, b) => a + b, 0) / numbers.length;
            break;
        case 'min':
            result = Math.min(...numbers);
            break;
        case 'max':
            result = Math.max(...numbers);
            break;
        case 'product':
            result = numbers.reduce((a, b) => a * b, 1);
            break;
        case 'difference':
            result = numbers[0] - numbers[1];
            break;
        case 'ratio':
            result = numbers[0] / numbers[1];
            break;
        case 'percentage':
            result = (numbers[0] / numbers[1]) * 100;
            break;
    }
    return result === null ? [null, null] : [decimal(result, decimals), null];
}

/** Rounded half away from zero, as an exact decimal string without trailing zeros. */
export function decimal(n: number, decimals: number): string {
    const factor = 10 ** decimals;
    // As on the server: settle the scaled value to six places first.
    const scaled = Number((Math.abs(n) * factor).toFixed(6));
    const rounded = ((n < 0 ? -1 : 1) * Math.floor(scaled + 0.5)) / factor;
    let text = rounded.toFixed(decimals);
    if (text.includes('.')) text = text.replace(/0+$/, '').replace(/\.$/, '');
    return text === '-0' ? '0' : text;
}

function legacyShows(field: LogicField, values: LogicValues): boolean {
    const condition = field.show_if;
    if (!condition || typeof condition.field !== 'string') return true;
    const answer = values[condition.field];
    const listed = (condition.in ?? []).map(String);
    if (typeof answer === 'boolean')
        return listed.includes(answer ? 'yes' : 'no');
    if (Array.isArray(answer))
        return answer.some((a) => listed.includes(String(a)));
    if (typeof answer === 'string' || typeof answer === 'number')
        return listed.includes(String(answer));
    return false;
}

function answerText(answer: unknown): string {
    if (typeof answer === 'boolean') return answer ? 'yes' : 'no';
    if (typeof answer === 'string' || typeof answer === 'number')
        return String(answer);
    return '';
}

function isNumeric(v: unknown): boolean {
    if (typeof v === 'number') return Number.isFinite(v);
    return (
        typeof v === 'string' &&
        /^\s*[-+]?(\d+\.?\d*|\.\d+)([eE][-+]?\d+)?\s*$/.test(v)
    );
}

function compare(type: string, a: string, b: string): number {
    if (NUMBER_TYPES.includes(type) && isNumeric(a) && isNumeric(b)) {
        const [x, y] = [Number(a), Number(b)];
        return x < y ? -1 : x > y ? 1 : 0;
    }
    return a < b ? -1 : a > b ? 1 : 0;
}

function minutesBetween(from: string, to: string): number | null {
    const parse = (v: string): number | null => {
        let m = /^([01]\d|2[0-3]):([0-5]\d)$/.exec(v);
        if (m) return Number(m[1]) * 60 + Number(m[2]);
        m = /^(\d{4})-(\d{2})-(\d{2})(?:[T ]([01]\d|2[0-3]):([0-5]\d))?$/.exec(v);
        if (m) {
            const days = Math.floor(
                Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])) /
                    86400000,
            );
            return days * 1440 + Number(m[4] ?? 0) * 60 + Number(m[5] ?? 0);
        }
        return null;
    };
    const a = parse(from);
    let b = parse(to);
    if (a === null || b === null) return null;
    if (!from.includes('-') && b < a) b += 1440;
    return b - a;
}
