import { useState } from 'react';
import { Button, Card, Group, Text, ThemeIcon, Title } from '@mantine/core';
import { IconEye, IconSparkles, IconTrash, IconWand } from '@tabler/icons-react';
import { __ } from '@wordpress/i18n';
import { api } from '../api';
import { ErrorAlert, guestPreviewUrl, messageOf, useLoad } from '../ui';
import { useProperties } from '../App';

/**
 * Saltmere Marina, the demo: a complete marina with bookings, to explore
 * before setting up your own. It is ADDED beside the owner's marinas and
 * removed on its own — see Domain/Setup/DemoMarina.php.
 */

/** Offered in the setup wizard, while no demo marina is loaded. */
export function LoadDemoCard() {
  const { reloadProperties, setPropertyId } = useProperties();
  const { data } = useLoad(() => api.get<{ propertyId: number }>('setup/demo'));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (!data || data.propertyId > 0) return null;

  const load = async () => {
    setBusy(true);
    setError('');
    try {
      const made = await api.post<{ propertyId: number }>('setup/demo', {});
      setPropertyId(made.propertyId);
      reloadProperties();
      window.location.hash = '#/dashboard';
    } catch (e) {
      setError(messageOf(e));
      setBusy(false);
    }
  };

  return (
    <Card withBorder padding="md">
      <Group justify="space-between" wrap="nowrap" align="flex-start">
        <Group wrap="nowrap" align="flex-start" gap="sm">
          <ThemeIcon variant="light" size={36} radius="xl">
            <IconSparkles size={20} />
          </ThemeIcon>
          <div>
            <Text fw={600}>{wp.i18n.__('Want to look around first?', 'calendarista-marina-lite')}</Text>
            <Text size="sm" c="dimmed">
              {busy
                ? wp.i18n.__('Building Saltmere Marina — this takes about ten seconds…', 'calendarista-marina-lite')
                : wp.i18n.__('Load Saltmere Marina, a demo marina with berths on a map, prices, extras and bookings. It sits beside your own marinas and you can remove it in one click.', 'calendarista-marina-lite')}
            </Text>
          </div>
        </Group>
        <Button variant="light" onClick={() => void load()} loading={busy} style={{ flexShrink: 0 }}>
          {wp.i18n.__('Load the demo marina', 'calendarista-marina-lite')}
        </Button>
      </Group>
      <ErrorAlert message={error} />
    </Card>
  );
}

/** On the Dashboard of the demo marina, in place of the setup checklist. */
export function DemoMarinaCard({ propertyId }: { propertyId: number }) {
  const { properties, reloadProperties, setPropertyId } = useProperties();
  const [confirming, setConfirming] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const preview = guestPreviewUrl(propertyId);

  const remove = async () => {
    setBusy(true);
    setError('');
    try {
      await api.del('setup/demo');
      const next = properties.find((p) => p.id !== propertyId);
      setPropertyId(next ? next.id : 0);
      reloadProperties();
      window.location.hash = next ? '#/dashboard' : '#/setup';
    } catch (e) {
      setError(messageOf(e));
      setBusy(false);
    }
  };

  return (
    <Card withBorder padding="md" bg="var(--mantine-color-blue-light)">
      <Group wrap="nowrap" align="flex-start" gap="sm">
        <ThemeIcon variant="light" size={36} radius="xl">
          <IconSparkles size={20} />
        </ThemeIcon>
        <div style={{ flex: 1, minWidth: 0 }}>
          <Title order={5}>{wp.i18n.__('This is the demo marina', 'calendarista-marina-lite')}</Title>
          <Text size="sm" c="dimmed">
            {wp.i18n.__('Everything here is made up — guests, bookings and payments — so try anything: check guests in, move a booking, take a payment, change prices. Nobody is emailed. When you are done, remove it; your own marinas are never touched.', 'calendarista-marina-lite')}
          </Text>
          <Group gap="xs" mt="sm">
            {preview !== '' && (
              <Button size="xs" variant="default" leftSection={<IconEye size={14} />} component="a" href={preview} target="_blank" rel="noopener">
                {wp.i18n.__('Preview as a guest', 'calendarista-marina-lite')}
              </Button>
            )}
            <Button size="xs" variant="default" leftSection={<IconWand size={14} />} component="a" href="#/setup">
              {wp.i18n.__('Set up my own marina', 'calendarista-marina-lite')}
            </Button>
            {!confirming ? (
              <Button size="xs" variant="subtle" color="red" leftSection={<IconTrash size={14} />} onClick={() => setConfirming(true)}>
                {wp.i18n.__('Remove the demo marina', 'calendarista-marina-lite')}
              </Button>
            ) : (
              <Group gap="xs">
                <Text size="sm">{wp.i18n.__('Remove it with all its bookings?', 'calendarista-marina-lite')}</Text>
                <Button size="xs" color="red" onClick={() => void remove()} loading={busy}>
                  {wp.i18n.__('Yes, remove', 'calendarista-marina-lite')}
                </Button>
                <Button size="xs" variant="default" onClick={() => setConfirming(false)} disabled={busy}>
                  {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
                </Button>
              </Group>
            )}
          </Group>
          <ErrorAlert message={error} />
        </div>
      </Group>
    </Card>
  );
}
