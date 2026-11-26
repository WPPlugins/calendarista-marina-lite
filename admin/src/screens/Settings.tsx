import { useEffect, useState } from 'react';
import { Alert, Anchor, Badge, Button, Card, ColorInput, Divider, Group, Loader, MultiSelect, PasswordInput, SegmentedControl, Stack, Switch, Text, TextInput, Title } from '@mantine/core';
import { __ } from '@wordpress/i18n';
import { api, ApiError, bootConfig } from '../api';
import type { CheckoutFields, FieldMode, MapTheme, Settings as SettingsData } from '../types';
import { ErrorAlert, messageOf, useLoad } from '../ui';


const DEFAULT_FIELDS: CheckoutFields = { phone: 'optional', vehicle: 'optional', arrivalTime: 'off', notes: 'optional', terms: 'off', termsUrl: '' };

/**
 * What the booking page asks guests for beyond name and email. The same
 * config is enforced by the server at checkout, so "Required" really is.
 */
function CheckoutFieldsCard({ value, onChange, disabled }: { value: CheckoutFields; onChange: (next: CheckoutFields) => void; disabled: boolean }) {
  const modes = [
    { value: 'off', label: wp.i18n.__('Off', 'calendarista-marina-lite') },
    { value: 'optional', label: wp.i18n.__('Optional', 'calendarista-marina-lite') },
    { value: 'required', label: wp.i18n.__('Required', 'calendarista-marina-lite') },
  ];
  const rows: Array<[keyof Omit<CheckoutFields, 'terms' | 'termsUrl'>, string, string]> = [
    ['phone', wp.i18n.__('Phone', 'calendarista-marina-lite'), wp.i18n.__('So you can reach a guest who is running late.', 'calendarista-marina-lite')],
    ['vehicle', wp.i18n.__('Vehicle registration', 'calendarista-marina-lite'), wp.i18n.__('Guests list every vehicle, separated by commas — handy for the gate or barrier.', 'calendarista-marina-lite')],
    ['arrivalTime', wp.i18n.__('Expected arrival time', 'calendarista-marina-lite'), wp.i18n.__('Helps you staff check-in and spot late arrivals.', 'calendarista-marina-lite')],
    ['notes', wp.i18n.__('Special requests', 'calendarista-marina-lite'), wp.i18n.__('A free-text box for anything else the guest wants you to know.', 'calendarista-marina-lite')],
  ];
  return (
    <Card withBorder padding="md">
      <Title order={5}>{wp.i18n.__('Checkout form', 'calendarista-marina-lite')}</Title>
      <Text size="xs" c="dimmed" mb="sm">{wp.i18n.__('What your booking page asks guests for, besides their name and email. You see every answer on the reservation and in the booking email.', 'calendarista-marina-lite')}</Text>
      <Stack gap="sm">
        {rows.map(([key, label, help]) => (
          <Group key={key} justify="space-between" wrap="nowrap" align="flex-start">
            <div style={{ flex: 1, minWidth: 0 }}>
              <Text size="sm" fw={500}>{label}</Text>
              <Text size="xs" c="dimmed">{help}</Text>
            </div>
            <SegmentedControl style={{ flexShrink: 0 }} size="xs" data={modes} value={value[key]} onChange={(mode) => onChange({ ...value, [key]: mode as FieldMode })} disabled={disabled} />
          </Group>
        ))}
        <Divider />
        <Switch
          label={wp.i18n.__('Guests must accept your terms and conditions', 'calendarista-marina-lite')}
          description={wp.i18n.__('Adds a required checkbox. The time they accepted is saved on the reservation.', 'calendarista-marina-lite')}
          checked={value.terms === 'required'}
          onChange={(e) => onChange({ ...value, terms: e.currentTarget.checked ? 'required' : 'off' })}
          disabled={disabled}
        />
        {value.terms === 'required' && (
          <TextInput
            label={wp.i18n.__('Terms page URL', 'calendarista-marina-lite')}
            description={wp.i18n.__('The checkbox links here. Leave empty for plain text.', 'calendarista-marina-lite')}
            placeholder="https://"
            value={value.termsUrl}
            onChange={(e) => onChange({ ...value, termsUrl: e.currentTarget.value })}
            disabled={disabled}
          />
        )}
      </Stack>
    </Card>
  );
}

export default function Settings() {
  const { data, error: loadError, loading, reload } = useLoad(() => api.get<SettingsData>('settings'));
  const [accessRoles, setAccessRoles] = useState<string[]>([]);
  const [berthLabel, setBerthLabel] = useState('');
  const [accentColor, setAccentColor] = useState('');
  const [mapTheme, setMapTheme] = useState<MapTheme>('auto');
  const [checkoutFields, setCheckoutFields] = useState<CheckoutFields>(DEFAULT_FIELDS);
  const [error, setError] = useState('');
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    if (data) {
      setAccessRoles(data.general.accessRoles);
      setBerthLabel(data.general.berthLabel);
      setAccentColor(data.general.accentColor ?? '');
      setMapTheme(data.general.mapTheme ?? 'auto');
      setCheckoutFields(data.general.checkoutFields ?? DEFAULT_FIELDS);
    }
  }, [data]);

  const save = async () => {
    setSaving(true);
    setError('');
    setSaved(false);
    try {
      await api.put('settings', { general: { accessRoles, berthLabel, accentColor, mapTheme, checkoutFields } });
      setSaved(true);
      reload();
    } catch (e) {
      setError(messageOf(e));
    } finally {
      setSaving(false);
    }
  };

  if (loading && !data) return <Loader />;

  return (
    <Stack maw={560}>
      <Title order={3}>{wp.i18n.__('Settings', 'calendarista-marina-lite')}</Title>
      <ErrorAlert message={error || loadError} />
      {saved && <Alert color="green">{wp.i18n.__('Saved.', 'calendarista-marina-lite')}</Alert>}
      {data && !data.canEdit && (
        <Alert color="yellow">
          {wp.i18n.__('Only the site owner can change these settings.', 'calendarista-marina-lite')}
        </Alert>
      )}
      <MultiSelect
        label={wp.i18n.__('Roles with access', 'calendarista-marina-lite')}
        description={wp.i18n.__('Administrators always keep access.', 'calendarista-marina-lite')}
        value={accessRoles}
        onChange={setAccessRoles}
        data={(data?.availableRoles ?? []).map((role) => ({ value: role.key, label: role.label }))}
        disabled={!data?.canEdit}
      />
      <TextInput
        label={wp.i18n.__('Default berth label', 'calendarista-marina-lite')}
        description={wp.i18n.__('What a bookable spot is called when a marina does not set its own — Berth, Slip, Mooring, Posto barca…', 'calendarista-marina-lite')}
        value={berthLabel}
        onChange={(e) => setBerthLabel(e.currentTarget.value)}
        disabled={!data?.canEdit}
      />
      <ColorInput
        label={wp.i18n.__('Brand color', 'calendarista-marina-lite')}
        description={wp.i18n.__('One accent for the booking map and every email — buttons, highlights, headers and links. Clear it to use the default green.', 'calendarista-marina-lite')}
        placeholder="#173f5f"
        maw={260}
        value={accentColor}
        onChange={setAccentColor}
        disabled={!data?.canEdit}
      />
      <div>
        <Text size="sm" fw={500}>{wp.i18n.__('Booking map theme', 'calendarista-marina-lite')}</Text>
        <Text size="xs" c="dimmed" mb={6}>{wp.i18n.__('Auto follows each visitor’s own device setting; Light or Dark force one look for everyone. This only affects the booking map on your site, never this admin.', 'calendarista-marina-lite')}</Text>
        <SegmentedControl
          value={mapTheme}
          onChange={(value) => setMapTheme(value as MapTheme)}
          disabled={!data?.canEdit}
          data={[
            { value: 'light', label: wp.i18n.__('Light', 'calendarista-marina-lite') },
            { value: 'auto', label: wp.i18n.__('Auto', 'calendarista-marina-lite') },
            { value: 'dark', label: wp.i18n.__('Dark', 'calendarista-marina-lite') },
          ]}
        />
      </div>
      <CheckoutFieldsCard value={checkoutFields} onChange={setCheckoutFields} disabled={!data?.canEdit} />
      <Group justify="flex-end">
        <Button onClick={save} loading={saving} disabled={!data?.canEdit}>
          {wp.i18n.__('Save', 'calendarista-marina-lite')}
        </Button>
      </Group>
    </Stack>
  );
}
