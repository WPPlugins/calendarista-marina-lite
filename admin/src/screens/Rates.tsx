import { useState } from 'react';
import {
  Button,
  Card,
  Divider,
  Group,
  Loader,
  Modal,
  MultiSelect,
  NumberInput,
  Select,
  Stack,
  Switch,
  Table,
  Text,
  TextInput,
  Title,
} from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api, qs } from '../api';
import type { LosTier, BerthType, RatePlan, RateRule } from '../types';
import { dayOptions, ErrorAlert, formatDays, messageOf, money, useLoad, NoPropertyYet } from '../ui';
import { useProperties } from '../App';
import { formatLength, LengthInput, useLengthUnit } from '../units';

/**
 * Rate plans with their per-night rules (the seasons) and LOS tiers — the
 * whole admin surface of the quote engine on one screen, so an operator
 * prices a berth type without hunting through tabs.
 */

// ── Plan form ────────────────────────────────────────────────────────────

interface PlanForm {
  id: number;
  name: string;
  berthTypeId: number;
  pricingBasis: 'flat' | 'per_length';
  chargeBerthLength: boolean;
  minLength: number | '';
  multihullPct: number | '';
}

function PlanModal({
  form,
  setForm,
  types,
  onSaved,
}: {
  form: PlanForm | null;
  setForm: (f: PlanForm | null) => void;
  types: BerthType[];
  onSaved: () => void;
}) {
  const { propertyId } = useProperties();
  const unit = useLengthUnit();
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const save = async () => {
    if (!form) return;
    setSaving(true);
    setError('');
    const payload: Record<string, unknown> = {
      property_id: propertyId,
      berth_type_id: form.berthTypeId,
      name: form.name,
      pricingBasis: form.pricingBasis,
      chargeBerthLength: form.chargeBerthLength,
      minLength: form.minLength === '' ? null : form.minLength,
      multihullPct: form.multihullPct === '' ? null : form.multihullPct,
    };
    try {
      if (form.id > 0) {
        await api.put(`rate-plans/${form.id}`, payload);
      } else {
        await api.post('rate-plans', payload);
      }
      setForm(null);
      onSaved();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      opened={form !== null}
      onClose={() => setForm(null)}
      title={form && form.id > 0 ? wp.i18n.__('Edit rate plan', 'calendarista-marina-lite') : wp.i18n.__('Add rate plan', 'calendarista-marina-lite')}
    >
      {form && (
        <Stack>
          <ErrorAlert message={error} />
          <TextInput
            label={wp.i18n.__('Name', 'calendarista-marina-lite')}
            placeholder={wp.i18n.__('Standard', 'calendarista-marina-lite')}
            value={form.name}
            onChange={(e) => setForm({ ...form, name: e.currentTarget.value })}
            required
          />
          <Select
            label={wp.i18n.__('Berth type', 'calendarista-marina-lite')}
            value={String(form.berthTypeId)}
            onChange={(value) => value && setForm({ ...form, berthTypeId: Number(value) })}
            data={types.map((t) => ({ value: String(t.id), label: t.name }))}
            allowDeselect={false}
          />
          <Divider label={wp.i18n.__('Boat length', 'calendarista-marina-lite')} />
          <Select
            label={wp.i18n.__('Prices are', 'calendarista-marina-lite')}
            description={wp.i18n.__('A price per night for the berth, or a price per metre or foot of boat length per night. Each seasonal rate below is read this way.', 'calendarista-marina-lite')}
            value={form.pricingBasis}
            onChange={(value) => setForm({ ...form, pricingBasis: value === 'per_length' ? 'per_length' : 'flat' })}
            data={[
              { value: 'flat', label: wp.i18n.__('Per night', 'calendarista-marina-lite') },
              { value: 'per_length', label: unit === 'ft' ? wp.i18n.__('Per foot, per night', 'calendarista-marina-lite') : wp.i18n.__('Per metre, per night', 'calendarista-marina-lite') },
            ]}
            allowDeselect={false}
          />
          <Switch
            label={wp.i18n.__('Charge the berth length when it is longer than the boat', 'calendarista-marina-lite')}
            description={wp.i18n.__('The usual tariff rule: a boat in a longer berth pays for the berth. Uses each berth’s maximum boat length. Not applied to a berth type guests book without choosing the berth: there they pay for their boat.', 'calendarista-marina-lite')}
            checked={form.chargeBerthLength}
            onChange={(e) => setForm({ ...form, chargeBerthLength: e.currentTarget.checked })}
          />
          <Group grow>
            <LengthInput
              label={wp.i18n.__('Minimum charged length', 'calendarista-marina-lite')}
              description={wp.i18n.__('Shorter boats pay for this length. Empty = no minimum.', 'calendarista-marina-lite')}
              value={form.minLength}
              onChange={(metres) => setForm({ ...form, minLength: metres })}
            />
            <NumberInput
              label={wp.i18n.__('Multihull surcharge (%)', 'calendarista-marina-lite')}
              description={wp.i18n.__('Added to the berthing price for catamarans and trimarans. Empty = none.', 'calendarista-marina-lite')}
              value={form.multihullPct}
              onChange={(value) => setForm({ ...form, multihullPct: value === '' ? '' : Number(value) || 0 })}
              min={0}
              decimalScale={2}
            />
          </Group>
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setForm(null)}>
              {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
            </Button>
            <Button onClick={save} loading={saving} disabled={form.name.trim() === '' || form.berthTypeId === 0}>
              {wp.i18n.__('Save', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

// ── Rule form ────────────────────────────────────────────────────────────

interface RuleForm {
  id: number;
  dateFrom: string;
  dateTo: string;
  days: string[];
  arrivalDays: string[];
  minStay: number | '';
  maxStay: number | '';
  price: number;
  extraAdult: number;
  extraChild: number;
  priority: number;
  lengthFrom: number | '';
  lengthTo: number | '';
}

function RuleModal({
  planId,
  perLength,
  form,
  setForm,
  onSaved,
}: {
  planId: number;
  perLength: boolean;
  form: RuleForm | null;
  setForm: (f: RuleForm | null) => void;
  onSaved: () => void;
}) {
  const unit = useLengthUnit();
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);

  const save = async () => {
    if (!form) return;
    setSaving(true);
    setError('');
    const payload = {
      dateFrom: form.dateFrom,
      dateTo: form.dateTo,
      days: form.days.map(Number),
      arrivalDays: form.arrivalDays.map(Number),
      minStay: form.minStay === '' ? null : form.minStay,
      maxStay: form.maxStay === '' ? null : form.maxStay,
      price: form.price,
      extraAdult: form.extraAdult,
      extraChild: form.extraChild,
      priority: form.priority,
      lengthFrom: form.lengthFrom === '' ? null : form.lengthFrom,
      lengthTo: form.lengthTo === '' ? null : form.lengthTo,
    };
    try {
      if (form.id > 0) {
        await api.put(`rate-plans/${planId}/rules/${form.id}`, payload);
      } else {
        await api.post(`rate-plans/${planId}/rules`, payload);
      }
      setForm(null);
      onSaved();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      opened={form !== null}
      onClose={() => setForm(null)}
      title={form && form.id > 0 ? wp.i18n.__('Edit rate rule', 'calendarista-marina-lite') : wp.i18n.__('Add rate rule', 'calendarista-marina-lite')}
      size="lg"
    >
      {form && (
        <Stack>
          <ErrorAlert message={error} />
          <Group grow>
            <TextInput
              type="date"
              label={wp.i18n.__('From', 'calendarista-marina-lite')}
              description={wp.i18n.__('First night this price applies to.', 'calendarista-marina-lite')}
              value={form.dateFrom}
              onChange={(e) => setForm({ ...form, dateFrom: e.currentTarget.value })}
              required
            />
            <TextInput
              type="date"
              label={wp.i18n.__('To (inclusive)', 'calendarista-marina-lite')}
              description={wp.i18n.__('Last night this price applies to.', 'calendarista-marina-lite')}
              value={form.dateTo}
              onChange={(e) => setForm({ ...form, dateTo: e.currentTarget.value })}
              required
            />
          </Group>
          <Group grow>
            <NumberInput
              label={perLength ? (unit === 'ft' ? wp.i18n.__('Price per foot, per night', 'calendarista-marina-lite') : wp.i18n.__('Price per metre, per night', 'calendarista-marina-lite')) : wp.i18n.__('Nightly price', 'calendarista-marina-lite')}
              description={perLength ? wp.i18n.__('Multiplied by the charged length of the boat.', 'calendarista-marina-lite') : wp.i18n.__('For the berth with its included guests.', 'calendarista-marina-lite')}
              value={form.price}
              onChange={(value) => setForm({ ...form, price: Number(value) || 0 })}
              min={0}
              decimalScale={2}
              required
            />
            <NumberInput
              label={wp.i18n.__('Priority', 'calendarista-marina-lite')}
              description={wp.i18n.__('When rules overlap, the higher priority wins — give seasons a higher number than your all-year rule.', 'calendarista-marina-lite')}
              value={form.priority}
              onChange={(value) => setForm({ ...form, priority: Number(value) || 0 })}
            />
          </Group>
          <Group grow>
            <NumberInput
              label={wp.i18n.__('Extra adult / night', 'calendarista-marina-lite')}
              description={wp.i18n.__('Charged for each adult above the type’s included guests.', 'calendarista-marina-lite')}
              value={form.extraAdult}
              onChange={(value) => setForm({ ...form, extraAdult: Number(value) || 0 })}
              min={0}
              decimalScale={2}
            />
            <NumberInput
              label={wp.i18n.__('Extra child / night', 'calendarista-marina-lite')}
              description={wp.i18n.__('Charged for each child above the included guests.', 'calendarista-marina-lite')}
              value={form.extraChild}
              onChange={(value) => setForm({ ...form, extraChild: Number(value) || 0 })}
              min={0}
              decimalScale={2}
            />
          </Group>
          <Group grow>
            <LengthInput
              label={wp.i18n.__('Boats longer than', 'calendarista-marina-lite')}
              description={wp.i18n.__('Optional length band. Empty = from the smallest boat.', 'calendarista-marina-lite')}
              value={form.lengthFrom}
              onChange={(metres) => setForm({ ...form, lengthFrom: metres })}
            />
            <LengthInput
              label={wp.i18n.__('Up to and including', 'calendarista-marina-lite')}
              description={wp.i18n.__('Empty = no upper limit. Leave both empty for a price that applies to every boat.', 'calendarista-marina-lite')}
              value={form.lengthTo}
              onChange={(metres) => setForm({ ...form, lengthTo: metres })}
            />
          </Group>
          <MultiSelect
            label={wp.i18n.__('Applies on days', 'calendarista-marina-lite')}
            description={wp.i18n.__('Nights of the week this price is for — e.g. only Friday and Saturday for a weekend price. Empty = every night.', 'calendarista-marina-lite')}
            value={form.days}
            onChange={(value) => setForm({ ...form, days: value })}
            data={dayOptions()}
          />
          <MultiSelect
            label={wp.i18n.__('Arrival days', 'calendarista-marina-lite')}
            description={wp.i18n.__('Weekdays guests may arrive on during these dates, e.g. Saturday only. Empty = any day.', 'calendarista-marina-lite')}
            value={form.arrivalDays}
            onChange={(value) => setForm({ ...form, arrivalDays: value })}
            data={dayOptions()}
          />
          <Group grow>
            <NumberInput
              label={wp.i18n.__('Min stay (nights)', 'calendarista-marina-lite')}
              description={wp.i18n.__('Shortest stay allowed when arriving in these dates. Empty = no minimum.', 'calendarista-marina-lite')}
              value={form.minStay}
              onChange={(value) => setForm({ ...form, minStay: value === '' ? '' : Number(value) })}
              min={0}
            />
            <NumberInput
              label={wp.i18n.__('Max stay (nights)', 'calendarista-marina-lite')}
              description={wp.i18n.__('Longest stay allowed. Empty = no maximum.', 'calendarista-marina-lite')}
              value={form.maxStay}
              onChange={(value) => setForm({ ...form, maxStay: value === '' ? '' : Number(value) })}
              min={0}
            />
          </Group>
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setForm(null)}>
              {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
            </Button>
            <Button onClick={save} loading={saving} disabled={form.dateFrom === '' || form.dateTo === ''}>
              {wp.i18n.__('Save', 'calendarista-marina-lite')}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

// ── Plan detail (rules + tiers) ──────────────────────────────────────────

function PlanDetail({ plan, currency }: { plan: RatePlan; currency: string }) {
  const unit = useLengthUnit();
  const { data: rules, error: rulesError, reload: reloadRules } = useLoad(
    () => api.get<RateRule[]>(`rate-plans/${plan.id}/rules`),
    [plan.id],
  );
  const { data: tiers, error: tiersError, reload: reloadTiers } = useLoad(
    () => api.get<LosTier[]>(`rate-plans/${plan.id}/los-tiers`),
    [plan.id],
  );
  const [ruleForm, setRuleForm] = useState<RuleForm | null>(null);
  const [tierForm, setTierForm] = useState<{ id: number; minNights: number; mode: LosTier['mode']; amount: number } | null>(null);
  const [error, setError] = useState('');
  const [tierSaving, setTierSaving] = useState(false);

  const removeRule = async (rule: RateRule) => {
    if (!window.confirm(wp.i18n.__('Delete this rule?', 'calendarista-marina-lite'))) return;
    try {
      await api.del(`rate-plans/${plan.id}/rules/${rule.id}`);
      reloadRules();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  const saveTier = async () => {
    if (!tierForm) return;
    setTierSaving(true);
    setError('');
    const payload = { minNights: tierForm.minNights, mode: tierForm.mode, amount: tierForm.amount };
    try {
      if (tierForm.id > 0) {
        await api.put(`rate-plans/${plan.id}/los-tiers/${tierForm.id}`, payload);
      } else {
        await api.post(`rate-plans/${plan.id}/los-tiers`, payload);
      }
      setTierForm(null);
      reloadTiers();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setTierSaving(false);
    }
  };

  const removeTier = async (tier: LosTier) => {
    if (!window.confirm(wp.i18n.__('Delete this tier?', 'calendarista-marina-lite'))) return;
    try {
      await api.del(`rate-plans/${plan.id}/los-tiers/${tier.id}`);
      reloadTiers();
    } catch (e) {
      setError(messageOf(e));
    }
  };

  const tierLabel = (tier: LosTier) => {
    if (tier.mode === 'percent_discount') return `-${tier.amount}%`;
    if (tier.mode === 'flat_discount') return `-${money(tier.amount, currency)}`;
    return wp.i18n.__('nightly', 'calendarista-marina-lite') + ` ${money(tier.amount, currency)}`;
  };

  return (
    <Stack gap="sm" pl="md" pt="xs">
      <ErrorAlert message={error || rulesError || tiersError} />

      <Group justify="space-between">
        <Text fw={600}>{wp.i18n.__('Seasonal rates', 'calendarista-marina-lite')}</Text>
        <Button
          size="compact-sm"
          variant="light"
          onClick={() =>
            setRuleForm({
              id: 0,
              dateFrom: '',
              dateTo: '',
              days: [],
              arrivalDays: [],
              minStay: '',
              maxStay: '',
              price: 0,
              extraAdult: 0,
              extraChild: 0,
              priority: 0,
              lengthFrom: '',
              lengthTo: '',
            })
          }
        >
          {wp.i18n.__('Add rule', 'calendarista-marina-lite')}
        </Button>
      </Group>
      {(rules ?? []).length === 0 ? (
        <Text c="dimmed" size="sm">
          {wp.i18n.__('No rates yet — nights without a rule cannot be booked.', 'calendarista-marina-lite')}
        </Text>
      ) : (
        <Table striped>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>{wp.i18n.__('Window', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Days', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Boats', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Price', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Stay', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th>{wp.i18n.__('Priority', 'calendarista-marina-lite')}</Table.Th>
              <Table.Th />
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {(rules ?? []).map((rule) => (
              <Table.Tr key={rule.id}>
                <Table.Td>
                  {rule.dateFrom} → {rule.dateTo}
                </Table.Td>
                <Table.Td>{formatDays(rule.days)}</Table.Td>
                <Table.Td>
                  {rule.lengthFrom === null && rule.lengthTo === null
                    ? wp.i18n.__('All', 'calendarista-marina-lite')
                    : `${rule.lengthFrom === null ? 0 : formatLength(rule.lengthFrom, unit)} – ${rule.lengthTo === null ? '∞' : formatLength(rule.lengthTo, unit)}`}
                </Table.Td>
                <Table.Td>
                  {money(rule.price, currency)}
                  {plan.pricingBasis === 'per_length' ? ` / ${unit}` : ''}
                </Table.Td>
                <Table.Td>
                  {rule.minStay ?? 1}–{rule.maxStay ?? '∞'}
                </Table.Td>
                <Table.Td>{rule.priority}</Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button
                      size="compact-xs"
                      variant="light"
                      onClick={() =>
                        setRuleForm({
                          id: rule.id,
                          dateFrom: rule.dateFrom,
                          dateTo: rule.dateTo,
                          days: rule.days.length === 7 ? [] : rule.days.map(String),
                          arrivalDays: rule.arrivalDays.length === 7 ? [] : rule.arrivalDays.map(String),
                          minStay: rule.minStay ?? '',
                          maxStay: rule.maxStay ?? '',
                          price: rule.price,
                          extraAdult: rule.extraAdult,
                          extraChild: rule.extraChild,
                          priority: rule.priority,
                          lengthFrom: rule.lengthFrom ?? '',
                          lengthTo: rule.lengthTo ?? '',
                        })
                      }
                    >
                      {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                    </Button>
                    <Button size="compact-xs" variant="light" color="red" onClick={() => removeRule(rule)}>
                      {wp.i18n.__('Delete', 'calendarista-marina-lite')}
                    </Button>
                  </Group>
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      )}

      <Group justify="space-between" mt="sm">
        <Text fw={600}>{wp.i18n.__('Length-of-stay pricing', 'calendarista-marina-lite')}</Text>
        <Button
          size="compact-sm"
          variant="light"
          onClick={() => setTierForm({ id: 0, minNights: 7, mode: 'percent_discount', amount: 10 })}
        >
          {wp.i18n.__('Add tier', 'calendarista-marina-lite')}
        </Button>
      </Group>
      {(tiers ?? []).length === 0 ? (
        <Text c="dimmed" size="sm">
          {wp.i18n.__('No tiers — weekly/monthly stays price night by night.', 'calendarista-marina-lite')}
        </Text>
      ) : (
        <Table striped>
          <Table.Tbody>
            {(tiers ?? []).map((tier) => (
              <Table.Tr key={tier.id}>
                <Table.Td>
                  {tier.minNights}+ {wp.i18n.__('nights', 'calendarista-marina-lite')}
                </Table.Td>
                <Table.Td>{tierLabel(tier)}</Table.Td>
                <Table.Td>
                  <Group gap="xs" justify="flex-end">
                    <Button
                      size="compact-xs"
                      variant="light"
                      onClick={() => setTierForm({ id: tier.id, minNights: tier.minNights, mode: tier.mode, amount: tier.amount })}
                    >
                      {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                    </Button>
                    <Button size="compact-xs" variant="light" color="red" onClick={() => removeTier(tier)}>
                      {wp.i18n.__('Delete', 'calendarista-marina-lite')}
                    </Button>
                  </Group>
                </Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      )}

      <RuleModal planId={plan.id} perLength={plan.pricingBasis === 'per_length'} form={ruleForm} setForm={setRuleForm} onSaved={reloadRules} />

      <Modal
        opened={tierForm !== null}
        onClose={() => setTierForm(null)}
        title={tierForm && tierForm.id > 0 ? wp.i18n.__('Edit tier', 'calendarista-marina-lite') : wp.i18n.__('Add tier', 'calendarista-marina-lite')}
      >
        {tierForm && (
          <Stack>
            <NumberInput
              label={wp.i18n.__('From how many nights', 'calendarista-marina-lite')}
              description={wp.i18n.__('The discount applies to stays at least this long.', 'calendarista-marina-lite')}
              value={tierForm.minNights}
              onChange={(value) => setTierForm({ ...tierForm, minNights: Number(value) || 1 })}
              min={1}
            />
            <Select
              label={wp.i18n.__('Mode', 'calendarista-marina-lite')}
              description={wp.i18n.__('A percentage off, a fixed amount off the stay, or a different nightly price.', 'calendarista-marina-lite')}
              value={tierForm.mode}
              onChange={(value) => setTierForm({ ...tierForm, mode: (value as LosTier['mode']) ?? 'percent_discount' })}
              data={[
                { value: 'percent_discount', label: wp.i18n.__('Percent off lodging', 'calendarista-marina-lite') },
                { value: 'flat_discount', label: wp.i18n.__('Fixed amount off', 'calendarista-marina-lite') },
                { value: 'nightly_override', label: wp.i18n.__('Replace nightly rate', 'calendarista-marina-lite') },
              ]}
              allowDeselect={false}
            />
            <NumberInput
              label={wp.i18n.__('Amount', 'calendarista-marina-lite')}
              description={wp.i18n.__('The percentage, amount or nightly price for the mode above.', 'calendarista-marina-lite')}
              value={tierForm.amount}
              onChange={(value) => setTierForm({ ...tierForm, amount: Number(value) || 0 })}
              min={0}
              decimalScale={2}
            />
            <Group justify="flex-end">
              <Button variant="default" onClick={() => setTierForm(null)}>
                {wp.i18n.__('Cancel', 'calendarista-marina-lite')}
              </Button>
              <Button onClick={saveTier} loading={tierSaving}>
                {wp.i18n.__('Save', 'calendarista-marina-lite')}
              </Button>
            </Group>
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}

// ── Screen ───────────────────────────────────────────────────────────────

export default function Rates() {
  const { propertyId, property } = useProperties();
  const unit = useLengthUnit();
  const currency = property?.currency ?? 'USD';
  const { data: types } = useLoad(
    () => api.get<BerthType[]>(`berth-types${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const { data: plans, error: loadError, loading, reload } = useLoad(
    () => api.get<RatePlan[]>(`rate-plans${qs({ property_id: propertyId || undefined })}`),
    [propertyId],
  );
  const [planForm, setPlanForm] = useState<PlanForm | null>(null);
  const [openPlanId, setOpenPlanId] = useState<number>(0);
  const [error, setError] = useState('');

  const removePlan = async (plan: RatePlan) => {
    if (!window.confirm(wp.i18n.__('Delete this plan with all its rules and tiers?', 'calendarista-marina-lite'))) return;
    try {
      await api.del(`rate-plans/${plan.id}`);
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
        <Title order={3}>{wp.i18n.__('Rates', 'calendarista-marina-lite')}</Title>
        <Button
          disabled={noTypes}
          onClick={() =>
            setPlanForm({
              id: 0,
              name: '',
              berthTypeId: types?.[0]?.id ?? 0,
              pricingBasis: 'flat',
              chargeBerthLength: false,
              minLength: '',
              multihullPct: '',
            })
          }
        >
          {wp.i18n.__('Add rate plan', 'calendarista-marina-lite')}
        </Button>
      </Group>
      {noTypes && <Text c="dimmed">{wp.i18n.__('Create a berth type first.', 'calendarista-marina-lite')}</Text>}
      <ErrorAlert message={error || loadError} />
      {loading && !plans ? (
        <Loader />
      ) : (
        (plans ?? []).map((plan) => (
          <Card key={plan.id} withBorder padding="md">
            <Group justify="space-between">
              <div>
                <Text fw={700}>
                  {plan.name} <Text span c="dimmed">— {plan.typeName}</Text>
                </Text>
                <Text size="sm" c="dimmed">
                  {plan.pricingBasis === 'per_length' ? (unit === 'ft' ? wp.i18n.__('Priced per foot, per night', 'calendarista-marina-lite') : wp.i18n.__('Priced per metre, per night', 'calendarista-marina-lite')) : wp.i18n.__('Priced per night', 'calendarista-marina-lite')}
                </Text>
              </div>
              <Group gap="xs">
                <Button size="compact-sm" variant="light" onClick={() => setOpenPlanId(openPlanId === plan.id ? 0 : plan.id)}>
                  {openPlanId === plan.id ? wp.i18n.__('Close', 'calendarista-marina-lite') : wp.i18n.__('Rates & tiers', 'calendarista-marina-lite')}
                </Button>
                <Button
                  size="compact-sm"
                  variant="light"
                  onClick={() =>
                    setPlanForm({
                      id: plan.id,
                      name: plan.name,
                      berthTypeId: plan.berthTypeId,
                      pricingBasis: plan.pricingBasis,
                      chargeBerthLength: plan.chargeBerthLength,
                      minLength: plan.minLength ?? '',
                      multihullPct: plan.multihullPct ?? '',
                    })
                  }
                >
                  {wp.i18n.__('Edit', 'calendarista-marina-lite')}
                </Button>
                <Button size="compact-sm" variant="light" color="red" onClick={() => removePlan(plan)}>
                  {wp.i18n.__('Delete', 'calendarista-marina-lite')}
                </Button>
              </Group>
            </Group>
            {openPlanId === plan.id && <PlanDetail plan={plan} currency={currency} />}
          </Card>
        ))
      )}

      <PlanModal form={planForm} setForm={setPlanForm} types={types ?? []} onSaved={reload} />
    </Stack>
  );
}
