import { useCallback, useEffect, useState } from 'react';
import { Alert, Anchor, Badge, Text } from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { ApiError, bootConfig } from './api';

/** Load-on-mount with manual reload; the standard screen data shape. */
export function useLoad<T>(loader: () => Promise<T>, deps: unknown[] = []) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string>('');
  const [loading, setLoading] = useState(true);
  const [tick, setTick] = useState(0);

  useEffect(() => {
    let alive = true;
    setLoading(true);
    loader()
      .then((result) => {
        if (alive) {
          setData(result);
          setError('');
        }
      })
      .catch((e: unknown) => {
        if (alive) setError(messageOf(e));
      })
      .finally(() => {
        if (alive) setLoading(false);
      });
    return () => {
      alive = false;
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tick, ...deps]);

  const reload = useCallback(() => setTick((t) => t + 1), []);
  return { data, error, loading, reload };
}

export function messageOf(e: unknown): string {
  if (e instanceof ApiError) return e.message;
  if (e instanceof Error) return e.message;
  return String(e);
}

export function ErrorAlert({ message }: { message: string }) {
  if (!message) return null;
  return (
    <Alert color="red" mb="md" title={wp.i18n.__('Something went wrong', 'calendarista-marina-lite')}>
      {message}
    </Alert>
  );
}

export function money(amount: number, currency: string): string {
  try {
    return new Intl.NumberFormat(undefined, { style: 'currency', currency }).format(amount);
  } catch {
    return `${currency} ${amount.toFixed(2)}`;
  }
}

export function StatusBadge({ status }: { status: string }) {
  const colors: Record<string, string> = {
    confirmed: 'green',
    pending: 'yellow',
    checked_in: 'blue',
    checked_out: 'gray',
    cancelled: 'red',
    active: 'green',
    blocked: 'orange',
    retired: 'gray',
  };
  return (
    <Badge color={colors[status] ?? 'gray'} variant="light">
      {status.replace('_', ' ')}
    </Badge>
  );
}

/** ISO weekday labels, 1=Mon … 7=Sun — the rate-rule mask vocabulary. */
export function dayOptions(): Array<{ value: string; label: string }> {
  return [
    { value: '1', label: wp.i18n.__('Mon', 'calendarista-marina-lite') },
    { value: '2', label: wp.i18n.__('Tue', 'calendarista-marina-lite') },
    { value: '3', label: wp.i18n.__('Wed', 'calendarista-marina-lite') },
    { value: '4', label: wp.i18n.__('Thu', 'calendarista-marina-lite') },
    { value: '5', label: wp.i18n.__('Fri', 'calendarista-marina-lite') },
    { value: '6', label: wp.i18n.__('Sat', 'calendarista-marina-lite') },
    { value: '7', label: wp.i18n.__('Sun', 'calendarista-marina-lite') },
  ];
}

export function formatDays(days: number[]): string {
  if (days.length === 7 || days.length === 0) return wp.i18n.__('Every day', 'calendarista-marina-lite');
  const labels = dayOptions();
  return days.map((d) => labels[d - 1]?.label ?? String(d)).join(', ');
}

/**
 * The empty state of every marina-scoped screen: instead of a dead end
 * ("create a property first"), the way forward — the setup wizard.
 */
export function NoPropertyYet() {
  return (
    <Text c="dimmed">
      {wp.i18n.__('You have not set up a marina yet.', 'calendarista-marina-lite')}{' '}
      <Anchor href="#/setup">{wp.i18n.__('Start the setup wizard', 'calendarista-marina-lite')}</Anchor>
    </Text>
  );
}

/**
 * The marina's booking map as a guest sees it, on the site's front end —
 * works before any booking page exists. Empty when the user may not preview.
 */
export function guestPreviewUrl(propertyId: number): string {
  const base = bootConfig().previewUrl ?? '';
  if (base === '' || propertyId <= 0) return '';
  return `${base}${base.includes('?') ? '&' : '?'}calendarista-marina-preview=${propertyId}`;
}
