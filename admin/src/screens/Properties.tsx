import { useState } from 'react';
import {
  Button,
  Group,
  Modal,
  NumberInput,
  Select,
  Stack,
  Table,
  Text,
  Textarea,
  TextInput,
  Title,
} from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api } from '../api';
import type { Property } from '../types';
import { ErrorAlert, messageOf } from '../ui';
import { useProperties } from '../App';

interface FormState {
  id: number;
  name: string;
  timezone: string;
  currency: string;
  berthLabel: string;
  lengthUnit: 'm' | 'ft';
  address: string;
  taxRate: number;
  taxMode: 'exclusive' | 'inclusive';
}

const EMPTY: FormState = {
  id: 0,
  name: '',
  timezone: 'UTC',
  currency: 'USD',
  berthLabel: '',
  lengthUnit: 'm',
  address: '',
  taxRate: 0,
  taxMode: 'exclusive',
};

export default function Properties() {
  const { properties, reloadProperties } = useProperties();
  const [form, setForm] = useState<FormState | null>(null);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const openEdit = (p?: Property) =>
    setForm(
      p
        ? {
            id: p.id,
            name: p.name,
            timezone: p.timezone,
            currency: p.currency,
            berthLabel: p.berthLabel,
            lengthUnit: p.lengthUnit,
            address: p.address,
            taxRate: p.tax?.rate ?? 0,
            taxMode: p.tax?.mode ?? 'exclusive',
          }
        : { ...EMPTY },
    );

  const save = async () => {
    if (!form) return;
    setSaving(true);
    setError('');
    const payload = {
      name: form.name,
      timezone: form.timezone,
      currency: form.currency,
      berthLabel: form.berthLabel,
      lengthUnit: form.lengthUnit,
      address: form.address,
      tax: form.taxRate > 0 ? { rate: form.taxRate, mode: form.taxMode } : null,
    };
    try {
      if (form.id > 0) {
        await api.put(`properties/${form.id}`, payload);
      } else {
        await api.post('properties', payload);
      }
      setForm(null);
      reloadProperties();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (p: Property) => {
    if (!window.confirm(wp.i18n.__('Delete this marina?', 'calendarista-marina-lite'))) return;
    setError('');
    try {
      await api.del(`properties/${p.id}`);
      reloadProperties();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Marinas', 'calendarista-marina-lite')}</Title>
        <Button onClick={() => openEdit()}>{wp.i18n.__('Add marina', 'calendarista-marina-lite')}</Button>
      </Group>
      <ErrorAlert message={error} />
      {properties.length === 0 ? (
        <Text c="dimmed">
          {wp.i18n.__('Add your first marina.', 'calendarista-marina-lite')}
        </Text>
      ) : (
        <Table.ScrollContainer minWidth={640}>
        <Table striped highlightOnHover>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>{wp.i18n.__('Name', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Timezone', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Currency', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Tax', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Berths', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {properties.map((p) => (
              <Table.Tr key={p.id}>
                <Table.Td>{p.name}</Table.Td>
                <Table.Td>{p.timezone}</Table.Td>
                <Table.Td>{p.currency}</Table.Td>
                <Table.Td>{p.tax ? `${p.tax.rate}% (${p.tax.mode})` : '—'}</Table.Td>
                <Table.Td>{p.berthCount}</Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button size="compact-sm" variant="light" onClick={() => openEdit(p)}>
                      {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                    </Button>
                    <Button size="compact-sm" variant="light" color="red" onClick={() => remove(p)}>
                      {wp.i18n.__('Delete', 'calendarista-marina-lite')}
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
        onClose={() => setForm(null)}
        title={form && form.id > 0 ? wp.i18n.__('Edit marina', 'calendarista-marina-lite') : wp.i18n.__('Add marina', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <TextInput
              label={wp.i18n.__('Name', 'calendarista-marina-lite')}
              value={form.name}
              onChange={(e) => setForm({ ...form, name: e.currentTarget.value })}
              required
            />
            <Group grow>
              <TextInput
                label={wp.i18n.__('Timezone', 'calendarista-marina-lite')}
                description={wp.i18n.__('Decides when “today” starts and ends for arrivals, departures and check-outs.', 'calendarista-marina-lite')}
                value={form.timezone}
                onChange={(e) => setForm({ ...form, timezone: e.currentTarget.value })}
                placeholder="Europe/Rome"
              />
              <TextInput
                label={wp.i18n.__('Currency (ISO)', 'calendarista-marina-lite')}
                description={wp.i18n.__('Three letters, e.g. EUR, GBP, USD. All prices of this marina are in it.', 'calendarista-marina-lite')}
                value={form.currency}
                onChange={(e) => setForm({ ...form, currency: e.currentTarget.value.toUpperCase() })}
                maxLength={3}
              />
            </Group>
            <TextInput
              label={wp.i18n.__('Berth label', 'calendarista-marina-lite')}
              description={wp.i18n.__('What you call a bookable spot here — Berth, Slip, Mooring… Empty uses the default from Settings.', 'calendarista-marina-lite')}
              value={form.berthLabel}
              onChange={(e) => setForm({ ...form, berthLabel: e.currentTarget.value })}
            />
            <Select
              label={wp.i18n.__('Lengths in', 'calendarista-marina-lite')}
              description={wp.i18n.__('The unit for boat and berth sizes, and for a price per length. Changing it converts what is shown; a price per metre is NOT converted to a price per foot, so check your rates after switching.', 'calendarista-marina-lite')}
              value={form.lengthUnit}
              onChange={(value) => setForm({ ...form, lengthUnit: value === 'ft' ? 'ft' : 'm' })}
              data={[
                { value: 'm', label: wp.i18n.__('Metres', 'calendarista-marina-lite') },
                { value: 'ft', label: wp.i18n.__('Feet', 'calendarista-marina-lite') },
              ]}
              allowDeselect={false}
            />
            <Textarea
              label={wp.i18n.__('Address', 'calendarista-marina-lite')}
              description={wp.i18n.__('The location in the guest’s calendar invite, and available to your emails as {{propertyAddress}}.', 'calendarista-marina-lite')}
              value={form.address}
              onChange={(e) => setForm({ ...form, address: e.currentTarget.value })}
              autosize
              minRows={2}
            />
            <Group grow>
              <NumberInput
                label={wp.i18n.__('Tax rate %', 'calendarista-marina-lite')}
                description={wp.i18n.__('VAT or sales tax on stays and extras. 0 for none.', 'calendarista-marina-lite')}
                value={form.taxRate}
                onChange={(value) => setForm({ ...form, taxRate: Number(value) || 0 })}
                min={0}
                decimalScale={2}
              />
              <Select
                label={wp.i18n.__('Tax mode', 'calendarista-marina-lite')}
                description={wp.i18n.__('Inclusive: your prices already contain the tax. Exclusive: the tax is added on top.', 'calendarista-marina-lite')}
                value={form.taxMode}
                onChange={(value) => setForm({ ...form, taxMode: (value as FormState['taxMode']) ?? 'exclusive' })}
                data={[
                  { value: 'exclusive', label: wp.i18n.__('Added on top', 'calendarista-marina-lite') },
                  { value: 'inclusive', label: wp.i18n.__('Included in prices', 'calendarista-marina-lite') },
                ]}
                allowDeselect={false}
              />
            </Group>
            <Group justify="flex-end">
              <Button variant="default" onClick={() => setForm(null)}>
                {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
              </Button>
              <Button onClick={save} loading={saving} disabled={form.name.trim() === ''}>
                {wp.i18n.__('Save', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}
