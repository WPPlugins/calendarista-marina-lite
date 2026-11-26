import { useState } from 'react';
import { Alert, Button, Group, Loader, Modal, MultiSelect, SegmentedControl, Stack, Table, Text, TextInput, Title } from '@mantine/core';
import { IconCalendarOff, IconInfoCircle } from '@tabler/icons-react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Berth } from '../types';
import { ErrorAlert, messageOf, NoPropertyYet, useLoad } from '../ui';
import { useBerthLabel, useBerthLabelPlural, useProperties } from '../App';

/** One stored closure, as GET /closures presents it. */
interface Closure {
  id: number;
  dateFrom: string;
  dateTo: string;
  /** berth = one berth; marina = every berth of this marina; site = every marina. */
  scope: 'berth' | 'marina' | 'site';
  berthId: number | null;
  berthCode: string;
  propertyName: string;
  note: string;
  createdBy: string;
  createdAt: string;
}

interface CreatedPayload {
  closures: Closure[];
  affectedBookings: number;
}

interface FormState {
  dateFrom: string;
  dateTo: string;
  whole: boolean;
  berthIds: string[];
  note: string;
}

/** Today in the browser's calendar, as the date inputs want it. */
function todayIso(): string {
  const now = new Date();
  const pad = (n: number) => String(n).padStart(2, '0');
  return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/**
 * Closed days: whole days a marina, or some of its berths, is not for sale —
 * maintenance, dredging, a private event. The server owns every rule
 * (Domain\Availability\Closures); this screen only lists, adds and removes.
 * Existing reservations are never touched: the screen says how many already
 * fall on the days, so the operator can move them.
 */
export default function Closures() {
  const { propertyId } = useProperties();
  const berthLabel = useBerthLabel();
  const berthLabelPlural = useBerthLabelPlural();

  const { data, error: loadError, loading, reload } = useLoad(
    () => (propertyId > 0 ? api.get<Closure[]>(`closures${qs({ property_id: propertyId })}`) : Promise.resolve([] as Closure[])),
    [propertyId],
  );
  const { data: berths } = useLoad(
    () => (propertyId > 0 ? api.get<Berth[]>(`berths${qs({ property_id: propertyId })}`) : Promise.resolve([] as Berth[])),
    [propertyId],
  );

  const [form, setForm] = useState<FormState | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');
  const [notice, setNotice] = useState<{ affected: number } | null>(null);

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }

  const berthOptions = (berths ?? [])
    .filter((berth) => berth.status !== 'retired')
    .map((berth) => ({ value: String(berth.id), label: berth.code }));

  const open = () => {
    setError('');
    setNotice(null);
    setForm({ dateFrom: todayIso(), dateTo: todayIso(), whole: true, berthIds: [], note: '' });
  };

  const save = async () => {
    if (!form) return;
    setBusy('save');
    setError('');
    try {
      const created = await api.post<CreatedPayload>('closures', {
        propertyId,
        dateFrom: form.dateFrom,
        dateTo: form.dateTo,
        berthIds: form.whole ? 'all' : form.berthIds.map(Number),
        note: form.note,
      });
      setForm(null);
      setNotice({ affected: created.affectedBookings });
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy('');
    }
  };

  const remove = async (closure: Closure) => {
    if (!window.confirm(wp.i18n.__('Open these days again? Guests will be able to book them.', 'calendarista-marina-lite'))) {
      return;
    }
    setBusy(`del-${closure.id}`);
    setError('');
    setNotice(null);
    try {
      await api.del(`closures/${closure.id}`);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy('');
    }
  };

  const covers = (closure: Closure): string => {
    if (closure.scope === 'berth') return closure.berthCode || '—';
    if (closure.scope === 'marina') return wp.i18n.__('Whole marina', 'calendarista-marina-lite');
    return wp.i18n.__('Every marina', 'calendarista-marina-lite');
  };

  const days = (closure: Closure): string => (closure.dateFrom === closure.dateTo ? closure.dateFrom : `${closure.dateFrom} → ${closure.dateTo}`);

  const rows = data ?? [];
  const canSave = form !== null && form.dateFrom !== '' && form.dateTo !== '' && (form.whole || form.berthIds.length > 0);

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Closed days', 'calendarista-marina-lite')}</Title>
        <Button leftSection={<IconCalendarOff size={16} />} onClick={open}>
          {wp.i18n.__('Close days', 'calendarista-marina-lite')}
        </Button>
      </Group>

      <Alert color="blue" icon={<IconInfoCircle size={18} />}>
        {wp.i18n.__('A closed day cannot be booked for the night. Guests can still leave on the first closed day and arrive on the day after the last one. Reservations already on those days are not changed.', 'calendarista-marina-lite')}
      </Alert>

      <ErrorAlert message={form === null ? error || loadError : loadError} />

      {notice !== null &&
        (notice.affected > 0 ? (
          <Alert color="orange" withCloseButton onClose={() => setNotice(null)}>
            {sprintf(
              /* translators: %d: number of reservations already on the closed days. */
              wp.i18n._n('%d reservation is already on these days. It has not been changed: move or cancel it in Reservations if needed.', '%d reservations are already on these days. They have not been changed: move or cancel them in Reservations if needed.', notice.affected, 'calendarista-marina-lite'),
              notice.affected,
            )}
          </Alert>
        ) : (
          <Alert color="green" withCloseButton onClose={() => setNotice(null)}>
            {wp.i18n.__('Closed. Those nights can no longer be booked.', 'calendarista-marina-lite')}
          </Alert>
        ))}

      {loading && !data ? (
        <Loader />
      ) : rows.length === 0 ? (
        <Text c="dimmed">{wp.i18n.__('No closed days coming up.', 'calendarista-marina-lite')}</Text>
      ) : (
        <Table.ScrollContainer minWidth={640}>
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>{wp.i18n.__('Days', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Closed', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Note', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Added', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {rows.map((closure) => (
                <Table.Tr key={closure.id}>
                  <Table.Td>
                    <Text fw={500}>{days(closure)}</Text>
                  </Table.Td>
                  <Table.Td>{covers(closure)}</Table.Td>
                  <Table.Td>{closure.note || '—'}</Table.Td>
                  <Table.Td>
                    <Text size="xs" c="dimmed">
                      {[closure.createdBy, closure.createdAt].filter((part) => part !== '').join(' · ') || '—'}
                    </Text>
                  </Table.Td>
                  <Table.Td>
                    <Group justify="flex-end">
                      <Button size="compact-sm" variant="light" color="red" onClick={() => void remove(closure)} loading={busy === `del-${closure.id}`}>
                        {wp.i18n.__('Open again', 'calendarista-marina-lite')}
                      </Button>
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}

      <Modal
        opened={form !== null}
        onClose={() => {
          setForm(null);
          setError('');
        }}
        title={wp.i18n.__('Close days', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <ErrorAlert message={error} />
            <Group grow>
              <TextInput type="date" label={wp.i18n.__('First closed day', 'calendarista-marina-lite')} value={form.dateFrom} onChange={(e) => setForm({ ...form, dateFrom: e.currentTarget.value, dateTo: form.dateTo < e.currentTarget.value ? e.currentTarget.value : form.dateTo })} required />
              <TextInput type="date" label={wp.i18n.__('Last closed day', 'calendarista-marina-lite')} value={form.dateTo} min={form.dateFrom} onChange={(e) => setForm({ ...form, dateTo: e.currentTarget.value })} required />
            </Group>
            <SegmentedControl
              value={form.whole ? 'whole' : 'some'}
              onChange={(value) => setForm({ ...form, whole: value === 'whole' })}
              data={[
                { value: 'whole', label: wp.i18n.__('Whole marina', 'calendarista-marina-lite') },
                { value: 'some', label: berthLabelPlural },
              ]}
            />
            {!form.whole && (
              <MultiSelect
                label={berthLabelPlural}
                placeholder={sprintf(
                  /* translators: %s: the operator's word for a bookable spot, e.g. "Berth" or "Site". */
                  wp.i18n.__('Choose: %s', 'calendarista-marina-lite'),
                  berthLabel,
                )}
                data={berthOptions}
                value={form.berthIds}
                onChange={(value) => setForm({ ...form, berthIds: value })}
                searchable
                clearable
              />
            )}
            <TextInput label={wp.i18n.__('Note (only staff see it)', 'calendarista-marina-lite')} placeholder={wp.i18n.__('Maintenance, flooding, private event…', 'calendarista-marina-lite')} maxLength={190} value={form.note} onChange={(e) => setForm({ ...form, note: e.currentTarget.value })} />
            <Group justify="flex-end">
              <Button
                variant="default"
                onClick={() => {
                  setForm(null);
                  setError('');
                }}
              >
                {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
              </Button>
              <Button onClick={() => void save()} loading={busy === 'save'} disabled={!canSave}>
                {wp.i18n.__('Close these days', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}
