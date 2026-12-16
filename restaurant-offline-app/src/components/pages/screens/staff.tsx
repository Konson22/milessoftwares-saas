import { useState } from 'react';
import { Text, View } from 'react-native';

import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Badge, EmptyState } from '@/components/ui/misc';
import { Sheet } from '@/components/ui/sheet';
import { openPage, useAction } from '@/hooks/use-page';
import { amountInput, currencyCode, isoDate, money, prettyDate } from '@/lib/format';
import { priceInput } from '@/local/common';
import { ROLE_LABEL, type Role } from '@/local/session';

import { Chips, Detail, ListRow, Panel, Scroll, Toggle } from '../kit';
import type { ScreenProps } from '../types';

interface Person {
  id: string;
  name: string;
  username: string;
  role: Role;
  active: boolean;
  phone: string | null;
  jobTitle: string | null;
  salaryMinor: number;
  payPeriod: 'month' | 'week' | 'day';
  hiredOn: string | null;
}

const PERIODS = [
  { value: 'month' as const, label: 'Per month' },
  { value: 'week' as const, label: 'Per week' },
  { value: 'day' as const, label: 'Per day' },
];

const periodLabel = (period: Person['payPeriod']) => PERIODS.find((item) => item.value === period)?.label.toLowerCase() ?? period;

const salaryLine = (person: Pick<Person, 'salaryMinor' | 'payPeriod'>) => (person.salaryMinor > 0 ? `${money(person.salaryMinor)} ${periodLabel(person.payPeriod)}` : 'No salary set');

function PersonFields({
  creating,
  name,
  setName,
  username,
  setUsername,
  password,
  setPassword,
  role,
  setRole,
  phone,
  setPhone,
  job,
  setJob,
  salary,
  setSalary,
  period,
  setPeriod,
  hired,
  setHired,
  active,
  setActive,
  errors,
}: {
  creating: boolean;
  name: string;
  setName: (value: string) => void;
  username: string;
  setUsername: (value: string) => void;
  password: string;
  setPassword: (value: string) => void;
  role: Role;
  setRole: (value: Role) => void;
  phone: string;
  setPhone: (value: string) => void;
  job: string;
  setJob: (value: string) => void;
  salary: string;
  setSalary: (value: string) => void;
  period: Person['payPeriod'];
  setPeriod: (value: Person['payPeriod']) => void;
  hired: string;
  setHired: (value: string) => void;
  active: boolean;
  setActive: (value: boolean) => void;
  errors: Record<string, string | undefined>;
}) {
  return (
    <>
      <Field label="Name" value={name} onChangeText={setName} maxLength={80} error={errors.name} autoFocus={creating} />
      <Field label="Username" value={username} onChangeText={setUsername} autoCapitalize="none" autoCorrect={false} maxLength={32} error={errors.username} />
      <Field
        label={creating ? 'Password' : 'New password'}
        value={password}
        onChangeText={setPassword}
        secureTextEntry
        autoCapitalize="none"
        hint={creating ? 'At least 6 characters.' : 'Leave blank to keep the current one.'}
        error={errors.password}
      />
      <View className="gap-1.5">
        <Text className="text-sm font-medium text-slate-700">Signs in as</Text>
        <Chips
          options={[
            { value: 'cashier', label: 'Cashier' },
            { value: 'global_admin', label: 'Global admin' },
          ]}
          value={role}
          onChange={setRole}
        />
        {errors.role ? <Badge label={errors.role} tone="red" /> : null}
      </View>
      <Field label="Job" value={job} onChangeText={setJob} maxLength={80} placeholder="Chef, server, cleaner…" error={errors.job_title} />
      <Field label="Phone" value={phone} onChangeText={setPhone} keyboardType="phone-pad" maxLength={32} error={errors.phone} />
      <Field label="Salary" prefix={currencyCode()} value={salary} onChangeText={setSalary} keyboardType="decimal-pad" hint="Leave blank when there is none." error={errors.salary} />
      <Chips options={PERIODS} value={period} onChange={setPeriod} />
      {errors.pay_period ? <Badge label={errors.pay_period} tone="red" /> : null}
      <Field label="Started on" value={hired} onChangeText={setHired} placeholder="2026-11-28" hint="Optional." error={errors.hired_on} />
      {creating ? null : <Toggle label="Can sign in" value={active} onChange={setActive} />}
      {errors.active ? <Badge label={errors.active} tone="red" /> : null}
    </>
  );
}

/** People who can sign in on this device. Only a global admin opens this. */
export function StaffScreen({ page, path, reload }: ScreenProps<{ users: Person[]; canManage: boolean }>) {
  const { users } = page.props;
  const { run, busy, errors, setErrors } = useAction(path, reload);
  const [open, setOpen] = useState(false);
  const [name, setName] = useState('');
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [role, setRole] = useState<Role>('cashier');
  const [phone, setPhone] = useState('');
  const [job, setJob] = useState('');
  const [salary, setSalary] = useState('');
  const [period, setPeriod] = useState<Person['payPeriod']>('month');
  const [hired, setHired] = useState('');

  const start = () => {
    setErrors({});
    setName('');
    setUsername('');
    setPassword('');
    setRole('cashier');
    setPhone('');
    setJob('');
    setSalary('');
    setPeriod('month');
    setHired(isoDate());
    setOpen(true);
  };

  const save = async () => {
    const ok = await run('POST', 'staff', {
      name: name.trim(),
      username: username.trim(),
      password,
      role,
      phone: phone.trim() || null,
      job_title: job.trim() || null,
      salary: salary.trim() || null,
      pay_period: period,
      hired_on: hired.trim() || null,
      active: true,
    });
    if (ok) setOpen(false);
  };

  return (
    <>
      <Scroll onRefresh={reload}>
        <Button title="Add a person" icon="person-add-outline" size="lg" onPress={start} />
        {users.length === 0 ? (
          <EmptyState icon="people-outline" title="No one else yet" message="Add the people who sign in on this device." />
        ) : (
          <Panel title="Staff">
            {users.map((person) => (
              <ListRow
                key={person.id}
                icon="person-outline"
                title={person.name}
                subtitle={[person.jobTitle, person.username, ROLE_LABEL[person.role]].filter(Boolean).join(' · ')}
                muted={!person.active}
                right={!person.active ? <Badge label="off" tone="neutral" /> : <Text className="text-sm font-semibold text-slate-700">{person.salaryMinor > 0 ? money(person.salaryMinor) : ''}</Text>}
                onPress={() => openPage(`staff/${person.id}`)}
              />
            ))}
          </Panel>
        )}
      </Scroll>

      <Sheet visible={open} onClose={() => setOpen(false)} title="New person">
        <PersonFields
          creating
          name={name}
          setName={setName}
          username={username}
          setUsername={setUsername}
          password={password}
          setPassword={setPassword}
          role={role}
          setRole={setRole}
          phone={phone}
          setPhone={setPhone}
          job={job}
          setJob={setJob}
          salary={salary}
          setSalary={setSalary}
          period={period}
          setPeriod={setPeriod}
          hired={hired}
          setHired={setHired}
          active
          setActive={() => undefined}
          errors={errors}
        />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={save} />
      </Sheet>
    </>
  );
}

interface Payment {
  id: string;
  kind: 'salary' | 'advance';
  amountMinor: number;
  advanceRecoveredMinor: number;
  paidOn: string;
  method: string;
  note: string | null;
  paidBy: string;
}

/** One person's profile, salary, and the payments and advances already given. */
export function StaffProfileScreen({ page, path, reload }: ScreenProps<{ person: Person & { advanceOutstandingMinor: number }; payments: Payment[]; paymentMethods: { value: string; label: string }[] }>) {
  const { person, payments, paymentMethods } = page.props;
  const { run, busy, errors, setErrors } = useAction(path, reload);
  const [editing, setEditing] = useState(false);
  const [paying, setPaying] = useState<'salary' | 'advance' | null>(null);
  const [name, setName] = useState(person.name);
  const [username, setUsername] = useState(person.username);
  const [password, setPassword] = useState('');
  const [role, setRole] = useState<Role>(person.role);
  const [phone, setPhone] = useState(person.phone ?? '');
  const [job, setJob] = useState(person.jobTitle ?? '');
  const [salary, setSalary] = useState(person.salaryMinor > 0 ? priceInput(person.salaryMinor) : '');
  const [period, setPeriod] = useState<Person['payPeriod']>(person.payPeriod);
  const [hired, setHired] = useState(person.hiredOn ?? '');
  const [active, setActive] = useState(person.active);
  const [amount, setAmount] = useState('');
  const [paidOn, setPaidOn] = useState(isoDate());
  const [method, setMethod] = useState(paymentMethods[0]?.value ?? 'cash');
  const [recovered, setRecovered] = useState('');
  const [note, setNote] = useState('');

  const edit = () => {
    setErrors({});
    setName(person.name);
    setUsername(person.username);
    setPassword('');
    setRole(person.role);
    setPhone(person.phone ?? '');
    setJob(person.jobTitle ?? '');
    setSalary(person.salaryMinor > 0 ? priceInput(person.salaryMinor) : '');
    setPeriod(person.payPeriod);
    setHired(person.hiredOn ?? '');
    setActive(person.active);
    setEditing(true);
  };

  const pay = (kind: 'salary' | 'advance') => {
    setErrors({});
    setAmount(kind === 'salary' && person.salaryMinor > 0 ? priceInput(person.salaryMinor) : '');
    setPaidOn(isoDate());
    setMethod(paymentMethods[0]?.value ?? 'cash');
    setRecovered(kind === 'salary' && person.salaryMinor > 0 && person.advanceOutstandingMinor > 0 ? priceInput(Math.min(person.advanceOutstandingMinor, person.salaryMinor)) : '');
    setNote('');
    setPaying(kind);
  };

  const saveProfile = async () => {
    const ok = await run('PUT', `staff/${person.id}`, {
      name: name.trim(),
      username: username.trim(),
      password,
      role,
      phone: phone.trim() || null,
      job_title: job.trim() || null,
      salary: salary.trim() || null,
      pay_period: period,
      hired_on: hired.trim() || null,
      active,
    });
    if (ok) setEditing(false);
  };

  const savePayment = async () => {
    if (!paying) return;
    const ok = await run('POST', `staff/${person.id}/payments`, {
      kind: paying,
      amount: amountInput(amount.trim()),
      paid_on: paidOn.trim(),
      method,
      note: note.trim() || null,
      advance_recovered: paying === 'salary' ? amountInput(recovered.trim()) : null,
    });
    if (ok) setPaying(null);
  };

  return (
    <>
      <Scroll onRefresh={reload}>
        <View className="flex-row items-start justify-between gap-3">
          <View className="flex-1">
            <Text className="text-2xl font-bold text-slate-900">{person.name}</Text>
            <Text className="text-base text-slate-500">{[person.jobTitle, ROLE_LABEL[person.role]].filter(Boolean).join(' · ')}</Text>
          </View>
          {person.active ? null : <Badge label="off" tone="neutral" />}
        </View>
        <Panel>
          <View className="px-4 py-2">
            <Detail label="Username" value={person.username} />
            <Detail label="Phone" value={person.phone ?? '—'} />
            <Detail label="Salary" value={salaryLine(person)} strong />
            <Detail label="Started" value={person.hiredOn ? prettyDate(person.hiredOn) : '—'} />
            <Detail label="Advance still out" value={money(person.advanceOutstandingMinor)} strong />
          </View>
        </Panel>
        <View className="flex-row gap-2">
          <Button title="Edit profile" icon="create-outline" className="flex-1" onPress={edit} />
          <Button title="Pay salary" icon="cash-outline" variant="accent" className="flex-1" onPress={() => pay('salary')} />
        </View>
        <Button title="Give an advance" icon="arrow-forward-outline" variant="secondary" onPress={() => pay('advance')} />
        <Panel title="Payments and advances">
          {payments.length === 0 ? (
            <Text className="px-4 py-4 text-base text-slate-500">Nothing paid yet.</Text>
          ) : (
            payments.map((payment) => (
              <ListRow
                key={payment.id}
                icon={payment.kind === 'advance' ? 'arrow-forward-outline' : 'cash-outline'}
                title={`${payment.kind === 'advance' ? 'Advance' : 'Salary'} · ${money(payment.amountMinor)}`}
                subtitle={`${prettyDate(payment.paidOn)} · ${payment.method}${payment.advanceRecoveredMinor > 0 ? ` · ${money(payment.advanceRecoveredMinor)} of an advance` : ''}${payment.note ? ` · ${payment.note}` : ''}`}
              />
            ))
          )}
        </Panel>
      </Scroll>

      <Sheet visible={editing} onClose={() => setEditing(false)} title={person.name}>
        <PersonFields
          creating={false}
          name={name}
          setName={setName}
          username={username}
          setUsername={setUsername}
          password={password}
          setPassword={setPassword}
          role={role}
          setRole={setRole}
          phone={phone}
          setPhone={setPhone}
          job={job}
          setJob={setJob}
          salary={salary}
          setSalary={setSalary}
          period={period}
          setPeriod={setPeriod}
          hired={hired}
          setHired={setHired}
          active={active}
          setActive={setActive}
          errors={errors}
        />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={saveProfile} />
      </Sheet>

      <Sheet visible={paying !== null} onClose={() => setPaying(null)} title={paying === 'advance' ? 'Advance' : 'Salary payment'}>
        <Field label="Amount" prefix={currencyCode()} value={amount} onChangeText={setAmount} keyboardType="decimal-pad" error={errors.amount} autoFocus />
        <Field label="Paid on" value={paidOn} onChangeText={setPaidOn} placeholder="2026-11-28" error={errors.paid_on} />
        <Chips options={paymentMethods} value={method} onChange={setMethod} />
        {errors.method ? <Badge label={errors.method} tone="red" /> : null}
        {paying === 'salary' && person.advanceOutstandingMinor > 0 ? (
          <Field
            label="Advance this covers"
            prefix={currencyCode()}
            value={recovered}
            onChangeText={setRecovered}
            keyboardType="decimal-pad"
            hint={`${money(person.advanceOutstandingMinor)} is still out. Leave blank to cover none.`}
            error={errors.advance_recovered}
          />
        ) : null}
        <Field label="Note" value={note} onChangeText={setNote} maxLength={255} error={errors.note} />
        <Button title="Save" icon="checkmark" size="lg" loading={busy} onPress={savePayment} />
      </Sheet>
    </>
  );
}
