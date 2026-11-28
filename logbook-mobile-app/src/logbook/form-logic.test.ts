/// <reference types="jest" />
/// <reference types="node" />
import { existsSync, readFileSync } from 'fs';
import { join } from 'path';
import { evaluate, type LogicField, type LogicValues } from './form-logic';

/*
 * ADR-0037: the server's table of rule and calculation cases, run on the
 * phone's copy of the rules. Run where logbook-app sits beside this app
 * (the monorepo); skipped elsewhere.
 */

const root = join(__dirname, '..', '..', '..', 'logbook-app');
const fixture = join(root, 'tests', 'fixtures', 'form-logic.json');
const webCopy = join(root, 'resources', 'js', 'lib', 'form-logic.ts');
const here = existsSync(fixture);

type Case = {
  name: string;
  fields: LogicField[];
  values: LogicValues;
  expect: Partial<Record<'visible' | 'required' | 'warnings' | 'errors' | 'values', Record<string, unknown>>>;
};

const cases: Case[] = here ? JSON.parse(readFileSync(fixture, 'utf8')).cases : [];

(here ? describe : describe.skip)('form rules and calculations (the server case table)', () => {
  it.each(cases.map((c) => [c.name, c] as const))('%s', (_name, c) => {
    const result = evaluate(c.fields, c.values);
    for (const key of ['visible', 'required', 'warnings', 'errors', 'values'] as const) {
      for (const [name, expected] of Object.entries(c.expect[key] ?? {})) {
        expect([key, name, (result[key] as Record<string, unknown>)[name] ?? null]).toEqual([key, name, expected]);
      }
    }
  });

  it('is the same file as the web form copy', () => {
    expect(readFileSync(join(__dirname, 'form-logic.ts'), 'utf8')).toBe(readFileSync(webCopy, 'utf8'));
  });
});
