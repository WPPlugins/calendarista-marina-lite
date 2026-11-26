import { useState } from 'react';
import { Button, CloseButton, ColorInput, Group, Loader, Modal, NumberInput, Radio, Stack, Table, Text, TextInput, Title } from '@mantine/core';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { BerthType, BerthTypePhoto } from '../types';
import { ErrorAlert, messageOf, useLoad, NoPropertyYet } from '../ui';
import { useBerthLabel, useBerthLabelPlural, useProperties } from '../App';

interface FormState {
  id: number;
  name: string;
  baseOccupancy: number;
  maxOccupancy: number;
  sortOrder: number;
  photos: BerthTypePhoto[];
  color: string;
  defaultColor: string;
  bookingMode: BerthType['bookingMode'];
}

const MAX_PHOTOS = 8;

/** Mirrors Platform\Brand::TYPE_COLORS, so the swatches are the automatic ones. */
const PALETTE = ['#7fa85c', '#c8842a', '#2f7fa8', '#8b5e3c', '#7c6aa8', '#3f8f80', '#b0605f', '#9a8b3f'];

function openPhotoPicker(onPick: (picked: BerthTypePhoto[]) => void): boolean {
  // wp.media ships untyped; same optional plumbing as the marina-map background.
  const wpAny = (window as unknown as { wp?: { media?: unknown } }).wp;
  const media = wpAny?.media as
    | undefined
    | ((options: object) => {
        open: () => void;
        on: (event: string, handler: () => void) => void;
        state: () => { get: (key: string) => { toJSON: () => Array<{ id?: number; url?: string; sizes?: Record<string, { url?: string }> }> } };
      });
  if (typeof media !== 'function') return false;
  const frame = media({
    title: wp.i18n.__('Choose photos', 'calendarista-marina-lite'),
    multiple: true,
    library: { type: 'image' },
  });
  frame.on('select', () => {
    const picked = frame
      .state()
      .get('selection')
      .toJSON()
      .map((item) => ({ id: item.id ?? 0, url: item.sizes?.thumbnail?.url ?? item.url ?? '' }))
      .filter((item): item is BerthTypePhoto => item.id > 0 && item.url !== '');
    if (picked.length > 0) onPick(picked);
  });
  frame.open();
  return true;
}

export default function BerthTypes() {
  const { propertyId } = useProperties();
  const berthLabel = useBerthLabel();
  const berthLabelPlural = useBerthLabelPlural();
  const { data, error: loadError, loading, reload } = useLoad(
    () => api.get<BerthType[]>(`berth-types${qs({ property_id: propertyId || undefined })}`),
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
      name: form.name,
      baseOccupancy: form.baseOccupancy,
      maxOccupancy: form.maxOccupancy,
      sortOrder: form.sortOrder,
      photos: form.photos.map((p) => p.id),
      color: form.color,
      bookingMode: form.bookingMode,
    };
    try {
      if (form.id > 0) {
        await api.put(`berth-types/${form.id}`, payload);
      } else {
        await api.post('berth-types', payload);
      }
      setForm(null);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const remove = async (t: BerthType) => {
    if (!window.confirm(wp.i18n.__('Delete this berth type (and its rate plans)?', 'calendarista-marina-lite'))) return;
    setError('');
    try {
      await api.del(`berth-types/${t.id}`);
      reload();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  if (propertyId === 0) {
    return <NoPropertyYet />;
  }

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{sprintf(wp.i18n.__('%s types', 'calendarista-marina-lite'), berthLabel)}</Title>
        <Button onClick={() => setForm({ id: 0, name: '', baseOccupancy: 2, maxOccupancy: 6, sortOrder: 0, photos: [], color: '', defaultColor: '', bookingMode: 'berth' })}>
          {wp.i18n.__('Add type', 'calendarista-marina-lite')}
        </Button>
      </Group>
      <ErrorAlert message={error || loadError} />
      {loading && !data ? (
        <Loader />
      ) : (
        <Table.ScrollContainer minWidth={640}>
        <Table striped highlightOnHover>
          <Table.Thead>
            <Table.Tr>
              <Table.Th w={44} />
              <Table.Th>{wp.i18n.__('Name', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Included guests', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Max guests', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{berthLabelPlural}</Table.Th>
              <Table.Th>{wp.i18n.__('Rate plans', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {(data ?? []).map((t) => (
              <Table.Tr key={t.id}>
                <Table.Td>
                  <span
                    aria-hidden="true"
                    title={t.color === '' ? wp.i18n.__('Automatic colour', 'calendarista-marina-lite') : t.color}
                    style={{
                      display: 'inline-block',
                      width: 14,
                      height: 14,
                      borderRadius: '50%',
                      background: t.color === '' ? t.defaultColor : t.color,
                    }}
                  />
                </Table.Td>
                <Table.Td>{t.name}</Table.Td>
                <Table.Td>{t.baseOccupancy}</Table.Td>
                <Table.Td>{t.maxOccupancy}</Table.Td>
                <Table.Td>{t.berthCount}</Table.Td>
                <Table.Td>{t.planCount}</Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button
                      size="compact-sm"
                      variant="light"
                      onClick={() =>
                        setForm({
                          id: t.id,
                          name: t.name,
                          baseOccupancy: t.baseOccupancy,
                          maxOccupancy: t.maxOccupancy,
                          sortOrder: t.sortOrder,
                          photos: t.photos ?? [],
                          color: t.color ?? '',
                          defaultColor: t.defaultColor ?? '',
                          bookingMode: t.bookingMode ?? 'berth',
                        })
                      }
                    >
                      {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                    </Button>
                    <Button size="compact-sm" variant="light" color="red" onClick={() => remove(t)}>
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
        title={form && form.id > 0 ? wp.i18n.__('Edit type', 'calendarista-marina-lite') : wp.i18n.__('Add type', 'calendarista-marina-lite')}
      >
        {form && (
          <Stack>
            <TextInput
              label={wp.i18n.__('Name', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Berth up to 12 m, Large yacht berth, Mooring buoy…', 'calendarista-marina-lite')}
              value={form.name}
              onChange={(e) => setForm({ ...form, name: e.currentTarget.value })}
              required
            />
            <Group grow>
              <NumberInput
                label={wp.i18n.__('Included guests', 'calendarista-marina-lite')}
                description={wp.i18n.__('Covered by the nightly price', 'calendarista-marina-lite')}
                value={form.baseOccupancy}
                onChange={(value) => setForm({ ...form, baseOccupancy: Number(value) || 0 })}
                min={0}
              />
              <NumberInput
                label={wp.i18n.__('Max guests', 'calendarista-marina-lite')}
                value={form.maxOccupancy}
                onChange={(value) => setForm({ ...form, maxOccupancy: Number(value) || 0 })}
                min={0}
              />
            </Group>
            <NumberInput
              label={wp.i18n.__('Sort order', 'calendarista-marina-lite')}
              value={form.sortOrder}
              onChange={(value) => setForm({ ...form, sortOrder: Number(value) || 0 })}
            />
            <Radio.Group
              label={wp.i18n.__('How guests book', 'calendarista-marina-lite')}
              value={form.bookingMode}
              onChange={(value) => setForm({ ...form, bookingMode: value === 'type' ? 'type' : 'berth' })}
            >
              <Stack gap={8} mt={6}>
                <Radio
                  value="berth"
                  label={wp.i18n.__('A specific berth', 'calendarista-marina-lite')}
                  description={wp.i18n.__('The guest picks a berth and gets exactly that one.', 'calendarista-marina-lite')}
                />
                <Radio
                  value="type"
                  label={wp.i18n.__('Any berth of this type — you assign it', 'calendarista-marina-lite')}
                  description={wp.i18n.__('The guest books the type. A free berth is assigned automatically (their pick counts as a preference), and you can move them to another berth before arrival. Bookings waiting for your confirmation show under Reservations → Needs a berth confirmed.', 'calendarista-marina-lite')}
                />
              </Stack>
            </Radio.Group>
            <div>
              <Text size="sm" fw={500}>{wp.i18n.__('Photos', 'calendarista-marina-lite')}</Text>
              <Text size="xs" c="dimmed" mb={6}>{wp.i18n.__('Guests see these in the booking map, first photo first.', 'calendarista-marina-lite')}</Text>
              <Group gap="xs">
                {form.photos.map((photo) => (
                  <div key={photo.id} style={{ position: 'relative' }}>
                    <img src={photo.url} alt="" style={{ width: 72, height: 54, objectFit: 'cover', borderRadius: 6, display: 'block' }} />
                    <CloseButton
                      size="xs"
                      variant="filled"
                      aria-label={wp.i18n.__('Delete', 'calendarista-marina-lite')}
                      style={{ position: 'absolute', top: 2, right: 2 }}
                      onClick={() => setForm({ ...form, photos: form.photos.filter((p) => p.id !== photo.id) })}
                    />
                  </div>
                ))}
                {form.photos.length < MAX_PHOTOS && (
                  <Button
                    variant="default"
                    onClick={() => {
                      openPhotoPicker((picked) => {
                        const merged = [...form.photos];
                        for (const photo of picked) {
                          if (merged.length >= MAX_PHOTOS) break;
                          if (!merged.some((p) => p.id === photo.id)) merged.push(photo);
                        }
                        setForm({ ...form, photos: merged });
                      });
                    }}
                  >
                    {wp.i18n.__('Add photos', 'calendarista-marina-lite')}
                  </Button>
                )}
              </Group>
            </div>
            <ColorInput
              label={wp.i18n.__('Map colour', 'calendarista-marina-lite')}
              description={wp.i18n.__('The dot beside this type on the booking map filters. Clear it to use the automatic colour.', 'calendarista-marina-lite')}
              placeholder={form.defaultColor || wp.i18n.__('Automatic', 'calendarista-marina-lite')}
              maw={260}
              format="hex"
              swatches={PALETTE}
              value={form.color}
              onChange={(value) => setForm({ ...form, color: value })}
            />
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
