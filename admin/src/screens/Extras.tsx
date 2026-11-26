import { useState } from 'react';
import { Badge, Button, Checkbox, Group, Loader, Modal, NumberInput, SegmentedControl, Select, Stack, Table, Text, TextInput, Title } from '@mantine/core';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Extra, BerthType } from '../types';
import { ErrorAlert, messageOf, money, useLoad, NoPropertyYet } from '../ui';
import { useProperties } from '../App';

interface FormState {
  id: number;
  name: string;
  pricingMode: Extra['pricingMode'];
  price: number;
  stock: number | '';
  sortOrder: number;
  /** 'all' = every berth type; 'some' = only the types in `types`. */
  scope: 'all' | 'some';
  /** berthTypeId → max per booking ('' = no limit). */
  types: Record<number, number | ''>;
}

const MODE_OPTIONS = () => [
  { value: 'per_stay', label: wp.i18n.__('Per stay', 'calendarista-marina-lite') },
  { value: 'per_night', label: wp.i18n.__('Per night', 'calendarista-marina-lite') },
  { value: 'per_person', label: wp.i18n.__('Per person', 'calendarista-marina-lite') },
  { value: 'per_person_night', label: wp.i18n.__('Per person per night', 'calendarista-marina-lite') },
];

const isPerPerson = (mode: Extra['pricingMode']) => mode === 'per_person' || mode === 'per_person_night';

function formFor(extra: Extra | null): FormState {
  if (!extra) {
    return { id: 0, name: '', pricingMode: 'per_stay', price: 0, stock: '', sortOrder: 0, scope: 'all', types: {} };
  }
  const types: Record<number, number | ''> = {};
  for (const row of extra.berthTypes ?? []) types[row.berthTypeId] = row.maxQuantity ?? '';
  return {
    id: extra.id,
    name: extra.name,
    pricingMode: extra.pricingMode,
    price: extra.price,
    stock: extra.stock ?? '',
    sortOrder: extra.sortOrder,
    scope: extra.berthTypes === null ? 'all' : 'some',
    types,
  };
}

export default function Extras() {
  const { propertyId, property } = useProperties();
  const currency = property?.currency ?? 'USD';
  const { data, error: loadError, loading, reload } = useLoad(
    () => api.get<Extra[]>(`extras${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const { data: berthTypes } = useLoad(
    () => api.get<BerthType[]>(`berth-types${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const [form, setForm] = useState<FormState | null>(null);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const typeName = (id: number) => (berthTypes ?? []).find((t) => t.id === id)?.name ?? `#${id}`;
  const chosenTypes = form ? Object.keys(form.types).map(Number) : [];

  const save = async () => {
    if (!form) return;
    setSaving(true);
    setError('');
    const payload = {
      property_id: propertyId,
      name: form.name,
      pricingMode: form.pricingMode,
      price: form.price,
      stock: form.stock === '' ? null : form.stock,
      sortOrder: form.sortOrder,
      berthTypes:
        form.scope === 'all'
          ? null
          : Object.entries(form.types).map(([id, max]) => ({
              berthTypeId: Number(id),
              maxQuantity: max === '' || isPerPerson(form.pricingMode) ? null : max,
            })),
    };
    try {
      if (form.id > 0) {
        await api.put(`extras/${form.id}`, payload);
      } else {
        await api.post('extras', payload);
      }
      setForm(null);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (extra: Extra) => {
    if (!window.confirm(wp.i18n.__('Delete this extra?', 'calendarista-marina-lite'))) return;
    setError('');
    try {
      await api.del(`extras/${extra.id}`);
      reload();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }

  const modeLabel = (mode: Extra['pricingMode']) => MODE_OPTIONS().find((o) => o.value === mode)?.label ?? mode;

  const offeredOn = (extra: Extra) =>
    extra.berthTypes === null ? (
      <Text size="sm" c="dimmed">
        {wp.i18n.__('Every berth type', 'calendarista-marina-lite')}
      </Text>
    ) : (
      <Group gap={4}>
        {extra.berthTypes.map((row) => (
          <Badge key={row.berthTypeId} variant="light" color="gray" tt="none">
            {row.maxQuantity !== null && !isPerPerson(extra.pricingMode)
              ? sprintf(wp.i18n.__('%1$s (max %2$d)', 'calendarista-marina-lite'), typeName(row.berthTypeId), row.maxQuantity)
              : typeName(row.berthTypeId)}
          </Badge>
        ))}
      </Group>
    );

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Extras', 'calendarista-marina-lite')}</Title>
        <Button onClick={() => setForm(formFor(null))}>{wp.i18n.__('Add extra', 'calendarista-marina-lite')}</Button>
      </Group>
      <ErrorAlert message={error || loadError} />
      {loading && !data ? (
        <Loader />
      ) : (
        <Table striped highlightOnHover>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>{wp.i18n.__('Name', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Pricing', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Price', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Stock', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Offered on', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {(data ?? []).map((extra) => (
              <Table.Tr key={extra.id}>
                <Table.Td>{extra.name}</Table.Td>
                <Table.Td>{modeLabel(extra.pricingMode)}</Table.Td>
                <Table.Td>{money(extra.price, currency)}</Table.Td>
                <Table.Td>{extra.stock ?? '∞'}</Table.Td>
                <Table.Td>{offeredOn(extra)}</Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button size="compact-sm" variant="light" onClick={() => setForm(formFor(extra))}>
                      {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                    </Button>
                    <Button size="compact-sm" variant="light" color="red" onClick={() => remove(extra)}>
                      {wp.i18n.__('Delete', 'calendarista-marina-lite')}
                    </Button>
                  </Group>
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      )}

      <Modal
        opened={form !== null}
        onClose={() => setForm(null)}
        title={form && form.id > 0 ? wp.i18n.__('Edit extra', 'calendarista-marina-lite') : wp.i18n.__('Add extra', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <TextInput
              label={wp.i18n.__('Name', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Shore power, Car parking, Pump-out…', 'calendarista-marina-lite')}
              value={form.name}
              onChange={(e) => setForm({ ...form, name: e.currentTarget.value })}
              required
            />
            <Group grow>
              <Select
                label={wp.i18n.__('Pricing mode', 'calendarista-marina-lite')}
                value={form.pricingMode}
                onChange={(value) => setForm({ ...form, pricingMode: (value as Extra['pricingMode']) ?? 'per_stay' })}
                data={MODE_OPTIONS()}
                allowDeselect={false}
              />
              <NumberInput
                label={wp.i18n.__('Price', 'calendarista-marina-lite')}
                description={wp.i18n.__('Negative = discount line', 'calendarista-marina-lite')}
                value={form.price}
                onChange={(value) => setForm({ ...form, price: Number(value) || 0 })}
                decimalScale={2}
              />
            </Group>
            <Group grow>
              <NumberInput
                label={wp.i18n.__('Stock', 'calendarista-marina-lite')}
                description={wp.i18n.__('How many you have. Shared by every booking on the same nights. Empty = unlimited', 'calendarista-marina-lite')}
                value={form.stock}
                onChange={(value) => setForm({ ...form, stock: value === '' ? '' : Number(value) })}
                min={0}
              />
              <NumberInput
                label={wp.i18n.__('Sort order', 'calendarista-marina-lite')}
                value={form.sortOrder}
                onChange={(value) => setForm({ ...form, sortOrder: Number(value) || 0 })}
              />
            </Group>

            <div>
              <Text size="sm" fw={500}>
                {wp.i18n.__('Offered on', 'calendarista-marina-lite')}
              </Text>
              <Text size="xs" c="dimmed" mb={6}>
                {wp.i18n.__('Guests only see this extra when they book one of these berth types. Use it for limits like “shore power on the pontoons, none on a mooring buoy”.', 'calendarista-marina-lite')}
              </Text>
              <SegmentedControl
                value={form.scope}
                onChange={(value) => setForm({ ...form, scope: value as FormState['scope'] })}
                data={[
                  { value: 'all', label: wp.i18n.__('Every berth type', 'calendarista-marina-lite') },
                  { value: 'some', label: wp.i18n.__('Only some berth types', 'calendarista-marina-lite') },
                ]}
              />
            </div>
            {form.scope === 'some' && (
              <Stack gap="xs">
                {(berthTypes ?? []).map((type) => {
                  const on = type.id in form.types;
                  return (
                    <Group key={type.id} justify="space-between" wrap="nowrap">
                      <Checkbox
                        label={type.name}
                        checked={on}
                        onChange={(e) => {
                          const types = { ...form.types };
                          if (e.currentTarget.checked) types[type.id] = '';
                          else delete types[type.id];
                          setForm({ ...form, types });
                        }}
                      />
                      {!isPerPerson(form.pricingMode) && (
                        <NumberInput
                          size="xs"
                          w={150}
                          min={1}
                          placeholder={wp.i18n.__('No limit', 'calendarista-marina-lite')}
                          aria-label={sprintf(wp.i18n.__('Most per booking on %s', 'calendarista-marina-lite'), type.name)}
                          disabled={!on}
                          value={on ? form.types[type.id] : ''}
                          onChange={(value) => setForm({ ...form, types: { ...form.types, [type.id]: value === '' ? '' : Math.max(1, Number(value) || 1) } })}
                        />
                      )}
                    </Group>
                  );
                })}
                {!isPerPerson(form.pricingMode) && (
                  <Text size="xs" c="dimmed">
                    {wp.i18n.__('The number is the most one booking can take on that type. Leave it empty for no limit.', 'calendarista-marina-lite')}
                  </Text>
                )}
                {chosenTypes.length === 0 && (
                  <Text size="xs" c="red">
                    {wp.i18n.__('Tick at least one berth type.', 'calendarista-marina-lite')}
                  </Text>
                )}
              </Stack>
            )}
            <Group justify="flex-end">
              <Button variant="default" onClick={() => setForm(null)}>
                {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
              </Button>
              <Button onClick={save} loading={saving} disabled={form.name.trim() === '' || (form.scope === 'some' && chosenTypes.length === 0)}>
                {wp.i18n.__('Save', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}
