import { useEffect, useState } from 'react';
import { Alert, Button, Card, Group, NumberInput, Stack, Switch, Table, Text, TextInput } from '@mantine/core';
import { __, sprintf } from '@wordpress/i18n';
import { api, qs } from '../api';
import { ErrorAlert, messageOf, money } from '../ui';

/**
 * The municipal tourist tax: its per-property rules and the comune-ready
 * monthly report. Rules are configurable, never hard-coded — two marinas of
 * one owner can sit in two towns with different rates, exemptions and caps.
 */

export interface TouristTaxConfig {
  enabled: boolean;
  perPersonNight: number;
  childrenExempt: boolean;
  maxNights: number;
  online: boolean;
  label: string;
}

interface ReportLine {
  ref: string;
  guestName: string;
  arrival: string;
  nights: number;
  taxedNights: number;
  taxablePersons: number;
  exemptChildren: number;
  amount: number;
  currency: string;
}

export function downloadText(filename: string, content: string, mime = 'text/plain'): void {
  const blob = new Blob([content], { type: `${mime};charset=utf-8` });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  link.click();
  URL.revokeObjectURL(url);
}

interface Props {
  propertyId: number;
  currency: string;
  /** The rules as last saved. */
  saved: TouristTaxConfig;
  onSaved: () => void;
}

export default function TouristTaxPanel({ propertyId, currency, saved: persisted, onSaved }: Props) {
  const [tax, setTax] = useState<TouristTaxConfig>(persisted);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);
  const [month, setMonth] = useState(() => new Date().toISOString().slice(0, 7));
  const [report, setReport] = useState<{ lines: ReportLine[]; totalAmount: number; totalPersonNights: number } | null>(null);
  const [loadingReport, setLoadingReport] = useState(false);

  useEffect(() => setTax(persisted), [persisted]);

  const saveConfig = async () => {
    setSaving(true);
    setError('');
    setSaved(false);
    try {
      await api.put('compliance/config', { property_id: propertyId, touristTax: tax });
      setSaved(true);
      onSaved();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  const loadReport = async () => {
    setLoadingReport(true);
    setError('');
    try {
      setReport(await api.get(`compliance/tourist-tax-report${qs({ property_id: propertyId, month })}`));
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setLoadingReport(false);
    }
  };

  const downloadReportCsv = () => {
    if (!report) return;
    const header = 'ref,guest,arrival,nights,taxed_nights,taxable_persons,exempt_children,amount,currency';
    const rows = report.lines.map((line) =>
      [line.ref, `"${line.guestName.replace(/"/g, '""')}"`, line.arrival, line.nights, line.taxedNights, line.taxablePersons, line.exemptChildren, line.amount.toFixed(2), line.currency].join(','),
    );
    downloadText(`tourist-tax-${month}.csv`, [header, ...rows].join('\n'), 'text/csv');
  };

  let onlineLabel = wp.i18n.__('Include in the booking total (off = collected separately on arrival)', 'calendarista-marina-lite');

  return (
    <>
      <ErrorAlert message={error} />
      <Card withBorder padding="md">
        <Group justify="space-between" mb="xs">
          <Text fw={600}>{wp.i18n.__('Tourist tax', 'calendarista-marina-lite')}</Text>
          <Button size="compact-sm" onClick={() => void saveConfig()} loading={saving}>
            {wp.i18n.__('Save', 'calendarista-marina-lite')}
          </Button>
        </Group>
        {saved && <Alert color="green" p="xs" mb="xs">{wp.i18n.__('Saved.', 'calendarista-marina-lite')}</Alert>}
        <Stack gap="xs">
          <Switch
            label={wp.i18n.__('Charge tourist tax', 'calendarista-marina-lite')}
            checked={tax.enabled}
            onChange={(e) => setTax({ ...tax, enabled: e.currentTarget.checked })}
          />
          <Group grow>
            <NumberInput
              label={sprintf(wp.i18n.__('Per person per night (%s)', 'calendarista-marina-lite'), currency)}
              value={tax.perPersonNight}
              onChange={(value) => setTax({ ...tax, perPersonNight: Number(value) || 0 })}
              min={0}
              decimalScale={2}
            />
            <NumberInput
              label={wp.i18n.__('Taxed nights cap (0 = unlimited)', 'calendarista-marina-lite')}
              description={wp.i18n.__('Many towns only tax the first nights of a stay, e.g. 7.', 'calendarista-marina-lite')}
              value={tax.maxNights}
              onChange={(value) => setTax({ ...tax, maxNights: Number(value) || 0 })}
              min={0}
            />
            <TextInput
              label={wp.i18n.__('Label', 'calendarista-marina-lite')}
              description={wp.i18n.__('How the tax is named to guests, e.g. “City tax”.', 'calendarista-marina-lite')}
              placeholder={wp.i18n.__('Tourist tax', 'calendarista-marina-lite')}
              value={tax.label}
              onChange={(e) => setTax({ ...tax, label: e.currentTarget.value })}
            />
          </Group>
          <Group>
            <Switch
              label={wp.i18n.__('Children exempt', 'calendarista-marina-lite')}
              description={wp.i18n.__('Children in the party pay no tourist tax.', 'calendarista-marina-lite')}
              checked={tax.childrenExempt}
              onChange={(e) => setTax({ ...tax, childrenExempt: e.currentTarget.checked })}
            />
            <Switch label={onlineLabel} checked={tax.online} onChange={(e) => setTax({ ...tax, online: e.currentTarget.checked })} />
          </Group>
        </Stack>
      </Card>

      <Card withBorder padding="md">
        <Text fw={600} mb="xs">
          {wp.i18n.__('Monthly tourist tax report', 'calendarista-marina-lite')}
        </Text>
        <Text size="xs" c="dimmed" mb="sm">
          {wp.i18n.__('Stays counted by arrival month. Amounts come from what each booking was actually charged; rate changes never rewrite history.', 'calendarista-marina-lite')}
        </Text>
        <Group align="flex-end" mb="sm">
          <TextInput type="month" label={wp.i18n.__('Month', 'calendarista-marina-lite')} value={month} onChange={(e) => setMonth(e.currentTarget.value)} w={160} />
          <Button variant="light" onClick={() => void loadReport()} loading={loadingReport}>
            {wp.i18n.__('Load', 'calendarista-marina-lite')}
          </Button>
          {report && report.lines.length > 0 && (
            <Button variant="light" onClick={downloadReportCsv}>
              {wp.i18n.__('Download CSV', 'calendarista-marina-lite')}
            </Button>
          )}
        </Group>
        {report &&
          (report.lines.length === 0 ? (
            <Text size="sm" c="dimmed">
              {wp.i18n.__('No arrivals in this month.', 'calendarista-marina-lite')}
            </Text>
          ) : (
            <>
              <Table striped>
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>{wp.i18n.__('Ref', 'calendarista-marina-lite')}</Table.Th>
                    <Table.Th>{wp.i18n.__('Guest', 'calendarista-marina-lite')}</Table.Th>
                    <Table.Th>{wp.i18n.__('Arrival', 'calendarista-marina-lite')}</Table.Th>
                    <Table.Th>{wp.i18n.__('Taxed nights × persons', 'calendarista-marina-lite')}</Table.Th>
                    <Table.Th>{wp.i18n.__('Amount', 'calendarista-marina-lite')}</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {report.lines.map((line) => (
                    <Table.Tr key={line.ref}>
                      <Table.Td>{line.ref}</Table.Td>
                      <Table.Td>{line.guestName || '—'}</Table.Td>
                      <Table.Td>{line.arrival}</Table.Td>
                      <Table.Td>
                        {line.taxedNights} × {line.taxablePersons}
                        {line.exemptChildren > 0 && (
                          <Text span size="xs" c="dimmed">
                            {' '}
                            (+{line.exemptChildren} {wp.i18n.__('exempt', 'calendarista-marina-lite')})
                          </Text>
                        )}
                      </Table.Td>
                      <Table.Td>{money(line.amount, line.currency)}</Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
              <Group justify="flex-end" mt="xs">
                <Text fw={700}>
                  {report.totalPersonNights} {wp.i18n.__('person-nights', 'calendarista-marina-lite')} · {money(report.totalAmount, currency)}
                </Text>
              </Group>
            </>
          ))}
      </Card>
    </>
  );
}
