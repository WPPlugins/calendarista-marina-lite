import { useState } from 'react';
import {
  Badge,
  Button,
  Checkbox,
  Group,
  Loader,
  Modal,
  MultiSelect,
  NumberInput,
  Select,
  Stack,
  Table,
  Text,
  TextInput,
  Title,
} from '@mantine/core';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Hookup, Berth, BerthType } from '../types';
import { ErrorAlert, messageOf, StatusBadge, useLoad, NoPropertyYet } from '../ui';
import { useBerthLabel, useBerthLabelPlural, useProperties } from '../App';
import { formatLength, LengthInput, useLengthUnit, type LengthUnit } from '../units';

/** "12 m × 4.2 m · 2.5 m deep": the three limits in the order a skipper reads them. */
function berthLimits(berth: Berth, unit: LengthUnit): string {
  const size = [berth.maxVesselLength, berth.maxBeam].filter((value): value is number => value !== null).map((value) => formatLength(value, unit)).join(' × ');
  /* translators: %s: a depth with its unit, e.g. "2.5 m". */
  const depth = berth.depth !== null ? sprintf(wp.i18n.__('%s deep', 'calendarista-marina-lite'), formatLength(berth.depth, unit)) : '';
  return [size, depth].filter(Boolean).join(' · ') || '—';
}

interface FormState {
  id: number;
  code: string;
  berthTypeId: number;
  status: Berth['status'];
  maxVesselLength: number | '';
  maxBeam: number | '';
  depth: number | '';
  amps: number | '';
  hookups: Hookup[];
  orientation: string;
  petsOk: boolean;
  isAccessible: boolean;
  sortOrder: number;
}

const HOOKUP_OPTIONS = () => [
  { value: 'electric', label: wp.i18n.__('Shore power', 'calendarista-marina-lite') },
  { value: 'water', label: wp.i18n.__('Water', 'calendarista-marina-lite') },
  { value: 'sewer', label: wp.i18n.__('Pump-out', 'calendarista-marina-lite') },
  { value: 'cable', label: wp.i18n.__('Cable TV', 'calendarista-marina-lite') },
  { value: 'wifi', label: wp.i18n.__('Wi-Fi', 'calendarista-marina-lite') },
];

export default function Berths() {
  const { propertyId } = useProperties();
  const berthLabel = useBerthLabel();
  const unit = useLengthUnit();
  const berthLabelPlural = useBerthLabelPlural();
  const { data: types } = useLoad(
    () => api.get<BerthType[]>(`berth-types${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const { data, error: loadError, loading, reload } = useLoad(
    () => api.get<Berth[]>(`berths${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const [form, setForm] = useState<FormState | null>(null);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const save = async () => {
    if (!form) return;
    setSaving(true);
    setError('');
    const payload = {
      property_id: propertyId,
      berth_type_id: form.berthTypeId,
      code: form.code,
      status: form.status,
      maxVesselLength: form.maxVesselLength === '' ? null : form.maxVesselLength,
      maxBeam: form.maxBeam === '' ? null : form.maxBeam,
      depth: form.depth === '' ? null : form.depth,
      amps: form.amps === '' ? null : form.amps,
      hookups: form.hookups,
      orientation: form.orientation,
      petsOk: form.petsOk,
      isAccessible: form.isAccessible,
      sortOrder: form.sortOrder,
    };
    try {
      if (form.id > 0) {
        await api.put(`berths/${form.id}`, payload);
      } else {
        await api.post('berths', payload);
      }
      setForm(null);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (p: Berth) => {
    if (!window.confirm(sprintf(wp.i18n.__('Delete %s?', 'calendarista-marina-lite'), p.code))) return;
    setError('');
    try {
      await api.del(`berths/${p.id}`);
      reload();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }
  const noTypes = (types ?? []).length === 0;

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{berthLabelPlural}</Title>
        <Button
          disabled={noTypes}
          onClick={() =>
            setForm({
              id: 0,
              code: '',
              berthTypeId: types?.[0]?.id ?? 0,
              status: 'active',
              maxVesselLength: '',
              maxBeam: '',
              depth: '',
              amps: '',
              hookups: [],
              orientation: '',
              petsOk: true,
              isAccessible: false,
              sortOrder: 0,
            })
          }
        >
          {sprintf(wp.i18n.__('Add %s', 'calendarista-marina-lite'), berthLabel.toLowerCase())}
        </Button>
      </Group>
      {noTypes && <Text c="dimmed">{wp.i18n.__('Create a berth type first.', 'calendarista-marina-lite')}</Text>}
      <ErrorAlert message={error || loadError} />
      {loading && !data ? (
        <Loader />
      ) : (
        <Table.ScrollContainer minWidth={720}>
        <Table striped highlightOnHover>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>{wp.i18n.__('Code', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Type', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Status', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Takes up to', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Amps', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Services', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {(data ?? []).map((p) => (
              <Table.Tr key={p.id}>
                <Table.Td fw={600}>{p.code}</Table.Td>
                <Table.Td>{p.typeName}</Table.Td>
                <Table.Td>
                  <StatusBadge status={p.status} />
                </Table.Td>
                <Table.Td>{berthLimits(p, unit)}</Table.Td>
                <Table.Td>{p.amps ?? '—'}</Table.Td>
                <Table.Td>
                  <Group gap={4}>
                    {p.hookups.map((h) => (
                      <Badge key={h} size="xs" variant="outline">
                        {HOOKUP_OPTIONS().find((option) => option.value === h)?.label ?? h}
                      </Badge>
                    ))}
                  </Group>
                </Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button
                      size="compact-sm"
                      variant="light"
                      onClick={() =>
                        setForm({
                          id: p.id,
                          code: p.code,
                          berthTypeId: p.berthTypeId,
                          status: p.status,
                          maxVesselLength: p.maxVesselLength ?? '',
                          maxBeam: p.maxBeam ?? '',
                          depth: p.depth ?? '',
                          amps: p.amps ?? '',
                          hookups: p.hookups,
                          orientation: p.orientation,
                          petsOk: p.petsOk,
                          isAccessible: p.isAccessible,
                          sortOrder: p.sortOrder,
                        })
                      }
                    >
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
        title={form && form.id > 0 ? wp.i18n.__('Edit', 'calendarista-marina-lite') : wp.i18n.__('Add', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <Group grow>
              <TextInput
                label={wp.i18n.__('Code', 'calendarista-marina-lite')}
                description={wp.i18n.__('What guests and staff call it, e.g. A12. Must be unique in the marina.', 'calendarista-marina-lite')}
                placeholder="A12"
                value={form.code}
                onChange={(e) => setForm({ ...form, code: e.currentTarget.value })}
                required
              />
              <Select
                label={wp.i18n.__('Type', 'calendarista-marina-lite')}
                description={wp.i18n.__('Price, photos, guest count and how it is booked come from its type.', 'calendarista-marina-lite')}
                value={String(form.berthTypeId)}
                onChange={(value) => value && setForm({ ...form, berthTypeId: Number(value) })}
                data={(types ?? []).map((t) => ({ value: String(t.id), label: t.name }))}
                allowDeselect={false}
              />
            </Group>
            <Group grow>
              <Select
                label={wp.i18n.__('Status', 'calendarista-marina-lite')}
                description={wp.i18n.__('Blocked keeps it on the map but closed (maintenance); Retired removes it from sale for good.', 'calendarista-marina-lite')}
                value={form.status}
                onChange={(value) => setForm({ ...form, status: (value as Berth['status']) ?? 'active' })}
                data={[
                  { value: 'active', label: wp.i18n.__('Active', 'calendarista-marina-lite') },
                  { value: 'blocked', label: wp.i18n.__('Blocked (maintenance)', 'calendarista-marina-lite') },
                  { value: 'retired', label: wp.i18n.__('Retired', 'calendarista-marina-lite') },
                ]}
                allowDeselect={false}
              />
              <NumberInput
                label={wp.i18n.__('Sort order', 'calendarista-marina-lite')}
                description={wp.i18n.__('Lower numbers come first in lists and when a berth is assigned automatically.', 'calendarista-marina-lite')}
                value={form.sortOrder}
                onChange={(value) => setForm({ ...form, sortOrder: Number(value) || 0 })}
              />
            </Group>
            <Group grow>
              <LengthInput
                label={wp.i18n.__('Max boat length', 'calendarista-marina-lite')}
                description={wp.i18n.__('Longest boat the berth takes, overall. A longer boat cannot book it. Empty = no limit.', 'calendarista-marina-lite')}
                value={form.maxVesselLength}
                onChange={(metres) => setForm({ ...form, maxVesselLength: metres })}
              />
              <LengthInput
                label={wp.i18n.__('Max beam', 'calendarista-marina-lite')}
                description={wp.i18n.__('Widest boat that goes between the fingers. Empty = no limit.', 'calendarista-marina-lite')}
                value={form.maxBeam}
                onChange={(metres) => setForm({ ...form, maxBeam: metres })}
              />
              <LengthInput
                label={wp.i18n.__('Depth', 'calendarista-marina-lite')}
                description={wp.i18n.__('Water at the berth at its lowest. A boat drawing more cannot book it. Empty = no limit.', 'calendarista-marina-lite')}
                value={form.depth}
                onChange={(metres) => setForm({ ...form, depth: metres })}
              />
            </Group>
            <Group grow>
              <NumberInput
                label={wp.i18n.__('Amps', 'calendarista-marina-lite')}
                description={wp.i18n.__('Shore power rating. Guests can filter for 32A.', 'calendarista-marina-lite')}
                value={form.amps}
                onChange={(value) => setForm({ ...form, amps: value === '' ? '' : Number(value) })}
                min={0}
              />
            </Group>
            <MultiSelect
              label={wp.i18n.__('Services', 'calendarista-marina-lite')}
              description={wp.i18n.__('Shown to guests and used by the map’s Water and Pump-out filters.', 'calendarista-marina-lite')}
              value={form.hookups}
              onChange={(value) => setForm({ ...form, hookups: value as Hookup[] })}
              data={HOOKUP_OPTIONS()}
            />
            <TextInput
              label={wp.i18n.__('Mooring', 'calendarista-marina-lite')}
              description={wp.i18n.__('How a boat lies here, in your own words. Guests see it on the berth.', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Finger pontoon, stern-to, alongside, buoy…', 'calendarista-marina-lite')}
              value={form.orientation}
              onChange={(e) => setForm({ ...form, orientation: e.currentTarget.value })}
            />
            <Group>
              <Checkbox
                label={wp.i18n.__('Accessible', 'calendarista-marina-lite')}
                description={wp.i18n.__('Step-free access; guests can filter for it.', 'calendarista-marina-lite')}
                checked={form.isAccessible}
                onChange={(e) => setForm({ ...form, isAccessible: e.currentTarget.checked })}
              />
            </Group>
            <Group justify="flex-end">
              <Button variant="default" onClick={() => setForm(null)}>
                {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
              </Button>
              <Button onClick={save} loading={saving} disabled={form.code.trim() === '' || form.berthTypeId === 0}>
                {wp.i18n.__('Save', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}
