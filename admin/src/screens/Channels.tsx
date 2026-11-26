import { useState } from 'react';
import {
  Alert,
  Anchor,
  Badge,
  Button,
  CopyButton,
  Group,
  Loader,
  Modal,
  Select,
  Stack,
  Table,
  Text,
  TextInput,
  Title,
  Tooltip,
} from '@mantine/core';
import { IconAlertTriangle, IconCheck, IconCopy, IconInfoCircle } from '@tabler/icons-react';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import { ErrorAlert, messageOf, useLoad, NoPropertyYet } from '../ui';
import { useProperties, useBerthLabel } from '../App';

interface ExportRow {
  berthId: number;
  berthCode: string;
  status: string;
  url: string;
}

interface FeedRow {
  id: number;
  propertyId: number;
  berthId: number;
  berthCode: string;
  label: string;
  url: string;
  status: 'active' | 'paused';
  lastSyncedAt: string;
  lastStatus: string;
  lastError: string;
  eventCount: number;
  conflictCount: number;
}

interface ChannelsPayload {
  exports: ExportRow[];
  feeds: FeedRow[];
}

interface FormState {
  id: number;
  berthId: string;
  label: string;
  url: string;
  status: 'active' | 'paused';
}

/** A copy button that says what it copied, since the value is a long URL. */
function CopyUrl({ url }: { url: string }) {
  return (
    <CopyButton value={url} timeout={2000}>
      {({ copied, copy }) => (
        <Tooltip label={copied ? wp.i18n.__('Copied', 'calendarista-marina-lite') : url} withArrow>
          <Button
            size="compact-sm"
            variant={copied ? 'filled' : 'light'}
            color={copied ? 'teal' : undefined}
            leftSection={copied ? <IconCheck size={14} /> : <IconCopy size={14} />}
            onClick={copy}
          >
            {copied ? wp.i18n.__('Copied', 'calendarista-marina-lite') : wp.i18n.__('Copy link', 'calendarista-marina-lite')}
          </Button>
        </Tooltip>
      )}
    </CopyButton>
  );
}

export default function Channels() {
  const { propertyId } = useProperties();
  const berthLabel = useBerthLabel();

  const { data, error: loadError, loading, reload } = useLoad(
    () => api.get<ChannelsPayload>(`channels${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );

  const [form, setForm] = useState<FormState | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState('');

  const run = async (key: string, action: () => Promise<unknown>) => {
    setBusy(key);
    setError('');
    try {
      await action();
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setBusy('');
    }
  };

  const save = async () => {
    if (!form) return;
    const payload = {
      berthId: Number(form.berthId),
      label: form.label,
      url: form.url,
      status: form.status,
    };
    await run('save', async () => {
      if (form.id > 0) {
        await api.put(`channels/feeds/${form.id}`, payload);
      } else {
        await api.post('channels/feeds', payload);
      }
      setForm(null);
    });
  };

  const remove = (feed: FeedRow) => {
    if (!window.confirm(wp.i18n.__('Stop syncing this calendar? The nights it is holding go back on sale.', 'calendarista-marina-lite'))) {
      return;
    }
    void run(`del-${feed.id}`, () => api.del(`channels/feeds/${feed.id}`));
  };

  const rotate = () => {
    if (
      !window.confirm(
        wp.i18n.__(
          'Every link you have already given to a booking site will stop working, and you will have to paste the new ones in again. Continue?',
          'calendarista-marina-lite',
        ),
      )
    ) {
      return;
    }
    void run('rotate', () => api.post('channels/rotate', { propertyId }));
  };

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }

  const exports = data?.exports ?? [];
  const feeds = data?.feeds ?? [];
  const failing = feeds.filter((f) => f.lastStatus === 'error');
  const conflicts = feeds.reduce((total, f) => total + f.conflictCount, 0);

  const berthOptions = exports.map((row) => ({ value: String(row.berthId), label: row.berthCode }));

  return (
    <Stack>
      <Title order={3}>{wp.i18n.__('Channels', 'calendarista-marina-lite')}</Title>

      {/*
        The limitation stated once, plainly, at the top. An operator who knows
        about the polling gap can work around it; one who believes this is
        real-time protection will be caught out by it exactly once.
      */}
      <Alert color="blue" icon={<IconInfoCircle size={18} />} title={wp.i18n.__('How calendar sync works', 'calendarista-marina-lite')}>
        {wp.i18n.__(
          'Booking sites read your calendar on their own schedule — usually every one to four hours. Sync stops most double bookings, but two guests booking the same night on two sites within the same hour can still both succeed. It is not a live connection, and no calendar sync is.',
          'calendarista-marina-lite',
        )}
      </Alert>

      {/*
        While the dialog is open its errors belong INSIDE it. A rejected
        address renders an alert on the page behind the overlay, where the
        operator cannot see it — the dialog simply appears to have stopped
        working, which is how a clear message becomes a support ticket.
      */}
      <ErrorAlert message={form === null ? error || loadError : loadError} />

      {failing.length > 0 && (
        <Alert color="red" icon={<IconAlertTriangle size={18} />} title={wp.i18n.__('A calendar could not be read', 'calendarista-marina-lite')}>
          {wp.i18n.__(
            'The nights it had already imported are still being held, so nothing has gone back on sale by mistake. Check the address below.',
            'calendarista-marina-lite',
          )}
        </Alert>
      )}

      {conflicts > 0 && (
        <Alert color="orange" icon={<IconAlertTriangle size={18} />} title={wp.i18n.__('Double booking', 'calendarista-marina-lite')}>
          {sprintf(
            /* translators: %d: number of imported bookings that clash with a direct booking. */
            wp.i18n.__(
              '%d imported booking clashes with one you already took directly. Both exist, and one of them needs moving — sync cannot decide which.',
              'calendarista-marina-lite',
            ),
            conflicts,
          )}
        </Alert>
      )}

      {loading && !data ? (
        <Loader />
      ) : (
        <>
          <Group justify="space-between" mt="md">
            <div>
              <Title order={4}>{wp.i18n.__('Your calendar links', 'calendarista-marina-lite')}</Title>
              <Text size="sm" c="dimmed">
                {sprintf(
                  /* translators: %s: the operator's word for a bookable spot, e.g. "berth" or "site". */
                  wp.i18n.__('Give one of these to another booking site so it can see when a %s is taken.', 'calendarista-marina-lite'),
                  berthLabel.toLowerCase(),
                )}
              </Text>
            </div>
            <Button variant="light" color="red" onClick={rotate} loading={busy === 'rotate'}>
              {wp.i18n.__('Reset all links', 'calendarista-marina-lite')}
            </Button>
          </Group>

          <Text size="sm" c="dimmed">
            {wp.i18n.__(
              'Treat a link like a password: anyone who has it can see when that spot is booked. Resetting is the only way to withdraw one, and it withdraws all of them at once.',
              'calendarista-marina-lite',
            )}
          </Text>

          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>{berthLabel}</Table.Th>
                <Table.Th>{wp.i18n.__('Link to publish', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {exports.map((row) => (
                <Table.Tr key={row.berthId}>
                  <Table.Td>
                    <Group gap="xs">
                      <Text fw={500}>{row.berthCode}</Text>
                      {row.status !== 'active' && (
                        <Badge color="gray" variant="light">
                          {row.status}
                        </Badge>
                      )}
                    </Group>
                  </Table.Td>
                  <Table.Td>
                    <Text size="xs" c="dimmed" style={{ wordBreak: 'break-all' }}>
                      {row.url}
                    </Text>
                  </Table.Td>
                  <Table.Td>
                    <Group justify="flex-end">
                      <CopyUrl url={row.url} />
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>

          <Group justify="space-between" mt="xl">
            <div>
              <Title order={4}>{wp.i18n.__('Calendars you follow', 'calendarista-marina-lite')}</Title>
              {/*
                No berth label in this sentence. The label is used verbatim
                when an operator sets one — it can be any language, and
                English cannot pluralise it — so a marina that calls a spot a
                "Berth" would read "bookable on your berth" here. A heading
                survives that; flowing prose does not.
              */}
              <Text size="sm" c="dimmed">
                {wp.i18n.__(
                  'Paste a booking site’s calendar address here and the nights it has sold stop being bookable on your own site.',
                  'calendarista-marina-lite',
                )}
              </Text>
            </div>
            <Group>
              <Button
                variant="light"
                onClick={() => void run('syncall', () => api.post('channels/sync', { propertyId }))}
                loading={busy === 'syncall'}
                disabled={feeds.length === 0}
              >
                {wp.i18n.__('Check now', 'calendarista-marina-lite')}
              </Button>
              <Button
                onClick={() => setForm({ id: 0, berthId: berthOptions[0]?.value ?? '', label: '', url: '', status: 'active' })}
                disabled={berthOptions.length === 0}
              >
                {wp.i18n.__('Follow a calendar', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Group>

          {feeds.length === 0 ? (
            <Text c="dimmed">{wp.i18n.__('You are not following any calendars yet.', 'calendarista-marina-lite')}</Text>
          ) : (
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>{berthLabel}</Table.Th>
                  <Table.Th>{wp.i18n.__('Calendar', 'calendarista-marina-lite')}</Table.Th>
                  <Table.Th>{wp.i18n.__('Last checked', 'calendarista-marina-lite')}</Table.Th>
                  <Table.Th>{wp.i18n.__('Nights held', 'calendarista-marina-lite')}</Table.Th>
                  <Table.Th />
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {feeds.map((feed) => (
                  <Table.Tr key={feed.id}>
                    <Table.Td>{feed.berthCode}</Table.Td>
                    <Table.Td>
                      <Stack gap={2}>
                        <Group gap="xs">
                          <Text fw={500}>{feed.label || wp.i18n.__('Untitled', 'calendarista-marina-lite')}</Text>
                          {feed.status === 'paused' && (
                            <Badge color="gray" variant="light">
                              {wp.i18n.__('Paused', 'calendarista-marina-lite')}
                            </Badge>
                          )}
                          {feed.conflictCount > 0 && (
                            <Badge color="orange" variant="light">
                              {wp.i18n.__('Clash', 'calendarista-marina-lite')}
                            </Badge>
                          )}
                        </Group>
                        <Anchor href={feed.url} target="_blank" rel="noreferrer noopener" size="xs" c="dimmed" style={{ wordBreak: 'break-all' }}>
                          {feed.url}
                        </Anchor>
                      </Stack>
                    </Table.Td>
                    <Table.Td>
                      {feed.lastStatus === 'error' ? (
                        <Stack gap={2}>
                          <Badge color="red" variant="light">
                            {wp.i18n.__('Failed', 'calendarista-marina-lite')}
                          </Badge>
                          <Text size="xs" c="red">
                            {feed.lastError}
                          </Text>
                        </Stack>
                      ) : (
                        <Stack gap={2}>
                          <Badge color="green" variant="light">
                            {wp.i18n.__('OK', 'calendarista-marina-lite')}
                          </Badge>
                          <Text size="xs" c="dimmed">
                            {feed.lastSyncedAt || '—'}
                          </Text>
                        </Stack>
                      )}
                    </Table.Td>
                    <Table.Td>{feed.status === 'paused' ? '—' : feed.eventCount}</Table.Td>
                    <Table.Td>
                      <Group gap="xs" justify="flex-end">
                        <Button
                          size="compact-sm"
                          variant="light"
                          onClick={() => void run(`sync-${feed.id}`, () => api.post(`channels/feeds/${feed.id}/sync`, {}))}
                          loading={busy === `sync-${feed.id}`}
                        >
                          {wp.i18n.__('Check', 'calendarista-marina-lite')}
                        </Button>
                        <Button
                          size="compact-sm"
                          variant="light"
                          onClick={() =>
                            setForm({
                              id: feed.id,
                              berthId: String(feed.berthId),
                              label: feed.label,
                              url: feed.url,
                              status: feed.status,
                            })
                          }
                        >
                          {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                        </Button>
                        <Button size="compact-sm" variant="light" color="red" onClick={() => remove(feed)} loading={busy === `del-${feed.id}`}>
                          {wp.i18n.__('Remove', 'calendarista-marina-lite')}
                        </Button>
                      </Group>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          )}
        </>
      )}

      <Modal
        opened={form !== null}
        onClose={() => {
          setForm(null);
          setError('');
        }}
        title={form && form.id > 0 ? wp.i18n.__('Edit calendar', 'calendarista-marina-lite') : wp.i18n.__('Follow a calendar', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <ErrorAlert message={error} />
            <Select
              label={berthLabel}
              description={wp.i18n.__('The spot whose nights this calendar controls.', 'calendarista-marina-lite')}
              value={form.berthId}
              onChange={(value) => setForm({ ...form, berthId: value ?? '' })}
              data={berthOptions}
              allowDeselect={false}
              searchable
              disabled={form.id > 0}
            />
            <TextInput
              label={wp.i18n.__('Name', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Booking.com, a harbour guide…', 'calendarista-marina-lite')}
              value={form.label}
              onChange={(e) => setForm({ ...form, label: e.currentTarget.value })}
            />
            <TextInput
              label={wp.i18n.__('Calendar address', 'calendarista-marina-lite')}
              description={wp.i18n.__(
                'The iCal export link from the other site. It usually ends in .ics — a webcal:// address works too.',
                'calendarista-marina-lite',
              )}
              placeholder="https://www.airbnb.com/calendar/ical/12345.ics?s=..."
              value={form.url}
              onChange={(e) => setForm({ ...form, url: e.currentTarget.value })}
              required
            />
            <Select
              label={wp.i18n.__('Status', 'calendarista-marina-lite')}
              description={wp.i18n.__('Pausing puts the nights it is holding back on sale.', 'calendarista-marina-lite')}
              value={form.status}
              onChange={(value) => setForm({ ...form, status: value === 'paused' ? 'paused' : 'active' })}
              data={[
                { value: 'active', label: wp.i18n.__('Active', 'calendarista-marina-lite') },
                { value: 'paused', label: wp.i18n.__('Paused', 'calendarista-marina-lite') },
              ]}
              allowDeselect={false}
            />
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
              <Button onClick={save} loading={busy === 'save'} disabled={form.url.trim() === '' || form.berthId === ''}>
                {wp.i18n.__('Save', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}
