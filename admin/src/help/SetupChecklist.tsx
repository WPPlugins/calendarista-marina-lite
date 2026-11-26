import { useEffect, useState } from 'react';
import { Anchor, Badge, Button, Card, Divider, Group, Progress, Stack, Text, ThemeIcon, Title } from '@mantine/core';
import { IconCheck, IconCircleDashed, IconConfetti } from '@tabler/icons-react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Checklist, ChecklistStep } from '../types';
import { ErrorAlert, guestPreviewUrl, messageOf, useLoad } from '../ui';
import { useBerthLabelPlural } from '../App';
import { DemoMarinaCard } from './DemoMarina';

/**
 * "Get your marina ready" on the Dashboard. Every tick comes from the
 * server's reading of real data, so the card cannot claim a step the
 * owner has not done — and it ends in a test booking made as a guest,
 * the one proof that page, map, prices, checkout and email all work.
 */

type Action = { label: string; href: string; external?: boolean } | { label: string; onClick: () => void };

export default function SetupChecklist({ propertyId }: { propertyId: number }) {
  const berthsLabel = useBerthLabelPlural();
  const { data, error, reload } = useLoad(
    () => api.get<Checklist>(`setup/checklist${qs({ property_id: propertyId })}`),
    [propertyId],
  );
  const [current, setCurrent] = useState<Checklist | null>(null);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState('');

  useEffect(() => setCurrent(data), [data]);

  // Publishing the page and booking as a guest happen in other tabs:
  // look again when the owner comes back.
  useEffect(() => {
    const onFocus = () => reload();
    window.addEventListener('focus', onFocus);
    return () => window.removeEventListener('focus', onFocus);
  }, [reload]);

  if (!current) return error ? <ErrorAlert message={error} /> : null;

  const post = async (path: string, body: Record<string, unknown>) => {
    setBusy(true);
    setActionError('');
    try {
      setCurrent(await api.post<Checklist>(path, { property_id: propertyId, ...body }));
    } catch (e) {
      setActionError(messageOf(e));
    } finally {
      setBusy(false);
    }
  };
  const hide = (hidden: boolean) => post('setup/checklist', { hidden });

  if (current.demo) return <DemoMarinaCard propertyId={propertyId} />;

  if (current.hidden) {
    return (
      <Group justify="flex-end" mt={-8}>
        <Anchor size="sm" component="button" type="button" onClick={() => hide(false)}>
          {wp.i18n.__('Show the setup checklist', 'calendarista-marina-lite')}
        </Anchor>
      </Group>
    );
  }

  const page = current.page;
  const copy = (step: ChecklistStep): { title: string; hint: string; action?: Action } => {
    switch (step.key) {
      case 'marina':
        return { title: wp.i18n.__('Create your marina', 'calendarista-marina-lite'), hint: '' };
      case 'berths':
        return {
          title: sprintf(wp.i18n.__('%s guests can book', 'calendarista-marina-lite'), berthsLabel),
          hint: step.done
            ? sprintf(wp.i18n._n('%d is open for booking.', '%d are open for booking.', step.detail ?? 0, 'calendarista-marina-lite'), step.detail ?? 0)
            : wp.i18n.__('Add at least one, with its type, and leave its status on Active.', 'calendarista-marina-lite'),
          action: { label: wp.i18n.__('Open Berths', 'calendarista-marina-lite'), href: '#/berths' },
        };
      case 'prices':
        return {
          title: wp.i18n.__('A price for every type', 'calendarista-marina-lite'),
          hint: step.done
            ? wp.i18n.__('Every type in use has a price from today on.', 'calendarista-marina-lite')
            : (step.detail ?? 0) > 0
              ? sprintf(wp.i18n._n('%d type has no price from today on — guests cannot book it.', '%d types have no price from today on — guests cannot book them.', step.detail ?? 0, 'calendarista-marina-lite'), step.detail ?? 0)
              : wp.i18n.__('Add berths first, then give their type a rate rule.', 'calendarista-marina-lite'),
          action: { label: wp.i18n.__('Open Rates', 'calendarista-marina-lite'), href: '#/rates' },
        };
      case 'page':
        if (step.done) {
          return {
            title: wp.i18n.__('Publish your booking page', 'calendarista-marina-lite'),
            hint: wp.i18n.__('Guests can find your map on your website.', 'calendarista-marina-lite'),
            action: { label: wp.i18n.__('View the page', 'calendarista-marina-lite'), href: page.viewUrl, external: true },
          };
        }
        if (page.id > 0) {
          return {
            title: wp.i18n.__('Publish your booking page', 'calendarista-marina-lite'),
            hint: wp.i18n.__('Your booking page is still a draft, so guests cannot see it. Open it, check it and press Publish.', 'calendarista-marina-lite'),
            action: { label: wp.i18n.__('Open the draft', 'calendarista-marina-lite'), href: page.editUrl, external: true },
          };
        }
        return {
          title: wp.i18n.__('Publish your booking page', 'calendarista-marina-lite'),
          hint: wp.i18n.__('No page shows your map yet. We create it as a draft — nothing goes on your site until you press Publish.', 'calendarista-marina-lite'),
          action: { label: wp.i18n.__('Create the page', 'calendarista-marina-lite'), onClick: () => void post('setup/page', {}) },
        };
      case 'test':
        return {
          title: wp.i18n.__('Make a test booking as a guest', 'calendarista-marina-lite'),
          hint: step.done
            ? wp.i18n.__('A booking came through your booking page — the whole chain works.', 'calendarista-marina-lite')
            : wp.i18n.__('Open your booking page — or the guest preview — book like a guest (Pay on arrival is fine) and check the emails arrive. Cancel it in Reservations afterwards.', 'calendarista-marina-lite'),
          // Before the page is live, the guest preview is the same map
          // and checkout, so the test booking need not wait for Publish.
          action: page.published
            ? { label: wp.i18n.__('Open your booking page', 'calendarista-marina-lite'), href: page.viewUrl, external: true }
            : guestPreviewUrl(propertyId) !== ''
              ? { label: wp.i18n.__('Preview as a guest', 'calendarista-marina-lite'), href: guestPreviewUrl(propertyId), external: true }
              : undefined,
        };
      case 'plan':
        return {
          title: wp.i18n.__('Your marina plan on the map', 'calendarista-marina-lite'),
          hint:
            (step.detail ?? 0) > 0
              ? sprintf(wp.i18n._n('%d is not on the map yet, so guests cannot click it.', '%d are not on the map yet, so guests cannot click them.', step.detail ?? 0, 'calendarista-marina-lite'), step.detail ?? 0)
              : wp.i18n.__('Upload a drawing or aerial photo of your marina so guests recognise their spot.', 'calendarista-marina-lite'),
          action: { label: wp.i18n.__('Open Marina map', 'calendarista-marina-lite'), href: '#/marina-map' },
        };
      default:
        return { title: step.key, hint: '' };
    }
  };

  const required = current.steps.filter((s) => !s.optional);
  const optional = current.steps.filter((s) => s.optional);
  const doneCount = required.filter((s) => s.done).length;
  // The first open step is the one to do now; later ones stay quiet.
  const nextKey = required.find((s) => !s.done)?.key;

  const row = (step: ChecklistStep) => {
    const { title, hint, action } = copy(step);
    const isNext = step.key === nextKey;
    return (
      <Group key={step.key} wrap="nowrap" align="flex-start" gap="sm">
        <ThemeIcon
          size={24}
          radius="xl"
          variant={step.done ? 'filled' : 'light'}
          color={step.done ? 'green' : isNext ? 'blue' : 'gray'}
          mt={2}
        >
          {step.done ? <IconCheck size={15} /> : <IconCircleDashed size={15} />}
        </ThemeIcon>
        <div style={{ flex: 1, minWidth: 0 }}>
          <Text fw={isNext ? 700 : 500} c={step.done ? 'dimmed' : undefined}>
            {title}
          </Text>
          {hint !== '' && (!step.done || step.key === 'test' || step.key === 'berths') && (
            <Text size="sm" c="dimmed">
              {hint}
            </Text>
          )}
        </div>
        {action && !step.done && (
          <ActionButton action={action} primary={isNext} busy={busy} />
        )}
        {action && step.done && step.key === 'page' && <ActionButton action={action} primary={false} busy={busy} />}
      </Group>
    );
  };

  if (current.ready) {
    return (
      <Card withBorder padding="md">
        <Group justify="space-between" wrap="nowrap">
          <Group wrap="nowrap" gap="sm">
            <ThemeIcon size={36} radius="xl" color="green" variant="light">
              <IconConfetti size={20} />
            </ThemeIcon>
            <div>
              <Title order={5}>{wp.i18n.__('Your marina is ready', 'calendarista-marina-lite')}</Title>
              <Text size="sm" c="dimmed">
                {wp.i18n.__('Guests can find your map, see prices, book and pay. A test booking came through.', 'calendarista-marina-lite')}{' '}
                {page.viewUrl !== '' && (
                  <Anchor href={page.viewUrl} target="_blank" rel="noopener noreferrer" size="sm">
                    {wp.i18n.__('View the booking page', 'calendarista-marina-lite')}
                  </Anchor>
                )}
              </Text>
            </div>
          </Group>
          <Button variant="subtle" color="gray" onClick={() => hide(true)} loading={busy} style={{ flexShrink: 0 }}>
            {wp.i18n.__('Hide', 'calendarista-marina-lite')}
          </Button>
        </Group>
        {optional.some((s) => !s.done) && (
          <>
            <Divider my="sm" label={wp.i18n.__('Nice to have', 'calendarista-marina-lite')} labelPosition="left" />
            <Stack gap="sm">{optional.filter((s) => !s.done).map(row)}</Stack>
          </>
        )}
        <ErrorAlert message={actionError} />
      </Card>
    );
  }

  return (
    <Card withBorder padding="md">
      <Group justify="space-between" wrap="nowrap" align="flex-start" mb="xs">
        <div style={{ minWidth: 0 }}>
          <Title order={4}>{wp.i18n.__('Get your marina ready', 'calendarista-marina-lite')}</Title>
          <Text size="sm" c="dimmed">
            {wp.i18n.__('Each step ticks itself when it is really done. The last one proves it all works: a booking made the way a guest makes it.', 'calendarista-marina-lite')}
          </Text>
        </div>
        <Group gap="xs" wrap="nowrap" style={{ flexShrink: 0 }}>
          <Badge variant="light" size="lg">
            {sprintf(wp.i18n.__('%1$d of %2$d', 'calendarista-marina-lite'), doneCount, required.length)}
          </Badge>
          <Button variant="subtle" color="gray" size="xs" onClick={() => hide(true)} loading={busy}>
            {wp.i18n.__('Hide', 'calendarista-marina-lite')}
          </Button>
        </Group>
      </Group>
      <Progress value={(doneCount / required.length) * 100} size="sm" mb="md" />
      <ErrorAlert message={actionError} />
      <Stack gap="sm">{required.map(row)}</Stack>
      <Divider my="md" label={wp.i18n.__('Nice to have', 'calendarista-marina-lite')} labelPosition="left" />
      <Stack gap="sm">{optional.map(row)}</Stack>
    </Card>
  );
}

function ActionButton({ action, primary, busy }: { action: Action; primary: boolean; busy: boolean }) {
  const variant = primary ? 'filled' : 'default';
  if ('onClick' in action) {
    return (
      <Button size="xs" variant={variant} onClick={action.onClick} loading={busy} style={{ flexShrink: 0 }}>
        {action.label}
      </Button>
    );
  }
  return (
    <Button
      size="xs"
      variant={variant}
      component="a"
      href={action.href}
      target={action.external ? '_blank' : undefined}
      rel={action.external ? 'noopener noreferrer' : undefined}
      style={{ flexShrink: 0 }}
    >
      {action.label}
    </Button>
  );
}
