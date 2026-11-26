import { useEffect, useMemo, useState } from 'react';
import {
  ActionIcon,
  Button,
  Card,
  Checkbox,
  Divider,
  Group,
  Loader,
  Menu,
  Modal,
  NumberInput,
  Pagination,
  Select,
  Stack,
  Table,
  Text,
  Textarea,
  TextInput,
  Title,
} from '@mantine/core';
import {
  IconArrowBackUp,
  IconCash,
  IconDotsVertical,
  IconLogin2,
  IconLogout2,
  IconPencil,
  IconReceiptRefund,
  IconX,
} from '@tabler/icons-react';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { Extra, GuestDetails, Berth, Quote, ReservationPage, VesselRecord } from '../types';
import { ErrorAlert, messageOf, money, StatusBadge, useLoad } from '../ui';
import { useBerthLabel, useProperties } from '../App';
import { formatLength, LengthInput, useLengthUnit } from '../units';

const PER_PAGE = 25;

const EMPTY_DETAILS: GuestDetails = { guestPhone: '', vehicleReg: '', arrivalTime: '', guestNotes: '' };

/** GuestDetails (camelCase) → the REST field names. */
function detailsPayload(details: GuestDetails) {
  return {
    guest_phone: details.guestPhone.trim(),
    vehicle_reg: details.vehicleReg.trim(),
    arrival_time: details.arrivalTime,
    guest_notes: details.guestNotes.trim(),
  };
}

/**
 * The checkout's extra guest details, editable at the front desk. The desk
 * always sees every field, whatever the public form asks for — a phone
 * booking still needs somewhere to put the plate.
 */
function GuestDetailsFields({ value, onChange, size }: { value: GuestDetails; onChange: (next: GuestDetails) => void; size?: 'xs' | 'sm' }) {
  return (
    <>
      <Group grow>
        <TextInput size={size} label={wp.i18n.__('Phone', 'calendarista-marina-lite')} value={value.guestPhone} onChange={(e) => onChange({ ...value, guestPhone: e.currentTarget.value })} />
        <TextInput size={size} label={wp.i18n.__('Vehicle registration', 'calendarista-marina-lite')} value={value.vehicleReg} onChange={(e) => onChange({ ...value, vehicleReg: e.currentTarget.value })} />
        <TextInput size={size} type="time" label={wp.i18n.__('Expected arrival time', 'calendarista-marina-lite')} value={value.arrivalTime} onChange={(e) => onChange({ ...value, arrivalTime: e.currentTarget.value })} />
      </Group>
      <Textarea size={size} label={wp.i18n.__('Special requests', 'calendarista-marina-lite')} autosize minRows={2} value={value.guestNotes} onChange={(e) => onChange({ ...value, guestNotes: e.currentTarget.value })} />
    </>
  );
}

// ── The boat ─────────────────────────────────────────────────────────────

interface BoatForm {
  name: string;
  registration: string;
  type: VesselRecord['type'];
  length: number | '';
  beam: number | '';
  draft: number | '';
}

const EMPTY_BOAT: BoatForm = { name: '', registration: '', type: '', length: '', beam: '', draft: '' };

function boatFormOf(vessel: VesselRecord | null): BoatForm {
  return vessel
    ? { name: vessel.name, registration: vessel.registration, type: vessel.type, length: vessel.length ?? '', beam: vessel.beam ?? '', draft: vessel.draft ?? '' }
    : EMPTY_BOAT;
}

/** As the API takes it. Every field is sent, so clearing one clears it. */
function boatPayload(boat: BoatForm) {
  return {
    vessel_name: boat.name,
    vessel_registration: boat.registration,
    vessel_type: boat.type,
    vessel_length: boat.length === '' ? 0 : boat.length,
    vessel_beam: boat.beam === '' ? 0 : boat.beam,
    vessel_draft: boat.draft === '' ? 0 : boat.draft,
  };
}

function BoatFields({ value, onChange, size }: { value: BoatForm; onChange: (next: BoatForm) => void; size?: 'xs' | 'sm' }) {
  const metres = (field: 'length' | 'beam' | 'draft', label: string) => (
    <LengthInput size={size} label={label} value={value[field]} onChange={(next) => onChange({ ...value, [field]: next })} />
  );
  return (
    <>
      <Group grow>
        <TextInput size={size} label={wp.i18n.__('Boat name', 'calendarista-marina-lite')} value={value.name} onChange={(e) => onChange({ ...value, name: e.currentTarget.value })} />
        <TextInput size={size} label={wp.i18n.__('Boat registration', 'calendarista-marina-lite')} value={value.registration} onChange={(e) => onChange({ ...value, registration: e.currentTarget.value })} />
        <Select
          size={size}
          label={wp.i18n.__('Boat type', 'calendarista-marina-lite')}
          value={value.type}
          onChange={(v) => onChange({ ...value, type: (v ?? '') as BoatForm['type'] })}
          data={[
            { value: '', label: wp.i18n.__('Not recorded', 'calendarista-marina-lite') },
            { value: 'sail', label: wp.i18n.__('Sailing boat', 'calendarista-marina-lite') },
            { value: 'motor', label: wp.i18n.__('Motor boat', 'calendarista-marina-lite') },
            { value: 'multihull', label: wp.i18n.__('Multihull', 'calendarista-marina-lite') },
          ]}
          allowDeselect={false}
        />
      </Group>
      <Group grow>
        {metres('length', wp.i18n.__('Length', 'calendarista-marina-lite'))}
        {metres('beam', wp.i18n.__('Beam', 'calendarista-marina-lite'))}
        {metres('draft', wp.i18n.__('Draft', 'calendarista-marina-lite'))}
      </Group>
    </>
  );
}

interface CreateForm {
  berthId: number;
  arrival: string;
  departure: string;
  adults: number;
  children: number;
  guestName: string;
  guestEmail: string;
  details: GuestDetails;
  boat: BoatForm;
  allowMisfit: boolean;
  extras: Record<number, number>; // extraId -> quantity
  manual: boolean;
  manualTotal: number;
}

function CreateModal({ opened, onClose, onCreated }: { opened: boolean; onClose: () => void; onCreated: () => void }) {
  const { propertyId, property } = useProperties();
  const currency = property?.currency ?? 'USD';
  const { data: berths } = useLoad(
    () => api.get<Berth[]>(`berths${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const { data: extras } = useLoad(
    () => api.get<Extra[]>(`extras${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );

  const [form, setForm] = useState<CreateForm>({
    berthId: 0,
    arrival: '',
    departure: '',
    adults: 2,
    children: 0,
    guestName: '',
    guestEmail: '',
    details: EMPTY_DETAILS,
    boat: EMPTY_BOAT,
    allowMisfit: false,
    extras: {},
    manual: false,
    manualTotal: 0,
  });
  const [quote, setQuote] = useState<Quote | null>(null);
  const [quoteError, setQuoteError] = useState('');
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const activeBerths = useMemo(() => (berths ?? []).filter((p) => p.status === 'active'), [berths]);
  const berth = activeBerths.find((p) => p.id === form.berthId) ?? null;
  const ready = form.berthId > 0 && form.arrival !== '' && form.departure !== '' && form.arrival < form.departure;

  // Only the extras offered on the chosen berth's type, each with its cap
  // for that type (null = no cap) — the server enforces the same rule.
  const offeredExtras = useMemo(
    () =>
      (extras ?? []).flatMap((extra) => {
        if (extra.berthTypes === null) return [{ extra, cap: null as number | null }];
        const row = berth ? extra.berthTypes.find((r) => r.berthTypeId === berth.berthTypeId) : undefined;
        return row ? [{ extra, cap: row.maxQuantity }] : [];
      }),
    [extras, berth],
  );

  const extrasPayload = useMemo(() => {
    const offered = new Set(offeredExtras.map((o) => o.extra.id));
    return Object.entries(form.extras)
      .filter(([id, quantity]) => quantity > 0 && offered.has(Number(id)))
      .map(([id, quantity]) => ({ id: Number(id), quantity }));
  }, [form.extras, offeredExtras]);

  // Live price preview: re-quote (debounced) whenever the inputs settle.
  useEffect(() => {
    if (!ready || form.manual || !berth) {
      setQuote(null);
      setQuoteError('');
      return;
    }
    const timer = window.setTimeout(() => {
      api
        .post<Quote>('quotes', {
          property_id: propertyId,
          berth_type_id: berth.berthTypeId,
          berth_id: berth.id,
          ...(form.boat.length !== '' && form.boat.length > 0 ? { vessel_length: form.boat.length } : {}),
          ...(form.boat.type !== '' ? { vessel_type: form.boat.type } : {}),
          arrival: form.arrival,
          departure: form.departure,
          adults: form.adults,
          children: form.children,
          extras: extrasPayload,
        })
        .then((result) => {
          setQuote(result);
          setQuoteError('');
        })
        .catch((e: unknown) => {
          setQuote(null);
          setQuoteError(messageOf(e));
        });
    }, 350);
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ready, form.manual, form.arrival, form.departure, form.adults, form.children, form.berthId, form.boat.length, form.boat.type, extrasPayload, propertyId]);

  const save = async () => {
    setSaving(true);
    setError('');
    try {
      await api.post('reservations', {
        property_id: propertyId,
        berth_id: form.berthId,
        arrival: form.arrival,
        departure: form.departure,
        adults: form.adults,
        children: form.children,
        guest_name: form.guestName,
        // format:'email' on the server rejects an empty string — omit instead.
        ...(form.guestEmail.trim() !== '' ? { guest_email: form.guestEmail.trim() } : {}),
        ...detailsPayload(form.details),
        ...boatPayload(form.boat),
        ...(form.allowMisfit ? { allow_misfit: true } : {}),
        ...(form.manual
          ? { total: form.manualTotal }
          : { quote: true, extras: extrasPayload }),
      });
      onCreated();
      onClose();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal opened={opened} onClose={onClose} title={wp.i18n.__('New reservation', 'calendarista-marina-lite')} size="lg">
      <Stack>
        <ErrorAlert message={error} />
        <Select
          label={wp.i18n.__('Berth', 'calendarista-marina-lite')}
          placeholder={wp.i18n.__('Choose…', 'calendarista-marina-lite')}
          value={form.berthId > 0 ? String(form.berthId) : null}
          onChange={(value) => setForm({ ...form, berthId: value ? Number(value) : 0 })}
          data={activeBerths.map((p) => ({ value: String(p.id), label: `${p.code} — ${p.typeName}` }))}
          searchable
        />
        <Group grow>
          <TextInput
            type="date"
            label={wp.i18n.__('Arrival', 'calendarista-marina-lite')}
            value={form.arrival}
            onChange={(e) => setForm({ ...form, arrival: e.currentTarget.value })}
          />
          <TextInput
            type="date"
            label={wp.i18n.__('Departure', 'calendarista-marina-lite')}
            value={form.departure}
            onChange={(e) => setForm({ ...form, departure: e.currentTarget.value })}
          />
        </Group>
        <Group grow>
          <NumberInput
            label={wp.i18n.__('Adults', 'calendarista-marina-lite')}
            value={form.adults}
            onChange={(value) => setForm({ ...form, adults: Math.max(1, Number(value) || 1) })}
            min={1}
          />
          <NumberInput
            label={wp.i18n.__('Children', 'calendarista-marina-lite')}
            value={form.children}
            onChange={(value) => setForm({ ...form, children: Math.max(0, Number(value) || 0) })}
            min={0}
          />
        </Group>
        <Group grow>
          <TextInput
            label={wp.i18n.__('Guest name', 'calendarista-marina-lite')}
            value={form.guestName}
            onChange={(e) => setForm({ ...form, guestName: e.currentTarget.value })}
          />
          <TextInput
            label={wp.i18n.__('Guest email', 'calendarista-marina-lite')}
            value={form.guestEmail}
            onChange={(e) => setForm({ ...form, guestEmail: e.currentTarget.value })}
          />
        </Group>
        <GuestDetailsFields value={form.details} onChange={(details) => setForm({ ...form, details })} />
        <Divider label={wp.i18n.__('Boat', 'calendarista-marina-lite')} />
        <BoatFields value={form.boat} onChange={(boat) => setForm({ ...form, boat })} />
        <Checkbox
          label={wp.i18n.__('Book even if the boat is larger than the berth’s limits', 'calendarista-marina-lite')}
          checked={form.allowMisfit}
          onChange={(e) => setForm({ ...form, allowMisfit: e.currentTarget.checked })}
        />

        {!form.manual && offeredExtras.length > 0 && (
          <>
            <Divider label={wp.i18n.__('Extras', 'calendarista-marina-lite')} />
            {offeredExtras.map(({ extra, cap }) => (
              <Group key={extra.id} justify="space-between">
                <Text size="sm">
                  {extra.name}{' '}
                  <Text span c="dimmed">
                    ({money(extra.price, currency)})
                  </Text>
                </Text>
                {extra.pricingMode === 'per_person' || extra.pricingMode === 'per_person_night' ? (
                  <Checkbox
                    checked={(form.extras[extra.id] ?? 0) > 0}
                    onChange={(e) =>
                      setForm({ ...form, extras: { ...form.extras, [extra.id]: e.currentTarget.checked ? 1 : 0 } })
                    }
                  />
                ) : (
                  <NumberInput
                    w={90}
                    size="xs"
                    min={0}
                    max={cap ?? extra.stock ?? undefined}
                    value={form.extras[extra.id] ?? 0}
                    onChange={(value) =>
                      setForm({ ...form, extras: { ...form.extras, [extra.id]: Math.max(0, Number(value) || 0) } })
                    }
                  />
                )}
              </Group>
            ))}
          </>
        )}

        <Checkbox
          label={wp.i18n.__('Set the price manually (skips rate plans and stay rules)', 'calendarista-marina-lite')}
          checked={form.manual}
          onChange={(e) => setForm({ ...form, manual: e.currentTarget.checked })}
        />
        {form.manual && (
          <NumberInput
            label={wp.i18n.__('Total', 'calendarista-marina-lite')}
            value={form.manualTotal}
            onChange={(value) => setForm({ ...form, manualTotal: Math.max(0, Number(value) || 0) })}
            min={0}
            decimalScale={2}
          />
        )}

        {!form.manual && ready && (
          <Card withBorder padding="sm">
            {quoteError !== '' ? (
              <Text c="red" size="sm">
                {quoteError}
              </Text>
            ) : quote ? (
              <Stack gap={4}>
                <Group justify="space-between">
                  <Text size="sm">{sprintf(wp.i18n.__('%d nights lodging', 'calendarista-marina-lite'), quote.nights)}</Text>
                  <Text size="sm">{money(quote.lodging_total, quote.currency)}</Text>
                </Group>
                {quote.extras_total !== 0 && (
                  <Group justify="space-between">
                    <Text size="sm">{wp.i18n.__('Extras', 'calendarista-marina-lite')}</Text>
                    <Text size="sm">{money(quote.extras_total, quote.currency)}</Text>
                  </Group>
                )}
                {quote.tax && (
                  <Group justify="space-between">
                    <Text size="sm">
                      {wp.i18n.__('Tax', 'calendarista-marina-lite')} ({quote.tax.rate}%)
                    </Text>
                    <Text size="sm">{money(quote.tax.amount, quote.currency)}</Text>
                  </Group>
                )}
                <Group justify="space-between">
                  <Text fw={700}>{wp.i18n.__('Total', 'calendarista-marina-lite')}</Text>
                  <Text fw={700}>{money(quote.total, quote.currency)}</Text>
                </Group>
              </Stack>
            ) : (
              <Loader size="xs" />
            )}
          </Card>
        )}

        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
          </Button>
          <Button onClick={save} loading={saving} disabled={!ready || (!form.manual && quote === null)}>
            {wp.i18n.__('Book', 'calendarista-marina-lite')}
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

interface ReservationDetail {
  id: number;
  ref: string;
  status: string;
  arrival: string;
  departure: string;
  adults: number;
  children: number;
  currency: string;
  total: number;
  balance: number;
  guestName: string;
  guestEmail: string;
  guestPhone: string;
  vehicleReg: string;
  arrivalTime: string;
  guestNotes: string;
  termsAcceptedAt: string;
  vessel: VesselRecord | null;
  netPaid: number;
  items: Array<{ id: number; berthId: number; code: string; arrival: string; departure: string; provisional: boolean }>;
}

function EditModal({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const { propertyId } = useProperties();
  const berthLabel = useBerthLabel();
  const { data: detail } = useLoad(() => api.get<ReservationDetail>(`reservations/${id}`), [id]);
  const { data: berths } = useLoad(
    () => api.get<Berth[]>(`berths${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const [items, setItems] = useState<Array<{ id: number; berthId: number; arrival: string; departure: string; provisional: boolean; keep: boolean }>>([]);
  const [adults, setAdults] = useState(1);
  const [children, setChildren] = useState(0);
  const [guestName, setGuestName] = useState('');
  const [guestEmail, setGuestEmail] = useState('');
  const [boat, setBoat] = useState<BoatForm>(EMPTY_BOAT);
  const [details, setDetails] = useState<GuestDetails>(EMPTY_DETAILS);
  const [total, setTotal] = useState(0);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!detail) return;
    setItems(detail.items.map((item) => ({ id: item.id, berthId: item.berthId, arrival: item.arrival, departure: item.departure, provisional: item.provisional, keep: false })));
    setAdults(detail.adults);
    setChildren(detail.children);
    setGuestName(detail.guestName);
    setGuestEmail(detail.guestEmail);
    setBoat(boatFormOf(detail.vessel));
    setDetails({ guestPhone: detail.guestPhone, vehicleReg: detail.vehicleReg, arrivalTime: detail.arrivalTime, guestNotes: detail.guestNotes });
    setTotal(detail.total);
  }, [detail]);

  const [allowMisfit, setAllowMisfit] = useState(false);
  // What re-pricing for a changed boat did to the total: a note for staff.
  const [repriceNote, setRepriceNote] = useState('');

  const activeBerths = useMemo(() => (berths ?? []).filter((p) => p.status === 'active'), [berths]);

  /*
   * A boat of a different length or type is a different price on a per-length
   * or banded tariff. The total moves by the DIFFERENCE between the tariff for
   * the old boat and for the new one, so extras and any amount staff agreed by
   * hand stay as they were. Staff can still type over the result.
   */
  const boatLength = boat.length === '' ? 0 : boat.length;
  const wasLength = detail?.vessel?.length ?? 0;
  const wasType = detail?.vessel?.type ?? '';
  useEffect(() => {
    if (!detail || !berths) return;
    if (boatLength === wasLength && boat.type === wasType) {
      setRepriceNote((note) => {
        if (note !== '') setTotal(detail.total);
        return '';
      });
      return;
    }
    let cancelled = false;
    const priceWith = (length: number, type: string) =>
      Promise.all(
        items.map((item) =>
          api
            .post<Quote>('quotes', {
              property_id: propertyId,
              berth_type_id: berths.find((b) => b.id === item.berthId)?.berthTypeId,
              berth_id: item.berthId,
              arrival: item.arrival,
              departure: item.departure,
              adults,
              children,
              ...(length > 0 ? { vessel_length: length } : {}),
              ...(type !== '' ? { vessel_type: type } : {}),
            })
            .then((quote) => quote.total),
        ),
      ).then((totals) => totals.reduce((sum, value) => sum + value, 0));
    const timer = window.setTimeout(() => {
      Promise.all([priceWith(wasLength, wasType), priceWith(boatLength, boat.type)])
        .then(([before, after]) => {
          if (cancelled) return;
          const delta = Math.round((after - before) * 100) / 100;
          setTotal(Math.round((detail.total + delta) * 100) / 100);
          setRepriceNote(
            delta === 0
              ? ''
              : sprintf(
                  /* translators: %s: a signed amount of money, e.g. "+12.00 EUR". */
                  wp.i18n.__('Total changed by %s for this boat. Type over it to charge something else.', 'calendarista-marina-lite'),
                  `${delta > 0 ? '+' : '−'}${money(Math.abs(delta), detail.currency)}`,
                ),
          );
        })
        .catch(() => {
          if (cancelled) return;
          setTotal(detail.total);
          setRepriceNote(wp.i18n.__('The price for this boat could not be worked out; set the total by hand if it should change.', 'calendarista-marina-lite'));
        });
    }, 400);
    return () => {
      cancelled = true;
      window.clearTimeout(timer);
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [detail, berths, boatLength, boat.type, items, adults, children]);

  const save = async () => {
    if (!detail) return;
    setSaving(true);
    setError('');
    try {
      await api.put(`reservations/${id}`, {
        // Changing the berth confirms it too (server side); "keep" confirms
        // a provisional one without moving the guest.
        items: items.map((item) => ({ id: item.id, berth_id: item.berthId, arrival: item.arrival, departure: item.departure, ...(item.keep ? { assignment: 'fixed' } : {}) })),
        adults,
        children,
        guest_name: guestName,
        guest_email: guestEmail,
        ...detailsPayload(details),
        ...boatPayload(boat),
        ...(allowMisfit ? { allow_misfit: true } : {}),
        ...(total !== detail.total ? { total } : {}),
      });
      onSaved();
      onClose();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal opened onClose={onClose} title={detail ? sprintf(wp.i18n.__('Edit %s', 'calendarista-marina-lite'), detail.ref) : '…'} size="lg">
      {!detail ? (
        <Loader />
      ) : (
        <Stack gap="sm">
          <ErrorAlert message={error} />
          {items.map((item, index) => (
            <Group key={item.id} gap="xs" align="flex-end" wrap="wrap">
              <Select
                size="xs"
                label={berthLabel}
                w={140}
                value={String(item.berthId)}
                onChange={(value) =>
                  value && setItems((prev) => prev.map((it, i) => (i === index ? { ...it, berthId: Number(value) } : it)))
                }
                data={activeBerths.map((p) => ({ value: String(p.id), label: p.code }))}
                allowDeselect={false}
                searchable
              />
              <TextInput
                size="xs"
                type="date"
                label={wp.i18n.__('Arrival', 'calendarista-marina-lite')}
                w={150}
                value={item.arrival}
                onChange={(e) => {
                  const value = e.currentTarget.value;
                  setItems((prev) => prev.map((it, i) => (i === index ? { ...it, arrival: value } : it)));
                }}
              />
              <TextInput
                size="xs"
                type="date"
                label={wp.i18n.__('Departure', 'calendarista-marina-lite')}
                w={150}
                value={item.departure}
                onChange={(e) => {
                  const value = e.currentTarget.value;
                  setItems((prev) => prev.map((it, i) => (i === index ? { ...it, departure: value } : it)));
                }}
              />
              {item.provisional && (
                <Checkbox
                  size="xs"
                  mb={6}
                  label={wp.i18n.__('Keep this berth (confirm it)', 'calendarista-marina-lite')}
                  description={wp.i18n.__('Booked by type: the berth was assigned automatically. Change it above, or confirm it.', 'calendarista-marina-lite')}
                  checked={item.keep}
                  onChange={(e) => {
                    const keep = e.currentTarget.checked;
                    setItems((prev) => prev.map((it, i) => (i === index ? { ...it, keep } : it)));
                  }}
                />
              )}
            </Group>
          ))}
          <Group gap="xs" align="flex-end" wrap="wrap">
            <NumberInput size="xs" label={wp.i18n.__('Adults', 'calendarista-marina-lite')} w={90} min={1} value={adults} onChange={(v) => setAdults(Number(v) || 1)} />
            <NumberInput size="xs" label={wp.i18n.__('Children', 'calendarista-marina-lite')} w={90} min={0} value={children} onChange={(v) => setChildren(Number(v) || 0)} />
            <TextInput size="xs" label={wp.i18n.__('Guest name', 'calendarista-marina-lite')} w={180} value={guestName} onChange={(e) => setGuestName(e.currentTarget.value)} />
            <TextInput size="xs" label={wp.i18n.__('Guest email', 'calendarista-marina-lite')} w={200} value={guestEmail} onChange={(e) => setGuestEmail(e.currentTarget.value)} />
            <NumberInput
              size="xs"
              label={sprintf(wp.i18n.__('Total (%s)', 'calendarista-marina-lite'), detail.currency)}
              description={wp.i18n.__('Changing it keeps what was paid and recomputes the balance.', 'calendarista-marina-lite')}
              w={190}
              min={0}
              decimalScale={2}
              value={total}
              onChange={(v) => setTotal(Number(v) || 0)}
            />
          </Group>
          <GuestDetailsFields size="xs" value={details} onChange={setDetails} />
          <BoatFields size="xs" value={boat} onChange={setBoat} />
          {repriceNote !== '' && (
            <Text size="xs" c="orange">
              {repriceNote}
            </Text>
          )}
          <Checkbox
            size="xs"
            label={wp.i18n.__('Save even if the boat is larger than the berth’s limits', 'calendarista-marina-lite')}
            description={wp.i18n.__('Without this, a boat that is too long, wide or deep for its berth is refused.', 'calendarista-marina-lite')}
            checked={allowMisfit}
            onChange={(e) => setAllowMisfit(e.currentTarget.checked)}
          />
          {detail.termsAcceptedAt && (
            <Text size="xs" c="dimmed">
              {sprintf(wp.i18n.__('Terms accepted at checkout on %s (UTC).', 'calendarista-marina-lite'), detail.termsAcceptedAt)}
            </Text>
          )}
          <Text size="xs" c="dimmed">
            {wp.i18n.__('Date and berth changes re-check availability with the same double-booking protection as new bookings. Prices are not recalculated automatically.', 'calendarista-marina-lite')}
          </Text>
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
            </Button>
            <Button onClick={() => void save()} loading={saving}>
              {wp.i18n.__('Save changes', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

function PaymentModal({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const { data: detail } = useLoad(() => api.get<ReservationDetail>(`reservations/${id}`), [id]);
  const [amount, setAmount] = useState(0);
  const [method, setMethod] = useState('cash');
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (detail) setAmount(detail.balance);
  }, [detail]);

  const save = async () => {
    setSaving(true);
    setError('');
    try {
      await api.post(`reservations/${id}/payment`, { amount, method });
      onSaved();
      onClose();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal opened onClose={onClose} title={detail ? sprintf(wp.i18n.__('Take payment — %s', 'calendarista-marina-lite'), detail.ref) : '…'}>
      {!detail ? (
        <Loader />
      ) : (
        <Stack gap="sm">
          <ErrorAlert message={error} />
          <Text size="sm">
            {wp.i18n.__('Open balance:', 'calendarista-marina-lite')} <b>{money(detail.balance, detail.currency)}</b>
          </Text>
          <Group gap="xs" align="flex-end">
            <NumberInput label={sprintf(wp.i18n.__('Amount (%s)', 'calendarista-marina-lite'), detail.currency)} w={170} min={0} decimalScale={2} value={amount} onChange={(v) => setAmount(Number(v) || 0)} />
            <Select
              label={wp.i18n.__('Method', 'calendarista-marina-lite')}
              w={160}
              value={method}
              onChange={(value) => setMethod(value ?? 'cash')}
              data={[
                { value: 'cash', label: wp.i18n.__('Cash', 'calendarista-marina-lite') },
                { value: 'card_terminal', label: wp.i18n.__('Card terminal', 'calendarista-marina-lite') },
                { value: 'bank_transfer', label: wp.i18n.__('Bank transfer', 'calendarista-marina-lite') },
              ]}
              allowDeselect={false}
            />
          </Group>
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
            </Button>
            <Button onClick={() => void save()} loading={saving} disabled={amount <= 0}>
              {wp.i18n.__('Record payment', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

function RefundModal({ id, onClose, onSaved }: { id: number; onClose: () => void; onSaved: () => void }) {
  const { data: detail } = useLoad(() => api.get<ReservationDetail>(`reservations/${id}`), [id]);
  const [amount, setAmount] = useState(0);
  const [note, setNote] = useState('');
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (detail) setAmount(detail.netPaid);
  }, [detail]);

  const save = async () => {
    setSaving(true);
    setError('');
    try {
      await api.post(`reservations/${id}/refund`, { amount, note });
      onSaved();
      onClose();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  let refundNote = wp.i18n.__('This records the refund you hand back at the desk.', 'calendarista-marina-lite');

  return (
    <Modal opened onClose={onClose} title={detail ? sprintf(wp.i18n.__('Refund — %s', 'calendarista-marina-lite'), detail.ref) : '…'}>
      {!detail ? (
        <Loader />
      ) : (
        <Stack gap="sm">
          <ErrorAlert message={error} />
          <Text size="sm">
            {wp.i18n.__('Refundable:', 'calendarista-marina-lite')} <b>{money(detail.netPaid, detail.currency)}</b>
          </Text>
          <Text size="xs" c="dimmed">
            {refundNote}
          </Text>
          <NumberInput label={sprintf(wp.i18n.__('Amount (%s)', 'calendarista-marina-lite'), detail.currency)} w={170} min={0} decimalScale={2} value={amount} onChange={(v) => setAmount(Number(v) || 0)} />
          <TextInput label={wp.i18n.__('Note', 'calendarista-marina-lite')} placeholder={wp.i18n.__('Early departure…', 'calendarista-marina-lite')} value={note} onChange={(e) => setNote(e.currentTarget.value)} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>
              {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
            </Button>
            <Button color="red" onClick={() => void save()} loading={saving} disabled={amount <= 0 || amount > detail.netPaid}>
              {wp.i18n.__('Refund', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

export default function Reservations() {
  const { propertyId } = useProperties();
  const unit = useLengthUnit();
  const berthLabel = useBerthLabel();
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState<string>('');
  // "#/reservations/MR-ABC123" (a link from another app) opens the list searched for that booking.
  const [search, setSearch] = useState(() => {
    try {
      return decodeURIComponent(window.location.hash.replace(/^#\/?/, '').split('/')[1] ?? '');
    } catch {
      return '';
    }
  });
  const [creating, setCreating] = useState(false);
  const [editing, setEditing] = useState<number | null>(null);
  const [paying, setPaying] = useState<number | null>(null);
  const [refunding, setRefunding] = useState<number | null>(null);
  const [error, setError] = useState('');

  const { data, error: loadError, loading, reload } = useLoad(
    () =>
      api.get<ReservationPage>(
        `reservations${qs({
          property_id: propertyId || undefined,
          status: status || undefined,
          search: search || undefined,
          page,
          per_page: PER_PAGE,
        })}`,
      ),
    [propertyId, status, search, page],
  );

  const cancel = async (id: number, ref: string) => {
    if (!window.confirm(sprintf(wp.i18n.__('Cancel %s and release its nights?', 'calendarista-marina-lite'), ref))) return;
    setError('');
    try {
      await api.del(`reservations/${id}`);
      reload();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  const setReservationStatus = async (id: number, action: string) => {
    setError('');
    try {
      await api.post(`reservations/${id}/status`, { action });
      reload();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  const totalPages = data ? Math.max(1, Math.ceil(data.total / PER_PAGE)) : 1;

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>{wp.i18n.__('Reservations', 'calendarista-marina-lite')}</Title>
        <Button onClick={() => setCreating(true)} disabled={propertyId === 0}>
          {wp.i18n.__('New reservation', 'calendarista-marina-lite')}
        </Button>
      </Group>
      <Group>
        <TextInput
          placeholder={wp.i18n.__('Search ref or guest…', 'calendarista-marina-lite')}
          value={search}
          onChange={(e) => {
            setSearch(e.currentTarget.value);
            setPage(1);
          }}
          w={240}
        />
        <Select
          placeholder={wp.i18n.__('Any status', 'calendarista-marina-lite')}
          value={status || null}
          onChange={(value) => {
            setStatus(value ?? '');
            setPage(1);
          }}
          data={[
            { value: 'pending', label: wp.i18n.__('Pending', 'calendarista-marina-lite') },
            { value: 'confirmed', label: wp.i18n.__('Confirmed', 'calendarista-marina-lite') },
            { value: 'checked_in', label: wp.i18n.__('Checked in', 'calendarista-marina-lite') },
            { value: 'checked_out', label: wp.i18n.__('Checked out', 'calendarista-marina-lite') },
            { value: 'cancelled', label: wp.i18n.__('Cancelled', 'calendarista-marina-lite') },
            { value: 'provisional', label: wp.i18n.__('Needs a berth confirmed', 'calendarista-marina-lite') },
          ]}
          clearable
          w={220}
        />
      </Group>
      <ErrorAlert message={error || loadError} />
      {loading && !data ? (
        <Loader />
      ) : (
        <>
          <Table.ScrollContainer minWidth={860}>
        <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>{wp.i18n.__('Ref', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Guest', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{berthLabel}</Table.Th>
                <Table.Th>{wp.i18n.__('Stay', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Party', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Total', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Balance', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th>{wp.i18n.__('Status', 'calendarista-marina-lite')}</Table.Th>
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {(data?.items ?? []).map((r) => (
                <Table.Tr key={r.id}>
                  <Table.Td fw={600}>{r.ref}</Table.Td>
                  <Table.Td>
                    {r.guestName || '—'}
                    {r.guestEmail && (
                      <Text size="xs" c="dimmed">
                        {r.guestEmail}
                      </Text>
                    )}
                    {r.vessel && (r.vessel.name || r.vessel.length) && (
                      <Text size="xs" c="dimmed">
                        {[r.vessel.name, r.vessel.registration, r.vessel.length && formatLength(r.vessel.length, unit)].filter(Boolean).join(' · ')}
                      </Text>
                    )}
                    {(r.guestPhone || r.vehicleReg || r.arrivalTime) && (
                      <Text size="xs" c="dimmed">
                        {[r.guestPhone, r.vehicleReg, r.arrivalTime && sprintf(wp.i18n.__('arrives ~%s', 'calendarista-marina-lite'), r.arrivalTime)].filter(Boolean).join(' · ')}
                      </Text>
                    )}
                    {r.guestNotes && (
                      <Text size="xs" c="dimmed" fs="italic" lineClamp={2} title={r.guestNotes}>
                        “{r.guestNotes}”
                      </Text>
                    )}
                  </Table.Td>
                  <Table.Td>
                    {r.berthCodes || '—'}
                    {r.provisional && (
                      <Text size="xs" c="orange" title={wp.i18n.__('Booked by type: the berth is provisional until you confirm or change it (Edit).', 'calendarista-marina-lite')}>
                        {wp.i18n.__('provisional', 'calendarista-marina-lite')}
                      </Text>
                    )}
                  </Table.Td>
                  <Table.Td>
                    {r.arrival} → {r.departure}
                  </Table.Td>
                  <Table.Td>{r.adults + r.children}</Table.Td>
                  <Table.Td>{money(r.total, r.currency)}</Table.Td>
                  <Table.Td>{r.balance > 0 ? money(r.balance, r.currency) : '—'}</Table.Td>
                  <Table.Td>
                    <StatusBadge status={r.status} />
                  </Table.Td>
                  <Table.Td>
                    <Group gap={4} wrap="nowrap" justify="flex-end">
                      {r.status === 'confirmed' && (
                        <Button size="compact-xs" variant="light" leftSection={<IconLogin2 size={14} />} onClick={() => void setReservationStatus(r.id, 'check_in')}>
                          {wp.i18n.__('Check in', 'calendarista-marina-lite')}
                        </Button>
                      )}
                      {r.status === 'checked_in' && (
                        <Button size="compact-xs" variant="light" color="orange" leftSection={<IconLogout2 size={14} />} onClick={() => void setReservationStatus(r.id, 'check_out')}>
                          {wp.i18n.__('Check out', 'calendarista-marina-lite')}
                        </Button>
                      )}
                      <Menu position="bottom-end" withinPortal>
                        <Menu.Target>
                          <ActionIcon variant="subtle" color="gray" aria-label={wp.i18n.__('More actions', 'calendarista-marina-lite')}>
                            <IconDotsVertical size={16} />
                          </ActionIcon>
                        </Menu.Target>
                        <Menu.Dropdown>
                          {['pending', 'confirmed', 'checked_in'].includes(r.status) && (
                            <Menu.Item leftSection={<IconPencil size={14} />} onClick={() => setEditing(r.id)}>
                              {wp.i18n.__('Edit stay…', 'calendarista-marina-lite')}
                            </Menu.Item>
                          )}
                          {r.status === 'checked_in' && (
                            <Menu.Item leftSection={<IconArrowBackUp size={14} />} onClick={() => void setReservationStatus(r.id, 'undo_check_in')}>
                              {wp.i18n.__('Undo check-in', 'calendarista-marina-lite')}
                            </Menu.Item>
                          )}
                          {r.status !== 'cancelled' && r.balance > 0 && (
                            <Menu.Item leftSection={<IconCash size={14} />} onClick={() => setPaying(r.id)}>
                              {wp.i18n.__('Take payment…', 'calendarista-marina-lite')}
                            </Menu.Item>
                          )}
                          <Menu.Item leftSection={<IconReceiptRefund size={14} />} onClick={() => setRefunding(r.id)}>
                            {wp.i18n.__('Refund…', 'calendarista-marina-lite')}
                          </Menu.Item>
                          {r.status !== 'cancelled' && (
                            <>
                              <Menu.Divider />
                              <Menu.Item color="red" leftSection={<IconX size={14} />} onClick={() => void cancel(r.id, r.ref)}>
                                {wp.i18n.__('Cancel reservation', 'calendarista-marina-lite')}
                              </Menu.Item>
                            </>
                          )}
                        </Menu.Dropdown>
                      </Menu>
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
          {totalPages > 1 && <Pagination value={page} onChange={setPage} total={totalPages} />}
        </>
      )}

      {creating && <CreateModal opened={creating} onClose={() => setCreating(false)} onCreated={reload} />}
      {editing !== null && <EditModal id={editing} onClose={() => setEditing(null)} onSaved={reload} />}
      {paying !== null && <PaymentModal id={paying} onClose={() => setPaying(null)} onSaved={reload} />}
      {refunding !== null && <RefundModal id={refunding} onClose={() => setRefunding(null)} onSaved={reload} />}
    </Stack>
  );
}
