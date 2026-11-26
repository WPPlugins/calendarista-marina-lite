import { useEffect, useState } from 'react';
import {
  Alert,
  Anchor,
  Button,
  Card,
  Checkbox,
  Group,
  Loader,
  NumberInput,
  SegmentedControl,
  Select,
  SimpleGrid,
  Stack,
  Stepper,
  Text,
  TextInput,
  Title,
} from '@mantine/core';
import { __, sprintf } from '@wordpress/i18n';
import { api } from '../api';
import { ErrorAlert, messageOf, useLoad } from '../ui';
import { useProperties } from '../App';
import { LoadDemoCard } from '../help/DemoMarina';

interface TypePreset {
  key: string;
  name: string;
  description: string;
  count: number;
  price: number;
  /** 'per_length': the price is per metre of boat, per night. */
  pricingBasis: 'flat' | 'per_length';
  bookingMode: 'berth' | 'type';
}

interface ExtraPreset {
  key: string;
  name: string;
  pricingMode: 'per_stay' | 'per_night';
  price: number;
}

interface Presets {
  types: TypePreset[];
  extras: ExtraPreset[];
}

interface SetupResult {
  propertyId: number;
  berthCount: number;
  pageId: number;
  pageEditUrl: string;
  pageViewUrl: string;
}

const CURRENCIES = ['EUR', 'GBP', 'USD', 'CHF', 'CAD', 'AUD', 'NZD', 'SEK', 'NOK', 'DKK', 'PLN', 'CZK', 'HUF', 'ZAR'];

/**
 * The setup wizard: four questions, then one POST /setup that builds a
 * marina that can take a booking — types priced all year, berths on a
 * starter map, common extras, and a DRAFT booking page. Everything it
 * creates is ordinary data, edited afterwards on the normal screens.
 */
export default function Setup() {
  const { properties, reloadProperties, setPropertyId } = useProperties();
  const { data: presets, loading, error: loadError } = useLoad(() => api.get<Presets>('setup/presets'));

  const [step, setStep] = useState(0);
  const [name, setName] = useState('');
  const [currency, setCurrency] = useState('EUR');
  const [berthLabel, setBerthLabel] = useState('');
  const [types, setTypes] = useState<Record<string, TypePreset & { on: boolean }>>({});
  const [extras, setExtras] = useState<Record<string, ExtraPreset & { on: boolean }>>({});
  const [createPage, setCreatePage] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [result, setResult] = useState<SetupResult | null>(null);

  useEffect(() => {
    if (!presets) return;
    // Sensible first guess: the two everyday berth sizes on, the rest off.
    setTypes(Object.fromEntries(presets.types.map((t) => [t.key, { ...t, on: t.key === 'small' || t.key === 'medium' }])));
    setExtras(Object.fromEntries(presets.extras.map((x) => [x.key, { ...x, on: x.key === 'power' || x.key === 'parking' }])));
  }, [presets]);

  const chosenTypes = Object.values(types).filter((t) => t.on);
  const canNext = step === 0 ? name.trim() !== '' : step === 1 ? chosenTypes.length > 0 : true;

  const finish = async () => {
    setSaving(true);
    setError('');
    try {
      const created = await api.post<SetupResult>('setup', {
        name: name.trim(),
        currency,
        berthLabel,
        types: chosenTypes.map((t) => ({ preset: t.key, name: t.name, count: t.count, price: t.price, bookingMode: t.bookingMode })),
        extras: Object.values(extras)
          .filter((x) => x.on)
          .map((x) => ({ preset: x.key, name: x.name, price: x.price })),
        createPage,
      });
      setResult(created);
      setPropertyId(created.propertyId);
      reloadProperties();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  if (loading && !presets) return <Loader />;

  if (result) {
    const go = (screen: string) => {
      window.location.hash = `#/${screen}`;
    };
    return (
      <Stack maw={640}>
        <Title order={3}>{wp.i18n.__('Your marina is ready', 'calendarista-marina-lite')}</Title>
        <Alert color="green">
          {sprintf(wp.i18n.__('%1$s is set up with %2$d berths, priced for the next two years. Guests can book and pay on arrival straight away.', 'calendarista-marina-lite'), name, result.berthCount)}
        </Alert>
        <Text fw={600}>{wp.i18n.__('What to do next', 'calendarista-marina-lite')}</Text>
        <Stack gap="xs">
          {result.pageId > 0 && (
            <Card withBorder padding="sm">
              <Text size="sm" fw={500}>{wp.i18n.__('1. Publish your booking page', 'calendarista-marina-lite')}</Text>
              <Text size="xs" c="dimmed" mb={6}>{wp.i18n.__('It was created as a draft so nothing goes live until you say so. Preview it, then press Publish.', 'calendarista-marina-lite')}</Text>
              <Group gap="xs">
                <Button size="xs" component="a" href={result.pageViewUrl} target="_blank" variant="light">{wp.i18n.__('Preview the page', 'calendarista-marina-lite')}</Button>
                <Button size="xs" component="a" href={result.pageEditUrl} target="_blank" variant="default">{wp.i18n.__('Open in the editor to publish', 'calendarista-marina-lite')}</Button>
              </Group>
            </Card>
          )}
          <Card withBorder padding="sm">
            <Text size="sm" fw={500}>{wp.i18n.__('2. Put the berths on your real marina plan', 'calendarista-marina-lite')}</Text>
            <Text size="xs" c="dimmed" mb={6}>{wp.i18n.__('They start in tidy rows. Upload your site plan and drag each one where it really is.', 'calendarista-marina-lite')}</Text>
            <Button size="xs" variant="light" onClick={() => go('marina-map')}>{wp.i18n.__('Open the marina map', 'calendarista-marina-lite')}</Button>
          </Card>
          <Card withBorder padding="sm">
            <Text size="sm" fw={500}>{wp.i18n.__('3. Add seasons and minimum stays', 'calendarista-marina-lite')}</Text>
            <Text size="xs" c="dimmed" mb={6}>{wp.i18n.__('Every type has one price all year. Add high-season prices, weekend rules or a minimum stay when you are ready.', 'calendarista-marina-lite')}</Text>
            <Button size="xs" variant="light" onClick={() => go('rates')}>{wp.i18n.__('Open rates', 'calendarista-marina-lite')}</Button>
          </Card>
        </Stack>
      </Stack>
    );
  }

  return (
    <Stack maw={760}>
      <div>
        <Title order={3}>{wp.i18n.__('Set up your marina', 'calendarista-marina-lite')}</Title>
        <Text size="sm" c="dimmed">
          {properties.length === 0
            ? wp.i18n.__('Four quick questions and your marina is ready to take bookings. You can change everything afterwards.', 'calendarista-marina-lite')
            : wp.i18n.__('Add another marina with the same four questions. Your existing marinas are not touched.', 'calendarista-marina-lite')}
        </Text>
      </div>
      <LoadDemoCard />
      <ErrorAlert message={error || loadError} />
      <Stepper active={step} onStepClick={(s) => s < step && setStep(s)} size="sm">
        <Stepper.Step label={wp.i18n.__('Your marina', 'calendarista-marina-lite')}>
          <Stack mt="md">
            <TextInput
              label={wp.i18n.__('Marina name', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Harbour Marina', 'calendarista-marina-lite')}
              value={name}
              onChange={(e) => setName(e.currentTarget.value)}
              required
              data-autofocus
            />
            <Group grow>
              <Select label={wp.i18n.__('Currency', 'calendarista-marina-lite')} data={CURRENCIES} value={currency} onChange={(v) => setCurrency(v ?? 'EUR')} searchable allowDeselect={false} />
              <TextInput
                label={wp.i18n.__('What do you call a berth?', 'calendarista-marina-lite')}
                description={wp.i18n.__('Berth, Slip, Mooring… Leave empty for “Berth”.', 'calendarista-marina-lite')}
                value={berthLabel}
                onChange={(e) => setBerthLabel(e.currentTarget.value)}
              />
            </Group>
          </Stack>
        </Stepper.Step>

        <Stepper.Step label={wp.i18n.__('What you rent', 'calendarista-marina-lite')}>
          <Text size="sm" c="dimmed" mt="md" mb="sm">
            {sprintf(wp.i18n.__('Tick what you have, and set how many and a price (%s). You can rename them, change how each is priced, add seasons and add more types later.', 'calendarista-marina-lite'), currency)}
          </Text>
          <SimpleGrid cols={{ base: 1, sm: 2 }}>
            {Object.values(types).map((t) => (
              <Card key={t.key} withBorder padding="sm" style={{ opacity: t.on ? 1 : 0.65 }}>
                <Checkbox
                  label={<Text fw={600} size="sm">{t.name}</Text>}
                  description={t.description}
                  checked={t.on}
                  onChange={(e) => setTypes({ ...types, [t.key]: { ...t, on: e.currentTarget.checked } })}
                />
                {t.on && (
                  <Stack gap={6} mt="sm">
                    <TextInput size="xs" label={wp.i18n.__('Name', 'calendarista-marina-lite')} value={t.name} onChange={(e) => setTypes({ ...types, [t.key]: { ...t, name: e.currentTarget.value } })} />
                    <Group grow>
                      <NumberInput size="xs" label={wp.i18n.__('How many', 'calendarista-marina-lite')} min={1} max={300} value={t.count} onChange={(v) => setTypes({ ...types, [t.key]: { ...t, count: Math.max(1, Number(v) || 1) } })} />
                      <NumberInput size="xs" label={sprintf(t.pricingBasis === 'per_length' ? wp.i18n.__('Per metre, per night (%s)', 'calendarista-marina-lite') : wp.i18n.__('Per night (%s)', 'calendarista-marina-lite'), currency)} min={0} decimalScale={2} value={t.price} onChange={(v) => setTypes({ ...types, [t.key]: { ...t, price: Math.max(0, Number(v) || 0) } })} />
                    </Group>
                    <div>
                      <Text size="xs" fw={500} mb={4}>{wp.i18n.__('Guests book', 'calendarista-marina-lite')}</Text>
                      <SegmentedControl
                        size="xs"
                        fullWidth
                        value={t.bookingMode}
                        onChange={(v) => setTypes({ ...types, [t.key]: { ...t, bookingMode: v === 'type' ? 'type' : 'berth' } })}
                        data={[
                          { value: 'berth', label: wp.i18n.__('A specific berth', 'calendarista-marina-lite') },
                          { value: 'type', label: wp.i18n.__('Any — you assign', 'calendarista-marina-lite') },
                        ]}
                      />
                    </div>
                  </Stack>
                )}
              </Card>
            ))}
          </SimpleGrid>
        </Stepper.Step>

        <Stepper.Step label={wp.i18n.__('Extras', 'calendarista-marina-lite')}>
          <Text size="sm" c="dimmed" mt="md" mb="sm">
            {wp.i18n.__('Things guests often add at checkout. Untick what you do not charge for — you can add your own later on the Extras screen.', 'calendarista-marina-lite')}
          </Text>
          <Stack gap="xs">
            {Object.values(extras).map((x) => (
              <Group key={x.key} justify="space-between" wrap="nowrap">
                <Checkbox label={x.name} checked={x.on} onChange={(e) => setExtras({ ...extras, [x.key]: { ...x, on: e.currentTarget.checked } })} />
                <NumberInput
                  size="xs"
                  w={200}
                  disabled={!x.on}
                  min={0}
                  decimalScale={2}
                  value={x.price}
                  onChange={(v) => setExtras({ ...extras, [x.key]: { ...x, price: Math.max(0, Number(v) || 0) } })}
                  rightSection={<Text size="xs" c="dimmed" pr={6}>{x.pricingMode === 'per_night' ? wp.i18n.__('/ night', 'calendarista-marina-lite') : wp.i18n.__('/ stay', 'calendarista-marina-lite')}</Text>}
                  rightSectionWidth={64}
                />
              </Group>
            ))}
          </Stack>
        </Stepper.Step>

        <Stepper.Step label={wp.i18n.__('Booking page', 'calendarista-marina-lite')}>
          <Stack mt="md">
            <Checkbox
              label={wp.i18n.__('Create a booking page for me', 'calendarista-marina-lite')}
              description={wp.i18n.__('A new page with the booking map on it, saved as a draft — you preview it and press Publish when you are happy.', 'calendarista-marina-lite')}
              checked={createPage}
              onChange={(e) => setCreatePage(e.currentTarget.checked)}
            />
            <Alert color="blue" variant="light">
              {wp.i18n.__('Guests pay on arrival. Record what they pay at the desk under Reservations.', 'calendarista-marina-lite')}
            </Alert>
            <Card withBorder padding="sm">
              <Text size="sm" fw={600} mb={4}>{wp.i18n.__('Summary', 'calendarista-marina-lite')}</Text>
              <Text size="sm">{name}</Text>
              {chosenTypes.map((t) => (
                <Text size="sm" c="dimmed" key={t.key}>
                  {sprintf(t.pricingBasis === 'per_length' ? wp.i18n.__('%1$d × %2$s at %3$s %4$s per metre a night', 'calendarista-marina-lite') : wp.i18n.__('%1$d × %2$s at %3$s %4$s a night', 'calendarista-marina-lite'), t.count, t.name, t.price.toFixed(2), currency)}
                </Text>
              ))}
            </Card>
          </Stack>
        </Stepper.Step>
      </Stepper>

      <Group justify="space-between">
        <Button variant="default" onClick={() => setStep((s) => Math.max(0, s - 1))} disabled={step === 0}>
          {wp.i18n.__('Back', 'calendarista-marina-lite')}
        </Button>
        {step < 3 ? (
          <Button onClick={() => setStep((s) => s + 1)} disabled={!canNext}>
            {wp.i18n.__('Next', 'calendarista-marina-lite')}
          </Button>
        ) : (
          <Button color="green" onClick={() => void finish()} loading={saving}>
            {wp.i18n.__('Create my marina', 'calendarista-marina-lite')}
          </Button>
        )}
      </Group>
      {properties.length > 0 && step === 0 && (
        <Text size="xs" c="dimmed">
          {wp.i18n.__('Already set up?', 'calendarista-marina-lite')}{' '}
          <Anchor size="xs" href="#/dashboard">{wp.i18n.__('Back to the dashboard', 'calendarista-marina-lite')}</Anchor>
        </Text>
      )}
    </Stack>
  );
}
